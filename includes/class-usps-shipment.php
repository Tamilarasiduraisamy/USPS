<?php
/**
 * USPS Shipment – creates a USPS label via the USPS REST Labels API.
 *
 * Endpoint: POST https://api.usps.com/labels/v3/label
 *
 * @package USPS_WC
 */
defined( 'ABSPATH' ) || exit;

class USPS_WC_Shipment {

    private USPS_WC_API $api;
    private array $settings;

    public function __construct() {
        $this->api      = new USPS_WC_API();
        $this->settings = (array) get_option( 'usps_wc_settings', array() );
    }

    private function s( $key, $default = '' ) {
        return $this->settings[ $key ] ?? $default;
    }

    // ── Public entry point ────────────────────────────────────────────────────

    /**
     * Create a USPS shipment for a WooCommerce order.
     * Saves tracking number and label (base64) to order meta.
     *
     * @param int $order_id WooCommerce order ID.
     * @return array { success: bool, message: string, tracking_number?: string }
     */
    public function create_for_order( int $order_id ): array {
        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            return array( 'success' => false, 'message' => 'Order not found.' );
        }

        if ( $order->get_meta( '_usps_tracking_number' ) ) {
            return array(
                'success'         => false,
                'message'         => 'A USPS shipment already exists for this order.',
                'tracking_number' => $order->get_meta( '_usps_tracking_number' ),
            );
        }

        $this->api->clear_token();
        $token = $this->api->get_token();
        if ( ! $token ) {
            return array( 'success' => false, 'message' => 'Could not obtain USPS OAuth token. Check your credentials.' );
        }

        $payload = $this->build_payload( $order );
        if ( is_wp_error( $payload ) ) {
            return array( 'success' => false, 'message' => $payload->get_error_message() );
        }

        $this->api->log( 'SHIPMENT PAYLOAD: ' . wp_json_encode( $payload ) );

        $resp = wp_remote_post( USPS_WC_API::BASE_URL . '/labels/v3/label', array(
            'headers' => array(
                'Authorization' => 'Bearer ' . $token,
                'Content-Type'  => 'application/json',
                'Accept'        => 'application/json',
            ),
            'body'    => wp_json_encode( $payload ),
            'timeout' => 30,
        ) );

        if ( is_wp_error( $resp ) ) {
            $this->api->log( 'SHIPMENT HTTP ERROR: ' . $resp->get_error_message(), 'error' );
            return array( 'success' => false, 'message' => 'HTTP error: ' . $resp->get_error_message() );
        }

        $code     = (int) wp_remote_retrieve_response_code( $resp );
        $raw_body = wp_remote_retrieve_body( $resp );
        $body     = json_decode( $raw_body, true );

        $this->api->log( 'SHIPMENT RESPONSE HTTP ' . $code . ': ' . $raw_body );

        if ( $code !== 200 ) {
            $msg = $this->extract_error( $body );
            $this->api->log( 'SHIPMENT ERROR: ' . $msg, 'error' );
            return array( 'success' => false, 'message' => 'USPS API error (' . $code . '): ' . $msg );
        }

        $tracking_number = $body['labelAddress']['trackingNumber']
                        ?? $body['trackingNumber']
                        ?? '';
        $label_b64       = $body['labels'][0]['labelImage']
                        ?? $body['labelImage']
                        ?? '';
        $label_format    = strtolower( $this->s( 'label_format', 'PDF' ) );

        if ( ! $tracking_number ) {
            return array( 'success' => false, 'message' => 'USPS did not return a tracking number.' );
        }

        // Persist to order meta
        $order->update_meta_data( '_usps_tracking_number', $tracking_number );
        $order->update_meta_data( '_usps_label_b64',       $label_b64 );
        $order->update_meta_data( '_usps_label_format',    $label_format );
        $order->update_meta_data( '_usps_service_code',    $this->s( 'default_service', 'PRIORITY_MAIL' ) );
        $order->update_meta_data( '_usps_created_at',      current_time( 'mysql' ) );
        $order->save();

        do_action( 'usps_wc_shipment_created', $order->get_id(), $tracking_number );

        $order->add_order_note(
            sprintf(
                '📦 USPS shipment created. Tracking: <strong>%s</strong>',
                esc_html( $tracking_number )
            )
        );

        if ( apply_filters( 'usps_wc_complete_order_on_shipment', false ) ) {
            $order->update_status( 'completed', 'Automatically completed after USPS shipment created.' );
        }

        return array(
            'success'         => true,
            'message'         => 'USPS shipment created successfully.',
            'tracking_number' => $tracking_number,
            'label_format'    => $label_format,
        );
    }

    // ── Payload builder ───────────────────────────────────────────────────────

    private function build_payload( WC_Order $order ): array|WP_Error {

        // Origin
        $from_postcode = trim( $this->s( 'from_postcode' ) ) ?: get_option( 'woocommerce_store_postcode', '' );
        if ( empty( $from_postcode ) ) {
            return new WP_Error( 'missing_origin', 'Ship-From postcode is missing. Fill it in USPS settings.' );
        }

        $from_name    = trim( $this->s( 'from_name' ) ) ?: get_bloginfo( 'name' );
        $from_company = trim( $this->s( 'from_company' ) );
        $from_address = trim( $this->s( 'from_address' ) ) ?: get_option( 'woocommerce_store_address', '' );
        $from_city    = trim( $this->s( 'from_city' ) )    ?: get_option( 'woocommerce_store_city', '' );
        $from_state   = trim( $this->s( 'from_state' ) );

        if ( empty( $from_state ) ) {
            $raw = get_option( 'woocommerce_default_country', 'US' );
            if ( strpos( $raw, ':' ) !== false ) {
                [ , $from_state ] = explode( ':', $raw, 2 );
            }
        }

        // Destination
        $to_country  = strtoupper( $order->get_shipping_country() ?: $order->get_billing_country() );
        if ( $to_country !== 'US' ) {
            return new WP_Error( 'non_us', 'USPS domestic labels only support US destinations. Use USPS International or another carrier for international shipments.' );
        }

        $to_postcode  = $order->get_shipping_postcode() ?: $order->get_billing_postcode();
        $to_first     = $order->get_shipping_first_name() ?: $order->get_billing_first_name();
        $to_last      = $order->get_shipping_last_name()  ?: $order->get_billing_last_name();
        $to_company   = $order->get_shipping_company()    ?: $order->get_billing_company();
        $to_address1  = $order->get_shipping_address_1()  ?: $order->get_billing_address_1();
        $to_address2  = $order->get_shipping_address_2()  ?: $order->get_billing_address_2();
        $to_city      = $order->get_shipping_city()        ?: $order->get_billing_city();
        $to_state     = $order->get_shipping_state()       ?: $order->get_billing_state();

        if ( empty( $to_postcode ) ) {
            return new WP_Error( 'missing_dest', 'Order is missing a shipping postcode.' );
        }

        // Weight (lbs)
        $weight = $this->order_weight_lbs( $order );

        // Service
        $service      = $this->s( 'default_service', 'PRIORITY_MAIL' );
        $label_format = strtoupper( $this->s( 'label_format', 'PDF' ) );

        $payload = array(
            'imageInfo' => array(
                'imageType'  => $label_format,
                'labelType'  => '4X6LABEL',
            ),
            'toAddress' => array_filter( array(
                'firstName'       => $to_first,
                'lastName'        => $to_last,
                'firm'            => $to_company ?: null,
                'streetAddress'   => $to_address1,
                'secondaryAddress'=> $to_address2 ?: null,
                'city'            => $to_city,
                'state'           => strtoupper( $to_state ),
                'ZIPCode'         => substr( preg_replace( '/[^0-9]/', '', $to_postcode ), 0, 5 ),
            ) ),
            'fromAddress' => array_filter( array(
                'firstName'       => $from_name,
                'firm'            => $from_company ?: null,
                'streetAddress'   => $from_address,
                'city'            => $from_city,
                'state'           => strtoupper( $from_state ),
                'ZIPCode'         => substr( preg_replace( '/[^0-9]/', '', $from_postcode ), 0, 5 ),
            ) ),
            'packageDescription' => array(
                'mailClass'            => $service,
                'processingCategory'   => 'MACHINABLE',
                'destinationEntryFacilityType' => 'NONE',
                'rateIndicator'        => 'DR',
                'weightUOM'            => 'oz',
                'weight'               => $weight * 16, // convert lbs to oz
                'length'               => 12,
                'width'                => 9,
                'height'               => 6,
            ),
        );

        return $payload;
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function order_weight_lbs( WC_Order $order ): float {
        $wc_unit = strtolower( get_option( 'woocommerce_weight_unit', 'lbs' ) );
        $total   = 0.0;

        foreach ( $order->get_items() as $item ) {
            /** @var WC_Order_Item_Product $item */
            $product = $item->get_product();
            if ( ! $product ) continue;
            $w = (float) $product->get_weight();
            if ( $w <= 0 && $product->is_type( 'variation' ) ) {
                $parent = wc_get_product( $product->get_parent_id() );
                $w      = $parent ? (float) $parent->get_weight() : 0.0;
            }
            $total += $w * (int) $item->get_quantity();
        }

        // Convert to lbs if needed
        if ( $wc_unit === 'kg' ) {
            $total *= 2.20462;
        } elseif ( $wc_unit === 'g' ) {
            $total /= 453.592;
        } elseif ( $wc_unit === 'oz' ) {
            $total /= 16;
        }

        return max( round( $total, 2 ), 0.5 ); // min 0.5 lbs
    }

    private function extract_error( ?array $body ): string {
        if ( ! $body ) return 'No response body.';
        // USPS error format
        $msg = $body['errors'][0]['message']
            ?? $body['error']['message']
            ?? $body['apiError']['message']
            ?? ( is_string( $body ) ? $body : wp_json_encode( $body ) );
        return $msg ?: 'Unknown USPS error.';
    }
}
