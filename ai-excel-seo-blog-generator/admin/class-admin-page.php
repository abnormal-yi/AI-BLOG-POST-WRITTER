<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

class AIESG_Admin_Page {

    const SLUG  = 'ai-excel-seo';
    const NONCE = 'aiesg_nonce';

    public function __construct() {
        add_action( 'admin_menu',            array( $this, 'register_menu' ) );
        add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
        // AJAX
        add_action( 'wp_ajax_aiesg_run_batch',     array( $this, 'ajax_run_batch' ) );
        add_action( 'wp_ajax_aiesg_retry_failed',  array( $this, 'ajax_retry_failed' ) );
        add_action( 'wp_ajax_aiesg_clear_queue',   array( $this, 'ajax_clear_queue' ) );
        add_action( 'wp_ajax_aiesg_refresh_links', array( $this, 'ajax_refresh_links' ) );
        add_action( 'wp_ajax_aiesg_clear_log',     array( $this, 'ajax_clear_log' ) );
        add_action( 'wp_ajax_aiesg_get_stats',       array( $this, 'ajax_get_stats' ) );
        add_action( 'wp_ajax_aiesg_regenerate_post', array( $this, 'ajax_regenerate_post' ) );
        add_action( 'wp_ajax_aiesg_test_api',        array( $this, 'ajax_test_api' ) );
        add_action( 'wp_ajax_aiesg_delete_post',     array( $this, 'ajax_delete_post' ) );
        // Sample CSV download (non-AJAX admin action)
        add_action( 'admin_init', array( $this, 'maybe_download_sample' ) );
    }

    // ── Menu ─────────────────────────────────────────────────────────────────

    public function register_menu() {
        add_menu_page(
            'AI SEO Blog Generator',
            'AI SEO Generator',
            'manage_options',
            self::SLUG,
            array( $this, 'render_page' ),
            'dashicons-database-import',
            30
        );
    }

    // ── Assets ────────────────────────────────────────────────────────────────

    public function enqueue_assets( $hook ) {
        if ( false === strpos( $hook, self::SLUG ) ) {
            return;
        }
        wp_enqueue_style( 'aiesg-css', AIESG_URL . 'assets/css/admin.css', array(), AIESG_VERSION );
        wp_enqueue_script( 'aiesg-js', AIESG_URL . 'assets/js/admin.js', array( 'jquery' ), AIESG_VERSION, true );
        wp_localize_script( 'aiesg-js', 'aiesgData', array(
            'nonce'   => wp_create_nonce( self::NONCE ),
            'ajaxurl' => admin_url( 'admin-ajax.php' ),
            'strings' => array(
                'processing'    => 'Processing…',
                'done'          => 'Done!',
                'confirm_clear' => 'Clear the entire queue? This cannot be undone.',
                'confirm_links' => 'Refresh internal links on all posts? This may take time.',
            ),
        ) );
    }

    // ── Sample CSV download ───────────────────────────────────────────────────

    public function maybe_download_sample() {
        if ( ! isset( $_GET['page'], $_GET['aiesg_sample'] ) ) {
            return;
        }
        if ( $_GET['page'] !== self::SLUG ) {
            return;
        }
        if ( ! check_admin_referer( 'aiesg_sample_csv' ) ) {
            return;
        }
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        $csv  = "title,seo_title,meta_description,image_prompt_1,image_prompt_2,image_prompt_3,category,tags\n";
        $csv .= "Serengeti Safari Guide for First Time Visitors,Serengeti Safari Guide,Complete guide for first-time visitors to Serengeti,Serengeti wildlife safari,Serengeti sunset elephants,Safari jeep Serengeti,Safari Guides,\"Serengeti,Safari,Wildlife\"\n";
        $csv .= "Kilimanjaro Climbing Tips for Beginners,Kilimanjaro Climbing Tips,Essential tips for safely climbing Kilimanjaro,Kilimanjaro summit view,Mountain climbers Kilimanjaro,Hiking group Kilimanjaro,Kilimanjaro Trekking,\"Kilimanjaro,Trekking,Hiking\"\n";
        $csv .= "Best Zanzibar Beaches to Visit,Best Zanzibar Beaches,Discover the most beautiful beaches in Zanzibar,Zanzibar beach sunset,Turquoise water Zanzibar,Palm trees Zanzibar,Zanzibar Travel,\"Zanzibar,Beaches,Travel\"\n";
        $csv .= "Ngorongoro Crater Wildlife Safari,Ngorongoro Wildlife Safari,Experience wildlife in Ngorongoro Crater,Lions Ngorongoro Crater,Wildebeest Ngorongoro,Crater panoramic view,Safari Guides,\"Ngorongoro,Wildlife,Safari\"\n";
        $csv .= "Tanzania Safari Packing Checklist,Tanzania Packing Checklist,What to pack for a Tanzania safari adventure,Safari backpack items,Safari clothing essentials,Safari gear checklist,Travel Tips,\"Tanzania,Safari,Packing\"\n";

        header( 'Content-Type: text/csv; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename="aiesg-sample.csv"' );
        header( 'Pragma: no-cache' );
        echo $csv;
        exit;
    }

    // ── Main page ─────────────────────────────────────────────────────────────

    public function render_page() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'Unauthorised.' );
        }

        // Handle POST with redirect-after-post pattern
        if ( 'POST' === $_SERVER['REQUEST_METHOD'] ) {

            if ( isset( $_POST['aiesg_save_settings'] ) ) {
                $this->handle_save_settings();
                $this->set_flash( 'success', '✅ Settings saved successfully.' );
                wp_safe_redirect( $this->tab_url( 'settings' ) );
                exit;
            }

            if ( isset( $_POST['aiesg_upload'] ) ) {
                $notice = $this->handle_upload();
                $this->set_flash( $notice['type'], $notice['msg'] );
                wp_safe_redirect( $this->tab_url( 'upload' ) );
                exit;
            }
        }

        $tab   = sanitize_key( isset( $_GET['tab'] ) ? $_GET['tab'] : 'upload' );
        $stats = AIESG_Scheduler::stats();
        $flash = $this->get_flash();

        ?>
        <div class="wrap aiesg-wrap">

            <!-- Header -->
            <div class="aiesg-header">
                <h1 class="aiesg-logo">
                    <span>⚡</span> AI Excel SEO Blog Generator
                    <span class="aiesg-ver">v<?php echo esc_html( AIESG_VERSION ); ?></span>
                </h1>
                <div class="aiesg-stats-bar">
                    <?php $this->stat_card( '📦', $stats['total'],      'Total' ); ?>
                    <?php $this->stat_card( '⏳', $stats['queued'],     'In Queue' ); ?>
                    <?php $this->stat_card( '✅', $stats['done'],       'Published' ); ?>
                    <?php $this->stat_card( '❌', $stats['failed'],     'Failed' ); ?>
                </div>
            </div>

            <!-- Tabs -->
            <nav class="aiesg-tabs">
                <?php $this->tab_link( 'upload',    '📂 Upload File',    $tab ); ?>
                <?php $this->tab_link( 'dashboard', '📊 Dashboard',      $tab ); ?>
                <?php $this->tab_link( 'queue',     '📋 Post Queue',     $tab ); ?>
                <?php $this->tab_link( 'settings',  '⚙️ Settings',       $tab ); ?>
            </nav>

            <!-- Flash notice -->
            <?php if ( $flash ) : ?>
                <div class="aiesg-flash aiesg-flash--<?php echo esc_attr( $flash['type'] ); ?>">
                    <?php echo wp_kses_post( $flash['msg'] ); ?>
                </div>
            <?php endif; ?>

            <!-- Tab content -->
            <div class="aiesg-content">
                <?php
                if ( 'dashboard' === $tab ) {
                    $this->tab_dashboard();
                } elseif ( 'queue' === $tab ) {
                    $this->tab_queue();
                } elseif ( 'settings' === $tab ) {
                    $this->tab_settings();
                } else {
                    $this->tab_upload();
                }
                ?>
            </div>

        </div>
        <?php
    }

    // ── Tab: Upload ───────────────────────────────────────────────────────────

    private function tab_upload() {
        $sample_url = wp_nonce_url(
            add_query_arg( array( 'page' => self::SLUG, 'tab' => 'upload', 'aiesg_sample' => '1' ), admin_url( 'admin.php' ) ),
            'aiesg_sample_csv'
        );
        ?>
        <div class="aiesg-panel">
            <h2>Upload CSV / Excel File</h2>
            <?php $this->api_key_warning(); ?>
            <p>Upload your <code>.csv</code> or <code>.xlsx</code> file. Each row will be added to the queue and published automatically.</p>

            <div class="aiesg-hint-box">
                <strong>Required:</strong> <code>title</code> &nbsp;
                <strong>Optional (AI fills if empty):</strong>
                <code>seo_title</code> <code>meta_description</code>
                <code>image_prompt_1</code> <code>image_prompt_2</code> <code>image_prompt_3</code>
                <code>category</code> <code>tags</code>
                <br>
                <a href="<?php echo esc_url( $sample_url ); ?>" class="aiesg-sample-link">⬇ Download sample CSV template</a>
            </div>

            <form method="post" enctype="multipart/form-data">
                <?php wp_nonce_field( 'aiesg_upload_nonce', 'aiesg_upload_nonce_field' ); ?>
                <input type="hidden" name="aiesg_upload" value="1">

                <table class="form-table">
                    <tr>
                        <th><label for="aiesg_file">Select File</label></th>
                        <td>
                            <input type="file" id="aiesg_file" name="aiesg_file" accept=".csv,.xlsx,.xls" required>
                            <p class="description">Supported: .csv (recommended) or .xlsx (requires PhpSpreadsheet)</p>
                        </td>
                    </tr>
                    <tr>
                        <th>Process Now?</th>
                        <td>
                            <label>
                                <input type="checkbox" name="aiesg_run_now" value="1">
                                Start processing the first batch immediately after upload
                            </label>
                        </td>
                    </tr>
                </table>

                <?php submit_button( '📤 Upload and Queue', 'primary', 'submit', false ); ?>
            </form>
        </div>
        <?php
    }

    // ── Shared: API key warning banner ───────────────────────────────────────

    private function api_key_warning() {
        if ( AIESG_Settings::ai_ready() ) { return; }
        $provider = AIESG_Settings::get( 'ai_provider', 'gemini' );
        $url      = $this->tab_url( 'settings' );
        if ( 'gemini' === $provider ) {
            $msg = '&#9888;&#65039; <strong>Gemini API key is not set!</strong> '
                 . 'Get a FREE key at <a href="https://aistudio.google.com" target="_blank"><strong>aistudio.google.com</strong></a> '
                 . 'then <a href="' . esc_url( $url ) . '"><strong>&#8594; add it in Settings</strong></a>';
        } else {
            $msg = '&#9888;&#65039; <strong>OpenAI API key is not set!</strong> '
                 . '<a href="' . esc_url( $url ) . '"><strong>&#8594; Go to Settings to add your key</strong></a>';
        }
        echo '<div class="aiesg-warn-banner">' . $msg . '</div>';
    }

    // ── Tab: Dashboard ────────────────────────────────────────────────────────

    private function tab_dashboard() {
        $log = array_reverse( AIESG_Logger::get_all() );
        ?>
        <div class="aiesg-panel">
            <h2>Dashboard</h2>
            <?php $this->api_key_warning(); ?>

            <!-- Next batch info -->
            <?php
            $next_ts  = AIESG_Scheduler::next_cron_timestamp();
            $next_str = wp_date( 'l, d M Y 	 H:i', $next_ts );
            $q_stats  = AIESG_Scheduler::stats();
            $limit    = (int) AIESG_Settings::get( 'daily_limit', 10 );
            $days     = $limit > 0 && $q_stats['queued'] > 0 ? ceil( $q_stats['queued'] / $limit ) : 0;
            $ptime    = AIESG_Scheduler::publish_time_label();
            ?>
            <div class="aiesg-next-batch-bar">
                <span>⏰ <strong>Next automatic batch:</strong> <?php echo esc_html( $next_str ); ?></span>
                <span class="aiesg-pipe">|</span>
                <span>📅 Publish time: <strong><?php echo esc_html( $ptime ); ?></strong> daily</span>
                <span class="aiesg-pipe">|</span>
                <span>⏳ Queue: <strong><?php echo (int) $q_stats['queued']; ?></strong> posts
                    <?php if ( $days > 0 ) : ?>
                        — approx <strong><?php echo (int) $days; ?> day<?php echo $days > 1 ? 's' : ''; ?></strong> to complete
                    <?php endif; ?>
                </span>
                <a href="<?php echo esc_url( $this->tab_url( 'settings' ) ); ?>" class="aiesg-change-time">⚙ Change time</a>
            </div>

            <div class="aiesg-action-row">
                <button class="button button-primary" id="aiesg-run-batch">▶ Run Batch Now</button>
                <button class="button" id="aiesg-retry-failed">🔄 Retry Failed</button>
                <button class="button" id="aiesg-refresh-links">🔗 Refresh Internal Links</button>
                <button class="button aiesg-danger" id="aiesg-clear-queue">🗑 Clear Queue</button>
                <button class="button" id="aiesg-clear-log">📝 Clear Log</button>
            </div>

            <div id="aiesg-notice" class="aiesg-ajax-notice" style="display:none;"></div>

            <h3 style="margin-top:24px;">Activity Log</h3>
            <div class="aiesg-log" id="aiesg-log">
                <?php if ( empty( $log ) ) : ?>
                    <p class="aiesg-empty">No activity yet.</p>
                <?php else : ?>
                    <?php foreach ( $log as $entry ) : ?>
                        <div class="aiesg-log-row aiesg-log-<?php echo esc_attr( $entry['type'] ); ?>">
                            <span class="aiesg-log-time"><?php echo esc_html( $entry['time'] ); ?></span>
                            <span class="aiesg-log-msg"><?php echo esc_html( $entry['message'] ); ?></span>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
        <?php
    }

    // ── Tab: Queue ────────────────────────────────────────────────────────────

    private function tab_queue() {
        $queue = array_reverse( AIESG_Scheduler::get_queue(), true );
        ?>
        <div class="aiesg-panel">
            <h2>Post Queue</h2>
            <?php if ( empty( $queue ) ) : ?>
                <p class="aiesg-empty">Queue is empty. Upload a file to begin.</p>
            <?php else : ?>
                <table class="widefat aiesg-queue-table">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Title</th>
                            <th>Category</th>
                            <th>Status</th>
                            <th>Post</th>
                            <th>Added</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ( $queue as $i => $item ) : ?>
                            <tr>
                                <td><?php echo esc_html( $i + 1 ); ?></td>
                                <td><?php echo esc_html( $item['row']['title'] ); ?></td>
                                <td><?php echo esc_html( $item['row']['category'] ? $item['row']['category'] : '—' ); ?></td>
                                <td>
                                    <span class="aiesg-badge aiesg-badge--<?php echo esc_attr( $item['status'] ); ?>">
                                        <?php echo esc_html( ucfirst( $item['status'] ) ); ?>
                                    </span>
                                    <?php if ( ! empty( $item['log'] ) ) : ?>
                                        <abbr title="<?php echo esc_attr( $item['log'] ); ?>">⚠</abbr>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ( $item['post_id'] > 0 ) : ?>
                                        <a href="<?php echo esc_url( get_edit_post_link( $item['post_id'] ) ); ?>" target="_blank">
                                            #<?php echo (int) $item['post_id']; ?>
                                        </a>
                                    <?php else : ?>
                                        —
                                    <?php endif; ?>
                                </td>
                                <td><?php echo esc_html( date_i18n( 'M j, Y', $item['added'] ) ); ?></td>
                                <td class="aiesg-row-actions">
                                    <?php if ( 'done' === $item['status'] && $item['post_id'] > 0 ) : ?>
                                        <button class="button button-small aiesg-regen-btn"
                                            data-post-id="<?php echo (int) $item['post_id']; ?>"
                                            data-title="<?php echo esc_attr( $item['row']['title'] ); ?>"
                                            title="Regenerate AI content for this post">
                                            ♻ Regen
                                        </button>
                                        <button class="button button-small aiesg-delete-btn"
                                            data-post-id="<?php echo (int) $item['post_id']; ?>"
                                            title="Delete this post">
                                            🗑
                                        </button>
                                    <?php elseif ( 'failed' === $item['status'] ) : ?>
                                        <button class="button button-small aiesg-requeue-single-btn"
                                            data-title="<?php echo esc_attr( $item['row']['title'] ); ?>"
                                            title="Requeue this post">
                                            🔄 Retry
                                        </button>
                                    <?php else : ?>
                                        —
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
        <?php
    }

    // ── Tab: Settings ─────────────────────────────────────────────────────────

    private function tab_settings() {
        $s = AIESG_Settings::all();
        ?>
        <div class="aiesg-panel">
            <h2>Settings</h2>
            <form method="post">
                <?php wp_nonce_field( 'aiesg_settings_nonce', 'aiesg_settings_nonce_field' ); ?>
                <input type="hidden" name="aiesg_save_settings" value="1">

                <!-- ── AI Provider Selector ──────────────────────────── -->
                <div class="aiesg-section aiesg-provider-box">
                    <h3>🤖 AI Provider</h3>
                    <table class="form-table">
                        <tr>
                            <th>Choose Provider</th>
                            <td>
                                <label class="aiesg-provider-radio">
                                    <input type="radio" name="ai_provider" value="gemini" <?php checked( $s['ai_provider'], 'gemini' ); ?>>
                                    <strong>Google Gemini</strong>
                                    <span class="aiesg-free-badge">FREE</span>
                                    — Direct from AI Studio, fast & free
                                </label>
                                <label class="aiesg-provider-radio">
                                    <input type="radio" name="ai_provider" value="openrouter" <?php checked( $s['ai_provider'], 'openrouter' ); ?>>
                                    <strong>OpenRouter</strong>
                                    <span class="aiesg-free-badge">FREE+</span>
                                    — 100+ models in one API (Gemini, Llama, Mistral &amp; more)
                                </label>
                                <label class="aiesg-provider-radio">
                                    <input type="radio" name="ai_provider" value="openai" <?php checked( $s['ai_provider'], 'openai' ); ?>>
                                    <strong>OpenAI (ChatGPT)</strong> — GPT-4o, paid
                                </label>
                            </td>
                        </tr>
                        <tr>
                            <th>Article Length</th>
                            <td>
                                <input type="number" id="article_words" name="article_words" value="<?php echo (int) $s['article_words']; ?>" min="500" max="4000" step="100"> words
                            </td>
                        </tr>
                    </table>
                </div>

                <!-- ── Google Gemini ──────────────────────────────────────── -->
                <div class="aiesg-section" id="aiesg-gemini-section">
                    <h3>
                        <img src="https://www.gstatic.com/lamda/images/gemini_sparkle_v002_d4735304ff6292a690345.svg" width="18" style="vertical-align:middle;margin-right:4px;">
                        Google Gemini
                        <span class="aiesg-free-badge">FREE</span>
                        <button type="button" class="button button-small" id="aiesg-test-gemini" style="margin-left:10px;vertical-align:middle;">🔌 Test Gemini Key</button>
                        <span id="aiesg-gemini-test-result" style="margin-left:8px;font-size:12px;"></span>
                    </h3>
                    <div class="aiesg-gemini-howto">
                        <strong>How to get your FREE Gemini API key:</strong><br>
                        1. Go to <a href="https://aistudio.google.com" target="_blank"><strong>aistudio.google.com</strong></a><br>
                        2. Click <strong>Get API key</strong> → <strong>Create API key</strong> → <strong>Create API key in new project</strong><br>
                        3. Copy the key and paste below. That's it — free quota, no credit card needed!
                    </div>
                    <table class="form-table">
                        <tr>
                            <th><label for="gemini_api_key">Gemini API Key</label></th>
                            <td>
                                <input type="password" id="gemini_api_key" name="gemini_api_key"
                                    value="<?php echo esc_attr( $s['gemini_api_key'] ); ?>" class="regular-text"
                                    placeholder="AIzaSy...">
                                <p class="description">Get free key at <a href="https://aistudio.google.com" target="_blank">aistudio.google.com</a></p>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="gemini_model">Gemini Model</label></th>
                            <td>
                                <select id="gemini_model" name="gemini_model">
                                    <?php foreach ( AIESG_AI_Generator::$gemini_models as $val => $label ) : ?>
                                        <option value="<?php echo esc_attr( $val ); ?>" <?php selected( $s['gemini_model'], $val ); ?>>
                                            <?php echo esc_html( $label ); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                        </tr>
                    </table>
                </div>

                <!-- ── OpenRouter ────────────────────────────────────────── -->
                <div class="aiesg-section" id="aiesg-openrouter-section">
                    <h3>
                        🔀 OpenRouter
                        <span class="aiesg-free-badge">FREE+</span>
                        <button type="button" class="button button-small" id="aiesg-test-openrouter" style="margin-left:10px;vertical-align:middle;">🔌 Test OpenRouter Key</button>
                        <span id="aiesg-openrouter-test-result" style="margin-left:8px;font-size:12px;"></span>
                    </h3>
                    <div class="aiesg-gemini-howto" style="border-color:#818CF8;background:#EEF2FF;color:#3730A3;">
                        <strong>How to get your FREE OpenRouter API key:</strong><br>
                        1. Go to <a href="https://openrouter.ai" target="_blank"><strong>openrouter.ai</strong></a> → Sign up free<br>
                        2. Go to <strong>Keys</strong> → <strong>Create Key</strong><br>
                        3. Copy the key (starts with <code>sk-or-v1-...</code>) and paste below<br>
                        4. Choose any <strong>:free</strong> model — no credit card needed!
                    </div>
                    <table class="form-table">
                        <tr>
                            <th><label for="openrouter_api_key">OpenRouter API Key</label></th>
                            <td>
                                <input type="password" id="openrouter_api_key" name="openrouter_api_key"
                                    value="<?php echo esc_attr( $s['openrouter_api_key'] ); ?>" class="regular-text"
                                    placeholder="sk-or-v1-...">
                                <p class="description">Get free key at <a href="https://openrouter.ai/keys" target="_blank">openrouter.ai/keys</a></p>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="openrouter_model">Model</label></th>
                            <td>
                                <select id="openrouter_model" name="openrouter_model">
                                    <?php foreach ( AIESG_AI_Generator::$openrouter_models as $val => $label ) : ?>
                                        <option value="<?php echo esc_attr( $val ); ?>" <?php selected( $s['openrouter_model'], $val ); ?>>
                                            <?php echo esc_html( $label ); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <p class="description">Models with <strong>:free</strong> suffix use no credits. <a href="https://openrouter.ai/models?q=free" target="_blank">Browse all free models →</a></p>
                            </td>
                        </tr>
                    </table>
                </div>

                <!-- ── OpenAI (optional) ──────────────────────────────────── -->
                <div class="aiesg-section" id="aiesg-openai-section">
                    <h3>
                        OpenAI (ChatGPT)
                        <button type="button" class="button button-small" id="aiesg-test-openai" style="margin-left:10px;vertical-align:middle;">🔌 Test OpenAI Key</button>
                        <span id="aiesg-openai-test-result" style="margin-left:8px;font-size:12px;"></span>
                    </h3>
                    <table class="form-table">
                        <tr>
                            <th><label for="openai_api_key">OpenAI API Key</label></th>
                            <td>
                                <input type="password" id="openai_api_key" name="openai_api_key"
                                    value="<?php echo esc_attr( $s['openai_api_key'] ); ?>" class="regular-text"
                                    placeholder="sk-...">
                                <p class="description">Get key at <a href="https://platform.openai.com/api-keys" target="_blank">platform.openai.com</a></p>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="openai_model">OpenAI Model</label></th>
                            <td>
                                <select id="openai_model" name="openai_model">
                                    <?php foreach ( array( 'gpt-4o-mini', 'gpt-4o', 'gpt-4-turbo', 'gpt-3.5-turbo' ) as $m ) : ?>
                                        <option value="<?php echo esc_attr( $m ); ?>" <?php selected( $s['openai_model'], $m ); ?>><?php echo esc_html( $m ); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                        </tr>
                    </table>
                </div>

                <!-- Images -->
                <div class="aiesg-section">
                    <h3>🖼 Images</h3>
                    <table class="form-table">
                        <tr>
                            <th><label for="image_source">Image Source</label></th>
                            <td>
                                <select id="image_source" name="image_source">
                                    <option value="pexels"   <?php selected( $s['image_source'], 'pexels' ); ?>>Pexels (API key required)</option>
                                    <option value="unsplash" <?php selected( $s['image_source'], 'unsplash' ); ?>>Unsplash (no key needed)</option>
                                </select>
                            </td>
                        </tr>
                        <tr id="pexels-row">
                            <th><label for="pexels_api_key">Pexels API Key</label></th>
                            <td><input type="password" id="pexels_api_key" name="pexels_api_key" value="<?php echo esc_attr( $s['pexels_api_key'] ); ?>" class="regular-text"></td>
                        </tr>
                    </table>
                </div>

                <!-- Scheduling -->
                <div class="aiesg-section">
                    <h3>📅 Scheduling &amp; Publish Time</h3>

                    <!-- Live preview -->
                    <div class="aiesg-schedule-preview" id="aiesg-schedule-preview">
                        <?php
                        $ph = (int) AIESG_Settings::get( 'publish_hour', 8 );
                        $pm = (int) AIESG_Settings::get( 'publish_minute', 0 );
                        $tz = wp_timezone_string();
                        $next_ts  = AIESG_Scheduler::next_cron_timestamp();
                        $next_str = wp_date( 'l, d M Y 	 H:i', $next_ts );
                        $remaining = AIESG_Scheduler::stats()['queued'];
                        $limit     = (int) AIESG_Settings::get( 'daily_limit', 10 );
                        $days_needed = $limit > 0 ? ceil( $remaining / $limit ) : 0;
                        ?>
                        <div class="aiesg-time-display">
                            <span class="aiesg-clock">🕐</span>
                            <div>
                                <strong>Next batch runs:</strong> <?php echo esc_html( $next_str ); ?><br>
                                <small>Timezone: <?php echo esc_html( $tz ); ?> &nbsp;|&nbsp;
                                Posts in queue: <strong><?php echo (int) $remaining; ?></strong> &nbsp;|&nbsp;
                                Days to complete: <strong><?php echo (int) $days_needed; ?></strong></small>
                            </div>
                        </div>
                    </div>

                    <table class="form-table">
                        <tr>
                            <th><label>Daily Publish Time</label></th>
                            <td>
                                <div class="aiesg-time-picker">
                                    <select name="publish_hour" id="publish_hour">
                                        <?php for ( $h = 0; $h <= 23; $h++ ) : ?>
                                            <option value="<?php echo $h; ?>" <?php selected( (int) $s['publish_hour'], $h ); ?>>
                                                <?php echo sprintf( '%02d', $h ); ?>:00 — <?php echo $h < 12 ? ( $h === 0 ? '12 AM (midnight)' : $h . ' AM' ) : ( $h === 12 ? '12 PM (noon)' : ($h-12) . ' PM' ); ?>
                                            </option>
                                        <?php endfor; ?>
                                    </select>
                                    <span style="margin:0 6px;font-weight:600;">:</span>
                                    <select name="publish_minute" id="publish_minute">
                                        <?php foreach ( array( 0, 15, 30, 45 ) as $min ) : ?>
                                            <option value="<?php echo $min; ?>" <?php selected( (int) $s['publish_minute'], $min ); ?>>
                                                <?php echo sprintf( '%02d', $min ); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <span class="aiesg-hint" style="margin-left:10px;">
                                        Site timezone: <strong><?php echo esc_html( wp_timezone_string() ); ?></strong>
                                        &nbsp;<a href="<?php echo esc_url( admin_url( 'options-general.php' ) ); ?>" target="_blank">Change →</a>
                                    </span>
                                </div>
                                <p class="description">Posts will be scheduled to publish at this time every day.</p>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="daily_limit">Posts Per Day</label></th>
                            <td>
                                <input type="number" id="daily_limit" name="daily_limit" value="<?php echo (int) $s['daily_limit']; ?>" min="1" max="50" style="width:70px;">
                                <span class="aiesg-hint">posts published per day (recommended: 5–10)</span>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="post_status">Post Status</label></th>
                            <td>
                                <select id="post_status" name="post_status">
                                    <option value="future"  <?php selected( $s['post_status'], 'future' ); ?>>⏰ Scheduled — publish at the set time</option>
                                    <option value="publish" <?php selected( $s['post_status'], 'publish' ); ?>>🟢 Publish Immediately when batch runs</option>
                                    <option value="draft"   <?php selected( $s['post_status'], 'draft' ); ?>>📝 Save as Draft (no auto-publish)</option>
                                </select>
                            </td>
                        </tr>
                    </table>
                </div>

                <!-- Content -->
                <div class="aiesg-section">
                    <h3>✍️ Content</h3>
                    <table class="form-table">
                        <tr>
                            <th>Table of Contents</th>
                            <td><label><input type="checkbox" name="generate_toc" value="1" <?php checked( $s['generate_toc'], 1 ); ?>> Auto-generate Table of Contents</label></td>
                        </tr>
                        <tr>
                            <th>FAQ Section</th>
                            <td><label><input type="checkbox" name="generate_faq" value="1" <?php checked( $s['generate_faq'], 1 ); ?>> Auto-generate FAQ section</label></td>
                        </tr>
                        <tr>
                            <th>Internal Linking</th>
                            <td><label><input type="checkbox" name="internal_links" value="1" <?php checked( $s['internal_links'], 1 ); ?>> Auto internal linking</label></td>
                        </tr>
                        <tr>
                            <th><label for="max_links">Max Links per Post</label></th>
                            <td><input type="number" id="max_links" name="max_links" value="<?php echo (int) $s['max_links']; ?>" min="1" max="20"></td>
                        </tr>
                    </table>
                </div>

                <!-- SEO Plugins -->
                <div class="aiesg-section">
                    <h3>🎯 SEO Plugins</h3>
                    <table class="form-table">
                        <tr>
                            <th>Rank Math</th>
                            <td><label><input type="checkbox" name="rankmath" value="1" <?php checked( $s['rankmath'], 1 ); ?>> Write Rank Math SEO meta fields</label></td>
                        </tr>
                        <tr>
                            <th>Yoast SEO</th>
                            <td><label><input type="checkbox" name="yoast" value="1" <?php checked( $s['yoast'], 1 ); ?>> Write Yoast SEO meta fields</label></td>
                        </tr>
                    </table>
                </div>

                <?php submit_button( '💾 Save Settings', 'primary', 'submit', false ); ?>
            </form>
        </div>
        <?php
    }

    // ── Form handlers ─────────────────────────────────────────────────────────

    private function handle_save_settings() {
        if ( ! check_admin_referer( 'aiesg_settings_nonce', 'aiesg_settings_nonce_field' ) ) {
            return;
        }

        $bool_keys = array( 'generate_toc', 'generate_faq', 'internal_links', 'rankmath', 'yoast' );
        $int_keys  = array( 'daily_limit', 'publish_hour', 'publish_minute', 'article_words', 'max_links', 'author_id' );

        $data = array();

        // AI Provider
        $raw_provider = isset( $_POST['ai_provider'] ) ? sanitize_key( $_POST['ai_provider'] ) : 'gemini';
        $provider     = in_array( $raw_provider, array( 'gemini', 'openrouter', 'openai' ), true ) ? $raw_provider : 'gemini';
        $data['ai_provider']  = $provider;

        // Gemini
        $data['gemini_api_key'] = sanitize_text_field( isset( $_POST['gemini_api_key'] ) ? $_POST['gemini_api_key'] : '' );
        $data['gemini_model']   = sanitize_text_field( isset( $_POST['gemini_model'] ) ? $_POST['gemini_model'] : 'gemini-1.5-flash' );

        // OpenRouter
        $data['openrouter_api_key'] = sanitize_text_field( isset( $_POST['openrouter_api_key'] ) ? $_POST['openrouter_api_key'] : '' );
        $data['openrouter_model']   = sanitize_text_field( isset( $_POST['openrouter_model'] ) ? $_POST['openrouter_model'] : 'google/gemini-flash-1.5' );

        // OpenAI
        $data['openai_api_key'] = sanitize_text_field( isset( $_POST['openai_api_key'] ) ? $_POST['openai_api_key'] : '' );
        $data['openai_model']   = sanitize_text_field( isset( $_POST['openai_model'] ) ? $_POST['openai_model'] : 'gpt-4o-mini' );

        // Images
        $data['pexels_api_key'] = sanitize_text_field( isset( $_POST['pexels_api_key'] ) ? $_POST['pexels_api_key'] : '' );
        $data['image_source']   = in_array( isset( $_POST['image_source'] ) ? $_POST['image_source'] : '', array( 'pexels', 'unsplash' ), true )
                                  ? $_POST['image_source'] : 'pexels';

        $data['post_status'] = in_array( isset( $_POST['post_status'] ) ? $_POST['post_status'] : '', array( 'future', 'draft', 'publish' ), true )
                               ? $_POST['post_status'] : 'future';

        foreach ( $int_keys as $key ) {
            $data[ $key ] = isset( $_POST[ $key ] ) ? absint( $_POST[ $key ] ) : 0;
        }
        foreach ( $bool_keys as $key ) {
            $data[ $key ] = isset( $_POST[ $key ] ) ? 1 : 0;
        }

        AIESG_Settings::save( $data );
    }

    private function handle_upload() {
        if ( ! check_admin_referer( 'aiesg_upload_nonce', 'aiesg_upload_nonce_field' ) ) {
            return array( 'type' => 'error', 'msg' => '❌ Security check failed. Please try again.' );
        }

        $err = isset( $_FILES['aiesg_file']['error'] ) ? (int) $_FILES['aiesg_file']['error'] : UPLOAD_ERR_NO_FILE;

        if ( UPLOAD_ERR_NO_FILE === $err || empty( $_FILES['aiesg_file']['tmp_name'] ) ) {
            return array( 'type' => 'error', 'msg' => '❌ No file selected. Please choose a file.' );
        }

        if ( UPLOAD_ERR_OK !== $err ) {
            $msgs = array(
                UPLOAD_ERR_INI_SIZE   => 'File too large (exceeds server limit).',
                UPLOAD_ERR_FORM_SIZE  => 'File too large (exceeds form limit).',
                UPLOAD_ERR_PARTIAL    => 'File only partially uploaded.',
                UPLOAD_ERR_NO_TMP_DIR => 'Server missing temp directory.',
                UPLOAD_ERR_CANT_WRITE => 'Server cannot write to disk.',
            );
            $msg = isset( $msgs[ $err ] ) ? $msgs[ $err ] : 'PHP upload error ' . $err;
            return array( 'type' => 'error', 'msg' => '❌ ' . $msg );
        }

        $file = $_FILES['aiesg_file'];
        $ext  = strtolower( pathinfo( $file['name'], PATHINFO_EXTENSION ) );

        if ( ! in_array( $ext, array( 'csv', 'xlsx', 'xls' ), true ) ) {
            return array( 'type' => 'error', 'msg' => '❌ Invalid file type. Please upload <strong>.csv</strong> or <strong>.xlsx</strong>.' );
        }

        // Save to uploads dir (preserving extension — critical for parser)
        $upload_dir = wp_upload_dir();
        $dest       = trailingslashit( $upload_dir['basedir'] ) . 'aiesg_' . time() . '.' . $ext;

        if ( ! move_uploaded_file( $file['tmp_name'], $dest ) ) {
            return array( 'type' => 'error', 'msg' => '❌ Could not save file to <code>' . esc_html( $upload_dir['basedir'] ) . '</code>. Check folder permissions.' );
        }

        $result = AIESG_CSV_Parser::parse( $dest );
        @unlink( $dest );

        foreach ( $result['errors'] as $e ) {
            AIESG_Logger::log( $e, AIESG_Logger::WARNING );
        }

        if ( empty( $result['rows'] ) ) {
            $hint = '';
            if ( in_array( $ext, array( 'xlsx', 'xls' ), true ) ) {
                $hint = '<br><strong>Tip:</strong> XLSX requires PhpSpreadsheet library. Save as <strong>CSV (UTF-8)</strong> in Excel → File → Save As, then re-upload.';
            } else {
                $hint = '<br><strong>Debug:</strong> ' . esc_html( $result['debug'] )
                      . '<br><strong>Tips:</strong> (1) First row = column headers. (2) Use comma separator. (3) "title" column must not be empty.';
            }
            AIESG_Logger::log( 'Upload failed — 0 rows. ' . $result['debug'], AIESG_Logger::ERROR );
            return array( 'type' => 'error', 'msg' => '❌ No valid rows found in the file.' . $hint );
        }

        $added   = AIESG_Scheduler::enqueue( $result['rows'] );
        $skipped = count( $result['rows'] ) - $added;

        $msg = '✅ Queued <strong>' . $added . ' posts</strong> from <strong>' . esc_html( $file['name'] ) . '</strong>.';
        if ( $skipped > 0 ) {
            $msg .= ' (' . $skipped . ' duplicates skipped)';
        }
        $queue_url = $this->tab_url( 'queue' );
        $msg      .= ' <a href="' . esc_url( $queue_url ) . '">View Queue →</a>';

        AIESG_Logger::log( 'Uploaded: ' . $added . ' queued from ' . sanitize_text_field( $file['name'] ), AIESG_Logger::SUCCESS );

        if ( ! empty( $_POST['aiesg_run_now'] ) ) {
            AIESG_Scheduler::process_daily_batch();
            $dash_url = $this->tab_url( 'dashboard' );
            $msg     .= '<br>🚀 First batch started. <a href="' . esc_url( $dash_url ) . '">Check Dashboard →</a>';
        }

        return array( 'type' => 'success', 'msg' => $msg );
    }

    // ── AJAX ─────────────────────────────────────────────────────────────────

    public function ajax_run_batch() {
        $this->check_ajax_nonce();
        AIESG_Scheduler::process_daily_batch();
        wp_send_json_success( array( 'stats' => AIESG_Scheduler::stats(), 'msg' => 'Batch processed successfully.' ) );
    }

    public function ajax_retry_failed() {
        $this->check_ajax_nonce();
        $n = AIESG_Scheduler::retry_failed();
        wp_send_json_success( array( 'msg' => 'Requeued ' . $n . ' failed posts.', 'stats' => AIESG_Scheduler::stats() ) );
    }

    public function ajax_clear_queue() {
        $this->check_ajax_nonce();
        AIESG_Scheduler::clear_queue();
        wp_send_json_success( array( 'msg' => 'Queue cleared.', 'stats' => AIESG_Scheduler::stats() ) );
    }

    public function ajax_refresh_links() {
        $this->check_ajax_nonce();
        $linker = new AIESG_Internal_Linker();
        $result = $linker->refresh_all();
        wp_send_json_success( array( 'msg' => 'Links refreshed: ' . $result['updated'] . ' updated, ' . $result['skipped'] . ' skipped.' ) );
    }

    public function ajax_clear_log() {
        $this->check_ajax_nonce();
        AIESG_Logger::clear();
        wp_send_json_success( array( 'msg' => 'Log cleared.' ) );
    }

    public function ajax_get_stats() {
        $this->check_ajax_nonce();
        wp_send_json_success( AIESG_Scheduler::stats() );
    }

    // ── New AJAX handlers ────────────────────────────────────────────────────

    /**
     * Regenerate AI content for an existing post.
     */
    public function ajax_regenerate_post() {
        $this->check_ajax_nonce();

        $post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
        if ( ! $post_id ) {
            wp_send_json_error( array( 'msg' => 'Invalid post ID.' ) );
        }

        $post = get_post( $post_id );
        if ( ! $post ) {
            wp_send_json_error( array( 'msg' => 'Post not found.' ) );
        }

        // Build a minimal row from the post
        $title = $post->post_title;
        $row   = array(
            'title'            => $title,
            'seo_title'        => get_post_meta( $post_id, 'rank_math_title', true ),
            'meta_description' => get_post_meta( $post_id, 'rank_math_description', true ),
            'image_prompt_1'   => $title . ' landscape',
            'image_prompt_2'   => $title . ' close up',
            'image_prompt_3'   => $title . ' wide view',
            'category'         => '',
            'tags'             => '',
        );

        // Re-run the full generation pipeline
        $result = AIESG_Scheduler::process_single( $row );

        if ( is_wp_error( $result ) ) {
            AIESG_Logger::log( 'Regen failed for post #' . $post_id . ': ' . $result->get_error_message(), AIESG_Logger::ERROR );
            wp_send_json_error( array( 'msg' => '❌ Regen failed: ' . $result->get_error_message() ) );
        }

        // Delete the old "failed" post, keep the new one
        if ( $result !== $post_id ) {
            wp_delete_post( $post_id, true );
        }

        AIESG_Logger::log( 'Regenerated post #' . $result . ': ' . $title, AIESG_Logger::SUCCESS );
        wp_send_json_success( array(
            'msg'      => '✅ Post regenerated! <a href="' . esc_url( get_edit_post_link( $result ) ) . '" target="_blank">Edit Post #' . $result . ' →</a>',
            'new_id'   => $result,
            'edit_url' => get_edit_post_link( $result ),
        ) );
    }

    /**
     * Test Gemini API key.
     */
    public function ajax_test_api() {
        $this->check_ajax_nonce();
        // Route: provider passed as POST param
        $which = isset( $_POST['which'] ) ? sanitize_key( $_POST['which'] ) : 'gemini';
        if ( 'openai' === $which ) {
            $this->test_openai();
        } elseif ( 'openrouter' === $which ) {
            $this->test_openrouter();
        } else {
            $this->test_gemini();
        }
    }

    private function test_gemini() {
        $key   = AIESG_Settings::get( 'gemini_api_key', '' );
        $model = AIESG_Settings::get( 'gemini_model', 'gemini-1.5-flash' );

        if ( empty( $key ) ) {
            wp_send_json_error( array( 'msg' => '❌ No Gemini API key set. Save settings first.' ) );
        }

        $url  = sprintf( AIESG_AI_Generator::GEMINI_URL, rawurlencode( $model ), $key );
        $body = wp_json_encode( array(
            'contents'         => array( array( 'parts' => array( array( 'text' => 'Reply with the word: CONNECTED' ) ) ) ),
            'generationConfig' => array( 'maxOutputTokens' => 5 ),
        ) );

        $response = wp_remote_post( $url, array(
            'timeout' => 20,
            'headers' => array( 'Content-Type' => 'application/json' ),
            'body'    => $body,
        ) );

        if ( is_wp_error( $response ) ) {
            wp_send_json_error( array( 'msg' => '❌ Network error: ' . $response->get_error_message() ) );
        }

        $code = (int) wp_remote_retrieve_response_code( $response );
        $data = json_decode( wp_remote_retrieve_body( $response ), true );

        if ( 200 === $code ) {
            wp_send_json_success( array( 'msg' => '✅ Gemini connected! Model: ' . esc_html( $model ) . ' — FREE quota active.' ) );
        } elseif ( 400 === $code ) {
            $err = isset( $data['error']['message'] ) ? $data['error']['message'] : 'Bad request';
            // "model not found" — guide the user
            if ( strpos( $err, 'not found' ) !== false || strpos( $err, 'not supported' ) !== false ) {
                wp_send_json_error( array( 'msg' => '❌ Model not found: <strong>' . esc_html( $model ) . '</strong>. Please select <strong>Gemini 1.5 Flash</strong> in the model dropdown and save settings.' ) );
            }
            wp_send_json_error( array( 'msg' => '❌ ' . esc_html( $err ) ) );
        } elseif ( 403 === $code || 401 === $code ) {
            wp_send_json_error( array( 'msg' => '❌ Invalid API key. Make sure you copied the full key from <a href="https://aistudio.google.com/app/apikey" target="_blank">AI Studio</a>.' ) );
        } elseif ( 404 === $code ) {
            wp_send_json_error( array( 'msg' => '❌ Model not found. Select <strong>Gemini 1.5 Flash</strong> in settings and save.' ) );
        } elseif ( 429 === $code ) {
            wp_send_json_error( array( 'msg' => '⚠️ Key is valid but rate limited. Try again in 60 seconds.' ) );
        } else {
            $err = isset( $data['error']['message'] ) ? $data['error']['message'] : 'HTTP ' . $code;
            wp_send_json_error( array( 'msg' => '❌ ' . esc_html( $err ) ) );
        }
    }

    private function test_openrouter() {
        $key   = AIESG_Settings::get( 'openrouter_api_key', '' );
        $model = AIESG_Settings::get( 'openrouter_model', 'google/gemini-flash-1.5' );

        if ( empty( $key ) ) {
            wp_send_json_error( array( 'msg' => '❌ No OpenRouter API key set. Save your key first.' ) );
        }

        $response = wp_remote_post( AIESG_AI_Generator::OPENROUTER_URL, array(
            'timeout' => 20,
            'headers' => array(
                'Authorization' => 'Bearer ' . $key,
                'Content-Type'  => 'application/json',
                'HTTP-Referer'  => get_site_url(),
                'X-Title'       => get_bloginfo( 'name' ),
            ),
            'body' => wp_json_encode( array(
                'model'      => $model,
                'max_tokens' => 5,
                'messages'   => array( array( 'role' => 'user', 'content' => 'Say: OK' ) ),
            ) ),
        ) );

        if ( is_wp_error( $response ) ) {
            wp_send_json_error( array( 'msg' => '❌ Network error: ' . $response->get_error_message() ) );
        }

        $code = (int) wp_remote_retrieve_response_code( $response );
        $data = json_decode( wp_remote_retrieve_body( $response ), true );

        if ( 200 === $code ) {
            wp_send_json_success( array( 'msg' => '✅ OpenRouter connected! Model: ' . esc_html( $model ) ) );
        } elseif ( 401 === $code ) {
            wp_send_json_error( array( 'msg' => '❌ Invalid API key — check openrouter.ai/keys' ) );
        } elseif ( 402 === $code ) {
            wp_send_json_error( array( 'msg' => '⚠️ No credits. Switch to a :free model.' ) );
        } elseif ( 429 === $code ) {
            wp_send_json_error( array( 'msg' => '⚠️ Rate limited. Retry in a moment.' ) );
        } else {
            $err = isset( $data['error']['message'] ) ? $data['error']['message'] : 'HTTP ' . $code;
            wp_send_json_error( array( 'msg' => '❌ ' . esc_html( $err ) ) );
        }
    }

    private function test_openai() {
        $api_key = AIESG_Settings::get( 'openai_api_key', '' );
        if ( empty( $api_key ) ) {
            wp_send_json_error( array( 'msg' => '❌ No OpenAI API key set.' ) );
        }

        $response = wp_remote_post( 'https://api.openai.com/v1/chat/completions', array(
            'timeout' => 20,
            'headers' => array(
                'Authorization' => 'Bearer ' . $api_key,
                'Content-Type'  => 'application/json',
            ),
            'body' => wp_json_encode( array(
                'model'      => AIESG_Settings::get( 'openai_model', 'gpt-4o-mini' ),
                'max_tokens' => 5,
                'messages'   => array( array( 'role' => 'user', 'content' => 'Say: OK' ) ),
            ) ),
        ) );

        if ( is_wp_error( $response ) ) {
            wp_send_json_error( array( 'msg' => '❌ ' . $response->get_error_message() ) );
        }

        $code = (int) wp_remote_retrieve_response_code( $response );
        $data = json_decode( wp_remote_retrieve_body( $response ), true );

        if ( 200 === $code ) {
            $model = isset( $data['model'] ) ? $data['model'] : 'unknown';
            wp_send_json_success( array( 'msg' => '✅ OpenAI connected! Model: ' . esc_html( $model ) ) );
        } elseif ( 401 === $code ) {
            wp_send_json_error( array( 'msg' => '❌ Invalid OpenAI API key.' ) );
        } elseif ( 429 === $code ) {
            wp_send_json_error( array( 'msg' => '⚠️ OpenAI quota exceeded or rate limited.' ) );
        } else {
            $err = isset( $data['error']['message'] ) ? $data['error']['message'] : 'HTTP ' . $code;
            wp_send_json_error( array( 'msg' => '❌ ' . esc_html( $err ) ) );
        }
    }

    /**
     * Delete a generated post and mark queue item as queued again.
     */
    public function ajax_delete_post() {
        $this->check_ajax_nonce();

        $post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
        if ( ! $post_id ) {
            wp_send_json_error( array( 'msg' => 'Invalid post ID.' ) );
        }

        wp_delete_post( $post_id, true );

        // Find in queue and reset to queued
        $queue   = AIESG_Scheduler::get_queue();
        $updated = false;
        foreach ( $queue as &$item ) {
            if ( (int) $item['post_id'] === $post_id ) {
                $item['status']  = AIESG_Scheduler::QUEUED;
                $item['post_id'] = 0;
                $item['log']     = '';
                $updated         = true;
                break;
            }
        }
        unset( $item );

        if ( $updated ) {
            update_option( AIESG_QUEUE, $queue, false );
        }

        AIESG_Logger::log( 'Deleted post #' . $post_id . ' and requeued.', AIESG_Logger::INFO );
        wp_send_json_success( array( 'msg' => '🗑 Post deleted and requeued.', 'stats' => AIESG_Scheduler::stats() ) );
    }

    private function check_ajax_nonce() {
        if ( ! check_ajax_referer( self::NONCE, 'nonce', false ) || ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( array( 'msg' => 'Unauthorised.' ), 403 );
        }
    }

    // ── UI Helpers ────────────────────────────────────────────────────────────

    private function tab_url( $tab ) {
        return add_query_arg( array( 'page' => self::SLUG, 'tab' => $tab ), admin_url( 'admin.php' ) );
    }

    private function tab_link( $slug, $label, $current ) {
        $url     = $this->tab_url( $slug );
        $active  = $slug === $current ? ' aiesg-tab--active' : '';
        echo '<a href="' . esc_url( $url ) . '" class="aiesg-tab' . esc_attr( $active ) . '">' . esc_html( $label ) . '</a>';
    }

    private function stat_card( $icon, $value, $label ) {
        echo '<div class="aiesg-stat">';
        echo '<span class="aiesg-stat-icon">' . esc_html( $icon ) . '</span>';
        echo '<span class="aiesg-stat-val" data-stat="' . esc_attr( strtolower( $label ) ) . '">' . (int) $value . '</span>';
        echo '<span class="aiesg-stat-lbl">' . esc_html( $label ) . '</span>';
        echo '</div>';
    }

    // Flash notice helpers (transient-based survive redirect)
    private function set_flash( $type, $msg ) {
        set_transient( 'aiesg_flash_' . get_current_user_id(), array( 'type' => $type, 'msg' => $msg ), 60 );
    }

    private function get_flash() {
        $key  = 'aiesg_flash_' . get_current_user_id();
        $data = get_transient( $key );
        if ( $data ) {
            delete_transient( $key );
            return $data;
        }
        return null;
    }
}
