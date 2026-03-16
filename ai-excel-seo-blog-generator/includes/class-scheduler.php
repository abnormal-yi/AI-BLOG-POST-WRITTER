<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Scheduler
 *
 * Admin sets:
 *   - publish_hour   (0-23)  e.g. 8  = 8:00 AM
 *   - publish_minute (0,15,30,45)
 *   - daily_limit    how many posts per day
 *   - post_status    'future' | 'publish' | 'draft'
 *
 * When a batch runs:
 *   - Takes up to daily_limit queued items
 *   - Generates content via AI
 *   - Sets post_date = today/tomorrow at the chosen time
 *   - If post_status = 'future'  → post is scheduled
 *   - If post_status = 'publish' → post goes live immediately
 *   - If post_status = 'draft'   → saved as draft
 *
 * WP-Cron fires AIESG_CRON once per day at the configured time.
 */
class AIESG_Scheduler {

    const QUEUED     = 'queued';
    const PROCESSING = 'processing';
    const DONE       = 'done';
    const FAILED     = 'failed';

    // ── Cron registration ─────────────────────────────────────────────────────

    /**
     * Register (or reschedule) the daily WP-Cron event at the admin-chosen time.
     * Call this on: activation, settings save, and plugins_loaded.
     */
    public static function register_cron() {
        $next = self::next_cron_timestamp();

        $existing = wp_next_scheduled( AIESG_CRON );

        // If already scheduled within 60 s of the target → leave it
        if ( $existing && abs( $existing - $next ) < 60 ) {
            return;
        }

        // Remove old event and schedule fresh
        wp_clear_scheduled_hook( AIESG_CRON );
        wp_schedule_event( $next, 'daily', AIESG_CRON );

        AIESG_Logger::log(
            'Cron scheduled: daily at ' . self::publish_time_label() . ' (next run: ' . date( 'Y-m-d H:i', $next ) . ' site time)',
            AIESG_Logger::INFO
        );
    }

    public static function remove_cron() {
        wp_clear_scheduled_hook( AIESG_CRON );
    }

    /**
     * Calculate the next Unix timestamp for the admin-chosen publish time.
     * Uses WordPress site timezone.
     */
    public static function next_cron_timestamp() {
        $hour   = (int) AIESG_Settings::get( 'publish_hour',   8 );
        $minute = (int) AIESG_Settings::get( 'publish_minute', 0 );
        $tz     = wp_timezone();

        $now  = new DateTime( 'now', $tz );
        $next = new DateTime( 'today', $tz );
        $next->setTime( $hour, $minute, 0 );

        // If today's time has already passed → schedule for tomorrow
        if ( $next <= $now ) {
            $next->modify( '+1 day' );
        }

        return $next->getTimestamp();
    }

    /** Human-readable publish time label e.g. "08:00" */
    public static function publish_time_label() {
        $h = (int) AIESG_Settings::get( 'publish_hour',   8 );
        $m = (int) AIESG_Settings::get( 'publish_minute', 0 );
        return sprintf( '%02d:%02d', $h, $m );
    }

    // ── Queue management ──────────────────────────────────────────────────────

    public static function enqueue( $rows ) {
        $queue = self::get_queue();
        $added = 0;
        $now   = time();

        foreach ( $rows as $row ) {
            // Skip duplicates (case-insensitive title match)
            $dupe = false;
            foreach ( $queue as $q ) {
                if ( strtolower( $q['row']['title'] ) === strtolower( $row['title'] ) ) {
                    $dupe = true;
                    break;
                }
            }
            if ( $dupe ) { continue; }

            $queue[] = array(
                'row'     => $row,
                'status'  => self::QUEUED,
                'post_id' => 0,
                'added'   => $now,
                'log'     => '',
            );
            $added++;
        }

        self::save_queue( $queue );
        AIESG_Logger::log( "Queued {$added} posts. Total in queue: " . count( $queue ), AIESG_Logger::INFO );
        return $added;
    }

    // ── Daily batch processor (called by WP-Cron or manual "Run Now") ─────────

    public static function process_daily_batch() {
        $limit  = (int) AIESG_Settings::get( 'daily_limit', 10 );
        $queue  = self::get_queue();

        // Collect queued items
        $queued_keys = array();
        foreach ( $queue as $idx => $item ) {
            if ( self::QUEUED === $item['status'] ) {
                $queued_keys[] = $idx;
            }
        }

        if ( empty( $queued_keys ) ) {
            AIESG_Logger::log( 'Batch skipped: queue is empty.', AIESG_Logger::INFO );
            return;
        }

        $batch   = array_slice( $queued_keys, 0, $limit );
        $success = 0;
        $failed  = 0;
        $time_label = self::publish_time_label();

        AIESG_Logger::log( 'Batch started: ' . count( $batch ) . ' posts. Publish time: ' . $time_label, AIESG_Logger::INFO );

        foreach ( $batch as $idx ) {
            // Mark as processing
            $queue[ $idx ]['status'] = self::PROCESSING;
            self::save_queue( $queue );

            $result = self::process_single( $queue[ $idx ]['row'] );

            if ( is_wp_error( $result ) ) {
                $queue[ $idx ]['status'] = self::FAILED;
                $queue[ $idx ]['log']    = $result->get_error_message();
                $failed++;
                AIESG_Logger::log(
                    'FAILED: ' . $result->get_error_message(),
                    AIESG_Logger::ERROR,
                    array( 'title' => $queue[ $idx ]['row']['title'] )
                );
            } else {
                $queue[ $idx ]['status']  = self::DONE;
                $queue[ $idx ]['post_id'] = $result;
                $success++;

                $post_date  = get_post_field( 'post_date', $result );
                $post_status = get_post_status( $result );
                AIESG_Logger::log(
                    'DONE post #' . $result . ' [' . $post_status . ' @ ' . $post_date . ']: ' . $queue[ $idx ]['row']['title'],
                    AIESG_Logger::SUCCESS
                );
            }

            self::save_queue( $queue );
        }

        // Count remaining
        $remaining = 0;
        foreach ( self::get_queue() as $item ) {
            if ( self::QUEUED === $item['status'] ) { $remaining++; }
        }

        AIESG_Logger::log(
            "Batch done. ✅ {$success} success, ❌ {$failed} failed. " .
            ( $remaining > 0 ? "⏳ {$remaining} remaining in queue." : '🎉 Queue is now empty.' ),
            AIESG_Logger::SUCCESS
        );
    }

    // ── Single post processor ─────────────────────────────────────────────────

    public static function process_single( $row ) {
        // 1. Generate AI content
        $ai      = new AIESG_AI_Generator();
        $article = $ai->generate_article( $row );

        // 2. Categories & tags
        $tax    = new AIESG_Taxonomy_Handler();
        $cat_id = $tax->resolve_category( $row['category'], $row['title'] );
        $tag_ids= $tax->resolve_tags( $row['tags'], $row['title'] );

        // 3. Assemble full content (TOC + body + FAQ)
        $content = '';
        if ( ! empty( $article['toc'] ) )  { $content .= $article['toc'] . "\n"; }
        $content .= $article['content'] . "\n";
        if ( ! empty( $article['faq'] ) )  { $content .= $article['faq'] . "\n"; }

        // 4. Determine publish datetime using admin-set time
        $post_date = self::calculate_post_date();

        // 5. Create post as draft first (need ID for media)
        $post_id = wp_insert_post( array(
            'post_title'    => sanitize_text_field( $row['title'] ),
            'post_content'  => $content,
            'post_status'   => 'draft',
            'post_author'   => (int) AIESG_Settings::get( 'author_id', 1 ),
            'post_category' => array( $cat_id ),
            'tags_input'    => $tag_ids,
        ), true );

        if ( is_wp_error( $post_id ) ) { return $post_id; }

        // 6. Download & inject images
        $imgs    = array_values( array_filter( array(
            $row['image_prompt_1'],
            $row['image_prompt_2'],
            $row['image_prompt_3'],
        ) ) );
        $handler = new AIESG_Image_Handler();
        $img_res = $handler->inject_images( $content, $imgs, $post_id );
        $content = $img_res['content'];

        if ( $img_res['featured_id'] > 0 ) {
            set_post_thumbnail( $post_id, $img_res['featured_id'] );
        }

        // 7. Internal links
        $linker  = new AIESG_Internal_Linker();
        $lnk_res = $linker->inject( $content, $post_id );
        $content = $lnk_res['content'];

        // 8. Determine final status
        $desired_status = AIESG_Settings::get( 'post_status', 'future' );
        $is_future      = strtotime( $post_date ) > time();

        if ( 'future' === $desired_status && ! $is_future ) {
            // Date is in the past → publish immediately
            $desired_status = 'publish';
        }

        // 9. Update post with final content, date, status
        wp_update_post( array(
            'ID'            => $post_id,
            'post_content'  => $content,
            'post_status'   => $desired_status,
            'post_date'     => $post_date,
            'post_date_gmt' => get_gmt_from_date( $post_date ),
        ) );

        // 10. SEO meta
        $seo = new AIESG_SEO_Enhancer();
        $seo->set_meta(
            $post_id,
            $row['title'],
            $row['seo_title'] ? $row['seo_title'] : $row['title'],
            $article['meta_description']
        );

        // 11. Enhance content for Rank Math 98/100
        //     - keyword in first paragraph
        //     - keyword in headings
        //     - external dofollow links
        //     - fix image alt texts
        $content = $seo->enhance_content( $post_id, $row['title'], $content );

        // Save enhanced content
        wp_update_post( array(
            'ID'           => $post_id,
            'post_content' => $content,
        ) );

        update_post_meta( $post_id, '_aiesg_generated',    '1' );
        update_post_meta( $post_id, '_aiesg_links_added',  $lnk_res['added'] );
        update_post_meta( $post_id, '_aiesg_provider',     AIESG_Settings::get( 'ai_provider', 'gemini' ) );

        return $post_id;
    }

    // ── Date/time helpers ─────────────────────────────────────────────────────

    /**
     * Calculate the exact publish datetime for a new post.
     *
     * Rules:
     *  - Use the admin-set publish_hour:publish_minute
     *  - Spread posts across days: once a day has reached daily_limit, move to next day
     *  - Start from today if today's publish time hasn't passed yet, otherwise tomorrow
     */
    public static function calculate_post_date() {
        $limit  = (int) AIESG_Settings::get( 'daily_limit', 10 );
        $hour   = (int) AIESG_Settings::get( 'publish_hour',   8 );
        $minute = (int) AIESG_Settings::get( 'publish_minute', 0 );
        $tz     = wp_timezone();
        $queue  = self::get_queue();

        // Count how many posts are already assigned per day
        $day_counts = array();
        foreach ( $queue as $item ) {
            if ( in_array( $item['status'], array( self::DONE, self::PROCESSING ), true ) && $item['post_id'] > 0 ) {
                $p = get_post( $item['post_id'] );
                if ( $p && $p->post_date ) {
                    $day_key = substr( $p->post_date, 0, 10 ); // 'YYYY-MM-DD'
                    $day_counts[ $day_key ] = isset( $day_counts[ $day_key ] ) ? $day_counts[ $day_key ] + 1 : 1;
                }
            }
        }

        // Start from today if publish time hasn't passed, else tomorrow
        $now     = new DateTime( 'now', $tz );
        $attempt = new DateTime( 'today', $tz );
        $attempt->setTime( $hour, $minute, 0 );
        if ( $attempt <= $now ) {
            $attempt->modify( '+1 day' );
        }

        // Find first day with available slot
        for ( $i = 0; $i < 365; $i++ ) {
            $key = $attempt->format( 'Y-m-d' );
            $cnt = isset( $day_counts[ $key ] ) ? $day_counts[ $key ] : 0;
            if ( $cnt < $limit ) {
                // Add small offset per slot so same-day posts don't all go at same second
                $offset_minutes = $cnt * 2; // +2 min per post on same day
                $attempt->setTime( $hour, $minute + $offset_minutes, 0 );
                return $attempt->format( 'Y-m-d H:i:s' );
            }
            $attempt->modify( '+1 day' );
            $attempt->setTime( $hour, $minute, 0 );
        }

        // Fallback: tomorrow
        $fb = new DateTime( 'tomorrow', $tz );
        $fb->setTime( $hour, $minute, 0 );
        return $fb->format( 'Y-m-d H:i:s' );
    }

    // ── Queue helpers ─────────────────────────────────────────────────────────

    public static function get_queue() {
        return (array) get_option( AIESG_QUEUE, array() );
    }

    private static function save_queue( $queue ) {
        update_option( AIESG_QUEUE, $queue, false );
    }

    public static function stats() {
        $queue  = self::get_queue();
        $counts = array(
            'total'      => count( $queue ),
            'queued'     => 0,
            'processing' => 0,
            'done'       => 0,
            'failed'     => 0,
        );
        foreach ( $queue as $item ) {
            $s = $item['status'];
            if ( isset( $counts[ $s ] ) ) { $counts[ $s ]++; }
        }
        return $counts;
    }

    public static function clear_queue() {
        update_option( AIESG_QUEUE, array(), false );
        AIESG_Logger::log( 'Queue cleared.', AIESG_Logger::INFO );
    }

    public static function retry_failed() {
        $queue   = self::get_queue();
        $retried = 0;
        foreach ( $queue as &$item ) {
            if ( self::FAILED === $item['status'] ) {
                $item['status'] = self::QUEUED;
                $item['log']    = '';
                $retried++;
            }
        }
        unset( $item );
        self::save_queue( $queue );
        return $retried;
    }
}
