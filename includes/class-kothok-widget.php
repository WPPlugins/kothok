<?php
/**
 * The chat widget on the front end.
 *
 * On a page that a shopper loads, the widget reads 1 autoloaded option and
 * enqueues 1 deferred script. It runs no query, sends no HTTP request, sets no
 * cookie and starts no session. The tag is the same for every visitor, so page
 * caches keep the page as before.
 *
 * @package Kothok
 */

defined( 'ABSPATH' ) || exit;

class Kothok_Widget {

	const HANDLE = 'kothok-widget';

	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_filter( 'script_loader_tag', array( __CLASS__, 'tag' ), 10, 2 );
	}

	private static function wanted( array $widget ) {
		if ( empty( $widget['enabled'] ) || '' === $widget['public_key'] ) {
			return false;
		}
		if ( is_admin() || is_feed() || is_embed() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}
		if ( function_exists( 'amp_is_request' ) && amp_is_request() ) {
			return false;
		}
		$show    = true;
		$hide_on = array_map( 'intval', (array) $widget['hide_on'] );
		if ( $hide_on && in_array( self::page_id(), $hide_on, true ) ) {
			$show = false;
		}
		// WooCommerce's own conditionals: they compare page IDs it has already
		// loaded. The order-received page stays: "where is my order" starts there.
		if ( ! empty( $widget['hide_checkout'] ) && function_exists( 'is_checkout' ) && ( is_cart() || ( is_checkout() && ! is_order_received_page() ) ) ) {
			$show = false;
		}
		/**
		 * Whether the chat loads on this page, after the Messenger tab's rules.
		 *
		 * Runs only where the chat may load at all: never in admin, feeds,
		 * REST or AMP, nor without a public key. The answer must be the same
		 * for every visitor of a URL, or a page cache serves the wrong one.
		 *
		 * @param bool  $show   True to load the chat.
		 * @param array $widget The widget option.
		 */
		return (bool) apply_filters( 'kothok_show_widget', $show, $widget );
	}

	/**
	 * The page this request shows, for "Hide on pages". The shop and the posts
	 * page are archives, so the queried object is not their page; both IDs
	 * are autoloaded options.
	 */
	private static function page_id() {
		if ( is_home() && ! is_front_page() ) {
			return (int) get_option( 'page_for_posts' );
		}
		if ( function_exists( 'is_shop' ) && is_shop() ) {
			return (int) wc_get_page_id( 'shop' );
		}
		return is_singular() ? (int) get_queried_object_id() : 0;
	}

	public static function enqueue() {
		$widget = Kothok_Options::widget();
		if ( ! self::wanted( $widget ) ) {
			return;
		}
		wp_enqueue_script(
			self::HANDLE,
			KOTHOK_WIDGET_SRC,
			array(),
			KOTHOK_VERSION,
			array(
				'strategy'  => 'defer',
				'in_footer' => true,
			)
		);
	}

	public static function tag( $tag, $handle ) {
		if ( self::HANDLE !== $handle ) {
			return $tag;
		}
		$widget = Kothok_Options::widget();
		$attrs  = array( 'data-public-key' => $widget['public_key'] );
		if ( in_array( $widget['position'], array( 'bottom-right', 'bottom-left' ), true ) ) {
			$attrs['data-position'] = $widget['position'];
		}
		if ( preg_match( '/^#[0-9a-fA-F]{3,8}$/', (string) $widget['color'] ) ) {
			$attrs['data-color'] = $widget['color'];
		}
		$offsets = array(
			'offset_x' => 'data-offset-x',
			'offset_y' => 'data-offset-y',
		);
		foreach ( $offsets as $key => $attr ) {
			if ( '' !== $widget[ $key ] && null !== $widget[ $key ] ) {
				$attrs[ $attr ] = (string) min( 200, absint( $widget[ $key ] ) );
			}
		}
		if ( ! empty( $widget['open'] ) ) {
			$attrs['data-open'] = 'true';
		}
		if ( empty( $widget['promo'] ) ) {
			$attrs['data-promo'] = 'false';
		}
		if ( 'https://backend.kothok.ai' !== untrailingslashit( KOTHOK_API_BASE ) ) {
			$attrs['data-api-base'] = untrailingslashit( KOTHOK_API_BASE );
		}
		// Where chats go is the connection's, not a filter's to change.
		$locked = array(
			'data-public-key' => $attrs['data-public-key'],
			'data-api-base'   => isset( $attrs['data-api-base'] ) ? $attrs['data-api-base'] : null,
		);
		/**
		 * The data- attributes of the chat's script tag, such as data-landing
		 * or data-home-links. The dashboard's settings still win where it has one.
		 * data-public-key and data-api-base stay the connection's.
		 *
		 * @param array $attrs  Attribute name => value.
		 * @param array $widget The widget option.
		 */
		$attrs = (array) apply_filters( 'kothok_widget_attributes', $attrs, $widget );
		unset( $attrs['data-api-base'] );
		$attrs = array_merge( $attrs, array_filter( $locked ) );
		$html  = '';
		foreach ( $attrs as $name => $value ) {
			if ( ! is_string( $name ) || ! preg_match( '/^data-[a-z0-9-]+$/', $name ) || ! is_scalar( $value ) ) {
				continue;
			}
			$html .= ' ' . $name . '="' . esc_attr( (string) $value ) . '"';
		}
		return str_replace( ' src=', $html . ' src=', $tag );
	}
}
