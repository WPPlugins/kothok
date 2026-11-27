<?php
/**
 * Pages for the assistant's knowledge base, and posts if the merchant chooses.
 *
 * Pages by default: they hold the shop's policies, such as refunds, shipping,
 * terms and privacy. Posts only when switched on, because any user with the
 * Author role can publish one, and the text reaches the assistant.
 *
 * As with products, a publish only notes the id. A job renders the text
 * later, so a slow the_content filter or a shortcode with side effects never
 * runs in the editor's request. Shortcodes are removed, not run.
 *
 * @package Kothok
 */

defined( 'ABSPATH' ) || exit;

class Kothok_Content {

	const HOOK_PUSH = 'kothok_push_content';
	const HOOK_FULL = 'kothok_push_all_content';
	const QUEUE     = 'content';
	// 1.1.0's queue option: read once by Kothok_Queue::install(), then deleted.
	const DIRTY     = 'kothok_dirty_content';
	// The batch that failed last, with its Idempotency-Key, so a retry reuses it.
	const RETRY     = 'kothok_content_retry';
	const BATCH     = 20;
	const PAGE      = 500;
	const MAX_TITLE = 500;
	// The page that Elementor renders now. If the option is still set when the
	// next job starts, the render killed the job with a fatal error (memory,
	// time limit) that no catch sees. Without this option, each retry renders
	// the same page and dies again, so content sync never gets past it.
	const RENDERING        = 'kothok_rendering';
	const ELEMENTOR_FAILED = 'kothok_elementor_failed';
	const MAX_FAILED       = 50;
	// Pages left out on purpose, post id => reason, for the Knowledge tab.
	const SKIPPED     = 'kothok_content_skipped';
	const MAX_SKIPPED = 500;
	// A page with fewer letters and digits than this has nothing to learn:
	// "No Access", a wishlist, a home page that renders to menus and
	// buttons. Digits count, because a contact page is mostly a phone
	// number and an address. Marks count, so Bangla text gets a fair count.
	const MIN_LETTERS = 40;
	// Increase when the rules for what is sent change. Then pages pushed under
	// the old rules are sent again once, as deletes if now skipped.
	// 1: store screens and near-empty pages are left out.
	const DATA_VERSION        = 1;
	const DATA_VERSION_OPTION = 'kothok_content_data_version';
	// Shortcodes of WooCommerce pages that are forms or app screens, not text.
	const STORE_SHORTCODES = array( 'woocommerce_cart', 'woocommerce_checkout', 'woocommerce_my_account', 'woocommerce_order_tracking' );

	private static $notes = array();
	// What item() decided in this job: post id => skip reason, '' when sent or removed.
	private static $decided = array();
	// text() sets this when the page is built with Elementor but the render
	// failed, before or now. Then the text is post_content.
	private static $fell_back = false;

	public static function init() {
		add_action( 'transition_post_status', array( __CLASS__, 'note' ), 10, 3 );
		add_action( 'before_delete_post', array( __CLASS__, 'note_deleted' ) );
		add_action( 'shutdown', array( __CLASS__, 'flush_notes' ) );
		add_action( self::HOOK_PUSH, array( __CLASS__, 'run' ) );
		add_action( self::HOOK_FULL, array( __CLASS__, 'queue_all' ), 10, 1 );
	}

	public static function post_types() {
		$settings = Kothok_Options::settings();
		return $settings['push_posts'] ? array( 'page', 'post' ) : array( 'page' );
	}

	public static function note( $new_status, $old_status, $post ) {
		if ( ! $post instanceof WP_Post || ! in_array( $post->post_type, self::post_types(), true ) ) {
			return;
		}
		if ( wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) ) {
			return;
		}
		if ( 'publish' === $new_status ) {
			self::$notes[ $post->ID ] = 'upsert';
		} elseif ( 'publish' === $old_status ) {
			self::$notes[ $post->ID ] = 'delete';
		}
	}

	public static function note_deleted( $post_id ) {
		if ( in_array( get_post_type( $post_id ), self::post_types(), true ) ) {
			self::$notes[ (int) $post_id ] = 'delete';
		}
	}

	public static function flush_notes() {
		if ( ! self::$notes || ! Kothok_Options::is_connected() ) {
			return;
		}
		Kothok_Queue::note( self::QUEUE, self::$notes );
		self::$notes = array();
		// Always enqueue: a queue that a stopped job left must not wait with no
		// job to run it. enqueue() does nothing when a job already waits. Pages
		// are saved in wp-admin, so this check never runs on a shopper's request.
		Kothok_Jobs::enqueue( self::HOOK_PUSH );
	}

	/**
	 * After the site connects: note every published page, PAGE ids per job,
	 * and do not load them. Each job schedules the next page of ids, so a site
	 * with many pages gets a full queue and no job runs long.
	 */
	public static function queue_all( $after_id = 0 ) {
		global $wpdb;
		if ( ! Kothok_Jobs::allowed( 'content' ) ) {
			if ( ! Kothok_Jobs::stopped_locally() ) {
				Kothok_Jobs::enqueue( self::HOOK_FULL, array( (int) $after_id ), Kothok_Jobs::retry_delay( 2 ) );
			}
			return;
		}
		// At most 2 types: pages, and posts when switched on. A single type goes in twice.
		$types = array_pad( self::post_types(), 2, 'page' );
		// WP_Query cannot page by "ID greater than". A background job reads each page once.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type IN ( %s, %s ) AND post_status = 'publish' AND ID > %d ORDER BY ID ASC LIMIT %d",
				$types[0],
				$types[1],
				(int) $after_id,
				self::PAGE
			)
		);
		if ( ! $ids ) {
			return;
		}
		$ids = array_map( 'intval', $ids );
		// A page already queued keeps its row: an edit noted in the meantime wins.
		Kothok_Queue::note( self::QUEUE, array_fill_keys( $ids, 'upsert' ), array(), false );
		Kothok_Jobs::enqueue( self::HOOK_PUSH );
		if ( count( $ids ) === self::PAGE ) {
			Kothok_Jobs::enqueue( self::HOOK_FULL, array( end( $ids ) ), Kothok_Jobs::BASE_PAUSE );
		}
	}

	private static function noindex( $post_id ) {
		if ( '1' === get_post_meta( $post_id, '_yoast_wpseo_meta-robots-noindex', true ) ) {
			return true;
		}
		$rank_math = get_post_meta( $post_id, 'rank_math_robots', true );
		return is_array( $rank_math ) && in_array( 'noindex', $rank_math, true );
	}

	/** The text the assistant learns from: headings kept as Markdown, everything else plain. */
	public static function text( WP_Post $post ) {
		$html            = self::elementor_html( $post->ID );
		self::$fell_back = null === $html && 'builder' === get_post_meta( $post->ID, '_elementor_edit_mode', true );
		return self::plain( null !== $html ? $html : $post->post_content );
	}

	/**
	 * A page built with Elementor, rendered as visitors see it, or null.
	 *
	 * Elementor keeps such a page in its own meta. post_content holds at most
	 * a stale copy, often empty. A shop's contact and store-location pages
	 * are usually Elementor widgets, and the assistant would never learn
	 * the address or phone number from post_content. The render runs only in
	 * the background job. If Elementor or one of its add-ons fails, the text
	 * falls back to post_content, so the page is not lost.
	 */
	private static function elementor_html( $post_id ) {
		if ( 'builder' !== get_post_meta( $post_id, '_elementor_edit_mode', true )
			|| ! class_exists( '\Elementor\Plugin' ) || ! isset( \Elementor\Plugin::$instance ) ) {
			return null;
		}
		if ( in_array( (int) $post_id, (array) get_option( self::ELEMENTOR_FAILED, array() ), true ) ) {
			return null; // The page killed a job once, so use post_content from now on.
		}
		$frontend = isset( \Elementor\Plugin::$instance->frontend ) ? \Elementor\Plugin::$instance->frontend : null;
		if ( ! is_object( $frontend ) || ! method_exists( $frontend, 'get_builder_content_for_display' ) ) {
			return null;
		}
		// Widgets can echo as well as return, and can leave their own buffers
		// open. Nothing from them can reach the job's output.
		update_option( self::RENDERING, (int) $post_id, false );
		$level = ob_get_level();
		ob_start();
		try {
			$html = $frontend->get_builder_content_for_display( $post_id );
		} catch ( Throwable $e ) {
			$html = null;
		} finally {
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
			delete_option( self::RENDERING );
		}
		return is_string( $html ) && '' !== trim( wp_strip_all_tags( $html ) ) ? $html : null;
	}

	/**
	 * HTML as plain text that keeps its breaks. wp_strip_all_tags alone joins
	 * "<li>Cotton</li><li>Made in Bangladesh</li>" into "CottonMade in
	 * Bangladesh", which the assistant then searches and quotes.
	 */
	public static function plain( $html ) {
		$html = strip_shortcodes( (string) $html );
		$html = preg_replace_callback(
			'#<h([1-6])[^>]*>(.*?)</h\1>#is',
			function ( $m ) {
				return "\n\n" . str_repeat( '#', (int) $m[1] ) . ' ' . wp_strip_all_tags( $m[2] ) . "\n\n";
			},
			$html
		);
		$html = preg_replace( '#</(p|li|div|br|tr)>|<br\s*/?>#i', "\n", $html );
		$text = html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' );
		$text = preg_replace( "/[ \t]+/", ' ', $text );
		return trim( preg_replace( "/\n{3,}/", "\n\n", $text ) );
	}

	/** Entities as characters: WordPress stores and displays names with &amp;, &#8211; and the like. */
	public static function decode( $text ) {
		return html_entity_decode( (string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * A WooCommerce screen rather than a page of text: cart, checkout, my
	 * account, shop, the blog index, or a page that is only a store
	 * shortcode or block. The terms page is kept: it is real policy text.
	 */
	private static function store_page( WP_Post $post ) {
		$ids = array( (int) get_option( 'page_for_posts' ) );
		if ( function_exists( 'wc_get_page_id' ) ) {
			foreach ( array( 'cart', 'checkout', 'myaccount', 'shop' ) as $page ) {
				$ids[] = (int) wc_get_page_id( $page );
			}
			$ids = array_diff( $ids, array( (int) wc_terms_and_conditions_page_id() ) );
		}
		if ( in_array( (int) $post->ID, array_filter( $ids, function ( $id ) {
			return $id > 0;
		} ), true ) ) {
			return true;
		}
		$content = (string) $post->post_content;
		$store   = false !== strpos( $content, '<!-- wp:woocommerce/' );
		foreach ( self::STORE_SHORTCODES as $shortcode ) {
			$store = $store || has_shortcode( $content, $shortcode );
		}
		if ( ! $store ) {
			return false;
		}
		// Only a store screen if no useful text is left without the store parts.
		$content = preg_replace( '#<!-- wp:woocommerce/([a-z0-9-]+).*?<!-- /wp:woocommerce/\1 -->|<!-- wp:woocommerce/[^>]*/-->#s', '', $content );
		$content = preg_replace( '#\[/?(' . implode( '|', self::STORE_SHORTCODES ) . ')[^\]]*\]#', '', $content );
		return self::letters( self::plain( $content ) ) < self::MIN_LETTERS;
	}

	private static function letters( $text ) {
		return (int) preg_match_all( '/[\p{L}\p{M}\p{N}]/u', (string) $text );
	}

	/**
	 * A phone number (7+ digits, with spaces, dashes or a leading +), an
	 * email address or a WhatsApp link. Shoppers ask about the contact page
	 * most, even when it is short.
	 */
	private static function has_contact( $text, $html ) {
		$all = $text . "\n" . $html;
		if ( preg_match( '/[\w.+-]+@[\w-]+\.[\w.-]+/u', $all ) || false !== stripos( $all, 'wa.me/' ) ) {
			return true;
		}
		if ( preg_match_all( '/\+?\d[\d\s-]{5,}\d/u', $all, $runs ) ) {
			foreach ( $runs[0] as $run ) {
				if ( preg_match_all( '/\d/', $run ) >= 7 ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Why a published page is left out, or ''. A store screen or an almost
	 * empty page teaches the assistant nothing, adds noise to its answers,
	 * and uses up the merchant's knowledge-source quota (3 on Free).
	 *
	 * @param string|null $text Set to the page's text when it was rendered here.
	 */
	private static function skip_reason( WP_Post $post, &$text ) {
		// The merchant's own choice wins over the rules and the filter below.
		if ( in_array( (int) $post->ID, array_map( 'intval', (array) Kothok_Options::settings()['exclude_pages'] ), true ) ) {
			return 'excluded';
		}
		$reason = self::store_page( $post ) ? 'store' : '';
		if ( '' === $reason ) {
			$text = self::text( $post );
			// Do not use this check for an Elementor page read from post_content
			// after its render failed. That text says nothing about the page, and
			// a page pushed before must not be deleted because Elementor failed in this run.
			if ( ! self::$fell_back && self::letters( $text ) < self::MIN_LETTERS && ! self::has_contact( $text, $post->post_content ) ) {
				$reason = 'short';
			}
		}
		/**
		 * Whether Kothok leaves a page out of the assistant's knowledge.
		 *
		 * @param bool    $skip True for store screens (cart, checkout, my
		 *                      account, shop, blog index) and pages with
		 *                      under 40 letters and digits and no phone
		 *                      number, email address or WhatsApp link.
		 * @param WP_Post $post The page or post.
		 */
		$skip = (bool) apply_filters( 'kothok_content_skip', '' !== $reason, $post );
		if ( $skip ) {
			return '' === $reason ? 'filter' : $reason;
		}
		return '';
	}

	public static function item( $post_id, $action ) {
		$post = get_post( $post_id );
		$key  = 'wp:' . (int) $post_id;
		$text = null;
		$gone = 'delete' === $action || ! $post || 'publish' !== $post->post_status
			|| ! in_array( $post->post_type, self::post_types(), true )
			|| post_password_required( $post ) || self::noindex( $post_id );
		$skip = $gone ? '' : self::skip_reason( $post, $text );
		if ( $gone || '' !== $skip ) {
			// A skipped page is sent as a delete, so a copy pushed before
			// this rule existed leaves the knowledge base too.
			self::$decided[ (int) $post_id ] = $skip;
			return array(
				'external_key' => $key,
				'action'       => 'delete',
			);
		}
		self::$decided[ (int) $post_id ] = '';
		return array(
			'external_key' => $key,
			'action'       => 'upsert',
			// get_the_title() is texturized: "Return &#038; Refund" must arrive as "Return & Refund".
			'title'        => mb_substr( self::decode( wp_strip_all_tags( get_the_title( $post ) ) ), 0, self::MAX_TITLE ),
			'url'          => get_permalink( $post ),
			'content'      => mb_substr( null === $text ? self::text( $post ) : $text, 0, 200000 ),
			'modified_at'  => gmdate( 'Y-m-d\TH:i:s+00:00', strtotime( $post->post_modified_gmt . ' UTC' ) ),
		);
	}

	/**
	 * A random key for each new batch. The same key only for a retry of the
	 * same items. With a hash of the items only, delete, republish, delete
	 * looks like a "resend" of the first delete, and Kothok ignores it.
	 *
	 * @return array{key:string, hash:string}
	 */
	private static function batch_key( $last, array $items ) {
		$hash = md5( wp_json_encode( $items ) );
		if ( is_array( $last ) && ! empty( $last['key'] ) && isset( $last['hash'] ) && hash_equals( (string) $last['hash'], $hash ) ) {
			return $last;
		}
		return array(
			'key'  => 'c-' . wp_generate_uuid4(),
			'hash' => $hash,
		);
	}

	/** A render that never finished: remember its page, so it is not rendered again. */
	private static function note_failed_render() {
		$post_id = (int) get_option( self::RENDERING, 0 );
		if ( ! $post_id ) {
			return;
		}
		$failed   = array_map( 'intval', (array) get_option( self::ELEMENTOR_FAILED, array() ) );
		$failed[] = $post_id;
		update_option( self::ELEMENTOR_FAILED, array_slice( array_values( array_unique( $failed ) ), -self::MAX_FAILED ), false );
		delete_option( self::RENDERING );
	}

	/**
	 * Once after an upgrade that changed which pages are sent: queue each
	 * page again, so that pages pushed under the old rules (Cart, Checkout...)
	 * are removed. The pace is the same as any queue_all. resume() and the
	 * nightly run call it.
	 */
	public static function maybe_requeue_all() {
		if ( (int) get_option( self::DATA_VERSION_OPTION, 0 ) >= self::DATA_VERSION || Kothok_Jobs::stopped_locally() ) {
			return;
		}
		update_option( self::DATA_VERSION_OPTION, self::DATA_VERSION, false );
		Kothok_Jobs::enqueue( self::HOOK_FULL );
	}

	/** Keep what this job left out, and forget pages it sent or removed. */
	private static function save_skipped() {
		if ( ! self::$decided ) {
			return;
		}
		$before  = self::skipped();
		$skipped = $before;
		foreach ( self::$decided as $post_id => $reason ) {
			unset( $skipped[ $post_id ] );
			if ( '' !== $reason ) {
				$skipped[ $post_id ] = $reason;
			}
		}
		self::$decided = array();
		if ( $skipped !== $before ) {
			update_option( self::SKIPPED, array_slice( $skipped, -self::MAX_SKIPPED, null, true ), false );
		}
	}

	/** @return array<int, string> Post id => "store", "short" or "filter". */
	public static function skipped() {
		return (array) get_option( self::SKIPPED, array() );
	}

	public static function run() {
		if ( ! Kothok_Jobs::lock() ) {
			Kothok_Jobs::enqueue( self::HOOK_PUSH, array(), 15 );
			return;
		}
		try {
			self::note_failed_render();
			$queued = Kothok_Queue::take( self::QUEUE, self::BATCH );
			if ( ! $queued ) {
				return;
			}
			if ( ! Kothok_Jobs::allowed( 'content' ) ) {
				// Keep the queue: an edit or a delete made now must still reach
				// Kothok. If paused on this site, resume() schedules the job. If
				// not, retry later.
				if ( ! Kothok_Jobs::stopped_locally() ) {
					Kothok_Jobs::enqueue( self::HOOK_PUSH, array(), Kothok_Jobs::retry_delay( 2 ) );
				}
				return;
			}
			$take = wp_list_pluck( $queued, 'action' );
			_prime_post_caches( array_keys( $take ), false, true );
			$items = array();
			$taken = array();
			foreach ( $take as $post_id => $action ) {
				// A render can be slow. When the job is out of time, push what
				// is ready and leave the rest in the queue. A long job holds a
				// PHP worker. After the lock's age, a second job can start.
				if ( $items && Kothok_Jobs::out_of_time() ) {
					break;
				}
				$items[]           = self::item( $post_id, $action );
				$taken[ $post_id ] = $queued[ $post_id ];
			}
			$key    = self::batch_key( get_option( self::RETRY ), $items );
			$result = Kothok_Api::push_content( $items, $key['key'] );
			if ( Kothok_Api::retryable( $result ) || Kothok_Api::rejected( $result ) ) {
				// A 401 keeps the queue too: the token may work again.
				update_option( self::RETRY, $key, false );
				Kothok_Jobs::enqueue( self::HOOK_PUSH, array(), max( $result['retry_after'], Kothok_Jobs::retry_delay( 1 ) ) );
				return;
			}
			delete_option( self::RETRY );
			if ( ! Kothok_Api::ok( $result ) ) {
				Kothok_Options::record_error( $result['error'] );
			}
			self::save_skipped();
			// A page noted again during the push has a new version and stays.
			Kothok_Queue::done( self::QUEUE, $taken );
			if ( Kothok_Queue::has( self::QUEUE ) ) {
				Kothok_Jobs::enqueue( self::HOOK_PUSH, array(), Kothok_Jobs::next_pause( Kothok_Jobs::BASE_PAUSE ) );
			}
		} finally {
			Kothok_Jobs::unlock();
		}
	}
}
