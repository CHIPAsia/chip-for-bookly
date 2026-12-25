<?php
/**
 * Standalone regression tests for the Bookly security fixes.
 *
 * Run with: php tests/security-audit-test.php
 */

namespace {
// Minimal WordPress stubs used by the classes under test.
$GLOBALS['test_options'] = array();
$GLOBALS['test_transients'] = array();

function get_option( $name, $default = false ) {
    return array_key_exists( $name, $GLOBALS['test_options'] ) ? $GLOBALS['test_options'][ $name ] : $default;
}

function update_option( $name, $value, $autoload = null ) {
    $GLOBALS['test_options'][ $name ] = $value;
    return true;
}

function delete_option( $name ) {
    unset( $GLOBALS['test_options'][ $name ] );
    return true;
}

function get_transient( $name ) {
    return isset( $GLOBALS['test_transients'][ $name ] ) ? $GLOBALS['test_transients'][ $name ] : false;
}

function set_transient( $name, $value, $expiration = 0 ) {
    $GLOBALS['test_transients'][ $name ] = $value;
    return true;
}

function wp_cache_delete( $key, $group = '' ) {
    return true;
}

function sanitize_text_field( $value ) {
    return trim( (string) $value );
}

function wp_unslash( $value ) {
    return $value;
}

function absint( $value ) {
    return abs( (int) $value );
}

function current_time( $type ) {
    return gmdate( 'Y-m-d H:i:s' );
}

function wp_remote_request( $url, $args = array() ) {
    return array(
        'body' => json_encode( $GLOBALS['test_public_key'] ),
        'response' => array( 'code' => 200 ),
    );
}

function wp_remote_retrieve_body( $response ) {
    return $response['body'];
}

function wp_remote_retrieve_response_code( $response ) {
    return $response['response']['code'];
}

function is_wp_error( $thing ) {
    return false;
}
}

// Minimal Bookly stubs for the classes under test.
namespace Bookly\Lib\Base {
    class Ajax {}
    class Gateway {
        const STATUS_COMPLETED = 'completed';
        const STATUS_PROCESSING = 'processing';
        public $test_payment;
        public function getPayment() {
            return $this->test_payment;
        }
    }
}

namespace Bookly\Lib\Entities {
    class Payment {
        const TYPE_CHIP = 'chip';
        const STATUS_PENDING = 'pending';
        const STATUS_COMPLETED = 'completed';
    }
}

namespace Bookly\Lib {
    class Config {
        public static function isZeroDecimalsCurrency() {
            return false;
        }
        public static function getCurrency() {
            return 'MYR';
        }
    }
}

namespace Bookly\Lib\Utils {
    class Log { public static function error( $m, $f, $l ) {} }
    class Common { public static function emptyResponse( $code ) {} }
}

namespace Bookly\Frontend\Modules\Payment {
    class Request {}
}

namespace BooklyChip\Lib {
    class Plugin {
        public static function getDirectory() {
            return dirname( __DIR__ );
        }
    }
}

namespace {
    require_once dirname( __DIR__ ) . '/frontend/modules/chip/Ajax.php';
    require_once dirname( __DIR__ ) . '/lib/payment/ChipGateway.php';

    class Test_Options_WPDB {
        public $options = 'wp_options';
        private $args = array();

        public function prepare( $query, ...$args ) {
            $this->args = $args;
            return $query;
        }

        public function esc_like( $text ) {
            return addcslashes( $text, '_%\\' );
        }

        public function query( $sql ) {
            $options = &$GLOBALS['test_options'];

            if ( false !== strpos( $sql, 'INSERT IGNORE' ) ) {
                $name = (string) $this->args[0];
                if ( array_key_exists( $name, $options ) ) {
                    return 0;
                }
                $options[ $name ] = (string) $this->args[1];
                return 1;
            }

            if ( false !== strpos( $sql, 'DELETE FROM' ) ) {
                if ( false !== strpos( $sql, 'LIKE' ) ) {
                    $prefix = rtrim( str_replace( array( '\\_', '\\%', '\\\\' ), array( '_', '%', '\\' ), (string) $this->args[0] ), '%' );
                    $cutoff = (int) $this->args[1];
                    $changed = 0;
                    foreach ( array_keys( $options ) as $name ) {
                        if ( 0 === strpos( $name, $prefix ) && (int) $options[ $name ] < $cutoff ) {
                            unset( $options[ $name ] );
                            $changed++;
                        }
                    }
                    return $changed;
                }
                $name = (string) $this->args[0];
                if ( array_key_exists( $name, $options ) && (string) $options[ $name ] === (string) $this->args[1] ) {
                    unset( $options[ $name ] );
                    return 1;
                }
            }

            return 0;
        }
    }

    class Test_Bookly_Payment {
        public $id = 7;
        public $ref_id = 'purchase-abc';
        public $status = 'pending';
        public $paid = 10.0;
        public $created_at = '';

        public function getId() { return $this->id; }
        public function getRefId() { return $this->ref_id; }
        public function getStatus() { return $this->status; }
        public function getPaid() { return $this->paid; }
        public function getCreatedAt() { return $this->created_at; }
    }

    class Test_Chip_API {
        public $payment;
        public $cancelled = array();

        public function get_payment( $id ) {
            return $this->payment;
        }

        public function cancel_payment( $id ) {
            $this->cancelled[] = $id;
            return array();
        }
    }

    $failures = 0;
    function check( $condition, $label ) {
        global $failures;
        if ( $condition ) {
            echo "ok - {$label}\n";
        } else {
            echo "FAIL - {$label}\n";
            $failures++;
        }
    }

    function call_private_static( $class, $method, $args = array() ) {
        $reflection = new ReflectionClass( $class );
        $method = $reflection->getMethod( $method );
        $method->setAccessible( true );
        return $method->invokeArgs( null, $args );
    }

    // Signature verification.
    $key = openssl_pkey_new( array( 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA ) );
    openssl_pkey_export( $key, $private_pem );
    $details = openssl_pkey_get_details( $key );
    $GLOBALS['test_options']['bookly_chip_public_key'] = $details['key'];
    $GLOBALS['test_public_key'] = $details['key'];

    $body = '{"event_type":"purchase.paid","id":"purchase-abc"}';
    openssl_sign( $body, $signature, $private_pem, OPENSSL_ALGO_SHA256 );
    $signature = base64_encode( $signature );

    $ajax_class = 'BooklyChip\\Frontend\\Modules\\Chip\\Ajax';
    check( true === call_private_static( $ajax_class, 'verify_signature', array( $body, $signature ) ), 'valid signature accepted' );
    check( false === call_private_static( $ajax_class, 'verify_signature', array( $body . 'x', $signature ) ), 'tampered body rejected' );
    check( false === call_private_static( $ajax_class, 'verify_signature', array( $body, base64_encode( 'bad' ) ) ), 'invalid signature rejected' );

    // Callback lock: first claim wins, concurrent claim fails, release allows retry.
    $GLOBALS['test_options'] = array();
    $GLOBALS['wpdb'] = new Test_Options_WPDB();
    check( true === call_private_static( $ajax_class, 'acquire_callback_lock', array( 'purchase-abc' ) ), 'first callback lock wins' );
    check( false === call_private_static( $ajax_class, 'acquire_callback_lock', array( 'purchase-abc' ) ), 'second concurrent callback lock fails' );
    call_private_static( $ajax_class, 'release_callback_lock', array( 'purchase-abc' ) );
    check( true === call_private_static( $ajax_class, 'acquire_callback_lock', array( 'purchase-abc' ) ), 'released callback lock can be reacquired' );
    $GLOBALS['test_options']['bookly_chip_cb_old-purchase'] = (string) ( time() - 120 );
    call_private_static( $ajax_class, 'acquire_callback_lock', array( 'purchase-new' ) );
    check( ! isset( $GLOBALS['test_options']['bookly_chip_cb_old-purchase'] ), 'stale callback lock rows are cleaned up' );

    // CHIP status mapping.
    $gateway_class = 'BooklyChip\\Lib\\Payment\\ChipGateway';
    $gateway_reflection = new ReflectionClass( $gateway_class );
    $gateway = $gateway_reflection->newInstanceWithoutConstructor();
    $gateway_property = $gateway_reflection->getParentClass()->getProperty( 'test_payment' );
    $gateway_property->setAccessible( true );
    $cached_api_property = $gateway_reflection->getProperty( 'cached_api' );
    $cached_api_property->setAccessible( true );
    $api = new Test_Chip_API();
    $cached_api_property->setValue( $gateway, $api );

    function set_gateway_payment( $gateway, $gateway_property, $payment ) {
        $gateway_property->setValue( $gateway, $payment );
    }

    $payment = new Test_Bookly_Payment();
    set_gateway_payment( $gateway, $gateway_property, $payment );

    $api->payment = array( 'id' => 'purchase-abc', 'status' => 'paid', 'payment' => array( 'amount' => 1000 ), 'purchase' => array( 'currency' => 'MYR' ) );
    check( 'completed' === $gateway->retrieveStatus(), 'paid purchase completes' );

    $api->payment['status'] = 'cleared';
    check( 'completed' === $gateway->retrieveStatus(), 'cleared purchase completes' );

    $api->payment['status'] = 'settled';
    check( 'completed' === $gateway->retrieveStatus(), 'settled purchase completes' );

    $payment->created_at = gmdate( 'Y-m-d H:i:s' );
    $GLOBALS['test_options']['bookly_chip_timeout'] = '3600';
    $api->cancelled = array();
    $api->payment = array( 'id' => 'purchase-abc', 'status' => 'viewed' );
    check( 'processing' === $gateway->retrieveStatus(), 'viewed purchase stays processing' );
    check( array() === $api->cancelled, 'fresh viewed purchase is not cancelled' );

    $payment->created_at = gmdate( 'Y-m-d H:i:s', time() - 7200 );
    $api->cancelled = array();
    check( 'processing' === $gateway->retrieveStatus(), 'expired viewed purchase stays processing' );
    check( array( 'purchase-abc' ) === $api->cancelled, 'expired viewed purchase is cancelled' );

    $payment->created_at = gmdate( 'Y-m-d H:i:s', time() - 7200 );
    $api->cancelled = array();
    $api->payment = array( 'id' => 'purchase-abc', 'status' => 'cancelled' );
    $threw = false;
    try {
        $gateway->retrieveStatus();
    } catch ( Exception $e ) {
        $threw = true;
    }
    check( $threw && array() === $api->cancelled, 'cancelled purchase fails without cancel call' );

    if ( $failures > 0 ) {
        echo "\n{$failures} failure(s)\n";
        exit( 1 );
    }
    echo "\nAll security audit tests passed\n";
}
