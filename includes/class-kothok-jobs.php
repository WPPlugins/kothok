<?php
/**
 * Background jobs, and the rules that stop them from slowing the site.
 *
 * A job runs in one of the PHP workers of the site. A shared host can have
 * only 2 to 4 workers. So only one Kothok job runs at a time, under a lock.
 * Each job stops after MAX_SECONDS and schedules the rest. Between two jobs
 * there is a pause, and the pause grows when the last job was slow. Before it
 * runs, each job asks the cached backend status if it can run at all.
 *
 * The jobs run on WP-Cron, which runs only when the site has a visit. On a
 * quiet site, jobs wait for the next visit. A server cron fixes that.
 *
 * @package Kothok
 */

defined( 'ABSPATH' ) || exit;

class Kothok_Jobs {

	const GROUP        = 'kothok';
	const ON_CRON      = 'kothok_jobs_on_cron';
	const MOVING       = 'kothok_jobs_moving';
	const HELD         = 'kothok_jobs_held';
	const MOVED        = 'kothok_jobs_moved';
	const MOVE_SECONDS = 120;
	const MOVE_WAIT    = 600;
	const DAILY        = 'kothok_daily_full_sync';
	const LOCK         = 'kothok_job_lock';
	const LOCK_SECONDS = 60;
	const MAX_SECONDS  = 10;
	const BASE_PAUSE   = 5;
	const MAX_PAUSE    = 60;
	const STATUS_TTL   = 300;
	const NIGHT_HOUR   = 3;

	private static $started_at = 0.0;

	public static function init() {
		add_action( self::DAILY, array( __CLASS__, 'nightly' ) );
		// After Action Scheduler: it sets up its data store on init, priority 1.
		add_action( 'init', array( __CLASS__, 'move_to_cron' ), 20 );
		if ( ! get_option( self::ON_CRON ) ) {
			// Until the move is done, note each moved job that runs.
			foreach ( self::hooks() as $hook ) {
				add_action( $hook, array( __CLASS__, 'ran' ), 0, 9 );
			}
		}
	}

	/** All the hooks of Kothok jobs. */
	public static function hooks() {
		return array( self::DAILY, Kothok_Products::HOOK_PUSH, Kothok_Full_Sync::HOOK_START, Kothok_Full_Sync::HOOK_STEP, Kothok_Content::HOOK_PUSH, Kothok_Content::HOOK_FULL );
	}

	/**
	 * Schedule a job if the same job is not already waiting.
	 *
	 * WP-Cron removes an event before it runs it. So a job that schedules its
	 * own next step does not see itself, and the chain continues.
	 */
	public static function enqueue( $hook, array $args = array(), $delay = 0 ) {
		if ( self::scheduled( $hook, $args ) ) {
			return;
		}
		wp_schedule_single_event( time() + max( 0, (int) $delay ), $hook, $args );
	}

	/**
	 * Is the job on WP-Cron? WordPress reads the list of events one time,
	 * when the request starts, and each change writes the full list back. So
	 * a change from a request that started before another request changed
	 * the list removes the events of that request. Before this request
	 * changes the list, read it again from the database.
	 */
	private static function scheduled( $hook, array $args = array() ) {
		if ( wp_next_scheduled( $hook, $args ) ) {
			return true;
		}
		$stored = self::row( 'cron' );
		if ( null !== $stored && maybe_serialize( get_option( 'cron' ) ) !== $stored ) {
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'cron', 'options' );
		}
		return (bool) wp_next_scheduled( $hook, $args );
	}

	/** Remove the waiting jobs: all of them, or only the jobs of one hook. */
	public static function unschedule( $hook = '' ) {
		foreach ( $hook ? array( $hook ) : self::hooks() as $one ) {
			wp_unschedule_hook( $one );
		}
	}

	/**
	 * The nightly job. Without WooCommerce it does nothing, but it stays:
	 * WooCommerce can be off for a short time, for example for an update.
	 * Otherwise schedule again any job that WP-Cron lost, then start the
	 * product sync.
	 */
	public static function nightly() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		self::resume();
		Kothok_Full_Sync::start();
	}

	/**
	 * Versions before 1.2.2 ran their jobs on Action Scheduler: the copy in
	 * WooCommerce, or the copy in the plugin. Those jobs can still wait there.
	 * Do this one time on each site, in two steps.
	 *
	 * Step 1: schedule each job again on WP-Cron, with its arguments and its
	 * time, keep the list (MOVED), then cancel the jobs in Action Scheduler.
	 * Then schedule what the site needs.
	 *
	 * Step 2, MOVE_WAIT later: schedule again each job of the list that is not
	 * on WP-Cron and did not run, then set the mark. A request that started
	 * before step 1 (for example wp-cron.php) writes back its old list of
	 * events, and so it can remove the moved jobs. Usually such a request has
	 * ended after MOVE_WAIT. A request that runs longer (for example WP-CLI)
	 * can still remove them. Then the nightly job schedules the queue pushes
	 * again, but a half-done job chain is lost.
	 *
	 * Only one request does a step, under the MOVING claim. If the request
	 * stops before the end of a step, a later request does the step again.
	 * enqueue() does not add a job two times.
	 */
	public static function move_to_cron() {
		if ( get_option( self::ON_CRON ) ) {
			self::keep_daily();
			return;
		}
		$moved = get_option( self::MOVED );
		if ( is_array( $moved ) && time() - (int) $moved['at'] < self::MOVE_WAIT ) {
			return;
		}
		$claim = time() . ' ' . wp_generate_password( 12, false );
		if ( ! self::take( self::MOVING, $claim, self::MOVE_SECONDS ) ) {
			return;
		}
		// If the request stops on an error, let the next request try at once.
		register_shutdown_function( array( __CLASS__, 'release' ), self::MOVING, $claim );
		// Another request can have done a step after this one read its options.
		if ( null === self::row( self::ON_CRON ) ) {
			$moved = self::moved();
			if ( null === $moved ) {
				self::move_first();
			} elseif ( time() - (int) $moved['at'] >= self::MOVE_WAIT ) {
				self::move_check( $moved['jobs'] );
			}
		}
		self::release( self::MOVING, $claim );
	}

	/** Step 1 of the move. */
	private static function move_first() {
		$api  = self::legacy_api();
		$jobs = array();
		foreach ( $api ? self::legacy_jobs_api() : self::legacy_jobs_sql() as $job ) {
			// The nightly job is recurring. schedule_daily() adds it again.
			if ( self::DAILY !== $job['hook'] && in_array( $job['hook'], self::hooks(), true ) ) {
				$jobs[ $job['hook'] . wp_json_encode( $job['args'] ) ] = $job;
			}
		}
		$keep = self::place( $jobs );
		update_option(
			self::MOVED,
			array(
				'at'   => time(),
				'jobs' => $keep,
			),
			true
		);
		self::cancel_legacy( $api );
		self::resume();
	}

	/** Step 2 of the move. */
	private static function move_check( array $jobs ) {
		$missing = array();
		foreach ( $jobs as $key => $job ) {
			if ( ! self::scheduled( $job['hook'], $job['args'] ) ) {
				$missing[ $key ] = $job;
			}
		}
		self::place( $missing );
		// Again, for a step 1 that stopped before the cancel.
		self::cancel_legacy( self::legacy_api() );
		self::resume();
		update_option( self::ON_CRON, 1, true );
		delete_option( self::MOVED );
	}

	/**
	 * Schedule the jobs on WP-Cron. On a paused or disabled site, keep them
	 * for resume() instead, which schedules them when the switch changes.
	 * Return the jobs that are on WP-Cron.
	 */
	private static function place( array $jobs ) {
		if ( ! self::stopped_locally() ) {
			self::schedule( $jobs );
			return $jobs;
		}
		if ( $jobs && Kothok_Options::is_connected() ) {
			self::hold( $jobs );
		}
		return array();
	}

	/** The list of step 1, read from the table, or null. */
	private static function moved() {
		$moved = maybe_unserialize( (string) self::row( self::MOVED ) );
		if ( ! is_array( $moved ) || ! isset( $moved['at'] ) ) {
			return null;
		}
		$moved['jobs'] = isset( $moved['jobs'] ) && is_array( $moved['jobs'] ) ? $moved['jobs'] : array();
		return $moved;
	}

	/**
	 * A Kothok job starts. Between the two steps of the move, remove it from
	 * the list of step 1, so that step 2 does not schedule it again.
	 */
	public static function ran( ...$args ) {
		global $wpdb;
		// do_action() gives one empty argument to a job without arguments.
		$args = array( '' ) === $args ? array() : array_values( $args );
		$key  = current_filter() . wp_json_encode( $args );
		// Another job can change the row at the same time. Then try again.
		for ( $try = 0; $try < 3; $try++ ) {
			$raw   = self::row( self::MOVED );
			$moved = null === $raw ? null : maybe_unserialize( $raw );
			if ( ! is_array( $moved ) || ! isset( $moved['jobs'][ $key ] ) ) {
				return;
			}
			unset( $moved['jobs'][ $key ] );
			// Change the row only if no other request changed it first.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$done = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", maybe_serialize( $moved ), self::MOVED, $raw ) );
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( self::MOVED, 'options' );
			if ( $done ) {
				return;
			}
		}
	}

	/** Schedule a list of jobs on WP-Cron, each with its arguments and time. */
	private static function schedule( array $jobs ) {
		foreach ( $jobs as $job ) {
			self::enqueue( $job['hook'], $job['args'], $job['at'] - time() );
		}
	}

	/** Keep jobs for resume(), with the jobs already kept. */
	private static function hold( array $jobs ) {
		$held = get_option( self::HELD );
		$held = is_array( $held ) ? $held : array();
		foreach ( $jobs as $job ) {
			$held[ $job['hook'] . wp_json_encode( $job['args'] ) ] = $job;
		}
		update_option( self::HELD, $held, false );
	}

	/**
	 * Cancel the waiting Kothok jobs in Action Scheduler. Without Action
	 * Scheduler, also remove its WP-Cron event that the copy in the plugin
	 * left. Its "every_minute" schedule no longer exists, so WP-Cron logs an
	 * error for it. An Action Scheduler that loads later adds the event again.
	 */
	private static function cancel_legacy( $api ) {
		if ( $api ) {
			as_unschedule_all_actions( '', array(), self::GROUP );
			return;
		}
		if ( ! class_exists( 'ActionScheduler' ) && ! function_exists( 'as_get_scheduled_actions' ) ) {
			wp_unschedule_hook( 'action_scheduler_run_queue' );
		}
		$group_id = self::legacy_group_id();
		if ( null === $group_id ) {
			return;
		}
		global $wpdb;
		$actions = $wpdb->prefix . 'actionscheduler_actions';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix plus a constant.
		$wpdb->query( $wpdb->prepare( "UPDATE {$actions} SET status = 'canceled' WHERE group_id = %d AND status = 'pending'", $group_id ) );
	}

	/** Is the Action Scheduler API ready to use? */
	private static function legacy_api() {
		if ( ! function_exists( 'as_get_scheduled_actions' ) || ! function_exists( 'as_unschedule_all_actions' ) ) {
			return false;
		}
		if ( class_exists( 'ActionScheduler' ) && method_exists( 'ActionScheduler', 'is_initialized' ) ) {
			return ActionScheduler::is_initialized();
		}
		return did_action( 'init' ) > 0;
	}

	/** The waiting Kothok jobs in Action Scheduler. */
	private static function legacy_jobs_api() {
		$jobs    = array();
		$actions = as_get_scheduled_actions(
			array(
				'group'    => self::GROUP,
				'status'   => 'pending',
				'per_page' => -1,
			)
		);
		foreach ( (array) $actions as $action ) {
			$date   = is_object( $action ) && method_exists( $action->get_schedule(), 'get_date' ) ? $action->get_schedule()->get_date() : null;
			$jobs[] = array(
				'hook' => is_object( $action ) ? (string) $action->get_hook() : '',
				'args' => is_object( $action ) ? array_values( (array) $action->get_args() ) : array(),
				'at'   => $date ? $date->getTimestamp() : time(),
			);
		}
		return $jobs;
	}

	/**
	 * The id of the "kothok" group in the Action Scheduler tables, or null
	 * when the tables or the group do not exist.
	 */
	private static function legacy_group_id() {
		global $wpdb;
		$actions = $wpdb->prefix . 'actionscheduler_actions';
		$groups  = $wpdb->prefix . 'actionscheduler_groups';
		foreach ( array( $actions, $groups ) as $table ) {
			// MySQL can return the name in lower case (lower_case_table_names).
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( 0 !== strcasecmp( $table, (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) ) {
				return null;
			}
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix plus a constant.
		$group_id = $wpdb->get_var( $wpdb->prepare( "SELECT group_id FROM {$groups} WHERE slug = %s", self::GROUP ) );
		return null === $group_id ? null : (int) $group_id;
	}

	/**
	 * Without Action Scheduler, its tables can still hold the jobs that the
	 * copy in the plugin scheduled. Read them, as the API would. Only where
	 * the tables exist.
	 */
	private static function legacy_jobs_sql() {
		global $wpdb;
		$group_id = self::legacy_group_id();
		if ( null === $group_id ) {
			return array();
		}
		$actions = $wpdb->prefix . 'actionscheduler_actions';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix plus a constant.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT hook, args, scheduled_date_gmt FROM {$actions} WHERE group_id = %d AND status = 'pending'", $group_id ), ARRAY_A );
		$jobs = array();
		foreach ( (array) $rows as $row ) {
			$args   = json_decode( (string) $row['args'], true );
			$at     = strtotime( $row['scheduled_date_gmt'] . ' UTC' );
			$jobs[] = array(
				'hook' => (string) $row['hook'],
				'args' => is_array( $args ) ? array_values( $args ) : array(),
				'at'   => $at ? $at : time(),
			);
		}
		return $jobs;
	}

	/**
	 * Can a Kothok job run now? First check the local switches. Then check the
	 * backend status, cached for STATUS_TTL. It holds the server-side kill switch.
	 */
	public static function allowed( $what = 'sync' ) {
		if ( defined( 'KOTHOK_SYNC_DISABLED' ) && KOTHOK_SYNC_DISABLED ) {
			return false;
		}
		if ( ! Kothok_Options::is_connected() ) {
			return false;
		}
		$settings = Kothok_Options::settings();
		if ( $settings['sync_paused'] ) {
			return false;
		}
		// Kothok refuses the token: no job runs until a status() call succeeds.
		// status() asks at most once per Kothok_Api::AUTH_RECHECK.
		if ( Kothok_Options::auth_failing() && ! Kothok_Api::ok( Kothok_Api::status() ) ) {
			return false;
		}
		$status = get_option( Kothok_Options::STATUS, array() );
		if ( empty( $status['fetched_at'] ) || time() - (int) $status['fetched_at'] > self::STATUS_TTL ) {
			$result = Kothok_Api::status();
			if ( ! Kothok_Api::ok( $result ) ) {
				return false;
			}
			$status = get_option( Kothok_Options::STATUS, array() );
		}
		if ( ! empty( $status['min_plugin_version'] ) && version_compare( KOTHOK_VERSION, $status['min_plugin_version'], '<' ) ) {
			return false;
		}
		$key = 'content' === $what ? 'content_push_enabled' : 'sync_enabled';
		return ! empty( $status[ $key ] );
	}

	/** Take the lock that lets only one job run at a time. */
	public static function lock() {
		if ( ! self::take( self::LOCK, (string) time(), self::LOCK_SECONDS ) ) {
			return false;
		}
		self::$started_at = microtime( true );
		return true;
	}

	public static function unlock() {
		global $wpdb;
		self::$started_at = 0.0;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", self::LOCK ) );
	}

	/**
	 * Take a claim: an options row that only one request can hold. $value
	 * starts with the Unix time.
	 *
	 * add_option is not enough. It reads first and then upserts, so two
	 * workers can both "add" it. INSERT IGNORE on the unique option_name is
	 * one atomic statement, and only the caller whose row went in wins. A claim
	 * older than $seconds belonged to a request that died. The DELETE removes
	 * it only if it still holds the value that this call read. So two callers
	 * cannot both take it over.
	 */
	private static function take( $name, $value, $seconds ) {
		global $wpdb;
		for ( $try = 0; $try < 2; $try++ ) {
			// The claim must bypass the options cache: every worker must see the row itself.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$won = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, $value ) );
			if ( 1 === (int) $won ) {
				return true;
			}
			$held = self::row( $name );
			if ( null !== $held && time() - (int) $held <= $seconds ) {
				return false;
			}
			if ( null !== $held ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$taken = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, $held ) );
				if ( 1 !== (int) $taken ) {
					return false; // Another worker took it over first.
				}
			}
		}
		return false;
	}

	/**
	 * Take a claim for $seconds. Return its value, for release(), or '' when
	 * another request holds it.
	 */
	public static function claim( $name, $seconds ) {
		$value = time() . ' ' . wp_generate_password( 12, false );
		return self::take( $name, $value, $seconds ) ? $value : '';
	}

	/** Give back a claim, only if this caller still holds it. */
	public static function release( $name, $value ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, $value ) );
	}

	/** The value of an options row, read from the table, not from the cache. */
	private static function row( $name ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
	}

	/**
	 * Stopped here, on this site: disabled in wp-config, not connected, or
	 * paused. Such a job waits for the switch to change. A job that Kothok
	 * stopped with a status failure or the server kill switch tries again later.
	 */
	public static function stopped_locally() {
		if ( defined( 'KOTHOK_SYNC_DISABLED' ) && KOTHOK_SYNC_DISABLED ) {
			return true;
		}
		$settings = Kothok_Options::settings();
		return ! Kothok_Options::is_connected() || $settings['sync_paused'];
	}

	public static function out_of_time() {
		return self::$started_at && ( microtime( true ) - self::$started_at ) > self::MAX_SECONDS;
	}

	public static function elapsed() {
		return self::$started_at ? microtime( true ) - self::$started_at : 0.0;
	}

	/** The pause before the next job. It doubles when this job was slow. */
	public static function next_pause( $pause ) {
		$pause = max( self::BASE_PAUSE, (int) $pause );
		return self::elapsed() > 5 ? min( self::MAX_PAUSE, $pause * 2 ) : self::BASE_PAUSE;
	}

	/** Backoff for a job whose request failed: about 1, 5 and 30 minutes. */
	public static function retry_delay( $attempt ) {
		$steps = array( MINUTE_IN_SECONDS, 5 * MINUTE_IN_SECONDS, 30 * MINUTE_IN_SECONDS );
		return $steps[ min( count( $steps ) - 1, max( 0, (int) $attempt ) ) ];
	}

	/** The next 03:00 in the site's own time zone, as a Unix time. */
	public static function next_night() {
		$zone = wp_timezone();
		$now  = new DateTimeImmutable( 'now', $zone );
		$at   = $now->setTime( self::NIGHT_HOUR, 0 );
		if ( $at <= $now ) {
			$at = $at->modify( '+1 day' );
		}
		return $at->getTimestamp();
	}

	public static function schedule_daily() {
		// The nightly run is a product sync. A site without WooCommerce has none.
		if ( class_exists( 'WooCommerce' ) && ! self::scheduled( self::DAILY ) ) {
			wp_schedule_event( self::next_night(), 'daily', self::DAILY );
		}
	}

	/**
	 * If WP-Cron lost the nightly job, schedule it again. The nightly job
	 * schedules again the other jobs that WP-Cron lost. Only in admin, in a
	 * WP-Cron run (a visit starts one when an event is due) and in WP-CLI:
	 * the check of the switches reads options that do not load on each page.
	 */
	public static function keep_daily() {
		if ( ! is_admin() && ! wp_doing_cron() && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}
		if ( ! class_exists( 'WooCommerce' ) || wp_next_scheduled( self::DAILY ) || self::stopped_locally() ) {
			return;
		}
		self::schedule_daily();
	}

	/**
	 * Forget that jobs are waiting. Call it each time the jobs are unscheduled.
	 * A retry count or a session left behind would make the next job wait
	 * for a job that no longer exists. The queued changes stay.
	 */
	public static function reset_markers() {
		$state = get_option( Kothok_Products::STATE );
		if ( is_array( $state ) ) {
			$state['attempt'] = 0;
			Kothok_Products::save_state( $state );
		}
		delete_option( Kothok_Full_Sync::STATE );
		self::unlock();
	}

	/**
	 * Schedule what a connected site needs: the jobs that the move kept while
	 * the site was paused, the nightly sync, and a job for changes noted while
	 * the jobs were stopped. It is safe to call more than once.
	 */
	public static function resume() {
		if ( self::stopped_locally() ) {
			return;
		}
		$held = get_option( self::HELD );
		if ( is_array( $held ) ) {
			self::schedule( $held );
			delete_option( self::HELD );
		}
		self::schedule_daily();
		if ( class_exists( 'WooCommerce' ) && Kothok_Full_Sync::stale_data() ) {
			// After an upgrade to a plugin that sends more per product, do one
			// full resend now, not at night. start() skips it while a session
			// already runs.
			self::enqueue( Kothok_Full_Sync::HOOK_START );
		}
		Kothok_Content::maybe_requeue_all();
		if ( class_exists( 'WooCommerce' ) && Kothok_Queue::has( Kothok_Products::QUEUE ) ) {
			self::enqueue( Kothok_Products::HOOK_PUSH );
		}
		if ( Kothok_Queue::has( Kothok_Content::QUEUE ) ) {
			self::enqueue( Kothok_Content::HOOK_PUSH );
		}
	}

	public static function activate( $network_wide = false ) {
		Kothok_Queue::install();
		// Activation must stay fast, so it only schedules. A site that was
		// connected before a deactivation gets its jobs back here.
		self::each_site( $network_wide, array( __CLASS__, 'resume' ) );
	}

	public static function deactivate( $network_wide = false ) {
		self::each_site( $network_wide, array( __CLASS__, 'stop' ) );
	}

	/** Remove the jobs of this site and forget them. */
	public static function stop() {
		self::unschedule();
		delete_option( self::HELD );
		delete_option( self::MOVED );
		self::reset_markers();
	}

	/**
	 * Run $callback on this site, or on each site of the network for a network
	 * (de)activation. Skip a site that activated the plugin for itself: there
	 * the plugin stays active.
	 *
	 * On a large network the loop can go past the PHP time limit, so only this
	 * site is done. Each other site schedules its jobs when its Kothok page
	 * loads. Disconnect and uninstall remove them.
	 */
	private static function each_site( $network_wide, $callback ) {
		if ( ! $network_wide || ! is_multisite() || wp_is_large_network( 'sites' ) ) {
			call_user_func( $callback );
			return;
		}
		foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $site_id ) {
			switch_to_blog( $site_id );
			if ( ! in_array( plugin_basename( KOTHOK_FILE ), (array) get_option( 'active_plugins', array() ), true ) ) {
				call_user_func( $callback );
			}
			restore_current_blog();
		}
	}
}
