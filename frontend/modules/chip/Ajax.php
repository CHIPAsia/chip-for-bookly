<?php
namespace BooklyChip\Frontend\Modules\Chip;

use Bookly\Lib as BooklyLib;
use Bookly\Frontend\Modules\Payment;
use BooklyChip\Lib\Payment\ChipGateway;

class Ajax extends BooklyLib\Base\Ajax
{
    /**
     * @inheritDoc
     */
    protected static function permissions()
    {
        return array( '_default' => 'anonymous' );
    }

    /**
     * Override parent method to exclude actions from CSRF token verification.
     *
     * @param string $action
     * @return bool
     */
    protected static function csrfTokenValid( $action = null )
    {
        $excluded_actions = array(
            'callback',
        );

        return in_array( $action, $excluded_actions ) || parent::csrfTokenValid( $action );
    }

    /**
     * WebHook endpoint to handle payment.
     */
    public static function callback()
    {
        $raw_body = file_get_contents( 'php://input' );
        $signature = isset( $_SERVER['HTTP_X_SIGNATURE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_SIGNATURE'] ) ) : '';

        if ( '' === $signature || ! self::verify_signature( $raw_body, $signature ) ) {
            BooklyLib\Utils\Common::emptyResponse( 403 );
            return;
        }

        $data = json_decode( $raw_body, true );
        $response_code = 200;

        $event_type = is_array( $data ) && isset( $data['event_type'] ) && is_string( $data['event_type'] )
            ? $data['event_type']
            : '';
        $purchase_id = is_array( $data ) && isset( $data['id'] ) && is_string( $data['id'] )
            ? trim( $data['id'] )
            : '';

        if ( 'purchase.paid' === $event_type && '' !== $purchase_id && preg_match( '/^[A-Za-z0-9_.-]{1,128}$/', $purchase_id ) ) {
            try {
                /** @var BooklyLib\Entities\Payment $payment */
                $payment = BooklyLib\Entities\Payment::query()->where( 'ref_id', $purchase_id )->findOne();

                if ( $payment && $payment->getStatus() === BooklyLib\Entities\Payment::STATUS_PENDING ) {
                    if ( self::acquire_callback_lock( $purchase_id ) ) {
                        try {
                            $chip = new ChipGateway( Payment\Request::getInstance() );
                            $chip->setPayment( $payment )->retrieve();
                        } finally {
                            self::release_callback_lock( $purchase_id );
                        }
                    } else {
                        // Another delivery is still processing this purchase; let
                        // CHIP retry instead of acknowledging and dropping it.
                        $response_code = 409;
                    }
                }
            } catch ( \Exception $e ) {
                BooklyLib\Utils\Log::error( $e->getMessage(), $e->getFile(), $e->getLine() );
                $response_code = 400;
            }
        }
        BooklyLib\Utils\Common::emptyResponse( $response_code );
    }

    /**
     * Verifies the X-Signature header against the account public key.
     *
     * @param string $body Raw request body.
     * @param string $signature Base64 encoded signature.
     * @return bool
     */
    private static function verify_signature( $body, $signature )
    {
        if ( '' === trim( (string) $body ) || '' === trim( (string) $signature ) ) {
            return false;
        }

        $decoded = base64_decode( $signature, true );
        if ( false === $decoded ) {
            return false;
        }

        $public_key = self::get_public_key();
        if ( '' !== $public_key && self::verify_with_key( $body, $decoded, $public_key ) ) {
            return true;
        }

        // The cached key may be from an earlier CHIP account. Refetch once,
        // rate-limited so invalid signatures cannot trigger repeated requests.
        $fresh_key = self::get_public_key( true );
        if ( '' === $fresh_key || $fresh_key === $public_key ) {
            return false;
        }

        return self::verify_with_key( $body, $decoded, $fresh_key );
    }

    /**
     * Verifies a decoded signature with a PEM public key.
     *
     * @param string $body Body.
     * @param string $decoded Decoded signature.
     * @param string $public_key PEM public key.
     * @return bool
     */
    private static function verify_with_key( $body, $decoded, $public_key )
    {
        $key = openssl_pkey_get_public( $public_key );
        if ( false === $key ) {
            return false;
        }

        return 1 === openssl_verify( $body, $decoded, $key, 'sha256WithRSAEncryption' );
    }

    /**
     * Fetches and caches the account public key from CHIP.
     *
     * @param bool $force_refresh Refetch even when a cached key exists.
     * @return string
     */
    private static function get_public_key( $force_refresh = false )
    {
        $cached = get_option( 'bookly_chip_public_key', '' );
        $has_cached = is_string( $cached ) && '' !== trim( $cached );

        if ( ! $force_refresh && $has_cached ) {
            return $cached;
        }

        $fetch_key = 'bookly_chip_public_key_fetch';
        if ( get_transient( $fetch_key ) ) {
            return $has_cached ? $cached : '';
        }

        set_transient( $fetch_key, 1, 60 );

        include_once \BooklyChip\Lib\Plugin::getDirectory() . '/lib/payment/Chip/class-bookly-api.php';
        $api = new \Chip_Bookly_API(
            get_option( 'bookly_chip_secret_key' ),
            get_option( 'bookly_chip_brand_id' )
        );
        $public_key = $api->public_key();

        if ( ! is_string( $public_key ) || '' === trim( $public_key ) ) {
            return $has_cached ? $cached : '';
        }

        $public_key = trim( $public_key );
        update_option( 'bookly_chip_public_key', $public_key, false );
        wp_cache_delete( 'bookly_chip_public_key', 'options' );

        return $public_key;
    }

    /**
     * Atomically claims the callback lock for a purchase.
     *
     * @param string $purchase_id Purchase id.
     * @return bool
     */
    private static function acquire_callback_lock( $purchase_id )
    {
        global $wpdb;
        $option_name = 'bookly_chip_cb_' . $purchase_id;
        $now = time();
        $existing = get_option( $option_name );

        if ( $existing && ( $now - (int) $existing ) > 30 ) {
            $wpdb->query(
                $wpdb->prepare(
                    "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
                    $option_name,
                    (string) $existing
                )
            );
            wp_cache_delete( $option_name, 'options' );
        }

        // Opportunistically remove stale lock rows left by crashed requests.
        $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value < %s",
                $wpdb->esc_like( 'bookly_chip_cb_' ) . '%',
                (string) ( $now - 30 )
            )
        );

        $inserted = $wpdb->query(
            $wpdb->prepare(
                "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
                $option_name,
                (string) $now
            )
        );

        wp_cache_delete( $option_name, 'options' );

        return 1 === (int) $inserted;
    }

    /**
     * Releases the callback lock for a purchase.
     *
     * @param string $purchase_id Purchase id.
     * @return void
     */
    private static function release_callback_lock( $purchase_id )
    {
        $option_name = 'bookly_chip_cb_' . $purchase_id;
        delete_option( $option_name );
        wp_cache_delete( $option_name, 'options' );
    }

}