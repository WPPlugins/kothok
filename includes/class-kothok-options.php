<?php
/**
 * Every option the plugin stores, and which ones load on each page.
 *
 * Only kothok_widget has autoload on. The front end reads it on every page,
 * and an option with autoload off costs a database query each time the site
 * reads it. All other options have autoload off. The ingest token most of
 * all must not load on every page. The plugin reads them only in admin and
 * in background jobs.
 *
 * @package Kothok
 */

defined( 'ABSPATH' ) || exit;

class Kothok_Options {

	const WIDGET     = 'kothok_widget';
	const CONNECTION = 'kothok_connection';
	const SETTINGS   = 'kothok_settings';
	const STATUS     = 'kothok_status';
	const LAST_ERROR = 'kothok_last_error';
	const BILLING    = 'kothok_billing';
	// Set while Kothok answers 401 to the token of this site. It holds the start
	// time, the time of the last try and the message to show. See
	// Kothok_Api::unauthorized().
	const AUTH_FAILING = 'kothok_auth_failing';
	// Kothok's last answer about selling in chat: {enabled, status, last_error, at}.
	const SELLING = 'kothok_selling';

	const ALL = array( self::WIDGET, self::CONNECTION, self::SETTINGS, self::STATUS, self::LAST_ERROR, self::BILLING, self::AUTH_FAILING, self::SELLING );

	public static function widget() {
		return wp_parse_args(
			(array) get_option( self::WIDGET, array() ),
			array(
				'public_key'    => '',
				'enabled'       => true,
				// Position and colour are the dashboard's: Kothok_Api::status()
				// copies them here, so the tag starts with the look that
				// /widget/config would apply a moment later.
				'position'      => 'bottom-right',
				'color'         => '',
				// True when color is the dashboard's copy, not one set in an earlier plugin version.
				'color_synced'  => false,
				'open'          => false,
				'promo'         => true,
				'hide_on'       => array(),
				// Cart and checkout: the shopper is paying, and the launcher can
				// cover the place-order button on small screens.
				'hide_checkout' => false,
				// Pixels from the corner, to clear a cookie badge or back-to-top
				// button. '' leaves the widget's own 20; 0 is a real value.
				'offset_x'      => '',
				'offset_y'      => '',
			)
		);
	}

	/**
	 * Copy the dashboard's position and colour from a status answer into the
	 * autoloaded widget option. Writes only when they changed.
	 *
	 * An empty dashboard colour keeps a colour saved by an earlier plugin
	 * version, which the widget still uses until the dashboard sets one.
	 *
	 * @param array|mixed $look The widget block of a status answer.
	 */
	public static function sync_widget_look( $look ) {
		if ( ! is_array( $look ) ) {
			return;
		}
		$widget  = self::widget();
		$changes = array();
		$side    = isset( $look['position'] ) && 'left' === $look['position'] ? 'bottom-left' : 'bottom-right';
		if ( $side !== $widget['position'] ) {
			$changes['position'] = $side;
		}
		$color = ! empty( $look['color'] ) && preg_match( '/^#[0-9a-fA-F]{3,8}$/', (string) $look['color'] ) ? (string) $look['color'] : '';
		if ( '' !== $color && $color !== $widget['color'] ) {
			$changes['color']        = $color;
			$changes['color_synced'] = true;
		} elseif ( '' === $color && ! empty( $widget['color_synced'] ) ) {
			// The dashboard dropped its colour: drop the copy, not a merchant's own.
			$changes['color']        = '';
			$changes['color_synced'] = false;
		}
		if ( $changes ) {
			self::save_widget( $changes );
		}
	}

	public static function save_widget( array $values ) {
		update_option( self::WIDGET, array_merge( self::widget(), $values ), true );
	}

	public static function connection() {
		return wp_parse_args(
			(array) get_option( self::CONNECTION, array() ),
			array(
				'ingest_token'  => '',
				'connection_id' => 0,
				'site_id'       => 0,
				'platform'      => '',
				'connected_at'  => '',
			)
		);
	}

	public static function save_connection( array $values ) {
		update_option( self::CONNECTION, array_merge( self::connection(), $values ), false );
	}

	public static function is_connected() {
		$connection = self::connection();
		return '' !== $connection['ingest_token'];
	}

	public static function settings() {
		return wp_parse_args(
			(array) get_option( self::SETTINGS, array() ),
			array(
				'sync_paused'             => false,
				'push_posts'              => false,
				// Pages and posts the merchant leaves out of the assistant's knowledge.
				'exclude_pages'           => array(),
				// Other chat plugins the merchant chose to keep next to Kothok, by folder slug.
				'chats_ok'                => array(),
				'image_hosts'             => array(),
				// The merchant's consent to orders created from the chat. Off
				// until an administrator turns it on in Settings.
				'selling_enabled'         => false,
				// WooCommerce's own customer email for chat orders.
				'selling_customer_emails' => true,
			)
		);
	}

	public static function save_settings( array $values ) {
		update_option( self::SETTINGS, array_merge( self::settings(), $values ), false );
	}

	/**
	 * Delete the token and the data that came with it.
	 *
	 * Use $keep_widget when Kothok dropped the connection on its own. The
	 * public key only shows the chat, so the storefront widget must keep
	 * working until the merchant decides otherwise. Disconnect and uninstall
	 * clear it.
	 */
	public static function forget_connection( $keep_widget = false ) {
		delete_option( self::CONNECTION );
		delete_option( self::STATUS );
		delete_option( self::BILLING );
		delete_option( self::AUTH_FAILING );
		delete_option( self::SELLING );
		// Kothok drops the selling row with the connection. An administrator must
		// turn selling on again for a new connection.
		self::save_settings( array( 'selling_enabled' => false ) );
		if ( ! $keep_widget ) {
			self::save_widget( array( 'public_key' => '' ) );
		}
	}

	/**
	 * The time since Kothok refuses the token of this site, or an empty array.
	 *
	 * @return array{since?:int, checked?:int, message?:string}
	 */
	public static function auth_failing() {
		$failing = get_option( self::AUTH_FAILING, array() );
		return is_array( $failing ) && ! empty( $failing['since'] ) ? $failing : array();
	}

	public static function save_auth_failing( array $failing ) {
		update_option( self::AUTH_FAILING, $failing, false );
	}

	/** The token works again. Drop the marker, and its error if no newer error replaced it. */
	public static function auth_recovered() {
		$failing = self::auth_failing();
		if ( ! $failing ) {
			return;
		}
		delete_option( self::AUTH_FAILING );
		$error = (array) get_option( self::LAST_ERROR, array() );
		if ( isset( $error['message'], $failing['message'] ) && $error['message'] === $failing['message'] ) {
			self::clear_error();
		}
	}

	/**
	 * Kothok's last answer to POST /selling, or an empty array.
	 *
	 * @return array{enabled?:bool, status?:string, last_error?:string|null, at?:int}
	 */
	public static function selling() {
		$selling = get_option( self::SELLING, array() );
		return is_array( $selling ) ? $selling : array();
	}

	public static function save_selling( array $selling ) {
		update_option( self::SELLING, $selling, false );
	}

	public static function record_error( $message ) {
		update_option(
			self::LAST_ERROR,
			array(
				'message' => (string) $message,
				'at'      => gmdate( 'c' ),
			),
			false
		);
	}

	public static function clear_error() {
		delete_option( self::LAST_ERROR );
	}
}
