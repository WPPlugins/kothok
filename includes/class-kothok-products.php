<?php
/**
 * Product and stock changes, pushed to Kothok in the background.
 *
 * A save or a checkout must not get slower, so a hook only notes the product
 * id in memory. On shutdown the ids go into the queue table in one statement,
 * and the plugin schedules one job. There is no HTTP request. Each id has its
 * own row, so two checkouts that end together keep both notes (see
 * Kothok_Queue). The job builds payloads in batches of 50 products (250 items
 * with the variations) and pushes them.
 *
 * @package Kothok
 */

defined( 'ABSPATH' ) || exit;

class Kothok_Products {

	const HOOK_PUSH   = 'kothok_push_products';
	const QUEUE       = 'product';
	// The job's own state: the last failed batch's key, attempts, pause.
	// Only the job writes it, under the job lock.
	const STATE       = 'kothok_product_push';
	// 1.1.0's queue option. Kothok_Queue::install() reads it once, then deletes it.
	const DIRTY       = 'kothok_dirty_products';
	const BATCH       = 50;
	const BATCH_ITEMS = 250;
	const MAX_IMAGES  = 5;
	// Increase this value when build() starts to send data that Kothok's
	// copies do not have. The manifest compares modified time, stock and
	// price. A plugin upgrade changes none of these. Without this value, the
	// upgrade gets to a product only when the merchant edits it. 2: variant titles.
	const DATA_VERSION = 2;

	// Kothok refuses the whole push batch (422) if any one product breaks one
	// of these limits. Then one backordered or very long product stops every
	// other change in its batch. Each value is the same as the backend's
	// _LIMITS and _push_problems in store_ingest.py. The plugin cuts each product
	// to fit before it sends it. Lengths count characters, as Python's len() does.
	const MAX_TITLE    = 500;
	const MAX_URL      = 2048;
	const MAX_TEXT     = 8000; // Kothok allows 20000. 8000 is enough for search and answers.
	const MAX_NAME     = 255;  // brand and product_type.
	const MAX_TAGS     = 100;
	const MAX_VARIANTS = 500;
	const MAX_VARIANT_TITLE = 255;

	private static $changed = array();
	private static $deleted = array();
	// Title and address of products deleted in this request, read while the
	// post still exists: after a permanent delete the job finds nothing.
	private static $gone = array();

	public static function init() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		add_action( 'woocommerce_new_product', array( __CLASS__, 'note' ) );
		add_action( 'woocommerce_update_product', array( __CLASS__, 'note' ) );
		add_action( 'woocommerce_update_product_variation', array( __CLASS__, 'note_variation' ) );
		add_action( 'woocommerce_product_set_stock', array( __CLASS__, 'note_product' ) );
		add_action( 'woocommerce_variation_set_stock', array( __CLASS__, 'note_product' ) );
		add_action( 'woocommerce_product_set_stock_status', array( __CLASS__, 'note' ) );
		add_action( 'woocommerce_variation_set_stock_status', array( __CLASS__, 'note_variation' ) );
		add_action( 'wp_trash_post', array( __CLASS__, 'note_deleted' ) );
		add_action( 'before_delete_post', array( __CLASS__, 'note_deleted' ) );
		add_action( 'shutdown', array( __CLASS__, 'flush_notes' ) );
		add_action( self::HOOK_PUSH, array( __CLASS__, 'run' ) );
	}

	public static function note( $product_id ) {
		$product_id = (int) $product_id;
		if ( $product_id > 0 ) {
			self::$changed[ $product_id ] = true;
		}
	}

	public static function note_variation( $variation_id ) {
		$parent = (int) wp_get_post_parent_id( (int) $variation_id );
		self::note( $parent ? $parent : $variation_id );
	}

	public static function note_product( $product ) {
		if ( $product instanceof WC_Product ) {
			self::note( $product->get_parent_id() ? $product->get_parent_id() : $product->get_id() );
		}
	}

	public static function note_deleted( $post_id ) {
		$type = get_post_type( $post_id );
		if ( 'product' === $type ) {
			self::$deleted[ (int) $post_id ] = true;
			$title = get_the_title( $post_id );
			$url   = get_permalink( $post_id );
			if ( $title && $url ) {
				self::$gone[ (int) $post_id ] = array(
					'title' => Kothok_Content::decode( wp_strip_all_tags( $title ) ),
					'url'   => $url,
				);
			}
		} elseif ( 'product_variation' === $type ) {
			self::note_variation( $post_id );
		}
	}

	/** On shutdown: one queue write and at most one job, never an HTTP request. */
	public static function flush_notes() {
		if ( ( ! self::$changed && ! self::$deleted ) || ! Kothok_Options::is_connected() ) {
			return;
		}
		$actions = array_fill_keys( array_keys( self::$changed ), 'upsert' );
		foreach ( array_keys( self::$deleted ) as $id ) {
			$actions[ $id ] = 'delete';
		}
		Kothok_Queue::note( self::QUEUE, $actions, self::$gone );
		self::$changed = array();
		self::$deleted = array();
		self::$gone    = array();
		// enqueue() adds nothing when a job is already waiting, and is a
		// database read, not an HTTP request.
		Kothok_Jobs::enqueue( self::HOOK_PUSH );
	}

	public static function state() {
		return wp_parse_args(
			(array) get_option( self::STATE, array() ),
			array(
				'batch'   => array(),
				'attempt' => 0,
				'pause'   => Kothok_Jobs::BASE_PAUSE,
			)
		);
	}

	public static function save_state( array $state ) {
		update_option( self::STATE, $state, false );
	}

	/** The job: push one batch of noted products, then schedule the rest. */
	public static function run() {
		if ( ! Kothok_Jobs::lock() ) {
			Kothok_Jobs::enqueue( self::HOOK_PUSH, array(), 15 );
			return;
		}
		try {
			$take = Kothok_Queue::take( self::QUEUE, self::BATCH );
			if ( ! $take ) {
				return;
			}
			if ( ! Kothok_Jobs::allowed() ) {
				// Paused here: wait for resume. Stopped by Kothok: the changes
				// stay queued and the job tries again later.
				if ( ! Kothok_Jobs::stopped_locally() ) {
					Kothok_Jobs::enqueue( self::HOOK_PUSH, array(), Kothok_Jobs::retry_delay( 2 ) );
				}
				return;
			}
			$state  = self::state();
			$built  = self::build_many( array_keys( array_filter( $take, function ( $row ) {
				return 'upsert' === $row['action'];
			} ) ) );
			$taken  = array();
			$items  = 0;
			$payload = array();
			foreach ( $take as $id => $row ) {
				$noted   = array( $id => (array) $row['payload'] );
				$product = 'delete' === $row['action'] ? self::gone( $id, $noted ) : ( isset( $built[ $id ] ) ? $built[ $id ] : self::gone( $id, $noted ) );
				if ( null === $product ) {
					$taken[ $id ] = $row;
					continue;
				}
				$count = 1 + count( $product['variants'] );
				if ( $payload && $items + $count > self::BATCH_ITEMS ) {
					break;
				}
				$payload[]    = $product;
				$items       += $count;
				$taken[ $id ] = $row;
			}

			$key    = $payload ? self::batch_key( $state['batch'], $payload ) : null;
			$result = $payload ? Kothok_Api::push_products( $payload, $key['key'] ) : array( 'code' => 202 );
			if ( $payload && ( Kothok_Api::retryable( $result ) || Kothok_Api::rejected( $result ) ) ) {
				// Keep the key. A retry of this batch then sends the same key, and
				// Kothok saves the batch once, also if the first try arrived. Keep it
				// on a 401 too: the token can work again, and the changes must not get
				// lost in the meantime. The rows stay queued.
				$state['batch']   = $key;
				$state['attempt'] = (int) $state['attempt'] + 1;
				self::save_state( $state );
				Kothok_Jobs::enqueue( self::HOOK_PUSH, array(), max( $result['retry_after'], Kothok_Jobs::retry_delay( $state['attempt'] - 1 ) ) );
				return;
			}
			if ( $payload && ! Kothok_Api::ok( $result ) ) {
				// Kothok refused the data (4xx). A retry of the same data cannot help.
				Kothok_Options::record_error( $result['error'] );
			}

			// A product noted again during the push has a new version and stays.
			Kothok_Queue::done( self::QUEUE, $taken );
			$state['batch']   = array();
			$state['attempt'] = 0;
			$state['pause']   = Kothok_Jobs::next_pause( $state['pause'] );
			self::save_state( $state );
			if ( Kothok_Queue::has( self::QUEUE ) ) {
				Kothok_Jobs::enqueue( self::HOOK_PUSH, array(), $state['pause'] );
			}
		} finally {
			Kothok_Jobs::unlock();
		}
	}

	/**
	 * The Idempotency-Key for a batch. It is random for each new batch, and it
	 * is the same only when the same payload goes again after a failed try. A
	 * hash of the payload alone would make a later identical change (in stock,
	 * out, in again) look like a resend, and Kothok would drop it.
	 *
	 * @return array{key:string, hash:string}
	 */
	public static function batch_key( $last, array $payload ) {
		$hash = md5( wp_json_encode( $payload ) );
		if ( is_array( $last ) && ! empty( $last['key'] ) && isset( $last['hash'] ) && hash_equals( (string) $last['hash'], $hash ) ) {
			return $last;
		}
		return array(
			'key'  => 'p-' . wp_generate_uuid4(),
			'hash' => $hash,
		);
	}

	/** A removed product: pushed as out of stock, so the assistant does not offer it. */
	private static function gone( $id, array $noted = array() ) {
		if ( isset( $noted[ $id ]['title'], $noted[ $id ]['url'] ) ) {
			$title = $noted[ $id ]['title'];
			$url   = $noted[ $id ]['url'];
		} else {
			$product = wc_get_product( $id );
			$title   = $product ? $product->get_name() : get_the_title( $id );
			$url     = $product ? $product->get_permalink() : get_permalink( $id );
		}
		// A trashed product's title comes from get_the_title(), which is
		// texturized: "Tea &amp; Coffee" must arrive as "Tea & Coffee".
		$title = self::title( $title );
		if ( '' === $title || ! self::sendable_url( $url ) ) {
			return null;
		}
		return array(
			'external_id' => (string) $id,
			'title'       => $title,
			'url'         => $url,
			'in_stock'    => false,
			'variants'    => array(),
			'images'      => array(),
		);
	}

	/**
	 * Payloads for up to BATCH product ids: one query for the products, one for
	 * all their variations, with the post and meta caches primed for both.
	 *
	 * The code reads every variation of each parent. A capped list would push
	 * a product with some of its variants missing, and Kothok would drop them.
	 * The parents (at most BATCH) set the limit of the query, which returns ids only.
	 *
	 * @return array<int, array>
	 */
	public static function build_many( array $ids ) {
		if ( ! $ids ) {
			return array();
		}
		// Not wc_get_products(): its type filter leaves out a product with no
		// type term or an unknown type. WooCommerce shows such a product as a
		// simple product, and the nightly manifest lists it.
		$posts    = get_posts(
			array(
				'post_type'      => 'product',
				'post_status'    => 'publish',
				'post__in'       => $ids,
				'posts_per_page' => count( $ids ),
				'no_found_rows'  => true,
			)
		);
		$products = array();
		foreach ( $posts as $post ) {
			$product = wc_get_product( $post );
			if ( $product ) {
				$products[] = $product;
			}
		}
		$parents = array();
		foreach ( $products as $product ) {
			if ( $product->is_type( 'variable' ) ) {
				$parents[] = $product->get_id();
			}
		}
		$variations = array();
		if ( $parents ) {
			$variation_ids = get_posts(
				array(
					'post_type'              => 'product_variation',
					'post_status'            => 'publish',
					'post_parent__in'        => $parents,
					'fields'                 => 'ids',
					'posts_per_page'         => -1, // Bounded by post_parent__in, at most BATCH parents.
					'no_found_rows'          => true,
					'update_post_term_cache' => false,
				)
			);
			if ( $variation_ids ) {
				_prime_post_caches( $variation_ids, false, true );
				foreach ( $variation_ids as $variation_id ) {
					$variation = wc_get_product( $variation_id );
					if ( $variation ) {
						$variations[ $variation->get_parent_id() ][] = $variation;
					}
				}
			}
		}
		$out = array();
		foreach ( $products as $product ) {
			if ( 'visible' !== $product->get_catalog_visibility() && 'catalog' !== $product->get_catalog_visibility() && 'search' !== $product->get_catalog_visibility() ) {
				continue;
			}
			if ( post_password_required( $product->get_id() ) ) {
				continue;
			}
			// Kothok refuses the whole batch for one product with a blank title
			// or no http(s) address it can link to, so the plugin leaves it out.
			if ( ! self::sendable( $product->get_name(), $product->get_permalink() ) ) {
				continue;
			}
			$vars = isset( $variations[ $product->get_id() ] ) ? $variations[ $product->get_id() ] : array();
			$out[ $product->get_id() ] = self::build( $product, $vars );
		}
		if ( function_exists( 'wp_cache_flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}
		return $out;
	}

	private static function display_price( WC_Product $product, $price = null ) {
		$value = null === $price ? $product->get_price() : $price;
		if ( '' === $value || null === $value ) {
			return null;
		}
		// A negative price (from a faulty discount plugin) would make Kothok
		// refuse the whole batch. With 0, the product at least stays listed.
		return wc_format_decimal( max( 0, (float) wc_get_price_to_display( $product, array( 'price' => $value ) ) ), 2 );
	}

	/**
	 * Stock as Kothok takes it: a whole number, never below 0. WooCommerce
	 * counts backorders as negative stock (-3 means 3 owed). Import plugins can
	 * store stock as "2.5". Either value would make Kothok refuse the whole
	 * batch. Null when the product does not track stock.
	 */
	private static function inventory( WC_Product $product ) {
		if ( ! $product->managing_stock() ) {
			return null;
		}
		$quantity = $product->get_stock_quantity();
		return null === $quantity ? null : max( 0, (int) $quantity );
	}

	/**
	 * A product name as plain text, at most MAX_TITLE characters.
	 *
	 * Trimmed as Python's str.strip() trims, not as PHP's trim(). A name of
	 * only &nbsp; decodes to U+00A0. trim() keeps it, but Kothok strips it to
	 * nothing, and a blank title makes Kothok refuse the whole batch.
	 */
	public static function title( $name ) {
		$strip = '/^[\s\p{Z}\x{1c}-\x{1f}\x{85}]+|[\s\p{Z}\x{1c}-\x{1f}\x{85}]+$/u';
		$name  = (string) preg_replace( $strip, '', Kothok_Content::decode( wp_strip_all_tags( (string) $name ) ) );
		return (string) preg_replace( $strip, '', mb_substr( $name, 0, self::MAX_TITLE ) );
	}

	/**
	 * Can Kothok take this product at all? A blank title or an address it
	 * cannot link to fails the whole batch. The plugin never sends such a
	 * product, and the nightly manifest leaves it out too. Kothok then retires it.
	 */
	public static function sendable( $name, $url ) {
		return '' !== self::title( $name ) && self::sendable_url( $url );
	}

	/** An address Kothok accepts: http(s) and at most MAX_URL characters. */
	private static function sendable_url( $url ) {
		$url = (string) $url;
		return '' !== $url && mb_strlen( $url ) <= self::MAX_URL && (bool) preg_match( '#^https?://#i', $url );
	}

	/** Brand and category names: at most MAX_NAME characters, or null. */
	private static function name( array $names ) {
		return $names ? mb_substr( $names[0], 0, self::MAX_NAME ) : null;
	}

	private static function terms( $id, $taxonomy ) {
		$terms = get_the_terms( $id, $taxonomy );
		// Term names are stored escaped: "Home &amp; Kitchen".
		return is_array( $terms ) ? array_map( array( 'Kothok_Content', 'decode' ), wp_list_pluck( $terms, 'name' ) ) : array();
	}

	private static function attribute_key( $name ) {
		$key = strtolower( wc_attribute_label( $name ) );
		if ( false !== strpos( $key, 'size' ) ) {
			return 'size';
		}
		if ( false !== strpos( $key, 'colour' ) || false !== strpos( $key, 'color' ) ) {
			return 'color';
		}
		return sanitize_key( $key );
	}

	/** One product as the push schema of the Kothok API. */
	public static function build( WC_Product $product, array $variations = array() ) {
		$id         = $product->get_id();
		$categories = self::terms( $id, 'product_cat' );
		$brands     = taxonomy_exists( 'product_brand' ) ? self::terms( $id, 'product_brand' ) : array();
		$text       = trim( Kothok_Content::plain( $product->get_short_description() . "\n\n" . $product->get_description() ) );

		// The parent's attribute order is the order the shop shows them in;
		// a variation stores its own copy, which can be in any order.
		$order    = array_flip( array_keys( $product->get_attributes() ) );
		$variants = array();
		$prices   = array();
		$regular  = array();
		foreach ( $variations as $variation ) {
			$entry = array(
				'id'        => $variation->get_id(),
				'sku'       => $variation->get_sku() ? $variation->get_sku() : null,
				'price'     => self::display_price( $variation ),
				'in_stock'  => $variation->is_in_stock(),
				'inventory' => self::inventory( $variation ),
			);
			$attributes = $variation->get_variation_attributes( false );
			uksort(
				$attributes,
				function ( $a, $b ) use ( $order ) {
					$a = isset( $order[ $a ] ) ? $order[ $a ] : PHP_INT_MAX;
					$b = isset( $order[ $b ] ) ? $order[ $b ] : PHP_INT_MAX;
					return $a - $b;
				}
			);
			$names = array();
			foreach ( $attributes as $attribute => $value ) {
				if ( '' === $value ) {
					continue;
				}
				$term = taxonomy_exists( $attribute ) ? get_term_by( 'slug', $value, $attribute ) : false;
				$name = Kothok_Content::decode( $term ? $term->name : $value );
				$entry[ self::attribute_key( $attribute ) ] = $name;
				$names[] = $name;
			}
			// Kothok describes a variant to the assistant by its size, colour
			// or title. A store that sells "Validity: 12 Months" and "Account
			// Type: Personal" has neither size nor colour, so without a title
			// the assistant cannot tell its variants apart at all.
			$entry['title'] = $names ? mb_substr( implode( ' / ', $names ), 0, self::MAX_VARIANT_TITLE ) : null;
			$variants[]     = array_filter( $entry, function ( $v ) {
				return null !== $v;
			} );
			if ( null !== $entry['price'] ) {
				$prices[] = (float) $entry['price'];
			}
			$regular_price = self::display_price( $variation, $variation->get_regular_price() );
			if ( null !== $regular_price ) {
				$regular[] = (float) $regular_price;
			}
		}
		if ( count( $variants ) > self::MAX_VARIANTS ) {
			// Over Kothok's limit: keep the ones a shopper can buy first.
			// Prices above still come from every variation.
			usort(
				$variants,
				function ( $a, $b ) {
					return (int) empty( $a['in_stock'] ) - (int) empty( $b['in_stock'] );
				}
			);
			$variants = array_slice( $variants, 0, self::MAX_VARIANTS );
		}
		if ( ! $variants && $product->get_sku() ) {
			$variants[] = array( 'sku' => $product->get_sku() );
		}

		if ( $prices ) {
			$price_min = wc_format_decimal( min( $prices ), 2 );
			$price_max = wc_format_decimal( max( $prices ), 2 );
		} else {
			$price_min = self::display_price( $product );
			$price_max = $price_min;
		}
		$compare_min = null;
		$compare_max = null;
		if ( $product->is_on_sale() ) {
			if ( $regular ) {
				$compare_min = wc_format_decimal( min( $regular ), 2 );
				$compare_max = wc_format_decimal( max( $regular ), 2 );
			} else {
				$compare_min = self::display_price( $product, $product->get_regular_price() );
				$compare_max = $compare_min;
			}
		}

		$images = array();
		$image_ids = array_merge( array( $product->get_image_id() ), $product->get_gallery_image_ids() );
		// MAX_IMAGES stays well under Kothok's limit of 30.
		foreach ( array_slice( array_filter( $image_ids ), 0, self::MAX_IMAGES ) as $image_id ) {
			$src = wp_get_attachment_image_url( $image_id, 'woocommerce_single' );
			if ( $src ) {
				$images[] = $src;
			}
		}

		$tags     = array_values( array_unique( array_merge( array_slice( $categories, 1 ), self::terms( $id, 'product_tag' ) ) ) );
		$currency = get_woocommerce_currency();
		$modified = $product->get_date_modified();
		return array(
			'external_id'        => (string) $id,
			'title'              => self::title( $product->get_name() ),
			'url'                => $product->get_permalink(),
			'description'        => $text ? mb_substr( $text, 0, self::MAX_TEXT ) : null,
			'brand'              => self::name( $brands ),
			'product_type'       => self::name( $categories ),
			// Categories come first, so a cut drops tags, not categories.
			'tags'               => array_slice( $tags, 0, self::MAX_TAGS ),
			'price_min'          => $price_min,
			'price_max'          => $price_max,
			'compare_at_min'     => $compare_min,
			'compare_at_max'     => $compare_max,
			'currency'           => preg_match( '/^[A-Za-z]{3}$/', $currency ) ? $currency : null,
			'in_stock'           => $product->is_in_stock(),
			'inventory'          => self::inventory( $product ),
			'variants'           => $variants,
			'images'             => $images,
			// The same moment the manifest reports, so the nightly sync can tell it is unchanged.
			'source_modified_at' => $modified ? gmdate( 'Y-m-d\TH:i:s+00:00', $modified->getTimestamp() ) : null,
		);
	}
}
