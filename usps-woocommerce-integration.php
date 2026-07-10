<?php
/**
 * Plugin Name:       USPS WooCommerce Integration
 * Description:       USPS shipping labels & live tracking via the official USPS REST API. No third-party plugin needed.
 * Version:           1.0.0
 * Author:            Hyperlinks Media
 * Author URI:        https://hyperlinksmedia.com
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * WC requires at least: 6.0
 * WC tested up to:   9.9
 * Text Domain:       usps-wc
 */

defined( 'ABSPATH' ) || exit;

define( 'USPS_WC_VERSION', '1.0.0' );
define( 'USPS_WC_DIR',     plugin_dir_path( __FILE__ ) );
define( 'USPS_WC_URL',     plugin_dir_url( __FILE__ ) );
define( 'USPS_WC_FILE',    __FILE__ );

add_action( 'init', function () {
    load_plugin_textdomain( 'usps-wc', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
} );

add_action( 'plugins_loaded', function () {
    if ( ! class_exists( 'WooCommerce' ) ) {
        add_action( 'admin_notices', function () {
            echo '<div class="notice notice-error"><p><strong>USPS WooCommerce Integration</strong> requires WooCommerce to be active.</p></div>';
        } );
        return;
    }

    require_once USPS_WC_DIR . 'includes/class-usps-api.php';
    require_once USPS_WC_DIR . 'includes/class-usps-shipment.php';
    require_once USPS_WC_DIR . 'admin/class-usps-admin.php';
    require_once USPS_WC_DIR . 'admin/class-usps-order-actions.php';
} );

// Register live rates shipping method
add_action( 'woocommerce_shipping_init', function () {
    require_once USPS_WC_DIR . 'includes/class-usps-shipping-method.php';
} );

add_filter( 'woocommerce_shipping_methods', function ( $methods ) {
    $methods['usps_wc_live_rates'] = 'USPS_WC_Shipping_Method';
    return $methods;
} );

// HPOS compatibility
add_action( 'before_woocommerce_init', function () {
    if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
    }
} );

// Activation defaults
register_activation_hook( __FILE__, function () {
    if ( ! get_option( 'usps_wc_settings' ) ) {
        update_option( 'usps_wc_settings', array(
            'client_id'       => '',
            'client_secret'   => '',
            'from_name'       => get_bloginfo( 'name' ),
            'from_company'    => '',
            'from_address'    => '',
            'from_city'       => '',
            'from_state'      => '',
            'from_postcode'   => '',
            'default_service' => 'PRIORITY_MAIL',
            'label_format'    => 'PDF',
            'debug'           => 'no',
        ) );
    }
} );

register_deactivation_hook( __FILE__, function () {
    delete_transient( 'usps_wc_access_token' );
} );
