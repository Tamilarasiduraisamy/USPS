<?php
/**
 * USPS Order Actions – adds a meta box to each WooCommerce order page
 * for creating USPS shipments, manually entering tracking numbers,
 * viewing tracking numbers, and downloading labels.
 *
 * @package USPS_WC
 */
defined( 'ABSPATH' ) || exit;

class USPS_WC_Order_Actions {

    public function __construct() {
        add_action( 'add_meta_boxes',                      array( $this, 'add_meta_box' ) );
        add_action( 'wp_ajax_usps_wc_create_shipment',     array( $this, 'ajax_create_shipment' ) );
        add_action( 'wp_ajax_usps_wc_download_label',      array( $this, 'ajax_download_label' ) );
        add_action( 'wp_ajax_usps_wc_save_manual_tracking',array( $this, 'ajax_save_manual_tracking' ) );
        add_action( 'wp_ajax_usps_wc_delete_shipment',     array( $this, 'ajax_delete_shipment' ) );
        add_action( 'admin_enqueue_scripts',               array( $this, 'enqueue_scripts' ) );
        add_action( 'woocommerce_email_order_meta',        array( $this, 'email_tracking' ), 10, 3 );
        add_action( 'woocommerce_order_details_after_order_table', array( $this, 'frontend_tracking' ) );
    }

    // ── Meta box registration ─────────────────────────────────────────────────

    public function add_meta_box() {
        $screens = array( 'shop_order' );

        if ( class_exists( '\Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController' ) ) {
            $hpos_enabled = wc_get_container()
                ->get( \Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController::class )
                ->custom_orders_table_usage_is_enabled();
            if ( $hpos_enabled ) {
                $screens[] = wc_get_page_screen_id( 'shop-order' );
            }
        }

        foreach ( $screens as $screen ) {
            add_meta_box(
                'usps-wc-shipment',
                '🏤 USPS Shipment',
                array( $this, 'render_meta_box' ),
                $screen,
                'side',
                'high'
            );
        }
    }

    // ── Meta box HTML ─────────────────────────────────────────────────────────

    public function render_meta_box( $post_or_order ) {
        $order = ( $post_or_order instanceof WP_Post )
            ? wc_get_order( $post_or_order->ID )
            : $post_or_order;
        if ( ! $order ) return;

        $order_id        = $order->get_id();
        $tracking_number = $order->get_meta( '_usps_tracking_number' );
        $created_at      = $order->get_meta( '_usps_created_at' );
        $service_code    = $order->get_meta( '_usps_service_code' );
        $is_manual       = $order->get_meta( '_usps_manual_tracking' );
        $has_label       = (bool) $order->get_meta( '_usps_label_b64' );

        $settings  = (array) get_option( 'usps_wc_settings', array() );
        $has_creds = ! empty( $settings['client_id'] ) && ! empty( $settings['client_secret'] );

        wp_nonce_field( 'usps_wc_create_shipment', 'usps_wc_order_nonce' );
        ?>
        <div id="usps-wc-order-box" data-order="<?php echo esc_attr( $order_id ); ?>">

        <?php if ( ! $has_creds ) : ?>
            <p style="color:#a00;">⚠️ USPS credentials not configured.
            <a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-settings&tab=usps_shipping' ) ); ?>">Configure →</a></p>
        <?php endif; ?>

        <?php if ( $tracking_number ) : ?>
            <p style="margin:0 0 4px;">
                <strong>Tracking #</strong>
                <?php if ( $is_manual ) : ?>
                    <span style="font-size:11px;background:#f0f0f1;padding:1px 5px;border-radius:3px;margin-left:4px;">Manual</span>
                <?php endif; ?>
                <br>
                <code style="font-size:13px;user-select:all;"><?php echo esc_html( $tracking_number ); ?></code>
            </p>
            <p style="margin:0 0 6px;font-size:12px;color:#666;">
                <?php if ( $service_code ) : ?><?php echo esc_html( USPS_WC_API::service_name( $service_code ) ); ?><br><?php endif; ?>
                <?php if ( $created_at ) : ?>Created: <?php echo esc_html( $created_at ); ?><?php endif; ?>
            </p>
            <p style="margin:0 0 8px;">
                <a href="https://tools.usps.com/go/TrackConfirmAction?tLabels=<?php echo esc_attr( $tracking_number ); ?>"
                   target="_blank" class="button button-small">
                    Track on USPS ↗
                </a>
                <?php if ( $has_label ) : ?>
                &nbsp;
                <button type="button" class="button button-small" id="usps-download-label-btn"
                    data-order="<?php echo esc_attr( $order_id ); ?>"
                    data-nonce="<?php echo esc_attr( wp_create_nonce( 'usps_wc_download_label' ) ); ?>">
                    ⬇ Label
                </button>
                <?php endif; ?>
            </p>
            <p style="margin:0;">
                <button type="button" class="button button-small" id="usps-delete-shipment-btn"
                    data-order="<?php echo esc_attr( $order_id ); ?>"
                    data-nonce="<?php echo esc_attr( wp_create_nonce( 'usps_wc_delete_shipment' ) ); ?>"
                    style="color:#a00;border-color:#a00;">
                    🗑 Remove Tracking
                </button>
            </p>

        <?php else : ?>
            <!-- <p style="font-size:13px;color:#444;margin:0 0 10px;">No shipment created yet for this order.</p> -->

            <?php /* --- Auto-create via USPS API --- */ ?>
            <!-- <button type="button" id="usps-create-shipment-btn" class="button button-primary"
                data-order="<?php echo esc_attr( $order_id ); ?>"
                data-nonce="<?php echo esc_attr( wp_create_nonce( 'usps_wc_create_shipment' ) ); ?>"
                <?php echo ! $has_creds ? 'disabled' : ''; ?>>
                📬 Create USPS Shipment
            </button> -->
            <span id="usps-shipment-result" style="display:block;margin-top:6px;font-size:13px;"></span>

            <?php /* --- Manual tracking number entry --- */ ?>
            <hr style="margin:12px 0 10px;">
            <p style="font-size:12px;color:#555;margin:0 0 6px;"><strong> Enter tracking number manually:</strong><br>
            <span style="color:#888;">Use this if you created the label outside of WooCommerce (e.g. USPS Click-N-Ship, Pirateship).</span></p>
            <input type="text" id="usps-manual-tracking-input"
                placeholder="e.g. 9400111899223397846146"
                style="width:100%;margin-bottom:6px;font-family:monospace;font-size:12px;" />
            <select id="usps-manual-service-select" style="width:100%;margin-bottom:6px;">
                <?php foreach ( USPS_WC_API::all_services() as $code => $name ) : ?>
                    <option value="<?php echo esc_attr( $code ); ?>"><?php echo esc_html( $name ); ?></option>
                <?php endforeach; ?>
            </select>
            <button type="button" id="usps-save-manual-btn" class="button button-secondary"
                data-order="<?php echo esc_attr( $order_id ); ?>"
                data-nonce="<?php echo esc_attr( wp_create_nonce( 'usps_wc_save_manual_tracking' ) ); ?>"
                style="width:100%;">
                💾 Save Tracking Number
            </button>
            <span id="usps-manual-result" style="display:block;margin-top:6px;font-size:13px;"></span>
        <?php endif; ?>

        </div>
        <?php
    }

    // ── AJAX: create shipment via API ─────────────────────────────────────────

    public function ajax_create_shipment() {
        check_ajax_referer( 'usps_wc_create_shipment', 'nonce' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) wp_send_json_error( array( 'message' => 'Permission denied.' ) );

        $order_id = absint( $_POST['order_id'] ?? 0 );
        if ( ! $order_id ) wp_send_json_error( array( 'message' => 'Invalid order ID.' ) );

        $shipment = new USPS_WC_Shipment();
        $result   = $shipment->create_for_order( $order_id );

        $result['success'] ? wp_send_json_success( $result ) : wp_send_json_error( $result );
    }

    // ── AJAX: save manual tracking number ─────────────────────────────────────

    public function ajax_save_manual_tracking() {
        check_ajax_referer( 'usps_wc_save_manual_tracking', 'nonce' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) wp_send_json_error( array( 'message' => 'Permission denied.' ) );

        $order_id        = absint( $_POST['order_id'] ?? 0 );
        $tracking_number = sanitize_text_field( wp_unslash( $_POST['tracking_number'] ?? '' ) );
        $service_code    = sanitize_text_field( wp_unslash( $_POST['service_code'] ?? 'PRIORITY_MAIL' ) );

        if ( ! $order_id ) wp_send_json_error( array( 'message' => 'Invalid order ID.' ) );

        $tracking_number = preg_replace( '/[^A-Za-z0-9]/', '', $tracking_number );
        if ( strlen( $tracking_number ) < 10 ) {
            wp_send_json_error( array( 'message' => 'Please enter a valid USPS tracking number (at least 10 characters).' ) );
        }

        $order = wc_get_order( $order_id );
        if ( ! $order ) wp_send_json_error( array( 'message' => 'Order not found.' ) );

        $order->update_meta_data( '_usps_tracking_number', strtoupper( $tracking_number ) );
        $order->update_meta_data( '_usps_service_code',    $service_code );
        $order->update_meta_data( '_usps_created_at',      current_time( 'mysql' ) );
        $order->update_meta_data( '_usps_manual_tracking', 'yes' );
        $order->save();

        $order->add_order_note(
            sprintf(
                '📦 USPS tracking number added manually: <strong>%s</strong> (%s)',
                esc_html( strtoupper( $tracking_number ) ),
                esc_html( USPS_WC_API::service_name( $service_code ) )
            )
        );

        do_action( 'usps_wc_shipment_created', $order_id, strtoupper( $tracking_number ) );

        wp_send_json_success( array(
            'message'         => 'Tracking number saved successfully.',
            'tracking_number' => strtoupper( $tracking_number ),
        ) );
    }

    // ── AJAX: delete/reset shipment ───────────────────────────────────────────

    public function ajax_delete_shipment() {
        check_ajax_referer( 'usps_wc_delete_shipment', 'nonce' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) wp_send_json_error( array( 'message' => 'Permission denied.' ) );

        $order_id = absint( $_POST['order_id'] ?? 0 );
        $order    = wc_get_order( $order_id );
        if ( ! $order ) wp_send_json_error( array( 'message' => 'Order not found.' ) );

        $old_tracking = $order->get_meta( '_usps_tracking_number' );
        $order->delete_meta_data( '_usps_tracking_number' );
        $order->delete_meta_data( '_usps_label_b64' );
        $order->delete_meta_data( '_usps_label_format' );
        $order->delete_meta_data( '_usps_service_code' );
        $order->delete_meta_data( '_usps_created_at' );
        $order->delete_meta_data( '_usps_manual_tracking' );
        $order->save();

        if ( $old_tracking ) {
            $order->add_order_note( 'USPS tracking number removed: ' . $old_tracking );
        }

        wp_send_json_success( array( 'message' => 'Tracking number removed.' ) );
    }

    // ── AJAX: download label ──────────────────────────────────────────────────

    public function ajax_download_label() {
        check_ajax_referer( 'usps_wc_download_label', 'nonce' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( array( 'message' => 'Permission denied.' ) );
            return;
        }

        $order_id = absint( $_POST['order_id'] ?? $_GET['order_id'] ?? 0 );
        $order    = wc_get_order( $order_id );
        if ( ! $order ) {
            wp_send_json_error( array( 'message' => 'Order not found.' ) );
            return;
        }

        $label_b64 = $order->get_meta( '_usps_label_b64' );
        $format    = strtolower( trim( $order->get_meta( '_usps_label_format' ) ?: 'pdf' ) );
        $tracking  = $order->get_meta( '_usps_tracking_number' );

        if ( ! $label_b64 ) {
            wp_send_json_error( array( 'message' => 'No label found. Please create a new shipment.' ) );
            return;
        }

        $mime_map = array(
            'pdf'  => 'application/pdf',
            'tiff' => 'image/tiff',
            'svg'  => 'image/svg+xml',
        );
        $mime = $mime_map[ $format ] ?? 'application/pdf';

        wp_send_json_success( array(
            'data_url' => 'data:' . $mime . ';base64,' . $label_b64,
            'filename' => 'usps-label-' . $tracking . '.' . $format,
            'format'   => $format,
        ) );
    }

    // ── Scripts ───────────────────────────────────────────────────────────────

    public function enqueue_scripts( $hook ) {
        $is_order_page = in_array( $hook, array( 'post.php', 'post-new.php' ), true );
        if ( ! $is_order_page ) {
            $screen = get_current_screen();
            if ( $screen && str_contains( $screen->id ?? '', 'woocommerce_page_wc-orders' ) ) {
                $is_order_page = true;
            }
        }
        if ( ! $is_order_page ) return;

        global $post;
        $screen        = get_current_screen();
        $is_shop_order = ( $post && $post->post_type === 'shop_order' )
                      || ( $screen && str_contains( $screen->id ?? '', 'wc-orders' ) );
        if ( ! $is_shop_order ) return;

        wp_enqueue_script( 'usps-wc-order', USPS_WC_URL . 'assets/js/order-actions.js', array( 'jquery' ), USPS_WC_VERSION, true );
        wp_localize_script( 'usps-wc-order', 'uspsWcOrder', array(
            'ajax' => admin_url( 'admin-ajax.php' ),
        ) );
    }

    // ── Email tracking info ───────────────────────────────────────────────────

    public function email_tracking( WC_Order $order, bool $sent_to_admin, bool $plain_text ) {
        $tracking = $order->get_meta( '_usps_tracking_number' );
        if ( ! $tracking ) return;

        $track_url = 'https://tools.usps.com/go/TrackConfirmAction?tLabels=' . urlencode( $tracking );

        if ( $plain_text ) {
            echo "\nUSPS Tracking\n";
            echo 'Tracking #: ' . $tracking . "\n";
            echo 'Track online: ' . $track_url . "\n\n";
        } else {
            echo '<h3 style="color:#333;font-family:sans-serif;">Track your USPS shipment</h3>';
            echo '<p style="font-family:sans-serif;font-size:14px;">Your USPS tracking number: <strong>' . esc_html( $tracking ) . '</strong><br>';
            echo '<a href="' . esc_url( $track_url ) . '" style="color:#007cba;">Track your package on USPS ↗</a></p>';
        }
    }

    // ── Frontend tracking (My Account) ────────────────────────────────────────

    public function frontend_tracking( WC_Order $order ) {
        $tracking = $order->get_meta( '_usps_tracking_number' );
        if ( ! $tracking ) return;

        $url = 'https://tools.usps.com/go/TrackConfirmAction?tLabels=' . urlencode( $tracking );
        echo '<section class="woocommerce-order-usps-tracking" style="margin-top:20px;">';
        echo '<h2 style="font-size:1em;">Track your USPS shipment</h2>';
        echo '<p>USPS Tracking #: <strong>' . esc_html( $tracking ) . '</strong><br>';
        echo '<a href="' . esc_url( $url ) . '" target="_blank">Track on USPS ↗</a></p>';
        echo '</section>';
    }
}

new USPS_WC_Order_Actions();
