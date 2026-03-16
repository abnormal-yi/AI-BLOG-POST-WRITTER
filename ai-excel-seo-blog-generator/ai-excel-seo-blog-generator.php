<?php
/**
 * Plugin Name:       AI Excel SEO Blog Generator
 * Plugin URI:        https://SafariSeoExprets.com
 * Description:       Generate up to 3000 SEO-optimised posts from CSV/Excel. AI content, auto images, internal linking, Rank Math SEO, daily scheduling.
 * Version:           2.1.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Yichang
 * License:           GPL v2 or later
 * Text Domain:       ai-excel-seo
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Constants
define( 'AIESG_VERSION',    '2.1.0' );
define( 'AIESG_DIR',        plugin_dir_path( __FILE__ ) );
define( 'AIESG_URL',        plugin_dir_url( __FILE__ ) );
define( 'AIESG_OPT',        'aiesg_settings' );
define( 'AIESG_QUEUE',      'aiesg_queue' );
define( 'AIESG_LOG',        'aiesg_log' );
define( 'AIESG_CRON',       'aiesg_daily_cron' );

// Load all classes
require_once AIESG_DIR . 'includes/class-settings.php';
require_once AIESG_DIR . 'includes/class-logger.php';
require_once AIESG_DIR . 'includes/class-csv-parser.php';
require_once AIESG_DIR . 'includes/class-ai-generator.php';
require_once AIESG_DIR . 'includes/class-image-handler.php';
require_once AIESG_DIR . 'includes/class-internal-linker.php';
require_once AIESG_DIR . 'includes/class-taxonomy-handler.php';
require_once AIESG_DIR . 'includes/class-seo-enhancer.php';
require_once AIESG_DIR . 'includes/class-scheduler.php';
require_once AIESG_DIR . 'admin/class-admin-page.php';

// Activation / Deactivation
register_activation_hook( __FILE__, 'aiesg_activate' );
register_deactivation_hook( __FILE__, 'aiesg_deactivate' );

function aiesg_activate() {
    AIESG_Settings::set_defaults();
    AIESG_Scheduler::register_cron();
}

function aiesg_deactivate() {
    AIESG_Scheduler::remove_cron();
}

// Reschedule cron whenever settings are saved (time may have changed)
add_action( 'update_option_' . AIESG_OPT, 'aiesg_reschedule_cron' );
function aiesg_reschedule_cron() {
    AIESG_Scheduler::register_cron();
}

// Boot
add_action( 'plugins_loaded', 'aiesg_boot' );
function aiesg_boot() {
    if ( is_admin() ) {
        new AIESG_Admin_Page();
    }
    add_action( AIESG_CRON, array( 'AIESG_Scheduler', 'process_daily_batch' ) );
    // Ensure cron is always registered
    if ( ! wp_next_scheduled( AIESG_CRON ) ) {
        AIESG_Scheduler::register_cron();
    }
}
