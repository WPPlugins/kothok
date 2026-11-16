<?php
/**
 * Selling in chat: Kothok creates and cancels cash-on-delivery orders here.
 *
 * Phase 1 is cash on delivery only. Kothok calls 3 routes, each with an
 * Ed25519-signed body (see Kothok_Orders::verify and
 * contract/site-contract-v1.json):
 *
 *   POST kothok/v1/orders/ping    orders.ping    Kothok checks it can reach the site.
 *   POST kothok/v1/orders         orders.create  A chat order becomes a WooCommerce order.
 *   POST kothok/v1/orders/cancel  orders.cancel  Kothok cancels an order it created.
 *
 * The plugin limits what Kothok can do, so a backend bug or a leaked signing
 * key cannot put arbitrary orders in the merchant's books:
 *
 * - Prices come from WooCommerce (add_product, calculate_totals). The plugin
 *   never writes the prices in the request. When the total differs from the
 *   chat quote, the plugin still creates the order and the answer sets
 *   price_changed, so Kothok can flag the order for the merchant.
 * - Only published, purchasable, in-stock products. A variation must belong
 *   to the product named with it.
 * - The delivery fee must be one the merchant published in Kothok (status
 *   delivery_fees).
 * - Kothok can cancel only the orders it created (meta _kothok_order), only
 *   from pending, on-hold or processing, and never a paid order.
 *
 * All order changes go through the WooCommerce order CRUD, so the code works
 * with both order storages (posts and HPOS). The plugin never logs requests
 * or customer data, and answers carry no customer data.
 *
 * @package Kothok
 */

defined( 'ABSPATH' ) || exit;

class Kothok_Selling {

	const NAMESPACE_V1 = 'kothok/v1';

	const OP_PING   = 'orders.ping';
	const OP_CREATE = 'orders.create';
	const OP_CANCEL = 'orders.cancel';
	const GATE      = 'selling_enabled';

	// The ops this plugin answers. Kothok gets this list when selling is switched on.
	const CAPABILITIES = array( 'orders.ping.v1', 'orders.create.v1', 'orders.cancel.v1' );

	const CREATED_VIA = 'kothok';
	const META_REF    = '_kothok_order_ref';
	const META_TOKEN  = '_kothok_order';
	const META_IDEM   = '_kothok_idem';

	// One create per idempotency key at a time. The lock is an options row,
	// taken with INSERT IGNORE the same way as in Kothok_Jobs::lock.
	const LOCK_PREFIX  = 'kothok_order_lock_';
	const LOCK_SECONDS = 30;

	// Maximum orders.create calls per minute for each site. Only requests that
	// pass the signature check count.
	const RATE_LIMIT  = 30;
	const RATE_PREFIX = 'kothok_order_rate_';
	const RATE_QUEUE  = 'order_rate';

	// At most one status refresh per REFRESH_TTL for each reason, so even
	// Kothok cannot make the site call Kothok on every request.
	const FEES_REFRESHED = 'kothok_claim_fees_refresh';
	const GATE_REFRESHED = 'kothok_claim_selling_refresh';
	const REFRESH_TTL    = 300;

	// Same limits as Kothok's chat orders (order_store.py MAX_ITEMS, MAX_QUANTITY).
	const MAX_ITEMS    = 10;
	const MAX_QUANTITY = 50;

	const CANCELLABLE = array( 'pending', 'on-hold', 'processing' );

	// WooCommerce's checkout draft status (Blocks checkout); see draft_first().
	const DRAFT = 'checkout-draft';

	/** @var array<string,string> Locks this request holds: name => value. */
	private static $held = array();

	public static function init() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_filter( 'woocommerce_email_enabled_customer_processing_order', array( __CLASS__, 'customer_email' ), 10, 2 );
	}

	public static function register_routes() {
		$routes = array(
			'/orders/ping'   => 'ping',
			'/orders'        => 'create',
			'/orders/cancel' => 'cancel',
		);
		foreach ( $routes as $route => $callback ) {
			register_rest_route(
				self::NAMESPACE_V1,
				$route,
				array(
					'methods'             => 'POST',
					// Public on purpose: Kothok's server calls these routes, not a
					// logged-in user. Each callback answers 401 unless the raw
					// body passes all of these checks: a valid Ed25519 signature
					// by a key that Kothok published, a time within 5 minutes, a
					// nonce not used in the last 10 minutes, this site's address
					// as "aud" and this route's "op". To create or cancel an
					// order, Kothok and the merchant (in Settings) must also
					// switch selling on. See signed() and Kothok_Orders::verify().
					'permission_callback' => '__return_true',
					'callback'            => array( __CLASS__, $callback ),
				)
			);
		}
	}

	/** False when the merchant turned WooCommerce's customer emails off for chat orders. */
	public static function customer_email( $enabled, $order ) {
		if ( $enabled && $order instanceof WC_Order && self::CREATED_VIA === $order->get_created_via() ) {
			$settings = Kothok_Options::settings();
			return (bool) $settings['selling_customer_emails'];
		}
		return $enabled;
	}

	// ------------------------------------------------------------------
	// Routes
	// ------------------------------------------------------------------

	public static function ping( WP_REST_Request $request ) {
		// No gate: Kothok pings while the merchant switches selling on.
		$data = self::signed( $request, self::OP_PING, null );
		if ( $data instanceof WP_REST_Response ) {
			return $data;
		}
		$hpos = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		return self::answer(
			array(
				'ok'               => true,
				'plugin_version'   => KOTHOK_VERSION,
				'wc_version'       => defined( 'WC_VERSION' ) ? WC_VERSION : '',
				'hpos'             => (bool) $hpos,
				'currency'         => get_woocommerce_currency(),
				'tax_enabled'      => wc_tax_enabled(),
				'tax_display_shop' => self::prices_include_tax() ? 'incl' : 'excl',
			)
		);
	}

	public static function create( WP_REST_Request $request ) {
		$data = self::signed( $request, self::OP_CREATE, self::GATE );
		if ( $data instanceof WP_REST_Response ) {
			return $data;
		}
		if ( ! self::within_rate() ) {
			return self::error( 429, 'rate_limited', 'Too many orders a minute for this site.' );
		}
		$input = self::parse_create( $data );
		if ( $input instanceof WP_REST_Response ) {
			return $input;
		}

		$lock = self::LOCK_PREFIX . $input['idempotency_key'];
		if ( ! self::lock( $lock ) ) {
			$response = self::error( 409, 'in_progress', 'An order with this idempotency key is being created.' );
			$response->header( 'Retry-After', '2' );
			return $response;
		}
		try {
			$existing = self::find_by_idempotency_key( $input['idempotency_key'] );
			if ( $existing ) {
				if ( $existing->has_status( self::DRAFT ) ) {
					// A create that died after the write: finish it as pending,
					// so WooCommerce's draft cleanup never deletes it.
					self::hold( $existing->get_id(), __( 'Kothok could not finish this chat order. Check its lines and totals, then confirm it by hand.', 'kothok' ) );
					$finished = self::fresh_order( $existing->get_id() );
					$existing = $finished ? $finished : $existing;
				}
				return self::created( $existing, $input['expected_total'], true );
			}
			return self::create_order( $input );
		} finally {
			self::unlock( $lock );
		}
	}

	public static function cancel( WP_REST_Request $request ) {
		$data = self::signed( $request, self::OP_CANCEL, self::GATE );
		if ( $data instanceof WP_REST_Response ) {
			return $data;
		}
		// Kothok sends exactly one of id and idempotency_key. The key is for a
		// create that timed out at Kothok after WooCommerce wrote the order. The
		// shopper can cancel before Kothok gets the order id.
		$has_id  = isset( $data['id'] );
		$has_key = isset( $data['idempotency_key'] );
		if ( $has_id === $has_key ) {
			return self::error( 422, 'bad_request', 'Send exactly one of id and idempotency_key.' );
		}
		if ( $has_id ) {
			$id = self::positive_int( $data['id'] );
			if ( ! $id ) {
				return self::error( 422, 'bad_request', 'id must be an order id.' );
			}
			$order = wc_get_order( $id );
		} else {
			$key = $data['idempotency_key'];
			if ( ! is_string( $key ) || ! preg_match( '/^[0-9a-f]{64}$/', $key ) ) {
				return self::error( 422, 'bad_request', 'idempotency_key must be 64 lowercase hex characters.' );
			}
			$order = self::find_by_idempotency_key( $key );
		}
		if ( ! $order instanceof WC_Order || 'shop_order' !== $order->get_type() || '' === (string) $order->get_meta( self::META_TOKEN ) ) {
			return self::error( 404, 'not_kothok_order', 'No order created by Kothok has this id or key.' );
		}
		if ( self::is_paid( $order ) ) {
			return self::error( 409, 'paid', 'The order is paid; a refund is the merchant\'s call.' );
		}
		if ( $order->has_status( 'cancelled' ) ) {
			// A retry of a cancel that went through.
			return self::answer( array( 'id' => $order->get_id(), 'status' => $order->get_status() ) );
		}
		if ( ! $order->has_status( self::CANCELLABLE ) ) {
			return self::error( 409, 'not_cancellable', 'Only pending, on-hold and processing orders can be cancelled.' );
		}
		// WooCommerce puts reduced stock back on the change to cancelled.
		$order->update_status( 'cancelled', __( 'Cancelled by Kothok.', 'kothok' ) );
		return self::answer( array( 'id' => $order->get_id(), 'status' => $order->get_status() ) );
	}

	// ------------------------------------------------------------------
	// Signature and answers
	// ------------------------------------------------------------------

	/**
	 * The decoded body when Kothok signed the request for this op, now.
	 * Otherwise, the response to send. Nothing is read until the headers look
	 * like a signature, so a stranger's request costs no option read.
	 *
	 * @return array|WP_REST_Response
	 */
	private static function signed( WP_REST_Request $request, $op, $gate ) {
		$key_id    = $request->get_header( 'x_kothok_key_id' );
		$signature = $request->get_header( 'x_kothok_signature' );
		if ( ! Kothok_Orders::well_formed( $key_id, $signature ) ) {
			return self::unauthorized();
		}
		$body = $request->get_body();
		// Check the signature first, with no gate. For a request that Kothok did
		// not sign, nothing below runs, not even a status refresh.
		if ( ! Kothok_Orders::verify( $body, $key_id, $signature, $op, null ) ) {
			return self::unauthorized();
		}
		if ( null !== $gate ) {
			if ( ! self::gate_open( $gate ) ) {
				return self::unauthorized();
			}
			$settings = Kothok_Options::settings();
			if ( ! $settings['selling_enabled'] ) {
				// Kothok's own flag is on, but the merchant did not agree, or
				// switched selling off while Kothok's answer was in the cache.
				return self::error( 403, 'selling_off', 'Selling in chat is switched off on this site.' );
			}
		}
		return (array) json_decode( $body, true );
	}

	/**
	 * True when Kothok's status flag $gate is on. If the merchant switched
	 * selling on but the cached status still says off, read status again, at
	 * most once per REFRESH_TTL. Call only after a valid signature.
	 */
	private static function gate_open( $gate ) {
		$status = (array) get_option( Kothok_Options::STATUS, array() );
		if ( ! empty( $status[ $gate ] ) ) {
			return true;
		}
		$settings = Kothok_Options::settings();
		if ( $settings['selling_enabled'] && Kothok_Options::is_connected() && Kothok_Orders::claim( self::GATE_REFRESHED, self::REFRESH_TTL ) ) {
			Kothok_Api::status( Kothok_Api::INTERACTIVE_TIMEOUT );
			$status = (array) get_option( Kothok_Options::STATUS, array() );
		}
		return ! empty( $status[ $gate ] );
	}

	private static function unauthorized() {
		return self::answer( array( 'code' => 'unauthorized' ), 401 );
	}

	private static function error( $code, $slug, $message, array $lines = array() ) {
		$body = array(
			'code'    => $slug,
			'message' => $message,
		);
		if ( $lines ) {
			$body['lines'] = $lines;
		}
		return self::answer( $body, $code );
	}

	private static function answer( array $body, $code = 200 ) {
		$response = new WP_REST_Response( $body, $code );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	// ------------------------------------------------------------------
	// orders.create
	// ------------------------------------------------------------------

	/**
	 * The create request, checked and cleaned, or the 422 to send.
	 *
	 * @return array|WP_REST_Response
	 */
	private static function parse_create( array $data ) {
		if ( ! empty( $data['pay_online'] ) ) {
			return self::error( 422, 'pay_online_unsupported', 'This plugin version takes cash-on-delivery orders only.' );
		}
		$bad = function ( $what ) {
			return Kothok_Selling::error( 422, 'bad_request', $what );
		};
		$key = isset( $data['idempotency_key'] ) ? $data['idempotency_key'] : '';
		if ( ! is_string( $key ) || ! preg_match( '/^[0-9a-f]{64}$/', $key ) ) {
			return $bad( 'idempotency_key must be 64 lowercase hex characters.' );
		}
		// Kothok's refs are "KO-123456" and its tokens "<id>.<ref>.<hex>".
		foreach ( array( 'order_ref' => 64, 'token' => 128 ) as $field => $max ) {
			if ( empty( $data[ $field ] ) || ! is_string( $data[ $field ] ) || ! preg_match( '/^[A-Za-z0-9._-]{1,' . $max . '}$/', $data[ $field ] ) ) {
				return $bad( $field . ' is missing, too long or has characters other than letters, digits, ".", "_" and "-".' );
			}
		}
		$currency = isset( $data['currency'] ) && is_string( $data['currency'] ) ? strtoupper( $data['currency'] ) : '';
		if ( ! preg_match( '/^[A-Z]{3}$/', $currency ) ) {
			return $bad( 'currency must be an ISO 4217 code.' );
		}
		$expected = isset( $data['expected_total'] ) ? self::cents( $data['expected_total'] ) : null;
		if ( null === $expected ) {
			return $bad( 'expected_total must be a decimal amount.' );
		}
		$customer = isset( $data['customer'] ) && is_array( $data['customer'] ) ? $data['customer'] : null;
		if ( ! $customer || empty( $customer['name'] ) || ! is_string( $customer['name'] ) ) {
			return $bad( 'customer.name is required.' );
		}
		foreach ( array( 'phone', 'email', 'address' ) as $field ) {
			if ( isset( $customer[ $field ] ) && ! is_string( $customer[ $field ] ) ) {
				return $bad( 'customer.' . $field . ' must be text.' );
			}
		}
		if ( isset( $data['note'] ) && ! is_string( $data['note'] ) ) {
			return $bad( 'note must be text.' );
		}
		$items = isset( $data['items'] ) && is_array( $data['items'] ) ? array_values( $data['items'] ) : array();
		if ( ! $items || count( $items ) > self::MAX_ITEMS ) {
			return $bad( 'items must hold 1 to ' . self::MAX_ITEMS . ' lines.' );
		}
		$lines = array();
		foreach ( $items as $item ) {
			$product_id   = is_array( $item ) && isset( $item['product_id'] ) ? self::positive_int( $item['product_id'] ) : 0;
			$variation_id = is_array( $item ) && isset( $item['variation_id'] ) ? self::positive_int( $item['variation_id'] ) : 0;
			$quantity     = is_array( $item ) && isset( $item['quantity'] ) ? self::positive_int( $item['quantity'] ) : 0;
			if ( ! $product_id || $quantity < 1 || $quantity > self::MAX_QUANTITY
				|| ( isset( $item['variation_id'] ) && null !== $item['variation_id'] && ! $variation_id )
				|| ( isset( $item['option'] ) && ! is_string( $item['option'] ) ) ) {
				return $bad( 'Each item needs product_id, an optional variation_id and a quantity of 1 to ' . self::MAX_QUANTITY . '.' );
			}
			$lines[] = array(
				'product_id'   => $product_id,
				// Kothok sends the product id again for a simple product.
				'variation_id' => $variation_id === $product_id ? 0 : $variation_id,
				'quantity'     => $quantity,
				'option'       => isset( $item['option'] ) ? self::text( $item['option'], 200 ) : '',
			);
		}
		$delivery = null;
		if ( isset( $data['delivery'] ) && null !== $data['delivery'] ) {
			$fee = is_array( $data['delivery'] ) ? $data['delivery'] : array();
			$cents = isset( $fee['amount'] ) ? self::cents( $fee['amount'] ) : null;
			$label = isset( $fee['label'] ) && is_string( $fee['label'] ) ? self::text( $fee['label'], 200 ) : '';
			if ( '' === $label || null === $cents ) {
				return $bad( 'delivery needs a label and an amount.' );
			}
			$delivery = array(
				'label' => $label,
				'cents' => $cents,
			);
		}
		return array(
			'idempotency_key' => $key,
			'order_ref'       => $data['order_ref'],
			'token'           => $data['token'],
			'currency'        => $currency,
			'expected_total'  => $expected,
			'customer'        => array(
				'name'    => self::text( $customer['name'], 200 ),
				'phone'   => isset( $customer['phone'] ) ? self::text( $customer['phone'], 40 ) : '',
				'email'   => isset( $customer['email'] ) && is_email( $customer['email'] ) ? sanitize_email( $customer['email'] ) : '',
				'address' => isset( $customer['address'] ) ? self::text( $customer['address'], 500, true ) : '',
			),
			'note'            => isset( $data['note'] ) ? self::text( $data['note'], 1000, true ) : '',
			'lines'           => $lines,
			'delivery'        => $delivery,
		);
	}

	/**
	 * Check the products and match the fee. Then build the order, let
	 * WooCommerce calculate the totals, save it and move it to processing.
	 * The move to processing reduces stock.
	 */
	private static function create_order( array $input ) {
		if ( get_woocommerce_currency() !== $input['currency'] ) {
			return self::error( 409, 'currency_mismatch', 'The store sells in another currency.' );
		}
		$products = self::resolve_lines( $input['lines'] );
		if ( $products instanceof WP_REST_Response ) {
			return $products;
		}
		if ( null !== $input['delivery'] && ! self::fee_published( $input['delivery'] ) ) {
			return self::error( 422, 'bad_delivery_fee', 'The delivery fee is not one of the fees set in Kothok.' );
		}

		// Build the order in memory first. Nothing goes to the database until
		// every prop, line, address, _kothok_* meta and a provisional total is
		// set. The first write occurs in calculate_totals(). WooCommerce cannot
		// calculate totals without a save, and its update_taxes() saves before
		// it sets the final totals. That first save creates the order, and
		// WooCommerce saves the lines only after the create.
		//
		// So that "woocommerce_new_order" listeners (ERP, webhooks) see the
		// full order, the order starts as checkout-draft where WooCommerce
		// defers that hook for drafts. That is 9.2 and later, in both storages
		// (see draft_first()). The hook then fires on the move to pending, when
		// the lines and totals are in the database. On older WooCommerce, the
		// hook fires at the create. It then has the provisional total and the
		// meta but not the lines, the same as WooCommerce's own checkout.
		//
		// A failure before the first write leaves nothing in the database.
		// After the first write, the plugin never deletes the order.
		$incomplete = false;
		try {
			$order = new WC_Order();
			$order->set_created_via( self::CREATED_VIA );
			$order->set_status( self::draft_first() ? self::DRAFT : 'pending' );
			$order->set_customer_id( 0 );
			$order->set_currency( $input['currency'] );
			$order->set_prices_include_tax( 'yes' === get_option( 'woocommerce_prices_include_tax' ) );
			$provisional = 0.0;
			foreach ( $input['lines'] as $index => $line ) {
				$item         = self::line_item( $products[ $index ], $line );
				$provisional += (float) $item->get_total();
				$order->add_item( $item );
			}
			self::set_customer( $order, $input['customer'] );
			if ( null !== $input['delivery'] ) {
				$shipping = new WC_Order_Item_Shipping();
				$shipping->set_method_title( $input['delivery']['label'] );
				$shipping->set_method_id( 'flat_rate' );
				$shipping->set_total( self::money( $input['delivery']['cents'] ) );
				$order->add_item( $shipping );
				$order->set_shipping_total( self::money( $input['delivery']['cents'] ) );
				$provisional += $input['delivery']['cents'] / 100;
			}
			// Before tax; calculate_totals() sets the real total right after.
			$order->set_total( $provisional );
			$order->set_payment_method( 'cod' );
			$order->set_payment_method_title( self::cod_title() );
			$order->update_meta_data( self::META_REF, $input['order_ref'] );
			$order->update_meta_data( self::META_TOKEN, $input['token'] );
			$order->update_meta_data( self::META_IDEM, $input['idempotency_key'] );
			if ( '' !== $input['note'] ) {
				$order->set_customer_note( $input['note'] );
			}
			$order->calculate_totals( true );
		} catch ( Throwable $e ) {
			if ( ! isset( $order ) || ! $order instanceof WC_Order || ! $order->get_id() ) {
				// Nothing was written. Log only the exception class, because
				// messages can contain what the shopper typed.
				self::log( 'Kothok order not created: ' . get_class( $e ) );
				return self::error( 500, 'create_failed', 'WooCommerce could not create the order.' );
			}
			// The order was written, then a step failed. Keep it as pending for
			// the merchant to check. A retry with the same key finds it.
			self::log( 'Kothok order saved, then failed: ' . get_class( $e ) );
			$incomplete = true;
		}
		if ( ! $order->get_id() ) {
			// WC_Order::save() catches its own exceptions and logs them.
			self::log( 'Kothok order not created: save failed' );
			return self::error( 500, 'create_failed', 'WooCommerce could not create the order.' );
		}
		if ( $incomplete ) {
			self::hold( $order->get_id(), __( 'Kothok could not finish this chat order. Check its lines and totals, then confirm it by hand.', 'kothok' ) );
		} else {
			self::confirm( $order->get_id(), self::cents( $order->get_total() ), count( $order->get_items() ) );
		}
		$fresh = self::fresh_order( $order->get_id() );
		return self::created( $fresh ? $fresh : $order, $input['expected_total'], false );
	}

	/**
	 * True when a new order starts as checkout-draft. WooCommerce must defer
	 * "woocommerce_new_order" for a draft on create and fire it on the move
	 * out of draft. Versions 9.2 and later do so in both the posts and the
	 * HPOS data stores (checked in the 7.0, 8.x, 9.1 and 9.2 sources). The
	 * status must also be registered. WooCommerce's bundled Blocks registers it.
	 */
	private static function draft_first() {
		return defined( 'WC_VERSION' ) && version_compare( WC_VERSION, '9.2', '>=' )
			&& array_key_exists( 'wc-' . self::DRAFT, wc_get_order_statuses() );
	}

	/**
	 * Confirm the written order: check it, move it to pending, then to processing.
	 *
	 * First, read the order back from the database. Compare its total and line
	 * count with the values from calculate_totals(). If they differ, the order
	 * stays pending for the merchant.
	 *
	 * A draft moves to pending first, so WooCommerce's pending-to-processing
	 * step runs as for any order. That step reduces stock and sends the admin
	 * "new order" email. A failure leaves the order pending with a note, and
	 * the plugin never deletes it. update_status() catches and logs exceptions
	 * itself, so the code reads back each result.
	 */
	private static function confirm( $id, $total_cents, $item_count ) {
		$fresh = self::fresh_order( $id );
		if ( ! $fresh ) {
			self::log( 'Kothok order left as is: it could not be read back' );
			return;
		}
		if ( self::cents( $fresh->get_total() ) !== $total_cents || count( $fresh->get_items() ) !== $item_count ) {
			self::log( 'Kothok order left pending: the saved order differs from the computed one' );
			self::hold( $id, __( 'Kothok found that this chat order as saved differs from the order it computed (total or lines). Check it, then confirm it by hand.', 'kothok' ) );
			return;
		}
		if ( ! self::to_pending( $fresh ) ) {
			self::log( 'Kothok order left in draft: the move to pending did not save' );
			return;
		}
		try {
			$fresh->update_status( 'processing', __( 'Order taken in the Kothok chat, cash on delivery.', 'kothok' ) );
		} catch ( Throwable $e ) {
			self::log( 'Kothok order left pending: ' . get_class( $e ) );
		}
		$after = self::fresh_order( $id );
		if ( $after && ! $after->has_status( 'processing' ) ) {
			self::log( 'Kothok order left pending: status change did not save' );
			$after->add_order_note( __( 'Kothok could not move this chat order to processing. Check it and confirm it by hand.', 'kothok' ) );
		}
	}

	/** Leave the order pending with a note for the merchant. Out of draft, WooCommerce never cleans it up. */
	private static function hold( $id, $note ) {
		$fresh = self::fresh_order( $id );
		if ( ! $fresh ) {
			return;
		}
		self::to_pending( $fresh );
		$fresh = self::fresh_order( $id );
		if ( $fresh ) {
			$fresh->add_order_note( $note );
		}
	}

	/** Move a draft to pending. True when the order is pending now or was pending before. */
	private static function to_pending( WC_Order $order ) {
		if ( $order->has_status( self::DRAFT ) ) {
			try {
				$order->update_status( 'pending' );
			} catch ( Throwable $e ) {
				self::log( 'Kothok order not moved out of draft: ' . get_class( $e ) );
			}
			$order = self::fresh_order( $order->get_id() );
		}
		return $order && $order->has_status( 'pending' );
	}

	/** The order as stored, not as cached in this request. */
	private static function fresh_order( $id ) {
		if ( function_exists( 'clean_post_cache' ) ) {
			clean_post_cache( $id );
		}
		if ( class_exists( '\Automattic\WooCommerce\Caches\OrderCache' ) && function_exists( 'wc_get_container' ) ) {
			try {
				wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->remove( $id );
			} catch ( Throwable $e ) {
				// No order cache in this version: nothing to drop.
				unset( $e );
			}
		}
		$order = wc_get_order( $id );
		return $order instanceof WC_Order ? $order : null;
	}

	/** A product line built in memory, as WC_Abstract_Order::add_product builds it but without saving it. */
	private static function line_item( WC_Product $product, array $line ) {
		$is_variation = $product->is_type( 'variation' );
		$total        = wc_get_price_excluding_tax( $product, array( 'qty' => $line['quantity'] ) );
		$item         = new WC_Order_Item_Product();
		$item->set_props(
			array(
				'name'         => $product->get_name(),
				'tax_class'    => $product->get_tax_class(),
				'product_id'   => $is_variation ? $product->get_parent_id() : $product->get_id(),
				'variation_id' => $is_variation ? $product->get_id() : 0,
				'variation'    => $is_variation ? $product->get_attributes() : array(),
				'subtotal'     => $total,
				'total'        => $total,
				'quantity'     => $line['quantity'],
			)
		);
		$item->set_backorder_meta();
		if ( '' !== $line['option'] ) {
			$item->add_meta_data( 'Option', $line['option'], true );
		}
		return $item;
	}

	private static function log( $message ) {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->error( $message, array( 'source' => 'kothok' ) );
		}
	}

	/**
	 * The WooCommerce product for each line (the variation when one is named),
	 * or the 422 bad_item / 409 out_of_stock to send, with the lines that failed.
	 *
	 * @return WC_Product[]|WP_REST_Response
	 */
	private static function resolve_lines( array $lines ) {
		$products = array();
		$bad      = array();
		$wanted   = array();
		foreach ( $lines as $index => $line ) {
			$product = self::sellable( $line['product_id'], $line['variation_id'] );
			if ( ! $product ) {
				$bad[] = self::line_ref( $line );
				continue;
			}
			$products[ $index ] = $product;
			// Two lines of the same product draw on the same stock.
			$stock_id            = $product->get_stock_managed_by_id();
			$wanted[ $stock_id ] = ( isset( $wanted[ $stock_id ] ) ? $wanted[ $stock_id ] : 0 ) + $line['quantity'];
		}
		if ( $bad ) {
			return self::error( 422, 'bad_item', 'A product is unknown, unpublished, not for sale, or the variation is not of that product.', $bad );
		}
		$short = array();
		foreach ( $lines as $index => $line ) {
			$product = $products[ $index ];
			if ( ! $product->is_in_stock() || ! $product->has_enough_stock( $wanted[ $product->get_stock_managed_by_id() ] ) ) {
				$short[] = self::line_ref( $line );
			}
		}
		if ( $short ) {
			return self::error( 409, 'out_of_stock', 'Not enough stock for a line.', $short );
		}
		return $products;
	}

	/** The product (or the variation of it) when it exists, is published and can be bought; else null. */
	private static function sellable( $product_id, $variation_id ) {
		$product = wc_get_product( $product_id );
		if ( ! $product || $product->is_type( 'variation' ) || 'publish' !== $product->get_status() ) {
			return null;
		}
		if ( $variation_id ) {
			$variation = wc_get_product( $variation_id );
			if ( ! $variation || ! $variation->is_type( 'variation' ) || (int) $variation->get_parent_id() !== (int) $product->get_id() ) {
				return null;
			}
			// A disabled variation has status "private".
			return 'publish' === $variation->get_status() && $variation->is_purchasable() ? $variation : null;
		}
		// A variable product cannot be bought without naming the variation.
		if ( $product->is_type( 'variable' ) || ! $product->is_purchasable() ) {
			return null;
		}
		return $product;
	}

	private static function line_ref( array $line ) {
		return array(
			'product_id'   => $line['product_id'],
			'variation_id' => $line['variation_id'] ? $line['variation_id'] : null,
		);
	}

	/**
	 * True when the fee equals one the merchant published in Kothok (status
	 * delivery_fees). On a miss, read status again, at most once per
	 * REFRESH_TTL. The merchant can change fees after the status was cached.
	 */
	private static function fee_published( array $fee ) {
		if ( self::fee_listed( $fee ) ) {
			return true;
		}
		if ( Kothok_Options::is_connected() && Kothok_Orders::claim( self::FEES_REFRESHED, self::REFRESH_TTL ) ) {
			Kothok_Api::status( Kothok_Api::INTERACTIVE_TIMEOUT );
			return self::fee_listed( $fee );
		}
		return false;
	}

	/** The label on the order is sanitized, so compare the published label after the same sanitize step. */
	private static function fee_listed( array $fee ) {
		$status = (array) get_option( Kothok_Options::STATUS, array() );
		$fees   = isset( $status['delivery_fees'] ) && is_array( $status['delivery_fees'] ) ? $status['delivery_fees'] : array();
		foreach ( $fees as $listed ) {
			if ( is_array( $listed ) && isset( $listed['label'], $listed['amount'] ) && is_string( $listed['label'] )
				&& self::text( $listed['label'], 200 ) === $fee['label'] && self::cents( $listed['amount'] ) === $fee['cents'] ) {
				return true;
			}
		}
		return false;
	}

	/** Billing and shipping from the chat: one name, one address line, phone, email if given. */
	private static function set_customer( WC_Order $order, array $customer ) {
		$parts = explode( ' ', trim( $customer['name'] ), 2 );
		$first = $parts[0];
		$last  = isset( $parts[1] ) ? $parts[1] : '';
		$order->set_billing_first_name( $first );
		$order->set_billing_last_name( $last );
		$order->set_billing_address_1( $customer['address'] );
		$order->set_billing_phone( $customer['phone'] );
		if ( '' !== $customer['email'] ) {
			$order->set_billing_email( $customer['email'] );
		}
		$order->set_shipping_first_name( $first );
		$order->set_shipping_last_name( $last );
		$order->set_shipping_address_1( $customer['address'] );
		if ( is_callable( array( $order, 'set_shipping_phone' ) ) ) {
			$order->set_shipping_phone( $customer['phone'] );
		}
	}

	private static function cod_title() {
		$gateways = WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();
		return isset( $gateways['cod'] ) ? $gateways['cod']->get_title() : __( 'Cash on delivery', 'kothok' );
	}

	/** The 201 answer: ids, totals and lines as WooCommerce computed them. No customer data. */
	private static function created( WC_Order $order, $expected_cents, $replayed ) {
		$include_tax = self::prices_include_tax();
		$lines       = array();
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}
			$lines[] = array(
				'product_id'   => (int) $item->get_product_id(),
				'variation_id' => $item->get_variation_id() ? (int) $item->get_variation_id() : null,
				'quantity'     => (int) $item->get_quantity(),
				'unit_price'   => self::money( self::cents( $order->get_item_subtotal( $item, $include_tax, true ) ) ),
			);
		}
		$total = self::cents( $order->get_total() );
		return self::answer(
			array(
				'id'             => $order->get_id(),
				'number'         => (string) $order->get_order_number(),
				'status'         => $order->get_status(),
				'total'          => self::money( $total ),
				'currency'       => $order->get_currency(),
				// Cash on delivery: no pay page.
				'payment_url'    => null,
				'lines'          => $lines,
				'price_changed'  => abs( $total - $expected_cents ) > 1,
				'replayed'       => (bool) $replayed,
			),
			201
		);
	}

	/**
	 * The order created with this idempotency key, or null.
	 *
	 * Use meta_key and meta_value, not meta_query. The posts data store builds
	 * its own meta_query and drops the caller's, so a meta_query there matches
	 * every order. Both data stores obey meta_key/meta_value. The code checks
	 * the match again, so a store that ignores the filter can never return a
	 * different order.
	 */
	private static function find_by_idempotency_key( $key ) {
		$orders = wc_get_orders(
			array(
				'type'       => 'shop_order',
				'status'     => array_keys( wc_get_order_statuses() ),
				'limit'      => 1,
				'meta_key'   => self::META_IDEM, // phpcs:ignore WordPress.DB.SlowDBQuery -- once per create, on an exact value.
				'meta_value' => $key, // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		foreach ( $orders as $order ) {
			if ( $order instanceof WC_Order && hash_equals( $key, (string) $order->get_meta( self::META_IDEM ) ) ) {
				return $order;
			}
		}
		return null;
	}

	/**
	 * Paid at the store means date_paid is set. For cash on delivery,
	 * WooCommerce's COD gateway makes "completed" the paid status. So a COD
	 * order that is still in processing has no date_paid, and Kothok can cancel it.
	 */
	private static function is_paid( WC_Order $order ) {
		return null !== $order->get_date_paid();
	}

	private static function prices_include_tax() {
		return 'incl' === get_option( 'woocommerce_tax_display_shop' );
	}

	// ------------------------------------------------------------------
	// Rate limit and lock
	// ------------------------------------------------------------------

	/**
	 * Count this create in the current minute. False when the count is more
	 * than RATE_LIMIT.
	 *
	 * The count and the decision are one step, so parallel requests cannot
	 * all read the same count and pass. With a persistent object cache, the
	 * count uses wp_cache_incr. The usual Redis and Memcached drop-ins make it
	 * atomic. With other drop-ins, it is best effort.
	 *
	 * Without a persistent object cache, the count is a row of the queue table
	 * (Kothok_Queue::bump), and the step is atomic. A refused create counts
	 * too, so a flood stays refused for the rest of the minute.
	 */
	private static function within_rate() {
		$minute = (int) floor( time() / MINUTE_IN_SECONDS );
		if ( wp_using_ext_object_cache() ) {
			$key = self::RATE_PREFIX . $minute;
			wp_cache_add( $key, 0, 'kothok', 2 * MINUTE_IN_SECONDS );
			$count = wp_cache_incr( $key, 1, 'kothok' );
			// False: the cache dropped the key between add and incr. Let it through.
			return false === $count || $count <= self::RATE_LIMIT;
		}
		// 0 when the query failed. The create then fails in the same way.
		return Kothok_Queue::bump( self::RATE_QUEUE, $minute ) <= self::RATE_LIMIT;
	}

	/**
	 * Take a named lock with one INSERT IGNORE on the unique option_name, so
	 * only one caller wins (see Kothok_Jobs::lock). The row holds
	 * "<time>:<random>", the value of this request, so unlock() removes only
	 * the lock of this request. A lock older than LOCK_SECONDS belongs to a
	 * request that died. The code takes it over only if the row still holds
	 * the value it read. A request that dies of a fatal error releases its
	 * lock at shutdown.
	 */
	private static function lock( $name ) {
		global $wpdb;
		for ( $try = 0; $try < 2; $try++ ) {
			$now   = time();
			$value = $now . ':' . wp_generate_password( 16, false, false );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$won = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, $value ) );
			if ( 1 === (int) $won ) {
				if ( ! self::$held ) {
					register_shutdown_function( array( __CLASS__, 'release_held' ) );
					// WordPress's fatal error handler is a shutdown function that
					// WordPress registers before any plugin. Its error page ends
					// in wp_die(), which exits before later shutdown functions
					// run. The handler filters the page arguments first, so
					// release the locks there too.
					add_filter( 'wp_php_error_args', array( __CLASS__, 'release_on_fatal' ), 1 );
				}
				self::$held[ $name ] = $value;
				return true;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$held = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
			if ( null !== $held && $now - (int) $held <= self::LOCK_SECONDS ) {
				return false;
			}
			if ( null !== $held ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$taken = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, $held ) );
				if ( 1 !== (int) $taken ) {
					return false;
				}
			}
		}
		return false;
	}

	/** Release the lock of this request, only if the row still holds its value. */
	private static function unlock( $name ) {
		global $wpdb;
		if ( ! isset( self::$held[ $name ] ) ) {
			return;
		}
		$value = self::$held[ $name ];
		unset( self::$held[ $name ] );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, $value ) );
	}

	/** At shutdown: locks still held here belong to a request that died. */
	public static function release_held() {
		foreach ( array_keys( self::$held ) as $name ) {
			self::unlock( $name );
		}
	}

	/** wp_php_error_args: the request is dying of a fatal error. Arguments unchanged. */
	public static function release_on_fatal( $args ) {
		self::release_held();
		return $args;
	}

	// ------------------------------------------------------------------
	// Values
	// ------------------------------------------------------------------

	/** A decimal amount (string or number, not negative) in cents, or null. */
	private static function cents( $value ) {
		if ( is_int( $value ) || is_float( $value ) ) {
			$value = (string) $value;
		}
		if ( ! is_string( $value ) || ! preg_match( '/^\d+(\.\d+)?$/', trim( $value ) ) ) {
			return null;
		}
		return (int) round( (float) $value * 100 );
	}

	private static function money( $cents ) {
		return number_format( $cents / 100, 2, '.', '' );
	}

	private static function positive_int( $value ) {
		if ( is_int( $value ) ) {
			return $value > 0 ? $value : 0;
		}
		return is_string( $value ) && preg_match( '/^[1-9]\d{0,18}$/', $value ) ? (int) $value : 0;
	}

	private static function text( $value, $max, $multiline = false ) {
		$value = $multiline ? sanitize_textarea_field( (string) $value ) : sanitize_text_field( (string) $value );
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max ) : substr( $value, 0, $max );
	}
}
