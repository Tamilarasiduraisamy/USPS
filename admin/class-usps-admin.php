<?php
/**
 * USPS Admin Settings Page
 * Adds WooCommerce → Settings → USPS Shipping tab.
 *
 * @package USPS_WC
 */
defined( 'ABSPATH' ) || exit;

class USPS_WC_Admin {

    public function __construct() {
        add_filter( 'woocommerce_settings_tabs_array',          array( $this, 'add_tab' ), 50 );
        add_action( 'woocommerce_settings_tabs_usps_shipping',  array( $this, 'render' ) );
        add_action( 'woocommerce_update_options_usps_shipping', array( $this, 'save' ) );
        add_action( 'admin_enqueue_scripts',                    array( $this, 'assets' ) );
        add_action( 'wp_ajax_usps_wc_test',                    array( $this, 'ajax_test' ) );
        add_action( 'wp_ajax_usps_wc_clear_token',             array( $this, 'ajax_clear' ) );
        add_action( 'admin_notices',                            array( $this, 'notices' ) );
    }

    public function add_tab( $tabs ) {
        $tabs['usps_shipping'] = '🏤 USPS Shipping';
        return $tabs;
    }

    public function fields() {
        $wc = new WC_Countries();
        return array(

            // API Credentials
            array( 'type' => 'title', 'id' => 'usps_cred', 'title' => 'USPS API Credentials',
                'desc' => 'Get credentials at <a href="https://developer.usps.com" target="_blank">developer.usps.com</a> → Register for API access. You need the <strong>Labels</strong> and <strong>Tracking</strong> APIs enabled.' ),
            array( 'id' => 'usps_wc_settings[client_id]',     'title' => 'Consumer Key (Client ID)',     'type' => 'text', 'default' => '',
                'desc' => 'Found in your USPS Developer Portal app.', 'desc_tip' => true ),
            array( 'id' => 'usps_wc_settings[client_secret]', 'title' => 'Consumer Secret (Client Secret)', 'type' => 'text', 'default' => '',
                'desc' => 'Found in your USPS Developer Portal app.', 'desc_tip' => true,
                'css' => 'font-family:monospace;letter-spacing:0.05em;' ),
            array( 'type' => 'sectionend', 'id' => 'usps_cred' ),

            // Ship-From Address
            array( 'type' => 'title', 'id' => 'usps_origin', 'title' => 'Ship-From Address (Your Store)',
                'desc' => 'The address used as the shipment origin. Must be a valid US address.' ),
            array( 'id' => 'usps_wc_settings[from_name]',     'title' => 'Full Name / Store Name',  'type' => 'text', 'default' => get_bloginfo( 'name' ) ),
            array( 'id' => 'usps_wc_settings[from_company]',  'title' => 'Company (optional)',       'type' => 'text', 'default' => '' ),
            array( 'id' => 'usps_wc_settings[from_address]',  'title' => 'Street Address',           'type' => 'text', 'default' => '' ),
            array( 'id' => 'usps_wc_settings[from_city]',     'title' => 'City',                     'type' => 'text', 'default' => '' ),
            array( 'id' => 'usps_wc_settings[from_state]',    'title' => 'State Code',               'type' => 'text', 'default' => '',
                'desc' => '2-letter code, e.g. CA, TX, NY', 'desc_tip' => true ),
            array( 'id' => 'usps_wc_settings[from_postcode]', 'title' => 'ZIP Code',                 'type' => 'text', 'default' => '' ),
            array( 'type' => 'sectionend', 'id' => 'usps_origin' ),

            // Shipment Defaults
            array( 'type' => 'title', 'id' => 'usps_shipment', 'title' => 'Shipment Defaults' ),
            array(
                'id'       => 'usps_wc_settings[default_service]',
                'title'    => 'Default Mail Class',
                'type'     => 'select',
                'default'  => 'PRIORITY_MAIL',
                'options'  => USPS_WC_API::all_services(),
                'desc'     => 'USPS service used when creating labels.',
                'desc_tip' => true,
            ),
            array(
                'id'      => 'usps_wc_settings[label_format]',
                'title'   => 'Label Format',
                'type'    => 'select',
                'default' => 'PDF',
                'options' => array( 'PDF' => 'PDF', 'TIFF' => 'TIFF', 'SVG' => 'SVG' ),
            ),
            array( 'type' => 'sectionend', 'id' => 'usps_shipment' ),

            // Debug
            array( 'type' => 'title', 'id' => 'usps_debug', 'title' => 'Debug & Tools' ),
            array( 'id' => 'usps_wc_settings[debug]', 'title' => 'Debug Logging', 'type' => 'checkbox',
                'label'   => 'Log all API activity to WooCommerce → Status → Logs → usps-wc',
                'default' => 'no' ),
            array( 'type' => 'sectionend', 'id' => 'usps_debug' ),
        );
    }

    public function render() {
        ?>
        <div id="usps-wc-wrap">
        <?php woocommerce_admin_fields( $this->fields() ); ?>
        <table class="form-table"><tbody>
        <tr>
            <th>Test API Connection</th>
            <td>
                <button type="button" id="usps-test-btn" class="button button-secondary">Test Connection</button>
                <button type="button" id="usps-clear-btn" class="button button-link" style="margin-left:10px;color:#a00;">Clear Token Cache</button>
                <span id="usps-test-result" style="margin-left:12px;font-weight:600;font-size:14px;"></span>
                <p class="description">Click to verify your USPS API credentials are working.</p>
            </td>
        </tr>
        <tr>
            <th>USPS API Resources</th>
            <td>
                <ul style="list-style:disc;margin-left:16px;">
                    <li><a href="https://developer.usps.com" target="_blank">USPS Developer Portal</a> – Register for API access</li>
                    <li><a href="https://developer.usps.com/apis" target="_blank">Available APIs</a> – Enable Labels &amp; Tracking</li>
                    <li>Track orders at: <code>https://tools.usps.com/go/TrackConfirmAction?tLabels=TRACKING_NUMBER</code></li>
                </ul>
            </td>
        </tr>
        </tbody></table>
        </div>
        <?php
    }

    public function save() {
        $existing = (array) get_option( 'usps_wc_settings', array() );
        $posted   = isset( $_POST['usps_wc_settings'] ) ? (array) $_POST['usps_wc_settings'] : array();
        $new      = array();

        $text_keys     = array( 'client_id', 'client_secret', 'from_name', 'from_company', 'from_address', 'from_city', 'from_state', 'from_postcode', 'default_service', 'label_format' );
        $checkbox_keys = array( 'debug' );

        foreach ( $text_keys as $k ) {
            if ( $k === 'client_secret' ) {
                $raw       = wp_unslash( $posted[ $k ] ?? '' );
                $new[ $k ] = ( trim( $raw ) !== '' ) ? trim( $raw ) : ( $existing[ $k ] ?? '' );
            } else {
                $new[ $k ] = sanitize_text_field( wp_unslash( $posted[ $k ] ?? '' ) );
            }
        }
        foreach ( $checkbox_keys as $k ) {
            $new[ $k ] = isset( $posted[ $k ] ) ? 'yes' : 'no';
        }

        update_option( 'usps_wc_settings', array_merge( $existing, $new ) );
        ( new USPS_WC_API() )->clear_token();
    }

    public function assets( $hook ) {
        if ( $hook !== 'woocommerce_page_wc-settings' || ( $_GET['tab'] ?? '' ) !== 'usps_shipping' ) {
            return;
        }
        wp_enqueue_script( 'usps-wc-admin', USPS_WC_URL . 'assets/js/admin.js', array( 'jquery' ), USPS_WC_VERSION, true );
        wp_localize_script( 'usps-wc-admin', 'uspsWc', array(
            'ajax'       => admin_url( 'admin-ajax.php' ),
            'testNonce'  => wp_create_nonce( 'usps_wc_test' ),
            'clearNonce' => wp_create_nonce( 'usps_wc_clear_token' ),
        ) );
    }

    public function ajax_test() {
        check_ajax_referer( 'usps_wc_test', 'nonce' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) wp_send_json_error();
        $result = ( new USPS_WC_API() )->test_credentials();
        $result['success'] ? wp_send_json_success( $result ) : wp_send_json_error( $result );
    }

    public function ajax_clear() {
        check_ajax_referer( 'usps_wc_clear_token', 'nonce' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) wp_send_json_error();
        ( new USPS_WC_API() )->clear_token();
        wp_send_json_success( array( 'message' => 'Token cache cleared.' ) );
    }

    public function notices() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) return;
        $s   = (array) get_option( 'usps_wc_settings', array() );
        $url = admin_url( 'admin.php?page=wc-settings&tab=usps_shipping' );

        if ( empty( $s['client_id'] ) ) return;

        if ( empty( trim( $s['from_postcode'] ?? '' ) ) ) {
            echo '<div class="notice notice-error is-dismissible"><p>';
            echo '❌ <strong>USPS Shipping:</strong> Ship-From ZIP Code is missing. ';
            echo '<a href="' . esc_url( $url ) . '">Complete your Ship-From address →</a>';
            echo '</p></div>';
        }
    }
}

new USPS_WC_Admin();
