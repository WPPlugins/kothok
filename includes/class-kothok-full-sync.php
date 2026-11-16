<?php
/**
 * The nightly full sync, which sends only what changed.
 *
 * 1. Start a session at Kothok.
 * 2. Manifest: read 500 products per page with a few indexed queries on
 *    posts and post meta, and send id, modified time, stock and price. Kothok
 *    answers with the ids that differ from its copy. This step builds no
 *    WC_Product.
 * 3. Push only those, as batches tagged with the session.
 * 4. Finish. After Kothok saves the batches, it retires the products that the
 *    manifest did not name. Deleted or hidden products then drop out of search.
 *
 * Each step is its own job, so no step holds a PHP worker for long.
 *
 * @package Kothok
 */

defined( 'ABSPATH' ) || exit;

class Kothok_Full_Sync {

	const HOOK_START = 'kothok_full_sync_start';
	const HOOK_STEP  = 'kothok_full_sync_step';
	const STATE      = 'kothok_full_sync';
	const PAGE       = 500;
	// A session left from a job that died (or a deactivation) must not block
	// every later sync. Kothok closes its side after the same time.
	const MAX_AGE    = 6 * HOUR_IN_SECONDS;
	// Kothok answers 409 to a start while an earlier session is still open
	// there. The plugin tries again after 15, 30, 60 minutes, then every 2
	// hours. That is long enough for Kothok's own 6-hour expiry to free it.
	const BUSY_FIRST    = 15 * MINUTE_IN_SECONDS;
	const BUSY_MAX      = 2 * HOUR_IN_SECONDS;
	const BUSY_ATTEMPTS = 8;
	// The Kothok_Products::DATA_VERSION that Kothok's copies were last fully
	// pushed with. Lower: the next full sync pushes every product once.
	const DATA_VERSION = 'kothok_data_version';

	public static function init() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		add_action( self::HOOK_START, array( __CLASS__, 'start' ) );
		add_action( self::HOOK_STEP, array( __CLASS__, 'step' ) );
	}

	public static function state() {
		return (array) get_option( self::STATE, array() );
	}

	private static function save( array $state ) {
		update_option( self::STATE, $state, false );
	}

	public static function start() {
		if ( ! class_exists( 'WooCommerce' ) || ! Kothok_Jobs::allowed() ) {
			return;
		}
		Kothok_Content::maybe_requeue_all(); // The nightly run: a site whose Kothok page is never opened.
		// Under the job lock, as step() is. Two start jobs at once would both
		// see no session. Kothok refuses the second one with 409, and its
		// busy() could then overwrite the session of the first one.
		if ( ! Kothok_Jobs::lock() ) {
			Kothok_Jobs::enqueue( self::HOOK_START, array(), 15 );
			return;
		}
		try {
			$state = self::state();
			if ( ! empty( $state['session_id'] ) ) {
				if ( ! empty( $state['started'] ) && time() - (int) $state['started'] < self::MAX_AGE ) {
					Kothok_Jobs::enqueue( self::HOOK_STEP ); // Running; make sure its next step is queued.
					return;
				}
				self::abandon( $state ); // Its job died; free Kothok's side too.
			}
			$result = Kothok_Api::start_session();
			if ( 409 === $result['code'] ) {
				self::busy( $state );
				return;
			}
			if ( ! Kothok_Api::ok( $result ) || empty( $result['body']['session_id'] ) ) {
				if ( Kothok_Api::retryable( $result ) ) {
					Kothok_Jobs::enqueue( self::HOOK_START, array(), Kothok_Jobs::retry_delay( 1 ) );
				}
				return;
			}
			$error = (array) get_option( Kothok_Options::LAST_ERROR, array() );
			if ( isset( $error['message'] ) && self::busy_message() === $error['message'] ) {
				Kothok_Options::clear_error();
			}
			self::save(
				array(
					'session_id' => $result['body']['session_id'],
					'phase'      => 'manifest',
					'after_id'   => 0,
					'changed'    => array(),
					'batch'      => 0,
					'pause'      => Kothok_Jobs::BASE_PAUSE,
					'started'    => time(),
					'resend'     => self::stale_data(),
				)
			);
			Kothok_Jobs::enqueue( self::HOOK_STEP );
		} finally {
			Kothok_Jobs::unlock();
		}
	}

	public static function step() {
		if ( ! Kothok_Jobs::lock() ) {
			Kothok_Jobs::enqueue( self::HOOK_STEP, array(), 15 );
			return;
		}
		try {
			$state = self::state();
			if ( empty( $state['session_id'] ) ) {
				return;
			}
			if ( ! Kothok_Jobs::allowed() ) {
				// Do not abort while Kothok refuses the token: it refuses the abort
				// too. Do not abort when Kothok was not reachable: another timeout can
				// occur while this job holds the lock. Kothok's own expiry closes the session.
				$status = (array) get_option( Kothok_Options::STATUS, array() );
				self::abandon( $state, ! Kothok_Options::auth_failing() && empty( $status['unreachable'] ) );
				return;
			}
			$done = 'manifest' === $state['phase'] ? self::manifest_step( $state ) : self::push_step( $state );
			if ( null === $done ) {
				return; // Retried or abandoned inside the step.
			}
			$state          = $done;
			$state['pause'] = Kothok_Jobs::next_pause( $state['pause'] );
			self::save( $state );
			Kothok_Jobs::enqueue( self::HOOK_STEP, array(), $state['pause'] );
		} finally {
			Kothok_Jobs::unlock();
		}
	}

	/**
	 * Compare prices only when the stored price is the price the shopper sees.
	 * If the store shows tax in a different way from how prices are entered, the
	 * stored price and the pushed (displayed) price differ every night. Modified
	 * time and stock still catch the real changes.
	 */
	private static function prices_comparable() {
		if ( ! wc_tax_enabled() ) {
			return true;
		}
		return ( 'incl' === get_option( 'woocommerce_tax_display_shop' ) ) === wc_prices_include_tax();
	}

	/**
	 * One page of the manifest, with the stock and price range that the push
	 * sends for each product. Kothok retires a product that the manifest
	 * leaves out, so the manifest must list every published product.
	 *
	 * The values come from post meta, read as WooCommerce reads them for the
	 * push. Do not use wc_product_meta_lookup here: WooCommerce fills it only
	 * when a product is saved, so a row can be missing or old, and it stores a
	 * blank price as 0. Each of these makes a product differ from Kothok's copy
	 * every night.
	 *
	 * Kothok keeps the price range of the variations a shopper can buy (in
	 * stock, stock above 0 when tracked). It uses the range of all priced
	 * variations when none of them can be bought, and the product's own price
	 * when no variation has a price.
	 */
	public static function manifest_rows( $after_id, $limit = self::PAGE ) {
		global $wpdb;
		$hidden       = get_term_by( 'slug', 'exclude-from-catalog', 'product_visibility' );
		$unsearchable = get_term_by( 'slug', 'exclude-from-search', 'product_visibility' );
		// "Hidden" visibility is both terms at once. With no such terms, 0
		// matches nothing, so no product is left out.
		$hidden_id       = $hidden ? (int) $hidden->term_taxonomy_id : 0;
		$unsearchable_id = $unsearchable ? (int) $unsearchable->term_taxonomy_id : 0;
		// A background job reads a fresh page each time, so there is nothing to cache.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID AS product_id, p.post_title, p.post_modified_gmt,
				        ( SELECT t.slug FROM {$wpdb->term_relationships} r
				          JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = r.term_taxonomy_id AND tt.taxonomy = 'product_type'
				          JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
				          WHERE r.object_id = p.ID LIMIT 1 ) AS product_type
				 FROM {$wpdb->posts} p
				 WHERE p.post_type = 'product' AND p.post_status = 'publish' AND p.post_password = ''
				   AND p.ID > %d
				   AND NOT ( EXISTS ( SELECT 1 FROM {$wpdb->term_relationships} a WHERE a.object_id = p.ID AND a.term_taxonomy_id = %d )
				         AND EXISTS ( SELECT 1 FROM {$wpdb->term_relationships} b WHERE b.object_id = p.ID AND b.term_taxonomy_id = %d ) )
				 ORDER BY p.ID ASC
				 LIMIT %d",
				$after_id,
				$hidden_id,
				$unsearchable_id,
				$limit
			),
			ARRAY_A
		);
		if ( ! $rows ) {
			return array();
		}
		$last = (int) end( $rows )['product_id'];
		// The ids run from $after_id to $last, so a range reads the meta of
		// the whole page in one indexed query.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$found = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT m.post_id, m.meta_key, m.meta_value FROM {$wpdb->postmeta} m
				 JOIN {$wpdb->posts} p ON p.ID = m.post_id
				 WHERE p.post_type = 'product' AND p.ID > %d AND p.ID <= %d
				   AND m.meta_key IN ( '_price', '_regular_price', '_sale_price', '_sale_price_dates_from', '_sale_price_dates_to', '_stock_status', '_stock', '_manage_stock' )
				 ORDER BY m.meta_id ASC",
				$after_id,
				$last
			),
			ARRAY_A
		);
		$meta  = self::meta_by_post( $found );
		$tracking = 'yes' === get_option( 'woocommerce_manage_stock' );
		$parents  = array();
		foreach ( $rows as $row ) {
			// The push reads variations only for a variable product.
			if ( self::is_variable( (int) $row['product_id'], $row['product_type'] ) ) {
				$parents[] = (int) $row['product_id'];
			}
		}
		$ranges = array();
		// A few parents per query, so a page of products with many
		// variations does not load them all at once.
		foreach ( array_chunk( $parents, 50 ) as $chunk ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$found = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT vp.post_parent, m.post_id, m.meta_key, m.meta_value FROM {$wpdb->posts} vp
					 JOIN {$wpdb->postmeta} m ON m.post_id = vp.ID
					 WHERE vp.post_parent >= %d AND vp.post_parent <= %d
					   AND vp.post_type = 'product_variation' AND vp.post_status = 'publish'
					   AND m.meta_key IN ( '_regular_price', '_sale_price', '_sale_price_dates_from', '_sale_price_dates_to', '_stock_status', '_stock', '_manage_stock' )
					 ORDER BY m.meta_id ASC",
					reset( $chunk ),
					end( $chunk )
				),
				ARRAY_A
			);
			$owner = wp_list_pluck( $found, 'post_parent', 'post_id' );
			foreach ( self::meta_by_post( $found ) as $variation_id => $variation ) {
				$parent = (int) $owner[ $variation_id ];
				if ( ! in_array( $parent, $chunk, true ) ) {
					continue; // A product the page leaves out.
				}
				$own   = isset( $meta[ $parent ] ) ? $meta[ $parent ] : array();
				$price = self::variation_price( $variation );
				if ( null === $price ) {
					continue;
				}
				$ranges[ $parent ]['all'][] = $price;
				if ( ! self::variation_sold_out( $variation, $own, $tracking ) ) {
					$ranges[ $parent ]['buy'][] = $price;
				}
			}
		}

		$out = array();
		foreach ( $rows as $row ) {
			$id  = (int) $row['product_id'];
			$own = isset( $meta[ $id ] ) ? $meta[ $id ] : array();
			if ( ! empty( $ranges[ $id ]['buy'] ) ) {
				$prices = $ranges[ $id ]['buy'];
			} elseif ( ! empty( $ranges[ $id ]['all'] ) ) {
				$prices = $ranges[ $id ]['all'];
			} else {
				$price  = self::price( $own );
				$prices = null === $price ? array() : array( $price );
			}
			$out[] = array(
				'product_id'        => $id,
				'post_title'        => $row['post_title'],
				'post_modified_gmt' => $row['post_modified_gmt'],
				'stock_status'      => isset( $own['_stock_status'] ) && '' !== $own['_stock_status'] ? $own['_stock_status'] : null,
				'stock_quantity'    => self::stock( $own, $tracking ),
				'min_price'         => $prices ? min( $prices ) : null,
				'max_price'         => $prices ? max( $prices ) : null,
			);
		}
		return $out;
	}

	/** Meta rows as post id => key => value. The first row of a key wins, as with get_post_meta( $id, $key, true ). */
	private static function meta_by_post( array $found ) {
		$meta = array();
		foreach ( $found as $m ) {
			if ( ! isset( $meta[ (int) $m['post_id'] ][ $m['meta_key'] ] ) ) {
				$meta[ (int) $m['post_id'] ][ $m['meta_key'] ] = (string) $m['meta_value'];
			}
		}
		return $meta;
	}

	/** Stock as the push sends it (Kothok_Products::inventory), from a product's meta. Null when not tracked. */
	private static function stock( array $meta, $tracking ) {
		if ( ! $tracking || ! wc_string_to_bool( isset( $meta['_manage_stock'] ) ? $meta['_manage_stock'] : 'no' ) ) {
			return null;
		}
		$quantity = isset( $meta['_stock'] ) ? $meta['_stock'] : '';
		return '' === $quantity ? null : max( 0, (int) wc_stock_amount( $quantity ) );
	}

	/**
	 * Does the push read this product's variations? It does when
	 * is_type( 'variable' ) is true, which is also true for subclasses such
	 * as 'variable-subscription'. The class comes from the same filter that
	 * wc_get_product() uses. A product with no type term or an unknown type
	 * is a simple product.
	 */
	private static function is_variable( $id, $type ) {
		static $known = array();
		$class = WC_Product_Factory::get_product_classname( $id, $type ? $type : 'simple' );
		if ( ! isset( $known[ $class ] ) ) {
			try {
				$product         = new $class();
				$known[ $class ] = $product->is_type( 'variable' );
			} catch ( Throwable $e ) {
				$known[ $class ] = is_a( $class, 'WC_Product_Variable', true );
			}
		}
		return $known[ $class ];
	}

	/**
	 * A variation's price, as WooCommerce reads it: the sale price while the
	 * sale runs, else the regular price. Not the _price meta, which can be
	 * old when the scheduled sale job did not run. Null for a blank price.
	 */
	private static function variation_price( array $meta ) {
		$regular = wc_format_decimal( isset( $meta['_regular_price'] ) ? $meta['_regular_price'] : '' );
		$sale    = wc_format_decimal( isset( $meta['_sale_price'] ) ? $meta['_sale_price'] : '' );
		$from    = isset( $meta['_sale_price_dates_from'] ) ? (int) $meta['_sale_price_dates_from'] : 0;
		$to      = isset( $meta['_sale_price_dates_to'] ) ? (int) $meta['_sale_price_dates_to'] : 0;
		// The same compare as WC_Product::is_on_sale().
		$on_sale = '' !== $sale && $regular > $sale && ( ! $from || $from <= time() ) && ( ! $to || $to >= time() );
		$price   = $on_sale ? $sale : $regular;
		return '' === $price ? null : (float) $price;
	}

	/**
	 * A simple product's price, as $product->get_price() gives it in the
	 * push: the _price meta.
	 * From WooCommerce 11.1, ScheduledSalePriceReconciler changes it when a
	 * scheduled sale started or ended and the sale job did not run yet. This
	 * uses the same rule. Null for a blank price.
	 */
	private static function price( array $meta ) {
		$price = wc_format_decimal( isset( $meta['_price'] ) ? $meta['_price'] : '' );
		if ( '' !== $price && class_exists( 'Automattic\WooCommerce\Internal\ScheduledSalePriceReconciler' ) ) {
			$regular = wc_format_decimal( isset( $meta['_regular_price'] ) ? $meta['_regular_price'] : '' );
			$sale    = wc_format_decimal( isset( $meta['_sale_price'] ) ? $meta['_sale_price'] : '' );
			$from    = isset( $meta['_sale_price_dates_from'] ) ? (int) $meta['_sale_price_dates_from'] : 0;
			$to      = isset( $meta['_sale_price_dates_to'] ) ? (int) $meta['_sale_price_dates_to'] : 0;
			if ( '' !== $sale && ( $from || $to ) && '' !== $regular && (float) $regular > (float) $sale ) {
				$running = ! ( ( $from && $from > time() ) || ( $to && $to < time() ) );
				if ( ! $running && (float) $price === (float) $sale ) {
					$price = $regular;
				} elseif ( $running && (float) $price === (float) $regular ) {
					$price = $sale;
				}
			}
		}
		return '' === $price ? null : (float) $price;
	}

	/**
	 * Sold out as Kothok counts it (variant_sold_out): out of stock, or
	 * tracked stock of 0 or less. A variation that does not track its own
	 * stock uses the parent's stock, as the push does.
	 */
	private static function variation_sold_out( array $meta, array $parent, $tracking ) {
		if ( isset( $meta['_stock_status'] ) && 'outofstock' === $meta['_stock_status'] ) {
			return true;
		}
		if ( ! $tracking ) {
			return false;
		}
		if ( wc_string_to_bool( isset( $meta['_manage_stock'] ) ? $meta['_manage_stock'] : 'no' ) ) {
			$quantity = isset( $meta['_stock'] ) ? $meta['_stock'] : '';
			return '' !== $quantity && (int) wc_stock_amount( $quantity ) <= 0;
		}
		if ( wc_string_to_bool( isset( $parent['_manage_stock'] ) ? $parent['_manage_stock'] : 'no' ) ) {
			// WooCommerce reads a blank parent stock as 0.
			return (int) wc_stock_amount( isset( $parent['_stock'] ) ? $parent['_stock'] : '' ) <= 0;
		}
		return false;
	}

	private static function manifest_step( array $state ) {
		$rows       = self::manifest_rows( (int) $state['after_id'] );
		$comparable = self::prices_comparable();
		$items      = array();
		if ( $rows ) {
			// Posts and terms for the permalinks below, in a few queries.
			_prime_post_caches( wp_list_pluck( $rows, 'product_id' ), true, false );
		}
		foreach ( $rows as $row ) {
			// A product that the push leaves out (blank title, unusable address)
			// is left out here too. If listed, it differs from Kothok's copy every
			// night and Kothok never retires it. If not listed, the finish retires it.
			if ( ! Kothok_Products::sendable( $row['post_title'], get_permalink( (int) $row['product_id'] ) ) ) {
				continue;
			}
			$items[] = array(
				'external_id'    => (string) $row['product_id'],
				'date_modified'  => gmdate( 'Y-m-d\TH:i:s+00:00', strtotime( $row['post_modified_gmt'] . ' UTC' ) ),
				'stock_status'   => $row['stock_status'] ? $row['stock_status'] : null,
				'stock_quantity' => $row['stock_quantity'],
				// Clamped as the pushed prices are (Kothok_Products::display_price).
				// The range is the one Kothok keeps (see manifest_rows).
				'min_price'      => $comparable && null !== $row['min_price'] ? wc_format_decimal( max( 0, $row['min_price'] ), 2 ) : null,
				'max_price'      => $comparable && null !== $row['max_price'] ? wc_format_decimal( max( 0, $row['max_price'] ), 2 ) : null,
			);
		}
		if ( $items ) {
			$result = Kothok_Api::manifest( $state['session_id'], $items );
			if ( ! self::handled( $result, $state ) ) {
				return null;
			}
			$changed = (array) $result['body']['changed'];
			if ( ! empty( $state['resend'] ) ) {
				// Once after an upgrade that changed what a product carries:
				// every listed product is pushed again, in the usual batches.
				$changed = array_merge( $changed, wp_list_pluck( $items, 'external_id' ) );
			}
			$state['changed'] = array_values( array_unique( array_merge( $state['changed'], $changed ) ) );
		}
		if ( $rows ) {
			// From the last row read, listed or not, so a page of skipped
			// products does not make the manifest read it again forever.
			$state['after_id'] = (int) end( $rows )['product_id'];
		}
		if ( count( $rows ) < self::PAGE ) {
			$state['phase'] = 'push';
		}
		return $state;
	}

	private static function push_step( array $state ) {
		if ( ! $state['changed'] ) {
			$result = Kothok_Api::finish_session( $state['session_id'] );
			if ( Kothok_Api::retryable( $result ) ) {
				Kothok_Jobs::enqueue( self::HOOK_STEP, array(), Kothok_Jobs::retry_delay( 0 ) );
				return null;
			}
			if ( ! empty( $state['resend'] ) && Kothok_Api::ok( $result ) ) {
				update_option( self::DATA_VERSION, Kothok_Products::DATA_VERSION, false );
			}
			delete_option( self::STATE );
			return null;
		}
		$ids     = array_slice( $state['changed'], 0, Kothok_Products::BATCH );
		$built   = Kothok_Products::build_many( array_map( 'intval', $ids ) );
		$payload = array();
		$items   = 0;
		$taken   = array();
		foreach ( $ids as $id ) {
			if ( ! isset( $built[ (int) $id ] ) ) {
				$taken[] = $id; // Gone since the manifest; the finish retires it.
				continue;
			}
			$count = 1 + count( $built[ (int) $id ]['variants'] );
			if ( $payload && $items + $count > Kothok_Products::BATCH_ITEMS ) {
				break;
			}
			$payload[] = $built[ (int) $id ];
			$items    += $count;
			$taken[]   = $id;
		}
		if ( $payload ) {
			$state['batch'] = (int) $state['batch'] + 1;
			$result         = Kothok_Api::push_products( $payload, 's-' . $state['session_id'] . '-' . $state['batch'], $state['session_id'] );
			if ( ! self::handled( $result, $state ) ) {
				return null;
			}
		}
		$state['changed'] = array_values( array_diff( $state['changed'], $taken ) );
		return $state;
	}

	/** True to continue. On failure, it tries again later or gives up the session. */
	private static function handled( array $result, array $state ) {
		if ( Kothok_Api::ok( $result ) ) {
			return true;
		}
		if ( Kothok_Api::retryable( $result ) ) {
			Kothok_Jobs::enqueue( self::HOOK_STEP, array(), max( $result['retry_after'], Kothok_Jobs::retry_delay( 1 ) ) );
			return false;
		}
		// 404: the session expired. 4xx: refused. In both cases, start again tomorrow.
		// Kothok retires nothing for a session that did not finish. A 401 is
		// already reported (Kothok_Api::unauthorized), and an abort would fail.
		if ( ! Kothok_Api::rejected( $result ) ) {
			Kothok_Options::record_error( $result['error'] );
		}
		self::abandon( $state, ! Kothok_Api::rejected( $result ) && 404 !== $result['code'] );
		return false;
	}

	/**
	 * Drop this session here and, when $tell, at Kothok too. Kothok holds one
	 * open session for each store. A session left open there blocks every new
	 * start for 6 hours, but nothing here will finish it. The abort is best
	 * effort. After a 404 (expired, or a backend without the route) or a
	 * failure, Kothok's expiry closes the session.
	 */
	private static function abandon( array $state, $tell = true ) {
		delete_option( self::STATE );
		if ( $tell && ! empty( $state['session_id'] ) ) {
			Kothok_Api::abort_session( (string) $state['session_id'] );
		}
	}

	/** True when Kothok's copies are older than the data build() sends now. */
	public static function stale_data() {
		return (int) get_option( self::DATA_VERSION, 0 ) < Kothok_Products::DATA_VERSION;
	}

	/**
	 * "Sync now" must start now. If a 409 retry waits for hours, the click has
	 * no effect, because enqueue() skips a hook that is already pending.
	 */
	public static function clear_busy() {
		Kothok_Jobs::unschedule( self::HOOK_START );
		$state = self::state();
		if ( isset( $state['busy_attempt'] ) && empty( $state['session_id'] ) ) {
			delete_option( self::STATE );
		}
	}

	private static function busy_message() {
		return __( 'A previous full sync is still open on Kothok; it will be retried.', 'kothok' );
	}

	/**
	 * Kothok has a session open for this store (409). This site gave it up
	 * without a message to Kothok, or an older plugin left it. The state is not
	 * final. Record it where the merchant sees it, and try again later, with a
	 * longer wait each time.
	 */
	private static function busy( array $state ) {
		$attempt = isset( $state['busy_attempt'] ) ? (int) $state['busy_attempt'] : 0;
		Kothok_Options::record_error( self::busy_message() );
		if ( $attempt >= self::BUSY_ATTEMPTS ) {
			// The nightly run starts a fresh round.
			delete_option( self::STATE );
			return;
		}
		self::save( array( 'busy_attempt' => $attempt + 1 ) );
		Kothok_Jobs::enqueue( self::HOOK_START, array(), min( self::BUSY_MAX, self::BUSY_FIRST * ( 2 ** $attempt ) ) );
	}
}
