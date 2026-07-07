<?php
/**
 * Plugin Name: WooCommerce Order Sheet Sync
 * Description: Sync WooCommerce orders to a Google Sheet with event-aware order rows, retry tools, and backfill support.
 * Version: 1.0.0
 * Author: Andrew Muchiri
 * Requires Plugins: woocommerce
 * Requires at least: 6.4
 * Requires PHP: 8.0
 * Text Domain: wc-order-sheet-sync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WOSS_VERSION', '1.0.0' );
define( 'WOSS_PLUGIN_FILE', __FILE__ );
define( 'WOSS_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );

require_once WOSS_PLUGIN_DIR . 'includes/class-woss-plugin.php';
require_once WOSS_PLUGIN_DIR . 'includes/class-woss-google-sheets-client.php';
require_once WOSS_PLUGIN_DIR . 'includes/class-woss-order-exporter.php';
require_once WOSS_PLUGIN_DIR . 'includes/class-woss-admin.php';
require_once WOSS_PLUGIN_DIR . 'includes/class-woss-cli.php';

add_action(
	'before_woocommerce_init',
		static function () {
			if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', WOSS_PLUGIN_FILE, true );
			}
		}
);

register_activation_hook( WOSS_PLUGIN_FILE, [ 'WOSS_Plugin', 'activate' ] );
register_deactivation_hook( WOSS_PLUGIN_FILE, [ 'WOSS_Plugin', 'deactivate' ] );

add_action( 'plugins_loaded', [ 'WOSS_Plugin', 'init' ] );
