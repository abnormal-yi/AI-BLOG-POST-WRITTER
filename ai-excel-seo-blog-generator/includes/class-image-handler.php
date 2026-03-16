<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

class AIESG_Image_Handler {

    private $source;
    private $pexels_key;

    public function __construct() {
        $this->source     = AIESG_Settings::get( 'image_source', 'pexels' );
        $this->pexels_key = AIESG_Settings::get( 'pexels_api_key', '' );
    }

    /**
     * Download image for a prompt, attach to post, return attachment ID.
     * Returns int (attachment ID) or WP_Error.
     */
    public function get_image( $prompt, $post_id, $alt_text = '' ) {
        if ( empty( $prompt ) ) {
            return new WP_Error( 'empty_prompt', 'Image prompt is empty.' );
        }

        if ( 'pexels' === $this->source ) {
            $url = $this->pexels_url( $prompt );
        } else {
            $url = $this->unsplash_url( $prompt );
        }

        if ( is_wp_error( $url ) ) {
            return $url;
        }

        return $this->sideload( $url, $post_id, $alt_text ? $alt_text : $prompt );
    }

    /**
     * Replace [IMAGE_1][IMAGE_2][IMAGE_3] placeholders with <figure> elements.
     * Returns array( 'content', 'featured_id', 'ids' )
     */
    public function inject_images( $content, $prompts, $post_id ) {
        $ids         = array();
        $featured_id = 0;

        foreach ( $prompts as $idx => $prompt ) {
            $num    = $idx + 1;
            $alt    = sanitize_text_field( $prompt );
            $att_id = $this->get_image( $prompt, $post_id, $alt );

            if ( is_wp_error( $att_id ) ) {
                AIESG_Logger::log(
                    'Image ' . $num . ' failed: ' . $att_id->get_error_message(),
                    AIESG_Logger::WARNING,
                    array( 'post_id' => $post_id )
                );
                $content = str_replace( '[IMAGE_' . $num . ']', '', $content );
                continue;
            }

            $ids[] = $att_id;
            if ( 0 === $featured_id ) {
                $featured_id = $att_id;
            }

            $img_tag = wp_get_attachment_image( $att_id, 'large', false, array(
                'alt'   => esc_attr( $alt ),
                'class' => 'aiesg-img',
            ) );

            $figure  = '<figure class="aiesg-figure">' . $img_tag
                     . '<figcaption>' . esc_html( ucfirst( $prompt ) ) . '</figcaption></figure>';

            $content = str_replace( '[IMAGE_' . $num . ']', $figure, $content );
        }

        // Remove any leftover placeholders
        $content = preg_replace( '/\[IMAGE_[0-9]+\]/', '', $content );

        return array(
            'content'     => $content,
            'featured_id' => $featured_id,
            'ids'         => $ids,
        );
    }

    // ── Private ───────────────────────────────────────────────────────────────

    private function pexels_url( $prompt ) {
        if ( empty( $this->pexels_key ) ) {
            return new WP_Error( 'no_pexels', 'Pexels API key is not set.' );
        }

        $api_url = 'https://api.pexels.com/v1/search?' . http_build_query( array(
            'query'    => $prompt,
            'per_page' => 1,
        ) );

        $response = wp_remote_get( $api_url, array(
            'timeout' => 30,
            'headers' => array( 'Authorization' => $this->pexels_key ),
        ) );

        if ( is_wp_error( $response ) ) {
            return $response;
        }

        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( empty( $data['photos'][0]['src']['large2x'] ) ) {
            return new WP_Error( 'pexels_empty', 'No Pexels result for: ' . $prompt );
        }

        return $data['photos'][0]['src']['large2x'];
    }

    private function unsplash_url( $prompt ) {
        return 'https://source.unsplash.com/1600x900/?' . urlencode( $prompt );
    }

    private function sideload( $url, $post_id, $alt_text ) {
        if ( ! function_exists( 'media_sideload_image' ) ) {
            require_once ABSPATH . 'wp-admin/includes/media.php';
            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/image.php';
        }

        $att_id = media_sideload_image( $url, $post_id, $alt_text, 'id' );
        if ( is_wp_error( $att_id ) ) {
            return $att_id;
        }

        update_post_meta( (int) $att_id, '_wp_attachment_image_alt', sanitize_text_field( $alt_text ) );
        return (int) $att_id;
    }
}
