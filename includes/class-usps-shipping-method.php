<?php
/**
 * USPS Live Rates – WooCommerce Shipping Method
 *
 * Strategy:
 *  1. Try USPS REST Prices API (requires 'prices' OAuth scope)
 *  2. Fall back to USPS Web Tools RateV4 XML API (free, separate User ID)
 *
 * Uses same Client ID/Secret from USPS settings tab.
 * Optional: enter a Web Tools User ID in instance settings as backup.
 *
 * @package USPS_WC
 */
defined( 'ABSPATH' ) || exit;

class USPS_WC_Shipping_Method extends WC_Shipping_Method {

    public function __construct( $instance_id = 0 ) {
        $this->id                 = 'usps_wc_live_rates';
        $this->instance_id        = absint( $instance_id );
        $this->method_title       = __( 'USPS Live Rates', 'usps-wc' );
        $this->method_description = __( 'Fetch live USPS rates at checkout. Uses USPS REST API credentials from the USPS Shipping settings tab.', 'usps-wc' );
        $this->supports           = array( 'shipping-zones', 'instance-settings' );

        $this->init();
    }

    public function init() {
        $this->init_form_fields();
        $this->init_settings();

        $this->enabled      = $this->get_option( 'enabled', 'yes' );
        $this->title        = $this->get_option( 'title', 'USPS' );
        $this->fallback     = $this->get_option( 'fallback', '' );
        $this->pkg_weight   = $this->get_option( 'pkg_weight', '1' );
        $this->webtools_uid = $this->get_option( 'webtools_uid', '' );

        add_action( 'woocommerce_update_options_shipping_' . $this->id, array( $this, 'process_admin_options' ) );
    }

    public function init_form_fields() {
        $this->instance_form_fields = array(
            'enabled' => array(
                'title'   => __( 'Enable', 'usps-wc' ),
                'type'    => 'checkbox',
                'label'   => __( 'Enable USPS Live Rates', 'usps-wc' ),
                'default' => 'yes',
            ),
            'title' => array(
                'title'   => __( 'Method Label', 'usps-wc' ),
                'type'    => 'text',
                'default' => 'USPS',
            ),
            'services_table' => array(
                'title' => __( 'Services', 'usps-wc' ),
                'type'  => 'services_table',
            ),
            'webtools_uid' => array(
                'title'       => __( 'Web Tools User ID (Backup)', 'usps-wc' ),
                'type'        => 'text',
                'description' => __( 'Optional. Free from usps.com/business/web-tools-apis. Used as fallback if REST Prices API is unavailable.', 'usps-wc' ),
                'default'     => '',
            ),
            'pkg_weight' => array(
                'title'             => __( 'Default Weight (lbs)', 'usps-wc' ),
                'type'              => 'number',
                'description'       => __( 'Used when a product has no weight set.', 'usps-wc' ),
                'default'           => '1',
                'custom_attributes' => array( 'min' => '0.1', 'step' => '0.1' ),
            ),
            'fallback' => array(
                'title'       => __( 'Fallback Rate ($)', 'usps-wc' ),
                'type'        => 'price',
                'description' => __( 'Flat rate if all USPS API calls fail. Leave empty to hide on failure.', 'usps-wc' ),
                'default'     => '',
            ),
        );
    }

    /**
     * Render the custom services checkbox table field.
     */
    public function generate_services_table_html( string $key, array $data ): string {
        $enabled = $this->get_enabled_services();

        ob_start();
        ?>
        <tr valign="top">
            <th scope="row" class="titledesc">
                <label><?php esc_html_e( 'Services', 'usps-wc' ); ?></label>
            </th>
            <td class="forminp">
                <table class="widefat wc_input_table" style="width:auto;min-width:680px;">
                    <thead>
                        <tr>
                            <th style="padding:8px 12px;"><?php esc_html_e( 'Code', 'usps-wc' ); ?></th>
                            <th style="padding:8px 12px;"><?php esc_html_e( 'Display Name', 'usps-wc' ); ?></th>
                            <th style="padding:8px 12px;"><?php esc_html_e( 'Price Adjustment ($)', 'usps-wc' ); ?></th>
                            <th style="padding:8px 12px;"><?php esc_html_e( 'Price Adjustment (%)', 'usps-wc' ); ?></th>
                            <th style="padding:8px 12px;text-align:center;"><?php esc_html_e( 'Enabled', 'usps-wc' ); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ( USPS_WC_API::all_services() as $code => $name ) :
                            $display_name = $this->get_service_display_name( $code, $name );
                            $adj_fixed    = $this->get_service_adjustment( $code, 'fixed' );
                            $adj_percent  = $this->get_service_adjustment( $code, 'percent' );
                        ?>
                        <tr>
                            <td style="padding:6px 12px;color:#666;font-size:12px;"><?php echo esc_html( $code ); ?></td>
                            <td style="padding:6px 12px;">
                                <input
                                    type="text"
                                    style="width:100%;"
                                    name="<?php echo esc_attr( $this->get_field_key( 'service_name_' . $code ) ); ?>"
                                    value="<?php echo esc_attr( $display_name ); ?>"
                                />
                            </td>
                            <td style="padding:6px 12px;">
                                <input
                                    type="number"
                                    step="0.01"
                                    style="width:90px;"
                                    name="<?php echo esc_attr( $this->get_field_key( 'service_adj_fixed_' . $code ) ); ?>"
                                    value="<?php echo esc_attr( $adj_fixed ); ?>"
                                />
                            </td>
                            <td style="padding:6px 12px;">
                                <input
                                    type="number"
                                    step="0.01"
                                    style="width:90px;"
                                    name="<?php echo esc_attr( $this->get_field_key( 'service_adj_percent_' . $code ) ); ?>"
                                    value="<?php echo esc_attr( $adj_percent ); ?>"
                                />
                            </td>
                            <td style="padding:6px 12px;text-align:center;">
                                <input
                                    type="checkbox"
                                    name="<?php echo esc_attr( $this->get_field_key( 'service_' . $code ) ); ?>"
                                    value="1"
                                    <?php checked( in_array( $code, $enabled, true ) ); ?>
                                />
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <p class="description" style="margin-top:6px;">
                    <?php esc_html_e( 'Tick to show a service at checkout. Only services returned by USPS API for the destination will appear. Price Adjustment ($) is added first, then Price Adjustment (%) is applied on top of that. E.g. $ = 5 and % = 10 on a $20 USPS quote gives ($20 + $5) * 1.10 = $27.50.', 'usps-wc' ); ?>
                </p>
            </td>
        </tr>
        <?php
        return ob_get_clean();
    }

    /**
     * Save the services checkboxes when the form is submitted.
     */
    public function process_admin_options(): bool {
        parent::process_admin_options();

        $saved       = array();
        $names       = array();
        $adj_fixed   = array();
        $adj_percent = array();

        foreach ( array_keys( USPS_WC_API::all_services() ) as $code ) {
            $enabled_key = $this->get_field_key( 'service_' . $code );
            $name_key    = $this->get_field_key( 'service_name_' . $code );
            $fixed_key   = $this->get_field_key( 'service_adj_fixed_' . $code );
            $percent_key = $this->get_field_key( 'service_adj_percent_' . $code );

            // phpcs:ignore WordPress.Security.NonceVerification.Missing
            if ( ! empty( $_POST[ $enabled_key ] ) ) {
                $saved[] = $code;
            }

            // phpcs:ignore WordPress.Security.NonceVerification.Missing
            if ( isset( $_POST[ $name_key ] ) && '' !== trim( wp_unslash( $_POST[ $name_key ] ) ) ) {
                $names[ $code ] = sanitize_text_field( wp_unslash( $_POST[ $name_key ] ) );
            }

            // phpcs:ignore WordPress.Security.NonceVerification.Missing
            $adj_fixed[ $code ] = isset( $_POST[ $fixed_key ] ) ? (float) wp_unslash( $_POST[ $fixed_key ] ) : 0.0;

            // phpcs:ignore WordPress.Security.NonceVerification.Missing
            $adj_percent[ $code ] = isset( $_POST[ $percent_key ] ) ? (float) wp_unslash( $_POST[ $percent_key ] ) : 0.0;
        }

        $this->update_option( 'enabled_services', $saved );
        $this->update_option( 'service_names', $names );
        $this->update_option( 'service_adj_fixed', $adj_fixed );
        $this->update_option( 'service_adj_percent', $adj_percent );

        return true;
    }

    /**
     * Get the list of enabled service codes from saved options.
     * Defaults to all services if nothing saved yet.
     */
    private function get_enabled_services(): array {
        $saved = $this->get_option( 'enabled_services', array() );
        if ( empty( $saved ) ) {
            return array_keys( USPS_WC_API::all_services() ); // default: all enabled
        }
        return (array) $saved;
    }

    /**
     * Get the admin-configured display name for a service, falling back to the
     * USPS API's default name if nothing custom has been saved.
     */
    private function get_service_display_name( string $code, string $default_name ): string {
        $names = (array) $this->get_option( 'service_names', array() );
        return ! empty( $names[ $code ] ) ? $names[ $code ] : $default_name;
    }

    /**
     * Get the saved price adjustment (fixed $ or percent) for a service.
     */
    private function get_service_adjustment( string $code, string $type ): float {
        $option = 'fixed' === $type ? 'service_adj_fixed' : 'service_adj_percent';
        $saved  = (array) $this->get_option( $option, array() );
        return isset( $saved[ $code ] ) ? (float) $saved[ $code ] : 0.0;
    }

    /**
     * Apply the admin-configured $ then % adjustment to a raw USPS price.
     */
    private function apply_service_adjustment( string $code, float $price ): float {
        $fixed   = $this->get_service_adjustment( $code, 'fixed' );
        $percent = $this->get_service_adjustment( $code, 'percent' );

        $adjusted = ( $price + $fixed ) * ( 1 + ( $percent / 100 ) );

        return round( max( $adjusted, 0 ), 2 );
    }

    // ── Main calculate_shipping ───────────────────────────────────────────────

    public function calculate_shipping( $package = array() ) {
        $settings     = (array) get_option( 'usps_wc_settings', array() );
        $dest_zip     = substr( preg_replace( '/[^0-9]/', '', $package['destination']['postcode'] ?? '' ), 0, 5 );
        $dest_country = strtoupper( $package['destination']['country'] ?? '' );

        if ( strlen( $dest_zip ) < 5 || $dest_country !== 'US' ) {
            return;
        }

        $origin_zip = substr( preg_replace( '/[^0-9]/', '', $settings['from_postcode'] ?? '' ), 0, 5 );
        if ( strlen( $origin_zip ) < 5 ) {
            $this->log( 'USPS Live Rates: Origin ZIP missing. Set Ship-From address in USPS Shipping settings.' );
            $this->maybe_fallback();
            return;
        }

        $weight_oz = $this->get_package_weight_oz( $package );
        $rates     = array();

        // Strategy 1: USPS REST Prices API
        if ( ! empty( $settings['client_id'] ) && ! empty( $settings['client_secret'] ) ) {
            $rates = $this->fetch_rest_rates( $origin_zip, $dest_zip, $weight_oz );
        }

        // Strategy 2: Web Tools XML fallback
        if ( empty( $rates ) && ! empty( $this->webtools_uid ) ) {
            $this->log( 'USPS Live Rates: REST failed, trying Web Tools XML API.' );
            $rates = $this->fetch_webtools_rates( $origin_zip, $dest_zip, $weight_oz );
        }

        if ( empty( $rates ) ) {
            $this->log( 'USPS Live Rates: No rates returned from any source.' );
            $this->maybe_fallback();
            return;
        }

        $enabled = $this->get_enabled_services();

        foreach ( $rates as $rate ) {
            if ( ! empty( $enabled ) && ! in_array( $rate['code'], $enabled, true ) ) {
                continue;
            }

            $display_name = $this->get_service_display_name( $rate['code'], $rate['name'] );
            $final_price  = $this->apply_service_adjustment( $rate['code'], $rate['price'] );

            $this->log( 'USPS: ' . $rate['code'] . ' raw=$' . $rate['price'] . ' adjusted=$' . $final_price );

            $this->add_rate( array(
                'id'    => $this->get_rate_id( $rate['code'] ),
                'label' => trim( $this->title . ' ' . $display_name ),
                'cost'  => $final_price,
            ) );
        }
    }

    // ── Strategy 1: USPS REST Prices API ─────────────────────────────────────

    private function fetch_rest_rates( string $origin_zip, string $dest_zip, float $weight_oz ): array {
        $api   = new USPS_WC_API();
        $token = $api->get_prices_token();

        if ( ! $token ) {
            $this->log( 'USPS REST Rates: Could not get OAuth token.' );
            return array();
        }

        $rates = array();

        // USPS max weight per package: split conservatively at 64oz per package
        $max_oz_per_pkg = 64.0;
        $num_packages   = max( 1, ceil( $weight_oz / $max_oz_per_pkg ) );
        $pkg_weight_oz  = round( $weight_oz / $num_packages, 2 );

        $this->log( 'USPS: Total weight=' . $weight_oz . 'oz, splitting into ' . $num_packages . ' packages of ' . $pkg_weight_oz . 'oz each' );

        // Try MACHINABLE first — this is the standard category for normal boxed
        // parcels and gets the correct published rate. NONSTANDARD/IRREGULAR apply
        // surcharge pricing (nonstandard length/volume fees) and should only be used
        // as a fallback if MACHINABLE is rejected for a given mail class/service.
        $categories = array( 'MACHINABLE', 'IRREGULAR', 'NONSTANDARD' );

        foreach ( USPS_WC_API::all_services() as $code => $name ) {

            $price = null;

            foreach ( $categories as $processing_cat ) {

                $request_body = array(
                    'originZIPCode'                => $origin_zip,
                    'destinationZIPCode'           => $dest_zip,
                    'weight'                       => $pkg_weight_oz,
                    'length'                       => 12,
                    'width'                        => 9,
                    'height'                       => 6,
                    'mailClass'                    => $code,
                    'processingCategory'           => $processing_cat,
                    'destinationEntryFacilityType' => 'NONE',
                    'rateIndicator'                => 'SP',
                    'priceType'                    => 'RETAIL',
                    'mailingDate'                  => date( 'Y-m-d' ),
                );

                $this->log( 'USPS REQUEST [' . $code . '] cat=' . $processing_cat . ' weight=' . $pkg_weight_oz . ' => ' . wp_json_encode( $request_body ) );

                $resp = wp_remote_post(
                    USPS_WC_API::BASE_URL . '/prices/v3/base-rates/search',
                    array(
                        'headers' => array(
                            'Authorization' => 'Bearer ' . $token,
                            'Content-Type'  => 'application/json',
                            'Accept'        => 'application/json',
                        ),
                        'body'    => wp_json_encode( $request_body ),
                        'timeout' => 10,
                    )
                );

                if ( is_wp_error( $resp ) ) {
                    $this->log( 'USPS REST: HTTP error for ' . $code . ': ' . $resp->get_error_message() );
                    continue;
                }

                $http = (int) wp_remote_retrieve_response_code( $resp );
                $body = json_decode( wp_remote_retrieve_body( $resp ), true );
                $this->log( 'USPS REST [' . $code . '][' . $processing_cat . '] HTTP ' . $http . ': ' . wp_json_encode( $body ) );

                if ( $http !== 200 ) {
                    continue;
                }

                // Extract price from response
                $found_price = null;
                if ( ! empty( $body['rates'] ) && is_array( $body['rates'] ) ) {
                    $prices = array_filter( array_column( $body['rates'], 'price' ) );
                    if ( ! empty( $prices ) ) {
                        $found_price = (float) min( $prices );
                    }
                } elseif ( isset( $body['totalBasePrice'] ) && $body['totalBasePrice'] > 0 ) {
                    $found_price = (float) $body['totalBasePrice'];
                } elseif ( isset( $body['price'] ) && $body['price'] > 0 ) {
                    $found_price = (float) $body['price'];
                }

                if ( $found_price !== null && $found_price > 0 ) {
                    $price = $found_price;
                    break; // got a price, stop trying categories
                }
            }

            if ( $price !== null && $price > 0 ) {
                $total_price = round( $price * $num_packages, 2 );

                $rates[] = array(
                    'code'  => $code,
                    'name'  => $name,
                    'price' => $total_price,
                );

                $this->log( 'USPS: Added rate ' . $code . ' = $' . $total_price );
            }
        }

        return $rates;
    }

    // ── Strategy 2: Web Tools XML (RateV4) ───────────────────────────────────

    private function fetch_webtools_rates( string $origin_zip, string $dest_zip, float $weight_oz ): array {
        $pounds = floor( $weight_oz / 16 );
        $ounces = round( fmod( $weight_oz, 16 ), 1 );

        $xml  = '<RateV4Request USERID="' . esc_attr( $this->webtools_uid ) . '">';
        $xml .= '<Revision>2</Revision>';
        $xml .= '<Package ID="1">';
        $xml .= '<Service>ALL</Service>';
        $xml .= '<ZipOrigination>' . esc_html( $origin_zip ) . '</ZipOrigination>';
        $xml .= '<ZipDestination>' . esc_html( $dest_zip ) . '</ZipDestination>';
        $xml .= '<Pounds>' . intval( $pounds ) . '</Pounds>';
        $xml .= '<Ounces>' . floatval( $ounces ) . '</Ounces>';
        $xml .= '<Container>VARIABLE</Container>';
        $xml .= '<Value>100</Value>';
        $xml .= '</Package>';
        $xml .= '</RateV4Request>';

        $url  = 'https://secure.shippingapis.com/ShippingAPI.dll?API=RateV4&XML=' . rawurlencode( $xml );
        $resp = wp_remote_get( $url, array( 'timeout' => 15 ) );

        if ( is_wp_error( $resp ) ) {
            $this->log( 'USPS Web Tools error: ' . $resp->get_error_message() );
            return array();
        }

        return $this->parse_webtools_response( wp_remote_retrieve_body( $resp ) );
    }

    private function parse_webtools_response( string $xml_string ): array {
        $rates = array();
        if ( strpos( $xml_string, '<Error>' ) !== false ) return $rates;

        libxml_use_internal_errors( true );
        $xml = simplexml_load_string( $xml_string );
        if ( ! $xml || ! isset( $xml->Package ) ) return $rates;

        foreach ( $xml->Package as $package ) {
            if ( ! isset( $package->Postage ) ) continue;
            foreach ( $package->Postage as $postage ) {
                $service = html_entity_decode( (string) $postage->MailService, ENT_QUOTES, 'UTF-8' );
                $service = preg_replace( '/<[^>]+>/', '', $service );
                $service = trim( $service );
                $rate    = (string) $postage->Rate;

                if ( $service && is_numeric( $rate ) ) {
                    $code    = strtoupper( preg_replace( '/[^A-Z0-9_\-]/', '_', strtoupper( $service ) ) );
                    $rates[] = array(
                        'code'  => $code,
                        'name'  => $service,
                        'price' => floatval( $rate ),
                    );
                }
            }
        }

        return $rates;
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function get_package_weight_oz( array $package ): float {
        $wc_unit = strtolower( get_option( 'woocommerce_weight_unit', 'lbs' ) );
        $total   = 0.0;

        foreach ( $package['contents'] as $item ) {
            $product = $item['data'];
            $qty     = (int) $item['quantity'];
            $w       = (float) $product->get_weight();
            if ( $w <= 0 ) {
                $w       = (float) $this->pkg_weight;
                $wc_unit = 'lbs';
            }
            $total += $w * $qty;
        }

        switch ( $wc_unit ) {
            case 'lbs': $total *= 16;       break;
            case 'kg':  $total *= 35.274;   break;
            case 'g':   $total *= 0.035274; break;
        }

        return max( round( $total, 2 ), 1.0 );
    }

    private function maybe_fallback(): void {
        if ( '' !== $this->fallback && is_numeric( $this->fallback ) ) {
            $this->add_rate( array(
                'id'    => $this->get_rate_id( 'fallback' ),
                'label' => $this->title . ' Shipping',
                'cost'  => (float) $this->fallback,
            ) );
        }
    }

    private function log( string $msg ): void {
        $s = (array) get_option( 'usps_wc_settings', array() );
        if ( ( $s['debug'] ?? 'no' ) === 'yes' ) {
            wc_get_logger()->debug( $msg, array( 'source' => 'usps-wc' ) );
        }
    }
}
