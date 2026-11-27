<?php
/**
 * How this site connects to Kothok, with nothing to copy or paste.
 *
 * 1. "Connect" makes a random state and a PKCE verifier, keeps both for this
 *    admin user, and sends the browser to the Kothok dashboard with the state
 *    and only the verifier's SHA-256 hash.
 * 2. The owner confirms there. The browser comes back here with a one-time
 *    code and the state, which must match the state that this site kept.
 * 3. This site's server sends the code and the verifier to Kothok, which
 *    answers with a challenge. The site shows it at
 *    /wp-json/kothok/v1/challenge.
 *    Kothok reads it back from this site as proof that this site sent the
 *    request. Only then does Kothok send the ingest token.
 *
 * @package Kothok
 */

defined( 'ABSPATH' ) || exit;

class Kothok_Connect {

	const ACTION_CONNECT    = 'kothok_connect';
	const ACTION_DISCONNECT = 'kothok_disconnect';
	const PENDING           = 'kothok_connect_';
	const CHALLENGE         = 'kothok_challenge';

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'admin_post_' . self::ACTION_CONNECT, array( __CLASS__, 'start' ) );
		add_action( 'admin_post_' . self::ACTION_DISCONNECT, array( __CLASS__, 'disconnect' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_finish' ) );
	}

	public static function register_routes() {
		register_rest_route(
			'kothok/v1',
			'/challenge',
			array(
				'methods'             => 'GET',
				// Public on purpose: Kothok's server reads it. It answers only
				// for the challenge id Kothok just issued, for 5 minutes.
				'permission_callback' => '__return_true',
				'callback'            => array( __CLASS__, 'challenge' ),
				'args'                => array(
					'id' => array(
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
	}

	public static function challenge( WP_REST_Request $request ) {
		$pending = get_transient( self::CHALLENGE );
		if ( ! is_array( $pending ) || ! hash_equals( (string) $pending['id'], (string) $request->get_param( 'id' ) ) ) {
			return new WP_REST_Response( array( 'code' => 'not_found' ), 404 );
		}
		$response = new WP_REST_Response( array( 'challenge' => $pending['value'] ), 200 );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	private static function random( $bytes ) {
		return rtrim( strtr( base64_encode( random_bytes( $bytes ) ), '+/', '-_' ), '=' );
	}

	private static function pkce_challenge( $verifier ) {
		return rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' );
	}

	public static function admin_url() {
		return admin_url( 'admin.php?page=kothok' );
	}

	/**
	 * The hosts the plugin sends the browser to: the Kothok dashboard, the
	 * Kothok API (its billing go-links redirect to the payment page, so a new
	 * payment provider needs no plugin update), and the payment pages of
	 * Stripe and SSLCommerz. Stripe uses the same hosts in test mode.
	 * SSLCommerz has a sandbox host.
	 */
	public static function redirect_hosts() {
		$dashboard = wp_parse_url( KOTHOK_DASHBOARD_URL, PHP_URL_HOST );
		$api       = wp_parse_url( KOTHOK_API_BASE, PHP_URL_HOST );
		return array_values(
			array_unique(
				array_filter(
					array(
						'kothok.ai',
						$dashboard ? strtolower( $dashboard ) : '',
						$api ? strtolower( $api ) : '',
						'checkout.stripe.com',
						'billing.stripe.com',
						'securepay.sslcommerz.com',
						'sandbox.sslcommerz.com',
					)
				)
			)
		);
	}

	/** allowed_redirect_hosts: add redirect_hosts(). */
	public static function allow_redirect_hosts( $hosts ) {
		return array_merge( (array) $hosts, self::redirect_hosts() );
	}

	/**
	 * Send the browser to Kothok or its payment provider, and stop.
	 *
	 * The hosts are allowed only for this redirect, so wp_safe_redirect()
	 * elsewhere on the site still refuses them. A URL on another host is not
	 * followed: the admin goes back to the plugin's page with an error.
	 */
	public static function redirect_out( $url ) {
		add_filter( 'allowed_redirect_hosts', array( __CLASS__, 'allow_redirect_hosts' ) );
		$url = wp_validate_redirect( esc_url_raw( (string) $url ), '' );
		if ( '' === $url ) {
			remove_filter( 'allowed_redirect_hosts', array( __CLASS__, 'allow_redirect_hosts' ) );
			Kothok_Options::record_error( __( 'Kothok sent a link to an unknown address, so it was not opened.', 'kothok' ) );
			wp_safe_redirect( self::admin_url() );
			exit;
		}
		wp_safe_redirect( $url );
		exit;
	}

	/** Step 1: the Connect button. */
	public static function start() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to connect this site.', 'kothok' ), 403 );
		}
		check_admin_referer( self::ACTION_CONNECT );
		$prepared = self::prepare( get_current_user_id() );
		self::redirect_out( $prepared['url'] );
	}

	/**
	 * Make and keep the state and PKCE verifier for this admin user, and the
	 * dashboard URL to send them to. Public so WP-CLI and tests can run the flow.
	 *
	 * @return array{url:string, state:string, verifier:string, challenge:string}
	 */
	public static function prepare( $user_id ) {
		$state     = self::random( 24 );
		$verifier  = self::random( 48 );
		$challenge = self::pkce_challenge( $verifier );
		set_transient(
			self::PENDING . (int) $user_id,
			array(
				'state'    => $state,
				'verifier' => $verifier,
			),
			15 * MINUTE_IN_SECONDS
		);
		$url = add_query_arg(
			array(
				'site'      => rawurlencode( home_url() ),
				'return'    => rawurlencode( self::admin_url() ),
				'state'     => rawurlencode( $state ),
				'challenge' => rawurlencode( $challenge ),
			),
			untrailingslashit( KOTHOK_DASHBOARD_URL ) . '/connect/wordpress'
		);
		return compact( 'url', 'state', 'verifier', 'challenge' );
	}

	/** Step 2: back from the dashboard with a code. */
	public static function maybe_finish() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the state value is the CSRF check here.
		if ( empty( $_GET['page'] ) || 'kothok' !== $_GET['page'] || empty( $_GET['kothok_code'] ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$code  = sanitize_text_field( wp_unslash( $_GET['kothok_code'] ) );
		$state = isset( $_GET['kothok_state'] ) ? sanitize_text_field( wp_unslash( $_GET['kothok_state'] ) ) : '';
		// phpcs:enable

		$key     = self::PENDING . get_current_user_id();
		$pending = get_transient( $key );
		delete_transient( $key );
		if ( ! is_array( $pending ) || '' === $state || ! hash_equals( $pending['state'], $state ) ) {
			Kothok_Options::record_error( __( 'The connection was not started from this admin, or it expired. Try Connect again.', 'kothok' ) );
		} else {
			$error = self::complete( $code, $pending['verifier'] );
			if ( $error ) {
				Kothok_Options::record_error( $error );
			}
		}
		wp_safe_redirect( self::admin_url() );
		exit;
	}

	/**
	 * Step 3. Returns an error message, or '' on success. Public so tests and
	 * WP-CLI can drive the flow without a browser.
	 */
	public static function complete( $code, $verifier ) {
		$redeemed = Kothok_Api::redeem(
			array(
				'code'          => $code,
				'code_verifier' => $verifier,
				'site_url'      => home_url(),
				'site'          => self::site_info(),
			)
		);
		if ( ! Kothok_Api::ok( $redeemed ) || empty( $redeemed['body']['challenge_id'] ) ) {
			return sprintf( /* translators: %s: error from Kothok */ __( 'Kothok refused the connection: %s', 'kothok' ), $redeemed['error'] );
		}
		return self::prove_and_finish( $redeemed['body'], array( 'Kothok_Api', 'verify' ) );
	}

	/** What this site tells Kothok about itself when it connects or signs up. */
	public static function site_info() {
		return array(
			'has_woocommerce' => class_exists( 'WooCommerce' ),
			'plugin_version'  => KOTHOK_VERSION,
			'wp_version'      => get_bloginfo( 'version' ),
			'wc_version'      => defined( 'WC_VERSION' ) ? WC_VERSION : null,
			'timezone'        => wp_timezone_string(),
		);
	}

	/**
	 * Publish Kothok's challenge on this site, ask Kothok to read it back, and
	 * keep the token it then sends. Shared by Connect and by signup.
	 * Returns an error message, or '' on success.
	 */
	public static function prove_and_finish( array $challenge, callable $verify ) {
		set_transient(
			self::CHALLENGE,
			array(
				'id'    => $challenge['challenge_id'],
				'value' => $challenge['challenge'],
			),
			5 * MINUTE_IN_SECONDS
		);
		$verified = call_user_func( $verify, $challenge['challenge_id'] );
		delete_transient( self::CHALLENGE );
		if ( ! Kothok_Api::ok( $verified ) || empty( $verified['body']['ingest_token'] ) ) {
			return sprintf( /* translators: %s: error from Kothok */ __( 'Kothok could not confirm this site: %s', 'kothok' ), $verified['error'] );
		}
		self::save( $verified['body'] );
		return '';
	}

	private static function save( array $body ) {
		Kothok_Options::save_connection(
			array(
				'ingest_token'  => $body['ingest_token'],
				'connection_id' => (int) $body['connection_id'],
				'site_id'       => (int) $body['site_id'],
				'platform'      => sanitize_key( $body['platform'] ),
				'connected_at'  => gmdate( 'c' ),
			)
		);
		Kothok_Options::save_widget( array( 'public_key' => sanitize_text_field( $body['public_key'] ) ) );
		Kothok_Options::clear_error();
		delete_option( Kothok_Options::AUTH_FAILING );
		delete_option( Kothok_Options::STATUS );
		delete_option( Kothok_Options::BILLING );

		Kothok_Jobs::schedule_daily();
		if ( class_exists( 'WooCommerce' ) ) {
			Kothok_Jobs::enqueue( Kothok_Full_Sync::HOOK_START );
		}
		Kothok_Jobs::enqueue( Kothok_Content::HOOK_FULL );
	}

	public static function disconnect() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to disconnect this site.', 'kothok' ), 403 );
		}
		check_admin_referer( self::ACTION_DISCONNECT );
		self::disconnect_now();
		wp_safe_redirect( self::admin_url() );
		exit;
	}

	/** Revoke the token at Kothok, then forget it here. Used by uninstall too. */
	public static function disconnect_now() {
		if ( Kothok_Options::is_connected() ) {
			Kothok_Api::disconnect();
		}
		Kothok_Options::forget_connection();
		Kothok_Jobs::stop();
	}
}
