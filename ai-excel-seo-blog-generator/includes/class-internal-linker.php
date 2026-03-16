<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

class AIESG_Internal_Linker {

    private static $index = null;
    private $max_links;

    public function __construct() {
        $this->max_links = (int) AIESG_Settings::get( 'max_links', 5 );
    }

    /**
     * Inject internal links into $content, skipping the current post.
     * Returns array( 'content' => string, 'added' => int )
     */
    public function inject( $content, $post_id ) {
        if ( ! AIESG_Settings::get( 'internal_links', 1 ) ) {
            return array( 'content' => $content, 'added' => 0 );
        }

        $candidates = $this->get_index( $post_id );
        if ( empty( $candidates ) ) {
            return array( 'content' => $content, 'added' => 0 );
        }

        $added     = 0;
        $used_urls = array();

        foreach ( $candidates as $item ) {
            if ( $added >= $this->max_links ) {
                break;
            }

            $url     = $item['url'];
            $anchor  = $item['anchor'];
            $keyword = $item['keyword'];

            if ( in_array( $url, $used_urls, true ) ) {
                continue;
            }
            if ( mb_strlen( $keyword ) < 3 ) {
                continue;
            }

            $stripped = preg_replace( '/<a\s[^>]*>.*?<\/a>/is', '', $content );
            if ( false === stripos( $stripped, $keyword ) ) {
                continue;
            }

            $new = $this->replace_first( $keyword, $url, $anchor, $content );
            if ( $new !== $content ) {
                $content     = $new;
                $used_urls[] = $url;
                $added++;
            }
        }

        return array( 'content' => $content, 'added' => $added );
    }

    /**
     * Re-process all published posts to refresh internal links.
     */
    public function refresh_all() {
        $post_ids = get_posts( array(
            'post_type'      => 'post',
            'post_status'    => array( 'publish', 'future' ),
            'posts_per_page' => -1,
            'fields'         => 'ids',
        ) );

        $updated = 0;
        $skipped = 0;

        foreach ( $post_ids as $pid ) {
            self::$index = null;
            $post        = get_post( $pid );
            if ( ! $post ) {
                continue;
            }

            $result = $this->inject( $post->post_content, $pid );
            if ( $result['added'] > 0 ) {
                wp_update_post( array( 'ID' => $pid, 'post_content' => $result['content'] ) );
                $updated++;
            } else {
                $skipped++;
            }
        }

        AIESG_Logger::log( "Links refreshed: {$updated} updated, {$skipped} skipped.", AIESG_Logger::SUCCESS );
        return array( 'updated' => $updated, 'skipped' => $skipped );
    }

    // ── Private ───────────────────────────────────────────────────────────────

    private function get_index( $exclude_id ) {
        if ( null === self::$index ) {
            self::$index = array();
            $posts = get_posts( array(
                'post_type'      => 'post',
                'post_status'    => array( 'publish', 'future' ),
                'posts_per_page' => 500,
                'orderby'        => 'date',
                'order'          => 'DESC',
            ) );

            foreach ( $posts as $p ) {
                $keyword = $this->extract_keyword( $p->post_title );
                if ( empty( $keyword ) ) {
                    continue;
                }
                self::$index[] = array(
                    'post_id' => $p->ID,
                    'url'     => get_permalink( $p->ID ),
                    'anchor'  => $p->post_title,
                    'keyword' => $keyword,
                );
            }
        }

        $result = array();
        foreach ( self::$index as $item ) {
            if ( $item['post_id'] !== $exclude_id ) {
                $result[] = $item;
            }
        }
        return $result;
    }

    private function extract_keyword( $title ) {
        static $stop = array( 'a','an','the','in','on','at','to','for','of','and','or','but',
                              'with','best','top','how','why','what','guide','tips','is','are' );

        $words    = preg_split( '/\s+/', strtolower( $title ) );
        $filtered = array();
        foreach ( $words as $w ) {
            if ( ! in_array( $w, $stop, true ) && mb_strlen( $w ) > 2 ) {
                $filtered[] = $w;
            }
        }

        if ( empty( $filtered ) ) {
            return '';
        }

        return implode( ' ', array_slice( $filtered, 0, 3 ) );
    }

    private function replace_first( $keyword, $url, $anchor, $content ) {
        $escaped = preg_quote( $keyword, '/' );
        $pattern = '/(<p[^>]*>(?:(?!<a[\s>]).)*?)(' . $escaped . ')((?:(?!<\/p>).)*?<\/p>)/is';
        $done    = false;

        $new = preg_replace_callback(
            $pattern,
            function ( $m ) use ( $url, $anchor, &$done ) {
                if ( $done ) {
                    return $m[0];
                }
                $done = true;
                $link = '<a href="' . esc_url( $url ) . '" title="' . esc_attr( $anchor ) . '">'
                      . esc_html( $m[2] ) . '</a>';
                return $m[1] . $link . $m[3];
            },
            $content,
            1
        );

        return $new !== null ? $new : $content;
    }
}
