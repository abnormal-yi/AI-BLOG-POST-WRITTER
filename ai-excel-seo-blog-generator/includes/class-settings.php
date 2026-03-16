<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

class AIESG_Settings {

    private static $defaults = array(
        // AI Provider: 'gemini' | 'openai' | 'openrouter'
        'ai_provider'          => 'gemini',
        // Google Gemini (FREE)
        'gemini_api_key'       => '',
        'gemini_model'         => 'gemini-1.5-flash',
        // OpenRouter (100+ models, free & paid)
        'openrouter_api_key'   => '',
        'openrouter_model'     => 'google/gemini-flash-1.5',
        // OpenAI (optional)
        'openai_api_key'       => '',
        'openai_model'         => 'gpt-4o-mini',
        // Images
        'pexels_api_key'       => '',
        'image_source'         => 'pexels',
        // Scheduling
        'daily_limit'          => 10,
        'publish_hour'         => 8,   // 0-23, default 8:00 AM
        'publish_minute'       => 0,   // 0, 15, 30, 45
        'post_status'          => 'future',
        'author_id'            => 1,
        // Content
        'article_words'        => 1200,
        'generate_toc'         => 1,
        'generate_faq'         => 1,
        // Linking
        'internal_links'       => 1,
        'max_links'            => 5,
        // SEO
        'rankmath'             => 1,
        'yoast'                => 0,
    );

    public static function set_defaults() {
        if ( ! get_option( AIESG_OPT ) ) {
            update_option( AIESG_OPT, self::$defaults );
        }
    }

    public static function get( $key, $fallback = null ) {
        $opts = get_option( AIESG_OPT, array() );
        if ( isset( $opts[ $key ] ) && $opts[ $key ] !== '' ) {
            return $opts[ $key ];
        }
        if ( array_key_exists( $key, self::$defaults ) ) {
            return self::$defaults[ $key ];
        }
        return $fallback;
    }

    public static function all() {
        $saved = get_option( AIESG_OPT, array() );
        return array_merge( self::$defaults, $saved );
    }

    public static function save( $data ) {
        $current = self::all();
        update_option( AIESG_OPT, array_merge( $current, $data ) );
    }

    /** True if the active AI provider has an API key set. */
    public static function ai_ready() {
        $p = self::get( 'ai_provider', 'gemini' );
        if ( 'gemini' === $p )      { return ! empty( self::get( 'gemini_api_key', '' ) ); }
        if ( 'openrouter' === $p )  { return ! empty( self::get( 'openrouter_api_key', '' ) ); }
        return ! empty( self::get( 'openai_api_key', '' ) );
    }
}
