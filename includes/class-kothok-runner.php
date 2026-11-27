<?php
/**
 * Runs the Kothok jobs when WP-Cron does not, and tells the merchant what
 * the jobs do.
 *
 * Many shared hosts set DISABLE_WP_CRON and have no server cron. Then
 * WP-Cron never runs, and no page or product gets to Kothok. A merchant
 * cannot fix that, so the plugin runs its own jobs. As in Chatway, the
 * browser starts the work: a page adds a short script when a Kothok job is
 * late. The script calls the /run route after the page loads, so no visitor
 * waits for it.
 *
 * The runner runs only the Kothok jobs. It never runs wp-cron.php, so
 * DISABLE_WP_CRON stays on for WordPress and for all other plugins. The jobs
 * keep their lock, their time limit and their pauses.
 *
 * @package Kothok
 */

defined( 'ABSPATH' ) || exit;

class Kothok_Runner {

	const CLAIM         = 'kothok_run_claim';
	const CLAIM_SECONDS = 60;
	const LAST_RUN      = 'kothok_last_run';
	// With a working WP-Cron, the browser starts a job only when it is this
	// late. Then the runner is a fallback for a broken WP-Cron only.
	const GRACE         = 600;
	// After this time, a page from a page cache does not call the runner.
	const SCRIPT_TTL    = HOUR_IN_SECONDS;
	// Jobs in one run, as a guard. The time limit usually stops the run first.
	const MAX_JOBS      = 20;
	// While the merchant watches the Kothok page, ask Kothok for the status at most this often.
	const LIVE_STATUS   = 15;
	const HANDLE        = 'kothok-run';
	const ACTION_RUN    = 'kothok_run_now';

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'front' ), 20 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'admin' ) );
		add_action( 'admin_post_' . self::ACTION_RUN, array( __CLASS__, 'run_now' ) );
	}

	public static function register_routes() {
		register_rest_route(
			'kothok/v1',
			'/run',
			array(
				'methods'             => 'POST',
				// Public on purpose: the browser of any visitor calls it, and a
				// page cache can keep the script, so a nonce would expire. It
				// reads no input. It runs only the Kothok jobs that are due, at
				// most once a minute for a visitor. A caller can at most run
				// these jobs some seconds early.
				'permission_callback' => '__return_true',
				'callback'            => array( __CLASS__, 'rest_run' ),
			)
		);
		register_rest_route(
			'kothok/v1',
			'/progress',
			array(
				'methods'             => 'GET',
				'permission_callback' => function () {
					return current_user_can( 'manage_options' );
				},
				'callback'            => array( __CLASS__, 'rest_progress' ),
			)
		);
	}

	/** WP-Cron is off on this site. */
	public static function cron_off() {
		return defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
	}

	/** The first waiting Kothok job: time, hook, args and schedule. Null when none waits. */
	private static function first_job( $due_only ) {
		$hooks = array_flip( Kothok_Jobs::hooks() );
		$crons = (array) _get_cron_array();
		ksort( $crons, SORT_NUMERIC );
		foreach ( $crons as $time => $events ) {
			if ( $due_only && (int) $time > time() ) {
				return null;
			}
			foreach ( array_intersect_key( (array) $events, $hooks ) as $hook => $list ) {
				foreach ( (array) $list as $event ) {
					return array(
						'time'     => (int) $time,
						'hook'     => $hook,
						'args'     => isset( $event['args'] ) ? (array) $event['args'] : array(),
						'schedule' => isset( $event['schedule'] ) ? $event['schedule'] : false,
					);
				}
			}
		}
		return null;
	}

	/** Seconds to the next Kothok job, 0 when one is due, null when none waits. */
	public static function next_in() {
		$job = self::first_job( false );
		return $job ? max( 0, $job['time'] - time() ) : null;
	}

	/**
	 * Is a Kothok job late? Without WP-Cron, a job is late when it is due.
	 * With WP-Cron, only GRACE seconds after it is due.
	 */
	public static function late( $grace = null ) {
		if ( Kothok_Jobs::stopped_locally() ) {
			return false;
		}
		$job = self::first_job( false );
		if ( ! $job ) {
			return false;
		}
		$grace = null === $grace ? ( self::cron_off() ? 0 : self::GRACE ) : (int) $grace;
		return $job['time'] <= time() - $grace;
	}

	/** A storefront page: add the script when a job is late. */
	public static function front() {
		if ( ! self::late() || ( function_exists( 'is_checkout' ) && is_checkout() ) || ( function_exists( 'amp_is_request' ) && amp_is_request() ) ) {
			return;
		}
		self::script();
	}

	/** Any admin screen except the Kothok page, which runs the jobs itself (assets/admin.js). */
	public static function admin( $hook ) {
		if ( 'toplevel_page_' . Kothok_Admin::PAGE === $hook || ! self::late() ) {
			return;
		}
		self::script();
	}

	/**
	 * The script that starts the runner. It calls the route after the page
	 * loads, and the page does not wait for the answer. One call each minute
	 * from one browser at most. A page from a page cache stops the calls
	 * after SCRIPT_TTL.
	 */
	private static function script() {
		wp_register_script( self::HANDLE, false, array(), KOTHOK_VERSION, array( 'in_footer' => true ) );
		wp_enqueue_script( self::HANDLE );
		wp_add_inline_script(
			self::HANDLE,
			sprintf(
				'(function(u,e){var n=Date.now();if(n>e)return;try{if(n-(+localStorage.getItem("kothok_run")||0)<6e4)return;localStorage.setItem("kothok_run",n)}catch(x){}'
				. 'function go(){try{if(navigator.sendBeacon&&navigator.sendBeacon(u))return}catch(x){}if(window.fetch)fetch(u,{method:"POST",keepalive:true,credentials:"omit"}).catch(function(){})}'
				. 'if(document.readyState==="complete")go();else window.addEventListener("load",go)})(%s,%d);',
				wp_json_encode( esc_url_raw( rest_url( 'kothok/v1/run' ) ) ),
				( time() + self::SCRIPT_TTL ) * 1000
			)
		);
	}

	public static function rest_run() {
		// The merchant on the Kothok page: no minute limit, see run().
		$response = new WP_REST_Response( self::run( current_user_can( 'manage_options' ) ? 'admin' : 'browser' ), 200 );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/** The "Run now" button of the Overview tab, for a browser without JavaScript. */
	public static function run_now() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to change Kothok settings.', 'kothok' ), 403 );
		}
		check_admin_referer( self::ACTION_RUN );
		self::run( 'admin' );
		wp_safe_redirect( add_query_arg( 'tab', 'overview', Kothok_Connect::admin_url() ) );
		exit;
	}

	/**
	 * Run the due Kothok jobs, one after the other, for up to
	 * Kothok_Jobs::MAX_SECONDS. A pause between two jobs is not kept here:
	 * the pauses free the PHP workers, and this run holds one worker only.
	 *
	 * For a visitor, the claim stays for CLAIM_SECONDS, so the runner starts
	 * at most once a minute. For the merchant, the claim ends with the run.
	 *
	 * @param string $via "browser", "admin" or "cli".
	 * @return array{ran:int, next:int|null}
	 */
	public static function run( $via = 'browser' ) {
		// Return before any write when nothing is due: a cached page can call often.
		if ( Kothok_Jobs::stopped_locally() || ! self::first_job( true ) ) {
			return array(
				'ran'  => 0,
				'next' => self::next_in(),
			);
		}
		$claim = Kothok_Jobs::claim( self::CLAIM, self::CLAIM_SECONDS );
		if ( '' === $claim ) {
			return array(
				'ran'  => 0,
				'next' => self::next_in(),
				'busy' => true,
			);
		}
		$started = microtime( true );
		$ran     = 0;
		try {
			while ( $ran < self::MAX_JOBS && microtime( true ) - $started < Kothok_Jobs::MAX_SECONDS ) {
				$job = self::first_job( true );
				if ( ! $job ) {
					break;
				}
				// As wp-cron.php does: schedule a recurring job again, then
				// remove this event and run it. A job that is not done
				// schedules its next step itself.
				if ( $job['schedule'] ) {
					wp_reschedule_event( $job['time'], $job['schedule'], $job['hook'], $job['args'] );
				}
				wp_unschedule_event( $job['time'], $job['hook'], $job['args'] );
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- first_job() returns only Kothok_Jobs::hooks(), which all start with "kothok_".
				do_action_ref_array( $job['hook'], $job['args'] );
				++$ran;
			}
			update_option(
				self::LAST_RUN,
				array(
					'at'  => time(),
					'via' => $via,
					'ran' => $ran,
				),
				false
			);
		} finally {
			if ( 'browser' !== $via ) {
				Kothok_Jobs::release( self::CLAIM, $claim );
			}
		}
		return array(
			'ran'  => $ran,
			'next' => self::next_in(),
		);
	}

	public static function rest_progress() {
		$status = (array) get_option( Kothok_Options::STATUS, array() );
		if ( Kothok_Options::is_connected() && ( empty( $status['fetched_at'] ) || time() - (int) $status['fetched_at'] > self::LIVE_STATUS ) ) {
			Kothok_Api::status( Kothok_Api::INTERACTIVE_TIMEOUT );
		}
		$response = new WP_REST_Response( self::progress(), 200 );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * What the merchant sees about the sync, for the Kothok page and the
	 * /progress route: one line for pages, one for products, and if work waits.
	 *
	 * @return array{busy:bool, next:int|null, content:array, products:array}
	 */
	public static function progress() {
		$status  = (array) get_option( Kothok_Options::STATUS, array() );
		$content = self::kind_progress(
			Kothok_Queue::count( Kothok_Content::QUEUE ),
			self::has_job( Kothok_Content::HOOK_FULL ),
			isset( $status['content_sync'] ) ? (array) $status['content_sync'] : array(),
			'content'
		);
		$woo      = class_exists( 'WooCommerce' );
		$full     = $woo ? Kothok_Full_Sync::state() : array();
		$products = $woo ? self::kind_progress(
			Kothok_Queue::count( Kothok_Products::QUEUE ),
			! empty( $full['session_id'] ),
			isset( $status['product_sync'] ) ? (array) $status['product_sync'] : array(),
			'products'
		) : array(
			'busy' => false,
			'line' => '',
		);
		// Kothok has not switched the feature on: no job can send, so nothing is "in progress".
		if ( isset( $status['content_push_enabled'] ) && ! $status['content_push_enabled'] ) {
			$content = array(
				'busy' => false,
				'line' => __( 'Page sync is not switched on for your account yet.', 'kothok' ),
			);
		}
		if ( $woo && isset( $status['sync_enabled'] ) && ! $status['sync_enabled'] ) {
			$products = array(
				'busy' => false,
				'line' => __( 'Product sync is not switched on for your account yet.', 'kothok' ),
			);
		}
		return array(
			'busy'     => $content['busy'] || $products['busy'],
			'next'     => self::next_in(),
			'content'  => $content,
			'products' => $products,
		);
	}

	/** A Kothok job of this hook waits, with any arguments. */
	private static function has_job( $hook ) {
		foreach ( (array) _get_cron_array() as $events ) {
			if ( ! empty( $events[ $hook ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param int    $queued    Items in this site's queue, not yet sent.
	 * @param bool   $preparing A job lists the items: the full send, or a product sync session.
	 * @param array  $remote    The summary from Kothok's status (empty for an old backend).
	 * @param string $kind      "content" or "products".
	 */
	private static function kind_progress( $queued, $preparing, array $remote, $kind ) {
		$waiting = isset( $remote['waiting'] ) ? (int) $remote['waiting'] : 0;
		$pages   = 'content' === $kind;
		if ( $queued > 0 ) {
			$line = sprintf(
				/* translators: %s: number of pages or products */
				$pages ? _n( 'Sending to Kothok: %s page left.', 'Sending to Kothok: %s pages left.', $queued, 'kothok' ) : _n( 'Sending to Kothok: %s product left.', 'Sending to Kothok: %s products left.', $queued, 'kothok' ),
				number_format_i18n( $queued )
			);
		} elseif ( $preparing ) {
			$line = $pages ? __( 'Getting your pages ready to send.', 'kothok' ) : __( 'Comparing your products with Kothok.', 'kothok' );
		} elseif ( $waiting > 0 ) {
			$line = sprintf(
				/* translators: %s: number of pages or products */
				$pages ? _n( 'Kothok is learning %s page.', 'Kothok is learning %s pages.', $waiting, 'kothok' ) : _n( 'Kothok is saving %s product.', 'Kothok is saving %s products.', $waiting, 'kothok' ),
				number_format_i18n( $waiting )
			);
		} else {
			$line = $pages ? __( 'Up to date. New and changed pages are sent when you publish.', 'kothok' ) : __( 'Up to date. Changes are sent when you save a product.', 'kothok' );
		}
		return array(
			'busy'    => $queued > 0 || $preparing || $waiting > 0,
			'queued'  => (int) $queued,
			'waiting' => $waiting,
			'line'    => $line,
		);
	}

	/**
	 * The state of the jobs, in words, for the Overview tab.
	 *
	 * @return array{state:string, text:string}
	 */
	public static function job_state() {
		if ( defined( 'KOTHOK_SYNC_DISABLED' ) && KOTHOK_SYNC_DISABLED ) {
			return array(
				'state' => 'off',
				'text'  => __( 'Off: KOTHOK_SYNC_DISABLED is set in wp-config.php.', 'kothok' ),
			);
		}
		if ( Kothok_Options::settings()['sync_paused'] ) {
			return array(
				'state' => 'paused',
				'text'  => __( 'Paused in Settings.', 'kothok' ),
			);
		}
		// Late even for the runner: no page view started it for some time.
		if ( self::late( self::cron_off() ? 15 * MINUTE_IN_SECONDS : self::GRACE + 5 * MINUTE_IN_SECONDS ) ) {
			return array(
				'state' => 'late',
				'text'  => __( 'Late. The next sync starts when someone opens a page of your site, or now with Run now.', 'kothok' ),
			);
		}
		if ( self::cron_off() ) {
			return array(
				'state' => 'browser',
				'text'  => __( 'Run when someone visits your site, because WP-Cron is off here. Nothing for you to do.', 'kothok' ),
			);
		}
		return array(
			'state' => 'cron',
			'text'  => __( 'Run in the background with WP-Cron.', 'kothok' ),
		);
	}
}
