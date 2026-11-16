<?php
/**
 * Order status for the Kothok assistant, answered from inside the store.
 *
 * Only Kothok can ask. Each request carries an Ed25519 signature. This site
 * checks it with Kothok's public key, which comes from the status route. The
 * site holds no secret, so data that leaks from its database cannot forge a
 * lookup. The site refuses a request that is older than 5 minutes, has a
 * nonce seen before, or is signed for another site. For another site, the
 * "aud" is not the address of this site. So a lookup signed for one store
 * cannot be replayed to another.
 *
 * The shopper must give both the order number and the billing email. The
 * lookup finds orders by email first, which is an indexed column. Then it
 * matches the number. So custom order-number plugins work, and nothing scans
 * order meta. Each failure gives the same {"found": false}, so a caller
 * cannot use "wrong email" versus "no such order" to probe.
 *
 * The answer has no address, phone number or payment detail, and tracking
 * numbers are masked. With email_tracking, the full tracking details go by
 * email to the billing address. They go to the owner of the order, not to
 * the chat.
 *
 * @package Kothok
 */

defined( 'ABSPATH' ) || exit;

class Kothok_Orders {

	const MAX_AGE      = 300;
	// verify() accepts a ts up to 300 s before or after now, both ends
	// included. Take a request first seen at T, with ts = T + 300. Its time
	// check passes again up to T + 600. So the claim on its nonce must stay
	// until the end of that second (see Kothok_Queue::claim()).
	const NONCE_TTL    = 600;
	// The 1.1.0 option that held the seen nonces. Now they are rows of the
	// queue table (Kothok_Queue::claim()).
	const NONCES       = 'kothok_order_nonces';
	const NONCE_QUEUE  = 'order_nonce';
	// One tracking email per order per hour (see email_tracking()).
	const MAIL_QUEUE   = 'order_mail';
	// While this claim is held, an unknown signing key does not cause
	// another status call.
	const REFRESHED    = 'kothok_claim_key_refresh';
	// Prefix of every claim row (see claim()); uninstall removes them.
	const CLAIM_PREFIX = 'kothok_claim_';
	const REFRESH_TTL  = 300;
	const RECENT_ORDERS = 20;

	public static function init() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	public static function register_routes() {
		register_rest_route(
			'kothok/v1',
			'/order-status',
			array(
				'methods'             => 'POST',
				// Public by design: Kothok's server calls this route, not a
				// logged-in user. lookup() answers 401 unless all of these are
				// true: the raw body has a valid Ed25519 signature by a key
				// Kothok published, a time within 5 minutes, a nonce not used in
				// the last 10 minutes, and this site's address as "aud". Also,
				// Kothok switched order status on for this store. See verify().
				'permission_callback' => '__return_true',
				'callback'            => array( __CLASS__, 'lookup' ),
			)
		);
	}

	private static function nobody() {
		return new WP_REST_Response( array( 'found' => false ), 200 );
	}

	/**
	 * True when this request really comes from Kothok, now, for the first
	 * time, for this route.
	 *
	 * $op is the operation of the route. The signed body must name it, so a
	 * body signed for one route cannot be replayed to another within its
	 * 5 minutes. For order-status, $op is null and the body can name no op
	 * or "order_status". The older signer of Kothok sends no op.
	 *
	 * $gate is the status flag that must be on for this route
	 * (order_tracking_enabled, selling_enabled), or null for none.
	 *
	 * verify() accepts any key in status.order_signing_keys, so Kothok can
	 * publish the next key before it signs with it. status.order_signing_key,
	 * the single key that older backends send, is the fallback.
	 */
	public static function verify( $body, $key_id, $signature, $op = null, $gate = 'order_tracking_enabled' ) {
		$status = (array) get_option( Kothok_Options::STATUS, array() );
		if ( null === self::public_key( $status, $key_id ) && Kothok_Options::is_connected() && self::claim( self::REFRESHED, self::REFRESH_TTL ) ) {
			// A quiet site can have no fresh status yet, or not the key that
			// Kothok rotated to. Ask Kothok, but at most once in REFRESH_TTL.
			// Then anonymous requests cannot make this site wait again and
			// again. The claim is atomic: a burst of random kids makes one call.
			Kothok_Api::status( Kothok_Api::INTERACTIVE_TIMEOUT );
			$status = (array) get_option( Kothok_Options::STATUS, array() );
		}
		if ( null !== $gate && empty( $status[ $gate ] ) ) {
			return false;
		}
		$encoded = self::public_key( $status, $key_id );
		if ( null === $encoded ) {
			return false;
		}
		$public = base64_decode( $encoded, true );
		$sig    = base64_decode( (string) $signature, true );
		if ( false === $public || false === $sig || 32 !== strlen( $public ) || 64 !== strlen( $sig ) ) {
			return false;
		}
		// sodium_compat ships with WordPress, so this exists on every PHP 7.4 site.
		try {
			if ( ! sodium_crypto_sign_verify_detached( $sig, $body, $public ) ) {
				return false;
			}
		} catch ( Exception $e ) {
			return false;
		}
		$data = json_decode( $body, true );
		// Read the time once. The ts check and the nonce claim both use it.
		// With a new time for each check, a replay at the last second could
		// pass.
		$now = time();
		if ( ! is_array( $data ) || empty( $data['ts'] ) || abs( $now - (int) $data['ts'] ) > self::MAX_AGE || empty( $data['nonce'] ) ) {
			return false;
		}
		if ( ! self::op_matches( $data, $op ) ) {
			return false;
		}
		if ( empty( $data['aud'] ) || ! is_string( $data['aud'] ) || ! hash_equals( self::site_address( home_url() ), self::site_address( $data['aud'] ) ) ) {
			return false;
		}
		return self::first_use( (string) $data['nonce'], $now );
	}

	/**
	 * Claim $name for $ttl seconds; true for exactly one caller in that time.
	 *
	 * A transient reads and then writes, so parallel requests can all see it
	 * unset. With an object cache, wp_cache_add is atomic. Without one, an
	 * options row taken with INSERT IGNORE is atomic, as in Kothok_Jobs::lock.
	 * The row holds the claim time. Only the caller whose DELETE removed the
	 * value it read can replace an expired claim.
	 */
	public static function claim( $name, $ttl ) {
		if ( wp_using_ext_object_cache() ) {
			return wp_cache_add( $name, 1, 'kothok', $ttl );
		}
		global $wpdb;
		for ( $try = 0; $try < 2; $try++ ) {
			$now = time();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$won = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, (string) $now ) );
			if ( 1 === (int) $won ) {
				return true;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$held = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
			if ( null !== $held && $now - (int) $held < $ttl ) {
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

	/** The body names the route's op; order-status (null) takes none or "order_status". */
	private static function op_matches( array $data, $op ) {
		$named = array_key_exists( 'op', $data ) ? $data['op'] : null;
		if ( null === $op ) {
			return null === $named || 'order_status' === $named;
		}
		return is_string( $named ) && hash_equals( $op, $named );
	}

	/**
	 * The base64 public key for $key_id from status, or null. Looks in
	 * order_signing_keys first, then the single order_signing_key.
	 */
	private static function public_key( array $status, $key_id ) {
		$keys = isset( $status['order_signing_keys'] ) && is_array( $status['order_signing_keys'] ) ? $status['order_signing_keys'] : array();
		if ( isset( $status['order_signing_key'] ) && is_array( $status['order_signing_key'] ) ) {
			$keys[] = $status['order_signing_key'];
		}
		foreach ( $keys as $key ) {
			if ( is_array( $key ) && ! empty( $key['kid'] ) && ! empty( $key['public_key'] ) && is_string( $key['public_key'] )
				&& hash_equals( (string) $key['kid'], (string) $key_id ) ) {
				return $key['public_key'];
			}
		}
		return null;
	}

	/**
	 * scheme://host[:port][/path], lowercase scheme and host, no trailing
	 * slash: the form Kothok stores for the site and signs as "aud".
	 */
	public static function site_address( $url ) {
		$parts = wp_parse_url( trim( (string) $url ) );
		if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return '';
		}
		$port = isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '';
		$path = isset( $parts['path'] ) ? rtrim( $parts['path'], '/' ) : '';
		return strtolower( $parts['scheme'] ) . '://' . strtolower( $parts['host'] ) . $port . $path;
	}

	/** Headers that can be a Kothok signature at all. lookup() checks them before any work. */
	public static function well_formed( $key_id, $signature ) {
		return is_string( $key_id ) && is_string( $signature )
			&& 1 === preg_match( '/^[A-Za-z0-9._-]{1,64}$/', $key_id )
			&& 1 === preg_match( '#^[A-Za-z0-9+/]{86}==$#', $signature );
	}

	/**
	 * Record a nonce. Returns false if the nonce came in the last NONCE_TTL
	 * seconds, or if the check cannot run. $now is the time of the ts check
	 * in verify(). Null means time().
	 */
	private static function first_use( $nonce, $now = null ) {
		if ( wp_using_ext_object_cache() ) {
			// 2 s more than NONCE_TTL. A cache counts its TTL in whole
			// seconds and can drop a key up to 1 s early.
			return wp_cache_add( 'nonce_' . md5( $nonce ), 1, 'kothok', self::NONCE_TTL + 2 );
		}
		// No object cache: one row per nonce. Only one of two parallel
		// requests with the same nonce gets the claim.
		return true === Kothok_Queue::claim( self::NONCE_QUEUE, self::nonce_id( $nonce ), self::NONCE_TTL, $now );
	}

	/**
	 * The row id of a nonce: the first hex digits of its hash. On 64-bit PHP
	 * the id has 15 digits, on 32-bit PHP it has 7. So the id is always a
	 * positive PHP integer.
	 */
	public static function nonce_id( $nonce ) {
		return (int) hexdec( substr( md5( $nonce ), 0, PHP_INT_SIZE * 2 - 1 ) );
	}

	public static function lookup( WP_REST_Request $request ) {
		$key_id    = $request->get_header( 'x_kothok_key_id' );
		$signature = $request->get_header( 'x_kothok_signature' );
		// Without a well-formed signature, do no work. Not even an option read.
		if ( ! self::well_formed( $key_id, $signature ) ) {
			return new WP_REST_Response( array( 'code' => 'unauthorized' ), 401 );
		}
		$body = $request->get_body();
		if ( ! self::verify( $body, $key_id, $signature, null, 'order_tracking_enabled' ) ) {
			return new WP_REST_Response( array( 'code' => 'unauthorized' ), 401 );
		}
		$data   = json_decode( $body, true );
		$number = ltrim( trim( (string) ( isset( $data['order_number'] ) ? $data['order_number'] : '' ) ), '#' );
		$email  = sanitize_email( (string) ( isset( $data['email'] ) ? $data['email'] : '' ) );
		if ( '' === $number || ! is_email( $email ) ) {
			return self::nobody();
		}
		$order = self::find( $number, $email );
		if ( ! $order ) {
			return self::nobody();
		}
		$answer = self::describe( $order );
		if ( ! empty( $data['email_tracking'] ) && $answer['shipments'] ) {
			$answer['tracking_emailed'] = self::email_tracking( $order );
		}
		foreach ( $answer['shipments'] as &$shipment ) {
			$shipment['tracking'] = self::mask( $shipment['tracking'] );
			unset( $shipment['url'] );
		}
		unset( $shipment );
		$response = new WP_REST_Response( $answer, 200 );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/** Find by billing email first, which is indexed. Then match the number as the store shows it. */
	public static function find( $number, $email ) {
		$orders = wc_get_orders(
			array(
				'billing_email' => $email,
				'limit'         => self::RECENT_ORDERS,
				'orderby'       => 'date',
				'order'         => 'DESC',
				'type'          => 'shop_order',
			)
		);
		foreach ( $orders as $order ) {
			if ( (string) $order->get_order_number() === $number && 0 === strcasecmp( $order->get_billing_email(), $email ) ) {
				return $order;
			}
		}
		return null;
	}

	private static function when( $date ) {
		return $date ? gmdate( 'Y-m-d\TH:i:s+00:00', $date->getTimestamp() ) : null;
	}

	/** What the shopper may be told. No address, phone or payment detail. */
	public static function describe( WC_Order $order ) {
		$items = array();
		foreach ( $order->get_items() as $item ) {
			$items[] = array(
				'name'     => wp_strip_all_tags( $item->get_name() ),
				'quantity' => (int) $item->get_quantity(),
			);
		}
		return array(
			'found'        => true,
			'order_number' => (string) $order->get_order_number(),
			'status'       => $order->get_status(),
			'status_label' => wc_get_order_status_name( $order->get_status() ),
			'created_at'   => self::when( $order->get_date_created() ),
			'paid_at'      => self::when( $order->get_date_paid() ),
			'completed_at' => self::when( $order->get_date_completed() ),
			'items'        => array_slice( $items, 0, 50 ),
			'shipments'    => self::shipments( $order ),
		);
	}

	/** Tracking from the common shipment plugins: WooCommerce Shipment Tracking, AfterShip. */
	public static function shipments( WC_Order $order ) {
		$out   = array();
		$items = $order->get_meta( '_wc_shipment_tracking_items' );
		foreach ( is_array( $items ) ? $items : array() as $item ) {
			$out[] = array(
				'carrier'    => ! empty( $item['custom_tracking_provider'] ) ? $item['custom_tracking_provider'] : ( isset( $item['tracking_provider'] ) ? $item['tracking_provider'] : null ),
				'tracking'   => isset( $item['tracking_number'] ) ? (string) $item['tracking_number'] : null,
				'url'        => isset( $item['custom_tracking_link'] ) ? $item['custom_tracking_link'] : null,
				'shipped_at' => ! empty( $item['date_shipped'] ) ? gmdate( 'Y-m-d', (int) $item['date_shipped'] ) : null,
			);
		}
		$aftership = $order->get_meta( '_aftership_tracking_number' );
		if ( $aftership ) {
			$out[] = array(
				'carrier'    => $order->get_meta( '_aftership_tracking_provider_name' ) ? $order->get_meta( '_aftership_tracking_provider_name' ) : null,
				'tracking'   => (string) $aftership,
				'url'        => null,
				'shipped_at' => null,
			);
		}
		return $out;
	}

	public static function mask( $number ) {
		if ( ! $number ) {
			return null;
		}
		$number = (string) $number;
		return str_repeat( '*', max( 0, strlen( $number ) - 4 ) ) . substr( $number, -4 );
	}

	/** Once an hour per order at most, to the billing address only. */
	private static function email_tracking( WC_Order $order ) {
		// The claim is atomic, so two parallel lookups send one email.
		$claim = Kothok_Queue::claim( self::MAIL_QUEUE, $order->get_id(), HOUR_IN_SECONDS );
		if ( null === $claim ) {
			// The query failed, so no email goes out.
			return false;
		}
		if ( ! $claim ) {
			// An email went out in the last hour.
			return true;
		}
		$lines = array();
		foreach ( self::shipments( $order ) as $shipment ) {
			$lines[] = trim( ( $shipment['carrier'] ? $shipment['carrier'] . ': ' : '' ) . $shipment['tracking'] . ( $shipment['url'] ? ' ' . $shipment['url'] : '' ) );
		}
		$sent = wp_mail(
			$order->get_billing_email(),
			/* translators: %s: order number */
			sprintf( __( 'Tracking for your order %s', 'kothok' ), $order->get_order_number() ),
			/* translators: 1: order number, 2: tracking lines */
			sprintf( __( "Here are the tracking details for order %1\$s:\n\n%2\$s\n", 'kothok' ), $order->get_order_number(), implode( "\n", $lines ) )
		);
		if ( ! $sent ) {
			Kothok_Queue::release( self::MAIL_QUEUE, $order->get_id() );
		}
		return (bool) $sent;
	}
}
