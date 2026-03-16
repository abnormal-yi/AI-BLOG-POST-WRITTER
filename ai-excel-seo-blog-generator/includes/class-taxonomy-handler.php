<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

class AIESG_Taxonomy_Handler {

    private $ai;

    public function __construct() {
        $this->ai = new AIESG_AI_Generator();
    }

    /**
     * Resolve or create a category, returning its term ID.
     */
    public function resolve_category( $category_name, $post_title ) {
        if ( empty( trim( $category_name ) ) ) {
            $category_name = $this->ai->generate_category( $post_title );
        }

        $category_name = sanitize_text_field( trim( $category_name ) );
        $term          = get_term_by( 'name', $category_name, 'category' );

        if ( $term instanceof WP_Term ) {
            return $term->term_id;
        }

        $result = wp_insert_term( $category_name, 'category' );
        if ( is_wp_error( $result ) ) {
            AIESG_Logger::log( 'Category error: ' . $result->get_error_message(), AIESG_Logger::WARNING );
            return (int) get_option( 'default_category', 1 );
        }

        return (int) $result['term_id'];
    }

    /**
     * Resolve tags from CSV string, top up with AI if fewer than 3.
     * Returns array of tag term IDs.
     */
    public function resolve_tags( $tags_string, $post_title ) {
        $names = array_filter( array_map( 'trim', explode( ',', $tags_string ) ) );

        if ( count( $names ) < 3 ) {
            $ai_tags = $this->ai->generate_tags( $post_title );
            $names   = array_unique( array_merge( $names, $ai_tags ) );
        }

        $names = array_slice( $names, 0, 5 );
        $ids   = array();

        foreach ( $names as $name ) {
            $name = sanitize_text_field( $name );
            if ( empty( $name ) ) {
                continue;
            }

            $term = get_term_by( 'name', $name, 'post_tag' );
            if ( $term instanceof WP_Term ) {
                $ids[] = $term->term_id;
                continue;
            }

            $result = wp_insert_term( $name, 'post_tag' );
            if ( ! is_wp_error( $result ) ) {
                $ids[] = (int) $result['term_id'];
            }
        }

        return $ids;
    }
}
