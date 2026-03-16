<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

class AIESG_Logger {

    const SUCCESS = 'success';
    const ERROR   = 'error';
    const INFO    = 'info';
    const WARNING = 'warning';

    public static function log( $message, $type = self::INFO, $context = array() ) {
        $entries   = self::get_all();
        $entries[] = array(
            'time'    => current_time( 'mysql' ),
            'type'    => $type,
            'message' => $message,
            'context' => $context,
        );

        // Keep only last 300 entries
        if ( count( $entries ) > 300 ) {
            $entries = array_slice( $entries, -300 );
        }

        update_option( AIESG_LOG, $entries, false );
    }

    public static function get_all() {
        return (array) get_option( AIESG_LOG, array() );
    }

    public static function clear() {
        update_option( AIESG_LOG, array(), false );
    }
}
