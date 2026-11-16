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
		$hide_on = array_map( 'intval', (array) $widget['hide_on'] );
		if ( $hide_on && is_singular() && in_array( (int) get_queried_object_id(), $hide_on, true ) ) {
			return false;
		}
		return true;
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
		if ( ! empty( $widget['open'] ) ) {
			$attrs['data-open'] = 'true';
		}
		if ( empty( $widget['promo'] ) ) {
			$attrs['data-promo'] = 'false';
		}
		if ( 'https://backend.kothok.ai' !== untrailingslashit( KOTHOK_API_BASE ) ) {
			$attrs['data-api-base'] = untrailingslashit( KOTHOK_API_BASE );
		}
		$html = '';
		foreach ( $attrs as $name => $value ) {
			$html .= ' ' . $name . '="' . esc_attr( $value ) . '"';
		}
		return str_replace( ' src=', $html . ' src=', $tag );
	}
}
