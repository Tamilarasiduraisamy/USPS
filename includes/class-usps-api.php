<?php
/**
 * USPS API – handles OAuth token and API requests.
 *
 * USPS REST API (2024):
 *   Token:  POST https://api.usps.com/oauth2/v3/token
 *   Labels: POST https://api.usps.com/labels/v3/label
 *   Track:  GET  https://api.usps.com/tracking/v3/tracking/{trackingNumber}
 *   Rates:  POST https://api.usps.com/prices/v3/base-rates/search
 *
 * @package USPS_WC
 */
defined( 'ABSPATH' ) || exit;

class USPS_WC_API {

    // const BASE_URL = 'https://apis.usps.com';
    const BASE_URL = 'https://api.usps.com';



const SERVICES = array(
    // ── Standard ──────────────────────────────────────────────
    'PRIORITY_MAIL'                          => 'Priority Mail',
    'PRIORITY_MAIL_EXPRESS'                  => 'Priority Mail Express',
    'FIRST_CLASS_PACKAGE_SERVICE'            => 'First-Class Package Service',
    'USPS_GROUND_ADVANTAGE'                  => ' Ground Advantage',
    'PARCEL_SELECT'                          => 'Parcel Select Ground',
    'PARCEL_SELECT_LIGHTWEIGHT'              => 'Parcel Select Lightweight',
    'MEDIA_MAIL'                             => 'Media Mail',
    'LIBRARY_MAIL'                           => 'Library Mail',
    'BOUND_PRINTED_MATTER'                   => 'Bound Printed Matter',
    'RETAIL_GROUND'                          => 'USPS Retail Ground',

    // ── Priority Mail Flat Rate ────────────────────────────────
    'PRIORITY_MAIL_CUBIC'                    => 'Priority Mail Cubic',
    'PRIORITY_MAIL_FLAT_RATE_ENVELOPE'       => 'Priority Mail Flat Rate Envelope',
    'PRIORITY_MAIL_LEGAL_FLAT_RATE_ENVELOPE' => 'Priority Mail Legal Flat Rate Envelope',
    'PRIORITY_MAIL_PADDED_FLAT_RATE_ENVELOPE'=> 'Priority Mail Padded Flat Rate Envelope',
    'PRIORITY_MAIL_SMALL_FLAT_RATE_BOX'      => 'Priority Mail Small Flat Rate Box',
    'PRIORITY_MAIL_MEDIUM_FLAT_RATE_BOX'     => 'Priority Mail Medium Flat Rate Box',
    'PRIORITY_MAIL_LARGE_FLAT_RATE_BOX'      => 'Priority Mail Large Flat Rate Box',
    'PRIORITY_MAIL_REGIONAL_RATE_BOX_A'      => 'Priority Mail Regional Rate Box A',
    'PRIORITY_MAIL_REGIONAL_RATE_BOX_B'      => 'Priority Mail Regional Rate Box B',

    // ── Priority Mail Express ──────────────────────────────────
    'PRIORITY_MAIL_EXPRESS_FLAT_RATE_ENVELOPE'       => 'Priority Mail Express Flat Rate Envelope',
    'PRIORITY_MAIL_EXPRESS_LEGAL_FLAT_RATE_ENVELOPE' => 'Priority Mail Express Legal Flat Rate Envelope',
    'PRIORITY_MAIL_EXPRESS_SUNDAY_HOLIDAY'           => 'Priority Mail Express Sunday/Holiday',

    // ── International ──────────────────────────────────────────
    'FIRST_CLASS_PACKAGE_INTERNATIONAL'      => 'First-Class Package International',
    'PRIORITY_MAIL_INTERNATIONAL'            => 'Priority Mail International',
    'PRIORITY_MAIL_EXPRESS_INTERNATIONAL'    => 'Priority Mail Express International',
);

    private array $settings;

    public function __construct() {
        $this->settings = (array) get_option( 'usps_wc_settings', array() );
    }

    private function s( $key, $default = '' ) {
        return $this->settings[ $key ] ?? $default;
    }

    public static function all_services(): array {
        return self::SERVICES;
    }

    public static function service_name( string $code ): string {
        return self::SERVICES[ $code ] ?? ( 'USPS ' . $code );
    }

    // ── OAuth token (shared helper) ───────────────────────────────────────────

    private function fetch_token( string $transient_key ): ?string {
        $cached = get_transient( $transient_key );
        if ( $cached ) {
            return $cached;
        }

        $client_id     = trim( $this->s( 'client_id' ) );
        $client_secret = trim( $this->s( 'client_secret' ) );

        if ( ! $client_id || ! $client_secret ) {
            $this->log( 'ERROR: Client ID or Client Secret is empty.', 'error' );
            return null;
        }

        // USPS REST API uses JSON body (not form-encoded)
        $resp = wp_remote_post( self::BASE_URL . '/oauth2/v3/token', array(
            'headers' => array(
                'Content-Type' => 'application/json',
            ),
            'body'    => wp_json_encode( array(
                'grant_type'    => 'client_credentials',
                'client_id'     => $client_id,
                'client_secret' => $client_secret,
            ) ),
            'timeout' => 20,
        ) );

        if ( is_wp_error( $resp ) ) {
            $this->log( 'ERROR: OAuth request failed — ' . $resp->get_error_message(), 'error' );
            return null;
        }

        $code = (int) wp_remote_retrieve_response_code( $resp );
        $data = json_decode( wp_remote_retrieve_body( $resp ), true );

        $this->log( 'OAuth response HTTP ' . $code . ': ' . wp_json_encode( $data ) );

        if ( empty( $data['access_token'] ) ) {
            $this->log( 'ERROR: No access_token in response: ' . wp_json_encode( $data ), 'error' );
            return null;
        }

        $expires = (int) ( $data['expires_in'] ?? 3600 );
        set_transient( $transient_key, $data['access_token'], max( $expires - 60, 300 ) );

        return $data['access_token'];
    }

    // Single token covers all APIs (labels, tracking, prices)
    public function get_token(): ?string {
        return $this->fetch_token( 'usps_wc_access_token' );
    }

    public function get_prices_token(): ?string {
        return $this->fetch_token( 'usps_wc_access_token' ); // same token
    }

    public function clear_token(): void {
        delete_transient( 'usps_wc_access_token' );
    }

    public function test_credentials(): array {
        $this->clear_token();
        $token = $this->get_token();
        return $token
            ? array( 'success' => true,  'message' => '✔ Connection successful! USPS API credentials are valid.' )
            : array( 'success' => false, 'message' => '✘ Connection failed. Check your Client ID and Client Secret.' );
    }

    // ── Fetch live tracking ───────────────────────────────────────────────────

    public function fetch_tracking( string $tracking_number ): ?array {
        $cache_key = 'usps_wc_track_' . md5( $tracking_number );
        $cached    = get_transient( $cache_key );
        if ( $cached ) {
            return $cached;
        }

        $token = $this->get_token();
        if ( ! $token ) {
            return null;
        }

        $resp = wp_remote_get(
            self::BASE_URL . '/tracking/v3/tracking/' . urlencode( $tracking_number ) . '?expand=SUMMARY',
            array(
                'headers' => array(
                    'Authorization' => 'Bearer ' . $token,
                    'Accept'        => 'application/json',
                ),
                'timeout' => 15,
            )
        );

        if ( is_wp_error( $resp ) ) {
            return null;
        }

        $body = json_decode( wp_remote_retrieve_body( $resp ), true );
        $data = $this->parse_tracking( $body, $tracking_number );

        if ( $data ) {
            set_transient( $cache_key, $data, 30 * MINUTE_IN_SECONDS );
        }

        return $data;
    }

    private function parse_tracking( ?array $body, string $tracking_number ): array {
        if ( ! $body ) {
            return array(
                'tracking_number' => $tracking_number,
                'status'          => 'Label Created',
                'description'     => 'USPS has not received the package yet.',
                'location'        => '',
                'updated'         => '',
            );
        }

        $summary = $body['TrackSummary'] ?? array();
        $status  = $body['StatusDescription'] ?? ( $summary['EventDescription'] ?? 'In Transit' );
        $loc     = trim( ( $summary['EventCity'] ?? '' ) . ', ' . ( $summary['EventState'] ?? '' ), ', ' );

        return array(
            'tracking_number' => $tracking_number,
            'status'          => $status,
            'description'     => $body['StatusDescription'] ?? $status,
            'location'        => $loc,
            'updated'         => $summary['EventDate'] ?? '',
        );
    }

    // ── Logger ────────────────────────────────────────────────────────────────

    public function log( string $msg, string $level = 'debug' ): void {
        $s = (array) get_option( 'usps_wc_settings', array() );
        if ( ( $s['debug'] ?? 'no' ) !== 'yes' && $level !== 'error' ) {
            return;
        }
        $logger = wc_get_logger();
        $ctx    = array( 'source' => 'usps-wc' );
        $level === 'error' ? $logger->error( $msg, $ctx ) : $logger->debug( $msg, $ctx );
    }
}
