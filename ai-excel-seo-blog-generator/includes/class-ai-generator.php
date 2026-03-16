<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * AI Generator — supports 3 providers:
 *
 *  1. Google Gemini   — FREE quota via AI Studio
 *                       Endpoint: /v1/models/{model}:generateContent
 *
 *  2. OpenRouter      — 100+ models (free & paid), one API key
 *                       Endpoint: OpenAI-compatible /v1/chat/completions
 *
 *  3. OpenAI          — Paid, optional fallback
 *                       Endpoint: /v1/chat/completions
 */
class AIESG_AI_Generator {

    private $provider;
    private $api_key;
    private $model;
    private $words;

    // ── Gemini: use /v1/ (stable). Do NOT use /v1beta/ — causes "model not found"
    const GEMINI_URL = 'https://generativelanguage.googleapis.com/v1/models/%s:generateContent?key=%s';

    // ── OpenRouter: OpenAI-compatible endpoint
    const OPENROUTER_URL = 'https://openrouter.ai/api/v1/chat/completions';

    // ── OpenAI endpoint
    const OPENAI_URL = 'https://api.openai.com/v1/chat/completions';

    // Gemini models confirmed on /v1/ endpoint — gemini-1.5-flash is the safest FREE choice
    public static $gemini_models = array(
        'gemini-1.5-flash'         => 'Gemini 1.5 Flash ⭐ FREE — Recommended',
        'gemini-1.5-flash-8b'      => 'Gemini 1.5 Flash-8B  FREE — Fastest',
        'gemini-1.5-pro'           => 'Gemini 1.5 Pro       FREE — Most Capable',
        'gemini-1.0-pro'           => 'Gemini 1.0 Pro       FREE — Stable',
    );

    // OpenRouter free models (no credit needed with :free suffix)
    public static $openrouter_models = array(
        'google/gemini-flash-1.5'                    => 'Google Gemini 1.5 Flash (via OR) — FREE',
        'google/gemini-flash-1.5-8b'                 => 'Google Gemini 1.5 Flash 8B (via OR) — FREE',
        'google/gemma-3-27b-it:free'                 => 'Google Gemma 3 27B — FREE',
        'meta-llama/llama-3.3-70b-instruct:free'     => 'Meta Llama 3.3 70B — FREE',
        'meta-llama/llama-3.1-8b-instruct:free'      => 'Meta Llama 3.1 8B — FREE',
        'microsoft/phi-3-medium-128k-instruct:free'  => 'Microsoft Phi-3 Medium — FREE',
        'mistralai/mistral-7b-instruct:free'         => 'Mistral 7B — FREE',
        'deepseek/deepseek-chat'                     => 'DeepSeek Chat (paid)',
        'openai/gpt-4o-mini'                         => 'OpenAI GPT-4o Mini (via OR, paid)',
        'anthropic/claude-3-haiku'                   => 'Claude 3 Haiku (via OR, paid)',
    );

    public function __construct() {
        $this->provider = AIESG_Settings::get( 'ai_provider', 'gemini' );
        $this->words    = (int) AIESG_Settings::get( 'article_words', 1200 );

        if ( 'gemini' === $this->provider ) {
            $this->api_key = AIESG_Settings::get( 'gemini_api_key', '' );
            $this->model   = AIESG_Settings::get( 'gemini_model', 'gemini-1.5-flash' );
        } elseif ( 'openrouter' === $this->provider ) {
            $this->api_key = AIESG_Settings::get( 'openrouter_api_key', '' );
            $this->model   = AIESG_Settings::get( 'openrouter_model', 'google/gemini-flash-1.5' );
        } else {
            $this->api_key = AIESG_Settings::get( 'openai_api_key', '' );
            $this->model   = AIESG_Settings::get( 'openai_model', 'gpt-4o-mini' );
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Public
    // ─────────────────────────────────────────────────────────────────────────

    public function generate_article( $row ) {
        $title = $row['title'];
        $meta  = $row['meta_description'];
        $imgs  = array_values( array_filter( array(
            $row['image_prompt_1'],
            $row['image_prompt_2'],
            $row['image_prompt_3'],
        ) ) );

        $article_html = $this->call( $this->article_prompt( $title, $meta, $imgs ), $this->words + 600 );
        if ( is_wp_error( $article_html ) ) {
            AIESG_Logger::log(
                'Article gen failed [' . $this->provider . '/' . $this->model . ']: ' . $article_html->get_error_message(),
                AIESG_Logger::ERROR,
                array( 'title' => $title )
            );
            $article_html = '<p><strong>Content generation failed.</strong> '
                          . 'Please check your API key in Settings and use the &#9855; Regen button in Post Queue.</p>';
        }

        $article_html = $this->strip_code_fences( $article_html );

        if ( empty( $meta ) || strlen( $meta ) < 50 ) {
            $meta = $this->generate_meta( $title );
        }

        $toc = '';
        if ( AIESG_Settings::get( 'generate_toc', 1 ) ) {
            $toc = $this->build_toc( $article_html );
        }

        $faq = '';
        if ( AIESG_Settings::get( 'generate_faq', 1 ) ) {
            $faq = $this->generate_faq( $title );
        }

        return array(
            'content'          => $article_html,
            'toc'              => $toc,
            'faq'              => $faq,
            'meta_description' => $meta,
        );
    }

    public function generate_category( $title ) {
        $r = $this->call( 'Suggest ONE short blog category name (2-4 words max) for a post titled: "' . $title . '". Reply with ONLY the category name.', 20 );
        return is_wp_error( $r ) ? 'Travel' : sanitize_text_field( trim( strip_tags( $r ) ) );
    }

    public function generate_tags( $title ) {
        $r = $this->call( 'Generate 3-5 SEO tags for: "' . $title . '". Reply ONLY with a comma-separated list.', 60 );
        if ( is_wp_error( $r ) ) { return array(); }
        return array_values( array_filter( array_map( 'trim', explode( ',', strip_tags( $r ) ) ) ) );
    }

    public function generate_meta( $title ) {
        $r = $this->call( 'Write an SEO meta description (150-160 chars) for: "' . $title . '". Reply ONLY with the meta description.', 80 );
        return is_wp_error( $r ) ? '' : sanitize_text_field( trim( strip_tags( $r ) ) );
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Private: Prompts
    // ─────────────────────────────────────────────────────────────────────────

    private function article_prompt( $title, $meta, $imgs ) {
        $img_hint = ! empty( $imgs ) ? 'Naturally reference these visual topics: ' . implode( ', ', $imgs ) . '.' : '';
        $w        = $this->words;
        $words_arr = explode( ' ', $title );
        $focus_kw  = implode( ' ', array_slice( $words_arr, 0, min( 4, count( $words_arr ) ) ) );

        return "You are a professional SEO travel blog writer. Write a {$w}-word HTML blog post optimised for Rank Math score 98/100.

Title: {$title}
Focus Keyword: {$focus_kw}
Context: {$meta}
{$img_hint}

=== STRICT SEO OUTPUT RULES — follow ALL of these or content will fail ===

FORMAT:
1. Output ONLY clean HTML. ZERO markdown, ZERO backticks, ZERO code fences.
2. Begin directly with the first <h2> tag. No <h1>, <html>, <head>, <body> tags.
3. Use ONLY: <h2> <h3> <p> <ul> <ol> <li> <strong> <em>

KEYWORD (most important for SEO):
4. Use the focus keyword \"{$focus_kw}\" in the FIRST sentence of the article.
5. Include \"{$focus_kw}\" inside at least 2 different <h2> or <h3> heading tags.
6. Use \"{$focus_kw}\" or natural variations 8-12 times throughout (1-2% density).
7. Wrap \"{$focus_kw}\" in <strong> tags at least 3 times.

STRUCTURE:
8. Write 5 to 6 <h2> sections. Each section has 1-2 <h3> sub-sections.
9. Each paragraph: 2-4 sentences maximum. Write short, clear sentences.
10. Spread image placeholders naturally: [IMAGE_1]  [IMAGE_2]  [IMAGE_3]
11. Do NOT add Table of Contents or FAQ — these are inserted automatically.

ENDING:
12. Final section must be: <h2>Final Thoughts on {$focus_kw}</h2>
13. End with a strong call-to-action paragraph encouraging readers to visit/explore.
14. Total word count MUST reach at least {$w} words.";
    }

    private function build_toc( $html ) {
        preg_match_all( '/<h2[^>]*>(.*?)<\/h2>/is', $html, $matches );
        if ( empty( $matches[1] ) ) { return ''; }
        $items = '';
        foreach ( $matches[1] as $h ) {
            $t     = strip_tags( $h );
            $slug  = sanitize_title( $t );
            $items .= '<li><a href="#' . esc_attr( $slug ) . '">' . esc_html( $t ) . '</a></li>' . "\n";
        }
        return '<div class="aiesg-toc"><p class="aiesg-toc-title"><strong>Table of Contents</strong></p><ol>' . $items . '</ol></div>' . "\n";
    }

    private function generate_faq( $title ) {
        $prompt = 'Write 3-5 FAQ questions and answers about: "' . $title . '". '
                . 'Output ONLY HTML — NO markdown. Use this format for each FAQ: '
                . '<div class="aiesg-faq"><h3>Question?</h3><p>Answer.</p></div>';
        $r = $this->call( $prompt, 700 );
        if ( is_wp_error( $r ) ) { return ''; }
        $r = $this->strip_code_fences( $r );
        return '<section class="aiesg-faq-section"><h2>Frequently Asked Questions</h2>' . "\n" . $r . "\n</section>\n";
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Private: API router
    // ─────────────────────────────────────────────────────────────────────────

    private function call( $prompt, $max_tokens = 2000 ) {
        if ( empty( $this->api_key ) ) {
            $names = array( 'gemini' => 'Gemini', 'openrouter' => 'OpenRouter', 'openai' => 'OpenAI' );
            $name  = isset( $names[ $this->provider ] ) ? $names[ $this->provider ] : $this->provider;
            return new WP_Error( 'no_key', $name . ' API key is not set. Go to Settings → AI Provider and add your key.' );
        }

        if ( 'gemini' === $this->provider )     { return $this->call_gemini( $prompt, $max_tokens ); }
        if ( 'openrouter' === $this->provider ) { return $this->call_openrouter( $prompt, $max_tokens ); }
        return $this->call_openai( $prompt, $max_tokens );
    }

    // ── Google Gemini /v1/ ────────────────────────────────────────────────────
    private function call_gemini( $prompt, $max_tokens ) {
        // IMPORTANT: use /v1/ NOT /v1beta/ — /v1beta/ gives "model not found" errors
        $url  = sprintf( self::GEMINI_URL, rawurlencode( $this->model ), $this->api_key );
        $body = wp_json_encode( array(
            'contents'         => array(
                array( 'parts' => array( array( 'text' => $prompt ) ) ),
            ),
            'generationConfig' => array(
                'maxOutputTokens' => $max_tokens,
                'temperature'     => 0.7,
            ),
        ) );

        $response = wp_remote_post( $url, array(
            'timeout' => 120,
            'headers' => array( 'Content-Type' => 'application/json' ),
            'body'    => $body,
        ) );

        if ( is_wp_error( $response ) ) { return $response; }

        $code = (int) wp_remote_retrieve_response_code( $response );
        $data = json_decode( wp_remote_retrieve_body( $response ), true );

        if ( 200 === $code ) {
            if ( isset( $data['candidates'][0]['content']['parts'][0]['text'] ) ) {
                return $data['candidates'][0]['content']['parts'][0]['text'];
            }
            // Safety block
            $reason = isset( $data['candidates'][0]['finishReason'] ) ? $data['candidates'][0]['finishReason'] : 'UNKNOWN';
            return new WP_Error( 'gemini_blocked', 'Gemini blocked response. Reason: ' . $reason );
        }

        $msg = isset( $data['error']['message'] ) ? $data['error']['message'] : 'HTTP ' . $code;
        // Common errors
        if ( 404 === $code ) {
            $msg = 'Model "' . $this->model . '" not found. Use gemini-1.5-flash.';
        } elseif ( 400 === $code && isset( $data['error']['status'] ) && 'INVALID_ARGUMENT' === $data['error']['status'] ) {
            $msg = 'Invalid request. Check model name. Use: gemini-1.5-flash';
        } elseif ( 403 === $code ) {
            $msg = 'API key invalid or missing permissions. Check your Gemini key.';
        } elseif ( 429 === $code ) {
            $msg = 'Rate limit reached. Retry in 60 seconds.';
        }

        return new WP_Error( 'gemini_error', $msg );
    }

    // ── OpenRouter (OpenAI-compatible) ────────────────────────────────────────
    private function call_openrouter( $prompt, $max_tokens ) {
        $body = wp_json_encode( array(
            'model'      => $this->model,
            'max_tokens' => $max_tokens,
            'messages'   => array(
                array( 'role' => 'user', 'content' => $prompt ),
            ),
        ) );

        $response = wp_remote_post( self::OPENROUTER_URL, array(
            'timeout' => 120,
            'headers' => array(
                'Authorization' => 'Bearer ' . $this->api_key,
                'Content-Type'  => 'application/json',
                'HTTP-Referer'  => get_site_url(),    // Required by OpenRouter
                'X-Title'       => get_bloginfo( 'name' ),
            ),
            'body' => $body,
        ) );

        if ( is_wp_error( $response ) ) { return $response; }

        $code = (int) wp_remote_retrieve_response_code( $response );
        $data = json_decode( wp_remote_retrieve_body( $response ), true );

        if ( 200 === $code ) {
            $text = isset( $data['choices'][0]['message']['content'] ) ? $data['choices'][0]['message']['content'] : '';
            if ( ! empty( $text ) ) { return $text; }
            return new WP_Error( 'openrouter_empty', 'OpenRouter returned empty content.' );
        }

        $msg = isset( $data['error']['message'] ) ? $data['error']['message'] : 'HTTP ' . $code;
        if ( 401 === $code ) { $msg = 'OpenRouter API key invalid.'; }
        if ( 402 === $code ) { $msg = 'OpenRouter: Insufficient credits. Use a free model (:free suffix).'; }
        if ( 429 === $code ) { $msg = 'OpenRouter rate limit. Retry in 60 seconds.'; }

        return new WP_Error( 'openrouter_error', $msg );
    }

    // ── OpenAI ────────────────────────────────────────────────────────────────
    private function call_openai( $prompt, $max_tokens ) {
        $body = wp_json_encode( array(
            'model'      => $this->model,
            'max_tokens' => $max_tokens,
            'messages'   => array(
                array( 'role' => 'user', 'content' => $prompt ),
            ),
        ) );

        $response = wp_remote_post( self::OPENAI_URL, array(
            'timeout' => 120,
            'headers' => array(
                'Authorization' => 'Bearer ' . $this->api_key,
                'Content-Type'  => 'application/json',
            ),
            'body' => $body,
        ) );

        if ( is_wp_error( $response ) ) { return $response; }

        $code = (int) wp_remote_retrieve_response_code( $response );
        $data = json_decode( wp_remote_retrieve_body( $response ), true );

        if ( 200 === $code ) {
            return isset( $data['choices'][0]['message']['content'] ) ? $data['choices'][0]['message']['content'] : '';
        }

        $msg = isset( $data['error']['message'] ) ? $data['error']['message'] : 'HTTP ' . $code;
        if ( 401 === $code ) { $msg = 'OpenAI API key invalid.'; }
        if ( 429 === $code ) { $msg = 'OpenAI quota exceeded.'; }

        return new WP_Error( 'openai_error', $msg );
    }

    // ── Strip markdown code fences Gemini/others sometimes add ───────────────
    private function strip_code_fences( $text ) {
        $text = preg_replace( '/^```(?:html|xml)?\s*/i', '', trim( $text ) );
        $text = preg_replace( '/\s*```\s*$/i', '', $text );
        return trim( $text );
    }
}
