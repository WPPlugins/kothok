<?php
/**
 * Plugin Name:       Kothok AI
 * Description:       The Kothok AI assistant on your site, with your WooCommerce products and pages kept in sync.
 * Version:           1.2.5
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Kothok
 * Author URI:        https://kothok.ai
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       kothok
 * WC requires at least: 7.0
 * WC tested up to:   11.3
 *
 * @package Kothok
 */

defined( 'ABSPATH' ) || exit;
define( 'KOTHOK_VERSION', '1.2.5' );
define( 'KOTHOK_FILE', __FILE__ );
define( 'KOTHOK_DIR', plugin_dir_path( __FILE__ ) );

// You can override these in wp-config.php for staging and local development.
if ( ! defined( 'KOTHOK_API_BASE' ) ) {
	define( 'KOTHOK_API_BASE', 'https://backend.kothok.ai' );
}
if ( ! defined( 'KOTHOK_DASHBOARD_URL' ) ) {
	define( 'KOTHOK_DASHBOARD_URL', 'https://kothok.ai/dashboard' );
}
if ( ! defined( 'KOTHOK_WIDGET_SRC' ) ) {
	define( 'KOTHOK_WIDGET_SRC', 'https://static.kothok.ai/js/widgets.js' );
}

require_once KOTHOK_DIR . 'includes/class-kothok-options.php';
require_once KOTHOK_DIR . 'includes/class-kothok-api.php';
require_once KOTHOK_DIR . 'includes/class-kothok-queue.php';
require_once KOTHOK_DIR . 'includes/class-kothok-jobs.php';
require_once KOTHOK_DIR . 'includes/class-kothok-runner.php';
require_once KOTHOK_DIR . 'includes/class-kothok-connect.php';
require_once KOTHOK_DIR . 'includes/class-kothok-widget.php';
require_once KOTHOK_DIR . 'includes/class-kothok-products.php';
require_once KOTHOK_DIR . 'includes/class-kothok-full-sync.php';
require_once KOTHOK_DIR . 'includes/class-kothok-content.php';
require_once KOTHOK_DIR . 'includes/class-kothok-account.php';
require_once KOTHOK_DIR . 'includes/class-kothok-orders.php';
require_once KOTHOK_DIR . 'includes/class-kothok-selling.php';
require_once KOTHOK_DIR . 'includes/class-kothok-admin.php';

// WooCommerce order tables (HPOS): order lookups use wc_get_orders and chat
// orders use the order CRUD, so both work with HPOS.
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', KOTHOK_FILE, true );
		}
	}
);

add_action(
	'plugins_loaded',
	function () {
		Kothok_Widget::init();
		Kothok_Connect::init();
		Kothok_Queue::init();
		Kothok_Jobs::init();
		Kothok_Runner::init();
		Kothok_Products::init();
		Kothok_Full_Sync::init();
		Kothok_Content::init();
		Kothok_Orders::init();
		Kothok_Selling::init();
		Kothok_Account::init();
		if ( is_admin() ) {
			Kothok_Admin::init();
		}
	}
);

register_activation_hook( KOTHOK_FILE, array( 'Kothok_Jobs', 'activate' ) );
register_deactivation_hook( KOTHOK_FILE, array( 'Kothok_Jobs', 'deactivate' ) );
