<?php
/**
 * The Kothok account from inside WordPress: signup, sign-in links into the
 * dashboard, and billing.
 *
 * Signup uses the same challenge as the Connect flow to prove that this site
 * sent the request. The login of the account is a system address. The email
 * typed here gets the mail from Kothok. The merchant opens the dashboard
 * through one-time links that this plugin asks for, such as "Update knowledge
 * base" and "Manage billing". So the merchant has no second password to keep.
 *
 * The merchant pays on the provider's own page, Stripe or SSLCommerz. That
 * page returns to the Billing tab. No card data goes through WordPress.
 *
 * @package Kothok
 */

defined( 'ABSPATH' ) || exit;

class Kothok_Account {

	const ACTION_SIGNUP   = 'kothok_signup';
	const ACTION_OPEN     = 'kothok_open';
	const ACTION_CHECKOUT = 'kothok_checkout';
	const ACTION_PORTAL   = 'kothok_portal';
	const BILLING_TTL     = 300;

	public static function init() {
		add_action( 'admin_post_' . self::ACTION_SIGNUP, array( __CLASS__, 'signup' ) );
		add_action( 'admin_post_' . self::ACTION_OPEN, array( __CLASS__, 'open' ) );
		add_action( 'admin_post_' . self::ACTION_CHECKOUT, array( __CLASS__, 'checkout' ) );
		add_action( 'admin_post_' . self::ACTION_PORTAL, array( __CLASS__, 'portal' ) );
	}

	private static function guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage the Kothok account.', 'kothok' ), 403 );
		}
		check_admin_referer( $action );
	}

	private static function back( $tab = '', array $args = array() ) {
		$url = Kothok_Connect::admin_url();
		if ( $tab ) {
			$args['tab'] = $tab;
		}
		wp_safe_redirect( add_query_arg( $args, $url ) );
		exit;
	}

	/**
	 * Create the account and connect this site in one step. Returns an error
	 * message, or '' on success. The method is public so that tests and WP-CLI
	 * can run it.
	 */
	public static function create_account( $name, $email, $store_name, $country ) {
		$started = Kothok_Api::signup(
			array(
				'site_url'   => home_url(),
				'name'       => $name,
				'email'      => $email,
				'store_name' => $store_name,
				'country'    => $country ? $country : null,
				'site'       => Kothok_Connect::site_info(),
			)
		);
		if ( ! Kothok_Api::ok( $started ) || empty( $started['body']['challenge_id'] ) ) {
			return $started['error'] ? $started['error'] : __( 'Kothok could not start the signup.', 'kothok' );
		}
		return Kothok_Connect::prove_and_finish( $started['body'], array( 'Kothok_Api', 'signup_verify' ) );
	}

	public static function signup() {
		self::guard( self::ACTION_SIGNUP );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in guard().
		$name    = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
		$email   = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		$store   = isset( $_POST['store_name'] ) ? sanitize_text_field( wp_unslash( $_POST['store_name'] ) ) : '';
		$country = isset( $_POST['country'] ) ? strtoupper( substr( sanitize_key( wp_unslash( $_POST['country'] ) ), 0, 2 ) ) : '';
		// phpcs:enable
		if ( ! is_email( $email ) || '' === $store ) {
			Kothok_Options::record_error( __( 'Enter your store name and a valid email address.', 'kothok' ) );
			self::back();
		}
		$error = self::create_account( $name, $email, $store, $country );
		if ( $error ) {
			Kothok_Options::record_error( $error );
			self::back();
		}
		self::back( '', array( 'welcome' => '1' ) );
	}

	/** "Update knowledge base", "Open Kothok": a one-time signed-in link. */
	public static function open() {
		self::guard( self::ACTION_OPEN );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		$to = isset( $_POST['to'] ) ? sanitize_key( wp_unslash( $_POST['to'] ) ) : 'dashboard';
		if ( ! in_array( $to, array( 'dashboard', 'knowledge-base', 'billing', 'store', 'installation', 'behaviour', 'conversations' ), true ) ) {
			$to = 'dashboard';
		}
		$result = Kothok_Api::handoff( $to );
		if ( ! Kothok_Api::ok( $result ) || empty( $result['body']['url'] ) ) {
			Kothok_Options::record_error( $result['error'] ? $result['error'] : __( 'Kothok could not open your dashboard.', 'kothok' ) );
			self::back();
		}
		Kothok_Connect::redirect_out( $result['body']['url'] );
	}

	/**
	 * Plan and usage for the Billing and Overview tabs. The cache keeps them
	 * for a few minutes, so the admin page does not wait on Kothok each time.
	 */
	public static function billing( $fresh = false ) {
		$cached = get_option( Kothok_Options::BILLING, array() );
		if ( ! $fresh && ! empty( $cached['fetched_at'] ) && time() - (int) $cached['fetched_at'] < self::BILLING_TTL ) {
			return $cached;
		}
		$status = (array) get_option( Kothok_Options::STATUS, array() );
		if ( ! empty( $status['unreachable'] ) ) {
			// Kothok did not answer the status call a short time ago. A second
			// wait only doubles the time that this page hangs.
			return (array) $cached;
		}
		$result = Kothok_Api::billing( Kothok_Api::INTERACTIVE_TIMEOUT );
		if ( ! Kothok_Api::ok( $result ) || ! is_array( $result['body'] ) ) {
			// Wait a minute before asking again, so an outage does not slow every page load.
			$cached['fetched_at'] = time() - self::BILLING_TTL + Kothok_Api::RETRY_AFTER_FAILURE;
			update_option( Kothok_Options::BILLING, $cached, false );
			return $cached;
		}
		$data = array_merge( $result['body'], array( 'fetched_at' => time() ) );
		update_option( Kothok_Options::BILLING, $data, false );
		return $data;
	}

	public static function checkout() {
		self::guard( self::ACTION_CHECKOUT );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in guard().
		$plan     = isset( $_POST['plan'] ) ? sanitize_key( wp_unslash( $_POST['plan'] ) ) : '';
		$cycle    = isset( $_POST['cycle'] ) && 'yearly' === $_POST['cycle'] ? 'yearly' : 'monthly';
		$currency = isset( $_POST['currency'] ) && 'BDT' === $_POST['currency'] ? 'BDT' : 'USD';
		$discount = isset( $_POST['discount'] ) ? sanitize_text_field( wp_unslash( $_POST['discount'] ) ) : '';
		// phpcs:enable
		$result = Kothok_Api::checkout(
			array_filter(
				array(
					'target_plan_slug' => $plan,
					'billing_cycle'    => $cycle,
					'currency'         => $currency,
					'discount_code'    => $discount ? $discount : null,
				)
			)
		);
		delete_option( Kothok_Options::BILLING );
		if ( ! Kothok_Api::ok( $result ) ) {
			Kothok_Options::record_error( $result['error'] );
			self::back( 'billing' );
		}
		$body = (array) $result['body'];
		$url  = ! empty( $body['checkout_url'] ) ? $body['checkout_url'] : ( ! empty( $body['portal_url'] ) ? $body['portal_url'] : '' );
		if ( $url ) {
			Kothok_Connect::redirect_out( $url );
		}
		// No URL: a 100% discount activated the plan at once, or it is an enterprise inquiry.
		self::back( 'billing', array( 'checkout' => 'success' ) );
	}

	public static function portal() {
		self::guard( self::ACTION_PORTAL );
		$result = Kothok_Api::portal();
		if ( ! Kothok_Api::ok( $result ) || empty( $result['body']['portal_url'] ) ) {
			Kothok_Options::record_error( $result['error'] );
			self::back( 'billing' );
		}
		Kothok_Connect::redirect_out( $result['body']['portal_url'] );
	}
}
