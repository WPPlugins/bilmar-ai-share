<?php
/**
 * AdminInterface - Sidebar navigation admin interface
 * Fixed: Proper settings saving, analytics error handling
 */

namespace AiShare\Admin;

use AiShare\Core\ConfigManager;
use AiShare\Core\PlatformManager;
use AiShare\Core\ShortcodeRenderer;
use AiShare\Core\Analytics;

if (!defined('ABSPATH')) {
    exit;
}

class AdminInterface {
    
    private static ?AdminInterface $instance = null;
    private ConfigManager $config;
    private PlatformManager $pm;
    private string $currentSection = 'general';
    
    private array $sections = [
        'getting_started' => ['title' => 'Get Started', 'icon' => 'dashicons-rocket'],
        'general' => ['title' => 'General', 'icon' => 'dashicons-admin-generic'],
        'platforms' => ['title' => 'Platforms', 'icon' => 'dashicons-share'],
        'seo' => ['title' => 'SEO & AI', 'icon' => 'dashicons-search'],
        'ai_visibility' => ['title' => 'AI Crawlers', 'icon' => 'dashicons-visibility'],
        'ai_traffic' => ['title' => 'AI Traffic', 'icon' => 'dashicons-chart-area'],
        'engagement' => ['title' => 'Engagement', 'icon' => 'dashicons-megaphone'],
        'analytics' => ['title' => 'Analytics', 'icon' => 'dashicons-chart-bar'],
        'placement' => ['title' => 'Auto-Placement', 'icon' => 'dashicons-welcome-widgets-menus'],
        'help' => ['title' => 'Help', 'icon' => 'dashicons-editor-help'],
    ];
    
    public static function getInstance(): AdminInterface {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    private function __construct() {
        $this->config = ConfigManager::getInstance();
        $this->pm = new PlatformManager($this->config);
        
        add_action('admin_menu', [$this, 'addMenu']);
        add_action('admin_enqueue_scripts', [$this, 'enqueueAssets']);
        add_action('admin_init', [$this, 'handleFormSubmission']);
        
        // Dashboard widget
        add_action('wp_dashboard_setup', [$this, 'addDashboardWidget']);
        
        // AJAX handlers (admin-only — tracking handlers are registered globally in ai-share.php)
        add_action('wp_ajax_ai_share_save_prompt', [$this, 'ajaxSavePrompt']);
        add_action('wp_ajax_ai_share_add_platform', [$this, 'ajaxAddPlatform']);
        add_action('wp_ajax_ai_share_delete_platform', [$this, 'ajaxDeletePlatform']);
        add_action('wp_ajax_ai_share_export_csv', [$this, 'ajaxExportCSV']);
        add_action('wp_ajax_ai_share_clear_stats', [$this, 'ajaxClearStats']);
        add_action('wp_ajax_ai_share_reset_prompts', [$this, 'ajaxResetPrompts']);
    }
    
   public function addMenu(): void {
        add_menu_page(
            'Bilmar AI Share',
            'Bilmar AI Share',
            'manage_options',
            'bilmar-ai-share',
            [$this, 'renderPage'],
            'none',
            100
        );
    }

    
    public function enqueueAssets($hook): void {
        // Admin menu icon, needed on every admin screen.
        $menu_css_file = AI_SHARE_PLUGIN_DIR . 'assets/css/ai-share-menu.css';
        wp_enqueue_style(
            'ai-share-menu',
            AI_SHARE_PLUGIN_URL . 'assets/css/ai-share-menu.css',
            [],
            file_exists( $menu_css_file ) ? AI_SHARE_VERSION . '.' . filemtime( $menu_css_file ) : AI_SHARE_VERSION
        );
        
        // Dashboard widget styles — enqueued on WP dashboard (index.php)
        if ( 'index.php' === $hook ) {
            $widget_css_file = AI_SHARE_PLUGIN_DIR . 'assets/css/ai-share-widget.css';
            wp_enqueue_style(
                'ai-share-widget',
                AI_SHARE_PLUGIN_URL . 'assets/css/ai-share-widget.css',
                [],
                file_exists( $widget_css_file ) ? AI_SHARE_VERSION . '.' . filemtime( $widget_css_file ) : AI_SHARE_VERSION
            );
        }
        
        // Plugin settings page — full admin stylesheet and script
        if ( $hook !== 'toplevel_page_bilmar-ai-share' ) {
            return;
        }
        
        $css_file = AI_SHARE_PLUGIN_DIR . 'assets/css/ai-share-admin.css';
        $js_file  = AI_SHARE_PLUGIN_DIR . 'assets/js/ai-share-admin.js';
        
        wp_enqueue_style(
            'ai-share-admin',
            AI_SHARE_PLUGIN_URL . 'assets/css/ai-share-admin.css',
            [],
            file_exists( $css_file ) ? AI_SHARE_VERSION . '.' . filemtime( $css_file ) : AI_SHARE_VERSION
        );
        
        // Chart.js 4.4.1 (MIT) is bundled inside ai-share-admin.js itself.
        $adminDeps = ['jquery'];
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation parameter; sanitized and only used to pick which admin assets to load.
        $section   = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : 'general';
        
        wp_enqueue_script(
            'ai-share-admin',
            AI_SHARE_PLUGIN_URL . 'assets/js/ai-share-admin.js',
            $adminDeps,
            file_exists( $js_file ) ? AI_SHARE_VERSION . '.' . filemtime( $js_file ) : AI_SHARE_VERSION,
            true
        );
        
        wp_localize_script( 'ai-share-admin', 'aiShareAdmin', [
            'ajaxUrl' => admin_url( 'admin-ajax.php' ),
            'nonce'   => wp_create_nonce( 'ai_share_admin' ),
            // Chart.js 4.4.1 ships with the plugin (MIT). Nothing loads from a CDN.
        ] );
        
        // Pass chart data via wp_localize_script when on the analytics section
        if ( 'analytics' === $section ) {
            $analytics  = Analytics::getInstance();
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only report filter; sanitized and checked against the allowed ranges below.
            $range      = isset( $_GET['range'] ) ? sanitize_key( wp_unslash( $_GET['range'] ) ) : 'last_30_days';
            $dateRanges = $this->getDateRanges();
            if ( ! isset( $dateRanges[ $range ] ) ) {
                $range = 'last_30_days';
            }
            $stats = $analytics->getStats( $dateRanges[ $range ]['start'], $dateRanges[ $range ]['end'] );
            
            wp_localize_script( 'ai-share-admin', 'aiShareChartData', [
                'labels'         => array_column( $stats['by_day'], 'date' ),
                'data'           => array_map( 'intval', array_column( $stats['by_day'], 'clicks' ) ),
                'platformLabels' => array_map( function( $p ) { return ucfirst( $p['platform'] ); }, $stats['by_platform'] ),
                'platformData'   => array_map( 'intval', array_column( $stats['by_platform'], 'clicks' ) ),
            ] );
        }
    }
    
    public function handleFormSubmission(): void {
        if (!isset($_POST['ai_share_save']) || !current_user_can('manage_options')) {
            return;
        }
        
        $nonce = isset($_POST['_wpnonce']) ? sanitize_text_field(wp_unslash($_POST['_wpnonce'])) : '';
        if (!wp_verify_nonce($nonce, 'ai_share_settings')) {
            return;
        }
        
        $section = isset($_POST['ai_share_section']) ? sanitize_key(wp_unslash($_POST['ai_share_section'])) : 'general';
        
        switch ($section) {
            case 'general':
                $this->saveGeneralSettings();
                break;
            case 'platforms':
                $this->savePlatformSettings();
                break;
            case 'seo':
                $this->saveSeoSettings();
                break;
            case 'ai_visibility':
                $this->saveAiVisibilitySettings();
                break;
            case 'engagement':
                $this->saveEngagementSettings();
                break;
            case 'analytics':
                $this->saveAnalyticsSettings();
                break;
            case 'placement':
                $this->savePlacementSettings();
                break;
        }
        
        // Redirect with success message
        wp_safe_redirect( admin_url( 'admin.php?page=bilmar-ai-share&section=' . $section . '&saved=1' ), 302 );
        exit;
    }
    
    private function saveGeneralSettings(): void {
        check_admin_referer('ai_share_settings');
        $this->config->updateSettings([
            'default_style' => sanitize_key($_POST['default_style'] ?? 'horizontal'),
            'default_size' => sanitize_key($_POST['default_size'] ?? 'medium'),
            'show_labels' => isset($_POST['show_labels']),
            'share_label_text' => sanitize_text_field( wp_unslash( $_POST['share_label_text'] ?? 'Analyze with AI:' ) ),
            'open_in_new_window' => isset($_POST['open_in_new_window']),
            'global_prompt_override' => sanitize_textarea_field( wp_unslash( $_POST['global_prompt_override'] ?? '' ) ),
        ]);
    }
    
    private function savePlatformSettings(): void {
        check_admin_referer('ai_share_settings');
        $enabled = isset($_POST['enabled_platforms']) ? array_map('sanitize_key', (array) wp_unslash($_POST['enabled_platforms'])) : [];
        $this->config->updateSetting('enabled_platforms', $enabled);
    }
    
    private function saveEngagementSettings(): void {
        check_admin_referer('ai_share_settings');
        $this->config->updateSettings([
            'contextual_labels_enabled' => isset($_POST['contextual_labels_enabled']),
            'contextual_label_long' => sanitize_text_field( wp_unslash( $_POST['contextual_label_long'] ?? '' ) ),
            'contextual_label_tutorial' => sanitize_text_field( wp_unslash( $_POST['contextual_label_tutorial'] ?? '' ) ),
            'contextual_label_review' => sanitize_text_field( wp_unslash( $_POST['contextual_label_review'] ?? '' ) ),
            'contextual_min_words_long' => absint($_POST['contextual_min_words_long'] ?? 2000),
            'social_proof_enabled' => isset($_POST['social_proof_enabled']),
            'social_proof_min_clicks' => absint($_POST['social_proof_min_clicks'] ?? 10),
            'social_proof_text' => sanitize_text_field( wp_unslash( $_POST['social_proof_text'] ?? '' ) ),
            'scroll_reveal_enabled' => isset($_POST['scroll_reveal_enabled']),
            'scroll_reveal_percent' => min(90, max(10, absint($_POST['scroll_reveal_percent'] ?? 25))),
            'mobile_sticky_enabled' => isset($_POST['mobile_sticky_enabled']),
        ]);
    }
    
    private function saveAnalyticsSettings(): void {
        check_admin_referer('ai_share_settings');
        $this->config->updateSettings([
            'analytics_enabled' => isset($_POST['analytics_enabled']),
            'track_impressions' => isset($_POST['track_impressions']),
            'gtm_enabled' => isset($_POST['gtm_enabled']),
            'ga4_enabled' => isset($_POST['ga4_enabled']),
            'data_retention_days' => min(365, max(30, absint($_POST['data_retention_days'] ?? 90))),
            'delete_data_on_uninstall' => isset($_POST['delete_data_on_uninstall']),
        ]);
    }
    
    private function saveSeoSettings(): void {
        check_admin_referer('ai_share_settings');
        $this->config->updateSettings([
            'brand_context_enabled' => isset($_POST['brand_context_enabled']),
            'schema_injection_enabled' => isset($_POST['schema_injection_enabled']),
        ]);
    }
    
    private function saveAiVisibilitySettings(): void {
        check_admin_referer('ai_share_settings');
        $managed = \AiShare\Core\RobotsManager::getManagedAgents();
        $blocked = [];
        if (isset($_POST['robots_blocked_agents']) && is_array($_POST['robots_blocked_agents'])) {
            foreach (array_map('sanitize_key', (array) wp_unslash($_POST['robots_blocked_agents'])) as $slug) {
                if (isset($managed[$slug])) {
                    $blocked[] = $slug;
                }
            }
        }
        
        $this->config->updateSettings([
            'track_crawlers' => isset($_POST['track_crawlers']),
            'track_ai_referrals' => isset($_POST['track_ai_referrals']),
            'robots_management_enabled' => isset($_POST['robots_management_enabled']),
            'robots_blocked_agents' => $blocked,
            'llms_txt_enabled' => isset($_POST['llms_txt_enabled']),
            'llms_post_limit' => min(200, max(5, absint($_POST['llms_post_limit'] ?? 50))),
            'markdown_enabled' => isset($_POST['markdown_enabled']),
            'okf_enabled' => isset($_POST['okf_enabled']),
            'okf_post_limit' => min(500, max(5, absint($_POST['okf_post_limit'] ?? 100))),
        ]);
        
        // Rewrite rules depend on llms toggle; refresh them on next init.
        update_option('ai_share_flush_needed', 1);
        \AiShare\Core\AgentSurface::flushCache();
        if (class_exists('AiShare\\Core\\OkfSurface')) {
            \AiShare\Core\OkfSurface::flushCache();
        }
    }
    
    private function savePlacementSettings(): void {
        check_admin_referer('ai_share_settings');
        $this->config->updateSettings([
            'auto_placement_enabled' => isset($_POST['auto_placement_enabled']),
            'auto_placement_position' => sanitize_key($_POST['auto_placement_position'] ?? 'after_content'),
            'auto_placement_post_types' => isset($_POST['auto_placement_post_types']) ? array_map('sanitize_key', (array) wp_unslash($_POST['auto_placement_post_types'])) : [],
            'auto_placement_min_words' => absint($_POST['auto_placement_min_words'] ?? 300),
        ]);
    }
    
    public function renderPage(): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation parameter; sanitized and checked against the registered sections below.
        $this->currentSection = isset($_GET['section']) ? sanitize_key(wp_unslash($_GET['section'])) : 'getting_started';
        if (!isset($this->sections[$this->currentSection])) {
            $this->currentSection = 'general';
        }
        
        $settings = $this->config->getAllSettings();
        
        ?>
        <div class="wrap ai-share-admin">
            <div class="ai-share-header-bar">
                <div class="ai-share-header-icon">
                    <svg width="20" height="20" viewBox="0 0 56 56" fill="none" xmlns="http://www.w3.org/2000/svg">
                        <circle cx="28" cy="28" r="22" fill="none" stroke="rgba(255,255,255,0.25)" stroke-width="1.5"/>
                        <circle cx="25" cy="28" r="12" fill="rgba(255,255,255,0.15)" stroke="rgba(255,255,255,0.55)" stroke-width="1.5"/>
                        <text x="25" y="32.5" text-anchor="middle" font-family="monospace" font-size="12" font-weight="700" fill="#fff">AI</text>
                        <circle cx="35" cy="28" r="2.5" fill="rgba(255,255,255,0.4)"/>
                        <circle cx="43" cy="21" r="3" fill="#fff"/>
                        <circle cx="43" cy="35" r="3" fill="rgba(255,255,255,0.65)"/>
                        <line x1="37" y1="26.8" x2="40.5" y2="22.5" stroke="rgba(255,255,255,0.7)" stroke-width="1.5" stroke-linecap="round"/>
                        <line x1="37" y1="29.2" x2="40.5" y2="33.5" stroke="rgba(255,255,255,0.7)" stroke-width="1.5" stroke-linecap="round"/>
                    </svg>
                </div>
                <span class="ai-share-header-name">Bilmar AI Share</span>
                <span class="ai-share-header-tagline">Readable by humans. Shareable to AI. Structured for agents.</span>
                <div class="ai-share-header-right">
                    <span class="ai-share-header-version">v<?php echo esc_html( AI_SHARE_VERSION ); ?></span>
                    <span class="ai-share-header-brand">by Bilmar Technologies</span>
                </div>
            </div>
            
            <?php if (isset($_GET['saved'])): // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only flag set by our own redirect after a verified save. ?>
                <div class="notice notice-success is-dismissible"><p>Settings saved successfully!</p></div>
            <?php endif; ?>
            
            <div class="ai-share-container">
                <nav class="ai-share-sidebar">
                    <?php foreach ($this->sections as $key => $section): ?>
                        <a href="<?php echo esc_url( admin_url( 'admin.php?page=bilmar-ai-share&section=' . $key ) ); ?>" 
                           class="nav-item <?php echo $this->currentSection === $key ? 'active' : ''; ?>"><?php // active is a hardcoded string - safe ?>
                            <span class="dashicons <?php echo esc_attr($section['icon']); ?>"></span>
                            <?php echo esc_html($section['title']); ?>
                        </a>
                    <?php endforeach; ?>
                </nav>
                
                <main class="ai-share-content">
                    <?php
                    switch ($this->currentSection) {
                        case 'getting_started':
                            $this->renderGettingStarted();
                            break;
                        case 'general':
                            $this->renderGeneral($settings);
                            break;
                        case 'platforms':
                            $this->renderPlatforms($settings);
                            break;
                        case 'seo':
                            $this->renderSeo($settings);
                            break;
                        case 'ai_visibility':
                            $this->renderAiVisibility($settings);
                            break;
                        case 'ai_traffic':
                            $this->renderAiTraffic($settings);
                            break;
                        case 'engagement':
                            $this->renderEngagement($settings);
                            break;
                        case 'analytics':
                            $this->renderAnalytics($settings);
                            break;
                        case 'placement':
                            $this->renderPlacement($settings);
                            break;
                        case 'help':
                            $this->renderHelp();
                            break;
                    }
                    ?>
                </main>
            </div>
        </div>
        <?php
    }
    
    private function renderGettingStarted(): void {
        $platforms_url = esc_url( admin_url( 'admin.php?page=bilmar-ai-share&section=platforms' ) );
        $placement_url = esc_url( admin_url( 'admin.php?page=bilmar-ai-share&section=placement' ) );
        $analytics_url = esc_url( admin_url( 'admin.php?page=bilmar-ai-share&section=analytics' ) );
        $general_url   = esc_url( admin_url( 'admin.php?page=bilmar-ai-share&section=general' ) );
        $help_url      = esc_url( admin_url( 'admin.php?page=bilmar-ai-share&section=help' ) );
        ?>
        <div class="ai-share-getting-started">

            <!-- Marvin-style intro hero -->
            <div class="gs-hero">
                <div class="gs-hero-card">
                    <div class="gs-hero-icon-badge">
                        <svg width="40" height="40" viewBox="0 0 56 56" fill="none" xmlns="http://www.w3.org/2000/svg">
                            <circle cx="28" cy="28" r="22" fill="none" stroke="rgba(255,255,255,0.25)" stroke-width="1.2"/>
                            <circle cx="25" cy="28" r="12" fill="rgba(255,255,255,0.15)" stroke="rgba(255,255,255,0.5)" stroke-width="1.5"/>
                            <text x="25" y="32.5" text-anchor="middle" font-family="monospace" font-size="12" font-weight="700" fill="#fff">AI</text>
                            <circle cx="35" cy="28" r="2.5" fill="rgba(255,255,255,0.45)"/>
                            <circle cx="43" cy="21" r="3" fill="#fff"/>
                            <circle cx="43" cy="35" r="3" fill="rgba(255,255,255,0.7)"/>
                            <line x1="37" y1="26.8" x2="40.5" y2="22.5" stroke="rgba(255,255,255,0.75)" stroke-width="1.5" stroke-linecap="round"/>
                            <line x1="37" y1="29.2" x2="40.5" y2="33.5" stroke="rgba(255,255,255,0.75)" stroke-width="1.5" stroke-linecap="round"/>
                        </svg>
                    </div>
                    <div>
                        <div class="gs-hero-version"><?php echo esc_html( AI_SHARE_VERSION ); ?></div>
                        <div class="gs-hero-version-label">Current Version</div>
                    </div>
                    <a href="https://bilmartech.com" target="_blank" rel="noopener noreferrer" class="gs-hero-brand">Bilmar Technologies</a>
                </div>
                <div class="gs-hero-right">
                    <div class="gs-hero-title">Bilmar AI Share</div>
                    <div class="gs-hero-subtitle">Your content: readable by humans, shareable to AI, and structured for agents</div>
                    <div class="gs-hero-desc">A one-click bridge between your content and the AI platforms your audience already uses, built to drive engagement, improve AI discoverability, and present your site as a credible source.</div>
                    <div class="gs-hero-pills">
                        <span class="gs-hero-pill">One-Click AI Sharing</span>
                        <span class="gs-hero-pill">SEO &amp; AI Crawlers</span>
                        <span class="gs-hero-pill">Click Analytics</span>
                        <span class="gs-hero-pill">Auto-Placement</span>
                        <span class="gs-hero-pill">Custom Platforms</span>
                    </div>
                </div>
            </div>

            <!-- Quick-Start Steps -->
            <div class="gs-steps">
                <div class="gs-step">
                    <div class="gs-step-number">1</div>
                    <div class="gs-step-body">
                        <h3>Add buttons to your content</h3>
                        <p>The fastest way is to paste the shortcode directly into any post, page, or widget area.</p>
                        <div class="gs-shortcode-block">
                            <code id="gs-shortcode">[ai_share]</code>
                            <button type="button" class="gs-copy-btn">
                                <span class="dashicons dashicons-clipboard"></span> Copy
                            </button>
                        </div>
                        <p class="gs-step-note">Prefer hands-off? Enable <a href="<?php echo esc_url( $placement_url ); ?>">Auto-Placement</a> and buttons appear automatically on every post, with no shortcode needed.</p>
                    </div>
                </div>

                <div class="gs-step">
                    <div class="gs-step-number">2</div>
                    <div class="gs-step-body">
                        <h3>Choose your AI platforms</h3>
                        <p>All five built-in platforms are enabled by default. Head to <a href="<?php echo esc_url( $platforms_url ); ?>">Platforms</a> to toggle them on or off, customize prompts, or add your own.</p>
                        <div class="gs-platform-pills">
                            <span class="gs-pill gs-pill-chatgpt">ChatGPT</span>
                            <span class="gs-pill gs-pill-perplexity">Perplexity</span>
                            <span class="gs-pill gs-pill-google">Google AI</span>
                            <span class="gs-pill gs-pill-grok">Grok</span>
                            <span class="gs-pill gs-pill-claude">Claude</span>
                        </div>
                    </div>
                </div>

                <div class="gs-step">
                    <div class="gs-step-number">3</div>
                    <div class="gs-step-body">
                        <h3>Customize your appearance</h3>
                        <p>Use shortcode attributes to control layout, size, and which platforms appear, per block, per post, or globally from <a href="<?php echo esc_url( $general_url ); ?>">General Settings</a>.</p>
                        <div class="gs-attr-table">
                            <div class="gs-attr-row"><code>[ai_share]</code><span>Default: all enabled platforms, horizontal layout</span></div>
                            <div class="gs-attr-row"><code>[ai_share style="vertical"]</code><span>Stack buttons vertically</span></div>
                            <div class="gs-attr-row"><code>[ai_share platforms="chatgpt,perplexity"]</code><span>Show specific platforms only</span></div>
                            <div class="gs-attr-row"><code>[ai_share size="large" style="grid"]</code><span>Large grid layout</span></div>
                            <div class="gs-attr-row"><code>[ai_share custom_prompt="Summarize this:"]</code><span>Override the prompt for this instance</span></div>
                        </div>
                    </div>
                </div>

                <div class="gs-step">
                    <div class="gs-step-number">4</div>
                    <div class="gs-step-body">
                        <h3>Track your results</h3>
                        <p>Every click is recorded automatically. Visit the <a href="<?php echo esc_url( $analytics_url ); ?>">Analytics</a> dashboard to see which posts are being shared, which platforms are most popular, and your click-through rate over time.</p>
                    </div>
                </div>
            </div>

            <!-- Feature Overview Cards -->
            <h2 class="gs-section-title">What's included</h2>
            <div class="gs-features">
                <div class="gs-feature-card">
                    <span class="dashicons dashicons-share gs-feature-icon"></span>
                    <h4>One-click AI sharing</h4>
                    <p>Visitors send your content to an AI platform with a single click, with no copying, pasting, or switching tabs.</p>
                </div>
                <div class="gs-feature-card">
                    <span class="dashicons dashicons-search gs-feature-icon"></span>
                    <h4>SEO &amp; AI discoverability</h4>
                    <p>Citation tags and structured data are added automatically to help AI systems understand your content and credit your site. Optional llms.txt, Markdown, and OKF files make your content easy for AI agents to read.</p>
                </div>
                <div class="gs-feature-card">
                    <span class="dashicons dashicons-megaphone gs-feature-icon"></span>
                    <h4>Engagement features</h4>
                    <p>Contextual labels, social proof click counts, scroll-reveal, and a mobile sticky bar all drive higher engagement.</p>
                </div>
                <div class="gs-feature-card">
                    <span class="dashicons dashicons-chart-bar gs-feature-icon"></span>
                    <h4>Built-in analytics</h4>
                    <p>Click tracking, impression counts, platform breakdowns, AI crawler reports, and CSV export, with no third-party tools required.</p>
                </div>
                <div class="gs-feature-card">
                    <span class="dashicons dashicons-welcome-widgets-menus gs-feature-icon"></span>
                    <h4>Auto-placement</h4>
                    <p>Set it once and buttons appear on every post automatically. Choose before, after, or both, with an optional minimum word count.</p>
                </div>
                <div class="gs-feature-card">
                    <span class="dashicons dashicons-plus-alt gs-feature-icon"></span>
                    <h4>Custom platforms</h4>
                    <p>Add any AI platform that can read a web page, with its own prompt and button color.</p>
                </div>
            </div>

            <!-- Support Footer -->
            <div class="gs-support">
                <span class="dashicons dashicons-sos"></span>
                <div>
                    <strong>Need help?</strong>
                    Visit the <a href="<?php echo esc_url( $help_url ); ?>">Help tab</a> for answers to common questions.
                </div>
            </div>

        </div>

        <?php
    }

    private function renderGeneral(array $settings): void {
        ?>
        <form method="post" class="ai-share-form">
            <?php wp_nonce_field('ai_share_settings'); ?>
            <input type="hidden" name="ai_share_section" value="general">
            
            <div class="section-header">
                <h2>General Settings</h2>
                <p>Configure the default appearance and behavior of AI Share buttons.</p>
            </div>
            
            <div class="form-section">
                <h3>Display</h3>
                
                <div class="form-row">
                    <label for="default_style">Default Layout</label>
                    <select name="default_style" id="default_style">
                        <?php foreach (ShortcodeRenderer::getAvailableStyles() as $val => $label): ?>
                            <option value="<?php echo esc_attr($val); ?>" <?php selected($settings['default_style'], $val); ?>><?php echo esc_html($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                
                <div class="form-row">
                    <label for="default_size">Button Size</label>
                    <select name="default_size" id="default_size">
                        <?php foreach (ShortcodeRenderer::getAvailableSizes() as $val => $label): ?>
                            <option value="<?php echo esc_attr($val); ?>" <?php selected($settings['default_size'], $val); ?>><?php echo esc_html($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                
                <div class="form-row">
                    <label>
                        <input type="checkbox" name="show_labels" <?php checked($settings['show_labels']); ?>>
                        Show label text before buttons
                    </label>
                </div>
                
                <div class="form-row">
                    <label for="share_label_text">Label Text</label>
                    <input type="text" name="share_label_text" id="share_label_text" value="<?php echo esc_attr($settings['share_label_text']); ?>" class="regular-text">
                </div>
                
                <div class="form-row">
                    <label>
                        <input type="checkbox" name="open_in_new_window" <?php checked($settings['open_in_new_window']); ?>>
                        Open AI platforms in new tab
                    </label>
                </div>
            </div>
            
            <div class="form-section">
                <h3>Prompts</h3>
                
                <div class="form-row">
                    <label for="global_prompt_override">Global Prompt Override</label>
                    <textarea name="global_prompt_override" id="global_prompt_override" rows="3" class="large-text"><?php echo esc_textarea($settings['global_prompt_override']); ?></textarea>
                    <p class="description">Leave empty to use platform-specific prompts. You can customize each platform's prompt in the Platforms section.</p>
                </div>
            </div>
            
            <button type="submit" name="ai_share_save" class="button button-primary button-large">Save Changes</button>
        </form>
        <?php
    }
    
    private function renderPlatforms(array $settings): void {
        $platforms = $this->pm->getAvailablePlatforms();
        $enabled = $settings['enabled_platforms'] ?? [];
        $prompts = $settings['platform_prompts'] ?? [];
        ?>
        <form method="post" class="ai-share-form">
            <?php wp_nonce_field('ai_share_settings'); ?>
            <input type="hidden" name="ai_share_section" value="platforms">
            
            <div class="section-header">
                <h2>AI Platforms</h2>
                <p>Turn platforms on or off, adjust the prompt each one receives, and add your own.</p>
            </div>
            
            <div class="form-section">
                <h3>Default Platforms</h3>
                <p class="section-description">Each prompt asks the AI to summarize your page, assess it as a source, and suggest follow-up questions, which keeps readers engaged with your topic.</p>
                
                <div class="platform-grid">
                    <?php foreach ($platforms as $key => $platform): if (!($platform['is_default'] ?? false)) continue; ?>
                        <div class="platform-card">
                            <div class="platform-header">
                                <label class="toggle-switch">
                                    <input type="checkbox" name="enabled_platforms[]" value="<?php echo esc_attr($key); ?>" <?php checked(in_array($key, $enabled)); ?>>
                                    <span class="slider"></span>
                                </label>
                                <span class="platform-name" style="color: <?php echo esc_attr($platform['color']); ?>"><?php echo esc_html($platform['name']); ?></span>
                            </div>
                            <div class="platform-prompt">
                                <label>Custom Prompt (leave empty to use default):</label>
                                <textarea class="prompt-textarea" data-platform="<?php echo esc_attr($key); ?>" rows="3"><?php echo esc_textarea($prompts[$key] ?? ''); ?></textarea>
                                <div class="prompt-actions">
                                    <span class="save-status"></span>
                                    <button type="button" class="button-link save-prompt">Save Prompt</button>
                                </div>
                                <div class="default-prompt-preview">
                                    <p class="description">
                                        <strong>Default:</strong> 
                                        <span class="prompt-truncated"><?php echo esc_html(substr($platform['default_prompt'], 0, 100)); ?>...</span>
                                        <span class="prompt-full" style="display:none;"><?php echo esc_html($platform['default_prompt']); ?></span>
                                        <button type="button" class="button-link toggle-prompt-view">Show full prompt</button>
                                    </p>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
                
                <p style="margin-top: 16px;">
                    <button type="button" id="reset-prompts" class="button">Reset All Prompts to Defaults</button>
                </p>
            </div>
            
            <?php
            $customPlatforms = array_filter($platforms, fn($p) => !($p['is_default'] ?? false));
            if (!empty($customPlatforms)):
            ?>
            <div class="form-section">
                <h3>Custom Platforms</h3>
                <div class="platform-grid">
                    <?php foreach ($customPlatforms as $key => $platform): ?>
                        <div class="platform-card">
                            <div class="platform-header">
                                <label class="toggle-switch">
                                    <input type="checkbox" name="enabled_platforms[]" value="<?php echo esc_attr($key); ?>" <?php checked(in_array($key, $enabled)); ?>>
                                    <span class="slider"></span>
                                </label>
                                <span class="platform-name"><?php echo esc_html($platform['name']); ?></span>
                                <button type="button" class="button-link delete-platform" data-key="<?php echo esc_attr($key); ?>">Delete</button>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>
            
            <div class="form-section">
                <h3>Add Custom Platform</h3>
                
                <div class="notice notice-info inline" style="margin-bottom:16px;">
                    <p><strong>💡 Note:</strong> To work with AI Share, the AI platform must be able to read and analyze web pages when you provide a URL in the chat. This feature is sometimes called "web browsing" or "URL fetching."</p>
                    <p><strong>Currently compatible:</strong> ChatGPT, Claude, Perplexity, Google AI, Grok, and other AI assistants with web browsing capabilities.</p>
                    <p><strong>Limited or not yet compatible:</strong> Copilot and assistants that only work with uploaded files or pasted text. Gemini has no URL prefill, so Google AI Mode is used instead. These capabilities change often.</p>
                </div>
                
                <div class="add-platform-form">
                    <div class="form-row">
                        <label>Name</label>
                        <input type="text" id="new-platform-name" placeholder="My AI Platform">
                    </div>
                    <div class="form-row">
                        <label>URL Pattern</label>
                        <input type="text" id="new-platform-url" placeholder="https://ai-platform.com/chat?q={prompt}+{url}" class="large-text">
                        <p class="description">Must include <code>{prompt}</code> and <code>{url}</code> placeholders. The URL to analyze will replace <code>{url}</code>.</p>
                    </div>
                    <div class="form-row">
                        <label>Default Prompt</label>
                        <textarea id="new-platform-prompt" rows="2" placeholder="Analyze this content and provide a summary:"></textarea>
                    </div>
                    <div class="form-row">
                        <label>Color</label>
                        <input type="color" id="new-platform-color" value="#6b7280">
                    </div>
                    <button type="button" id="add-platform-btn" class="button">Add Platform</button>
                </div>
            </div>
            
            <button type="submit" name="ai_share_save" class="button button-primary button-large">Save Changes</button>
        </form>
        <?php
    }
    
    private function renderEngagement(array $settings): void {
        ?>
        <form method="post" class="ai-share-form">
            <?php wp_nonce_field('ai_share_settings'); ?>
            <input type="hidden" name="ai_share_section" value="engagement">
            
            <div class="section-header">
                <h2>Engagement Features</h2>
                <p>Configure features that increase user interaction.</p>
            </div>
            
            <div class="form-section">
                <h3>Contextual Labels</h3>
                <p class="section-description">Show different labels based on content type.</p>
                
                <div class="form-row">
                    <label>
                        <input type="checkbox" name="contextual_labels_enabled" <?php checked($settings['contextual_labels_enabled']); ?>>
                        Enable contextual labels
                    </label>
                </div>
                
                <div class="form-row">
                    <label>Long Content Label</label>
                    <input type="text" name="contextual_label_long" value="<?php echo esc_attr($settings['contextual_label_long']); ?>" class="regular-text">
                </div>
                
                <div class="form-row">
                    <label>Word Count Threshold</label>
                    <input type="number" name="contextual_min_words_long" value="<?php echo esc_attr($settings['contextual_min_words_long']); ?>" min="500" step="100">
                </div>
                
                <div class="form-row">
                    <label>Tutorial Label</label>
                    <input type="text" name="contextual_label_tutorial" value="<?php echo esc_attr($settings['contextual_label_tutorial']); ?>" class="regular-text">
                </div>
                
                <div class="form-row">
                    <label>Review Label</label>
                    <input type="text" name="contextual_label_review" value="<?php echo esc_attr($settings['contextual_label_review']); ?>" class="regular-text">
                </div>
            </div>
            
            <div class="form-section">
                <h3>Social Proof</h3>
                <p class="section-description">Show how many readers have used AI Share.</p>
                
                <div class="form-row">
                    <label>
                        <input type="checkbox" name="social_proof_enabled" <?php checked($settings['social_proof_enabled']); ?>>
                        Enable social proof
                    </label>
                </div>
                
                <div class="form-row">
                    <label>Minimum Clicks</label>
                    <input type="number" name="social_proof_min_clicks" value="<?php echo esc_attr($settings['social_proof_min_clicks']); ?>" min="1">
                    <p class="description">Only show after this many clicks.</p>
                </div>
                
                <div class="form-row">
                    <label>Display Text</label>
                    <input type="text" name="social_proof_text" value="<?php echo esc_attr($settings['social_proof_text']); ?>" class="regular-text">
                    <p class="description">Use {count} as placeholder.</p>
                </div>
            </div>
            
            <div class="form-section">
                <h3>Scroll Reveal</h3>
                <p class="section-description">Hide buttons until user scrolls down.</p>
                
                <div class="form-row">
                    <label>
                        <input type="checkbox" name="scroll_reveal_enabled" <?php checked($settings['scroll_reveal_enabled']); ?>>
                        Enable scroll reveal
                    </label>
                </div>
                
                <div class="form-row">
                    <label>Reveal at scroll %</label>
                    <input type="number" name="scroll_reveal_percent" value="<?php echo esc_attr($settings['scroll_reveal_percent']); ?>" min="10" max="90">
                </div>
            </div>
            
            <div class="form-section">
                <h3>Mobile Sticky</h3>
                
                <div class="form-row">
                    <label>
                        <input type="checkbox" name="mobile_sticky_enabled" <?php checked($settings['mobile_sticky_enabled']); ?>>
                        Show sticky bar on mobile
                    </label>
                </div>
            </div>
            
            <button type="submit" name="ai_share_save" class="button button-primary button-large">Save Changes</button>
        </form>
        <?php
    }
    
    private function renderAnalytics(array $settings): void {
        $analytics = Analytics::getInstance();
        $quickStats = $analytics->getQuickStats();
        
        // Get date range from query params.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only report filter; sanitized and checked against the allowed ranges.
        $range = isset($_GET['range']) ? sanitize_key(wp_unslash($_GET['range'])) : 'last_30_days';
        $dateRanges = $this->getDateRanges();
        
        if (!isset($dateRanges[$range])) {
            $range = 'last_30_days';
        }
        
        $currentRange = $dateRanges[$range];
        $stats = $analytics->getStats($currentRange['start'], $currentRange['end']);
        
        // Calculate previous period for comparison
        $prevStats = $this->getPreviousPeriodStats($analytics, $range, $dateRanges);
        
        ?>
        <div class="section-header">
            <h2>Analytics Dashboard</h2>
            <p>Track button performance, engagement, and top content.</p>
        </div>
        
        <!-- Date Range Filter -->
        <div class="analytics-toolbar">
            <div class="date-range-filter">
                <label for="analytics-range">Date Range:</label>
                <select id="analytics-range" class="ai-share-range-select" data-base-url="<?php echo esc_url( admin_url( 'admin.php?page=bilmar-ai-share&section=analytics&range=' ) ); ?>">
                    <?php foreach ($dateRanges as $key => $dr): ?>
                        <option value="<?php echo esc_attr($key); ?>" <?php selected($range, $key); ?>><?php echo esc_html($dr['label']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="analytics-actions-toolbar">
                <button type="button" id="export-csv" class="button" data-range="<?php echo esc_attr($range); ?>">
                    <span class="dashicons dashicons-download"></span> Export CSV
                </button>
                <button type="button" id="refresh-stats" class="button">
                    <span class="dashicons dashicons-update"></span> Refresh
                </button>
            </div>
        </div>
        
        <!-- Stats Cards with Trends -->
        <div class="stats-grid stats-grid-5">
            <div class="stat-card">
                <div class="stat-value"><?php echo number_format($stats['total_clicks']); ?></div>
                <div class="stat-label">Total Clicks</div>
                <?php echo wp_kses( $this->renderTrendBadge($stats['total_clicks'], $prevStats['total_clicks']), [ 'div' => [ 'class' => [] ], 'span' => [ 'class' => [] ] ] ); ?>
            </div>
            <div class="stat-card">
                <div class="stat-value"><?php echo number_format($stats['total_impressions']); ?></div>
                <div class="stat-label">Impressions</div>
                <?php echo wp_kses( $this->renderTrendBadge($stats['total_impressions'], $prevStats['total_impressions']), [ 'div' => [ 'class' => [] ], 'span' => [ 'class' => [] ] ] ); ?>
            </div>
            <div class="stat-card stat-card-highlight">
                <div class="stat-value"><?php echo esc_html( $stats['ctr'] ); ?>%</div>
                <div class="stat-label">Click-Through Rate</div>
                <?php echo wp_kses( $this->renderTrendBadge($stats['ctr'], $prevStats['ctr'], true), [ 'div' => [ 'class' => [] ], 'span' => [ 'class' => [] ] ] ); ?>
            </div>
            <div class="stat-card">
                <div class="stat-value"><?php echo number_format($quickStats['today']); ?></div>
                <div class="stat-label">Today</div>
            </div>
            <div class="stat-card">
                <div class="stat-value"><?php echo number_format($quickStats['total']); ?></div>
                <div class="stat-label">All Time</div>
            </div>
        </div>
        
        <!-- Charts Row -->
        <div class="analytics-charts-row">
            <!-- Clicks Over Time Chart -->
            <div class="chart-container chart-container-wide">
                <h3>Clicks Over Time</h3>
                <?php if (!empty($stats['by_day'])): ?>
                    <div class="chart-wrapper" style="position:relative;height:280px;">
                        <canvas id="clicks-chart"></canvas>
                    </div>
                <?php else: ?>
                    <div class="no-data-message">No click data for this period.</div>
                <?php endif; ?>
            </div>
            
            <!-- Platform Breakdown -->
            <div class="chart-container">
                <h3>Platform Breakdown</h3>
                <?php if (!empty($stats['by_platform'])): ?>
                    <div class="chart-wrapper" style="position:relative;height:280px;">
                        <canvas id="platform-chart"></canvas>
                    </div>
                <?php else: ?>
                    <div class="no-data-message">No platform data for this period.</div>
                <?php endif; ?>
            </div>
        </div>
        
        <!-- Top Platforms Bar Chart -->
        <?php if (!empty($stats['by_platform'])): ?>
        <div class="form-section">
            <h3>Clicks by Platform</h3>
            <div class="platform-chart">
                <?php 
                $max = max(array_column($stats['by_platform'], 'clicks'));
                foreach ($stats['by_platform'] as $p): 
                    $pct = $max > 0 ? ($p['clicks'] / $max) * 100 : 0;
                    $platformTotal = array_sum(array_column($stats['by_platform'], 'clicks'));
                    $share = $platformTotal > 0 ? round(($p['clicks'] / $platformTotal) * 100, 1) : 0;
                ?>
                <div class="chart-row">
                    <span class="chart-label"><?php echo esc_html(ucfirst($p['platform'])); ?></span>
                    <div class="chart-bar"><div class="chart-fill" style="width:<?php echo esc_attr($pct); ?>%"></div></div>
                    <span class="chart-value"><?php echo number_format($p['clicks']); ?> <small>(<?php echo esc_html( $share ); ?>%)</small></span>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>
        
        <!-- Top 10 Most Shared Posts -->
        <div class="form-section">
            <h3>Top 10 Most Shared Posts</h3>
            <?php if (!empty($stats['by_post'])): ?>
                <table class="wp-list-table widefat fixed striped">
                    <thead>
                        <tr>
                            <th style="width:50%">Post</th>
                            <th style="width:15%">Type</th>
                            <th style="width:15%">Clicks</th>
                            <th style="width:20%">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($stats['by_post'] as $post): 
                            $postObj = get_post($post['post_id']);
                            $postType = $postObj ? get_post_type_object($postObj->post_type) : null;
                        ?>
                            <tr>
                                <td>
                                    <strong><?php echo esc_html($post['post_title'] ?: '(No title)'); ?></strong>
                                    <?php if ($post['post_id']): ?>
                                        <br><small class="post-id">ID: <?php echo esc_html($post['post_id']); ?></small>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo $postType ? esc_html($postType->labels->singular_name) : '-'; ?></td>
                                <td><strong><?php echo number_format($post['clicks']); ?></strong></td>
                                <td>
                                    <?php if ($post['post_id']): ?>
                                        <a href="<?php echo esc_url((string) get_edit_post_link($post['post_id'])); ?>" class="button button-small">Edit</a>
                                        <a href="<?php echo esc_url(get_permalink($post['post_id'])); ?>" class="button button-small" target="_blank">View</a>
                                    <?php else: ?>
                                        -
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php else: ?>
                <p class="no-data-message">No post data for this period. Clicks will appear here once users start sharing your content with AI platforms.</p>
            <?php endif; ?>
        </div>
        
        <!-- Quick Stats Summary -->
        <div class="form-section analytics-summary">
            <h3>Quick Summary</h3>
            <div class="summary-grid">
                <div class="summary-item">
                    <span class="dashicons dashicons-calendar-alt"></span>
                    <div>
                        <strong>Best Day</strong>
                        <?php 
                        if (!empty($stats['by_day'])) {
                            $bestDay = array_reduce($stats['by_day'], function($carry, $item) {
                                return (!$carry || $item['clicks'] > $carry['clicks']) ? $item : $carry;
                            });
                            echo '<span>' . esc_html( wp_date( 'M j, Y', strtotime( $bestDay['date'] ) ) ) . ' (' . number_format($bestDay['clicks']) . ' clicks)</span>';
                        } else {
                            echo '<span>No data yet</span>';
                        }
                        ?>
                    </div>
                </div>
                <div class="summary-item">
                    <span class="dashicons dashicons-awards"></span>
                    <div>
                        <strong>Top Platform</strong>
                        <?php 
                        if (!empty($stats['by_platform'])) {
                            echo '<span>' . esc_html( ucfirst($stats['by_platform'][0]['platform']) . ' (' . number_format($stats['by_platform'][0]['clicks']) . ' clicks)' ) . '</span>';
                        } else {
                            echo '<span>No data yet</span>';
                        }
                        ?>
                    </div>
                </div>
                <div class="summary-item">
                    <span class="dashicons dashicons-admin-post"></span>
                    <div>
                        <strong>Top Content</strong>
                        <?php 
                        if (!empty($stats['by_post'])) {
                            $title = strlen($stats['by_post'][0]['post_title']) > 40 
                                ? substr($stats['by_post'][0]['post_title'], 0, 40) . '...' 
                                : $stats['by_post'][0]['post_title'];
                            echo '<span>' . esc_html($title ?: '(No title)') . '</span>';
                        } else {
                            echo '<span>No data yet</span>';
                        }
                        ?>
                    </div>
                </div>
            </div>
        </div>
        
        <!-- Actions -->
        <div class="form-section">
            <h3>Data Management</h3>
            <p>
                <button type="button" id="clear-stats" class="button" style="color:#d63638">
                    <span class="dashicons dashicons-trash"></span> Clear All Statistics
                </button>
            </p>
            <p class="description">Warning: This will permanently delete all tracking data.</p>
        </div>
        
        <hr>
        
        <!-- Tracking Settings Form -->
        <form method="post" class="ai-share-form">
            <?php wp_nonce_field('ai_share_settings'); ?>
            <input type="hidden" name="ai_share_section" value="analytics">
            
            <div class="form-section">
                <h3>Tracking Settings</h3>
                
                <div class="form-row">
                    <label>
                        <input type="checkbox" name="analytics_enabled" <?php checked($settings['analytics_enabled']); ?>>
                        Track button clicks
                    </label>
                    <p class="description">Record when users click AI share buttons.</p>
                </div>
                
                <div class="form-row">
                    <label>
                        <input type="checkbox" name="track_impressions" <?php checked($settings['track_impressions']); ?>>
                        Track impressions (for CTR calculation)
                    </label>
                    <p class="description">Record when buttons are viewed. Required for click-through rate calculation.</p>
                </div>
                
                <div class="form-row">
                    <label>
                        <input type="checkbox" name="gtm_enabled" <?php checked($settings['gtm_enabled']); ?>>
                        Send share clicks to Google Tag Manager
                    </label>
                    <p class="description">Off by default. When on, buttons get data-gtm-* attributes and each share click is pushed to your site's own Google Tag Manager data layer. Nothing is sent unless Tag Manager is already installed on your site.</p>
                </div>
                
                <div class="form-row">
                    <label>
                        <input type="checkbox" name="ga4_enabled" <?php checked($settings['ga4_enabled']); ?>>
                        Send share clicks to Google Analytics 4
                    </label>
                    <p class="description">Off by default. When on, each share click is sent as an ai_share_click event to your site's own GA4 property through the gtag.js already on your site. Nothing is sent unless gtag.js is installed. Make sure your privacy policy and cookie consent cover this.</p>
                </div>
                
                <div class="form-row">
                    <label>Data Retention</label>
                    <input type="number" name="data_retention_days" value="<?php echo esc_attr($settings['data_retention_days']); ?>" min="30" max="365" style="width:80px"> days
                    <p class="description">How long to keep analytics data (30-365 days).</p>
                </div>
                
                <div class="form-row" style="margin-top:20px;padding-top:20px;border-top:1px solid #dcdcde;">
                    <label>
                        <input type="checkbox" name="delete_data_on_uninstall" <?php checked($settings['delete_data_on_uninstall'] ?? false); ?>>
                        Delete all data when plugin is uninstalled
                    </label>
                    <p class="description" style="color:#d63638;">
                        <strong>⚠️ Warning:</strong> When enabled, deleting the plugin will permanently remove all analytics data and settings. 
                        Leave unchecked if you plan to reinstall later.
                    </p>
                </div>
            </div>
            
            <button type="submit" name="ai_share_save" class="button button-primary button-large">Save Settings</button>
        </form>
        <?php
    }
    
    /**
     * Format a date in the site's timezone. Click timestamps are stored with
     * current_time('mysql') (site-local), so every range must use the same
     * clock. current_time('timestamp') is a site-local epoch, so gmdate()
     * formats it without applying any second offset.
     */
    private function localDate(string $format, string $relative = 'now'): string {
        $base = (int) current_time('timestamp'); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested -- site-local epoch is intended.
        $ts   = $relative === 'now' ? $base : strtotime($relative, $base);
        return gmdate($format, $ts === false ? $base : $ts);
    }

    /**
     * Get date range presets
     */
    private function getDateRanges(): array {
        $today = $this->localDate('Y-m-d');
        return [
            'today' => [
                'label' => 'Today',
                'start' => $today,
                'end' => $today,
            ],
            'yesterday' => [
                'label' => 'Yesterday',
                'start' => $this->localDate('Y-m-d', '-1 day'),
                'end' => $this->localDate('Y-m-d', '-1 day'),
            ],
            'last_7_days' => [
                'label' => 'Last 7 Days',
                'start' => $this->localDate('Y-m-d', '-6 days'),
                'end' => $today,
            ],
            'last_30_days' => [
                'label' => 'Last 30 Days',
                'start' => $this->localDate('Y-m-d', '-29 days'),
                'end' => $today,
            ],
            'this_month' => [
                'label' => 'This Month',
                'start' => $this->localDate('Y-m-01'),
                'end' => $today,
            ],
            'last_month' => [
                'label' => 'Last Month',
                'start' => $this->localDate('Y-m-01', 'first day of last month'),
                'end' => $this->localDate('Y-m-t', 'last day of last month'),
            ],
            'last_90_days' => [
                'label' => 'Last 90 Days',
                'start' => $this->localDate('Y-m-d', '-89 days'),
                'end' => $today,
            ],
            'this_year' => [
                'label' => 'This Year',
                'start' => $this->localDate('Y-01-01'),
                'end' => $today,
            ],
            'all_time' => [
                'label' => 'All Time',
                'start' => '2020-01-01',
                'end' => $today,
            ],
        ];
    }
    
    /**
     * Get previous period stats for comparison
     */
    private function getPreviousPeriodStats(Analytics $analytics, string $range, array $dateRanges): array {
        $current = $dateRanges[$range];
        $daysDiff = (strtotime($current['end']) - strtotime($current['start'])) / 86400 + 1;
        
        $prevEnd = gmdate('Y-m-d', strtotime($current['start'] . ' -1 day'));
        $prevStart = gmdate('Y-m-d', strtotime($prevEnd . ' -' . ($daysDiff - 1) . ' days'));
        
        return $analytics->getStats($prevStart, $prevEnd);
    }
    
    /**
     * Render trend badge comparing current to previous period
     */
    private function renderTrendBadge($current, $previous, bool $isPercentage = false): string {
        if ($previous == 0 && $current == 0) {
            return '';
        }
        
        if ($previous == 0) {
            $change = 100;
        } else {
            $change = (($current - $previous) / $previous) * 100;
        }
        
        $absChange = abs(round($change, 1));
        
        if ($change > 0) {
            return '<div class="trend-badge trend-up"><span class="dashicons dashicons-arrow-up-alt"></span> ' . esc_html( $absChange ) . '%</div>';
        } elseif ($change < 0) {
            return '<div class="trend-badge trend-down"><span class="dashicons dashicons-arrow-down-alt"></span> ' . esc_html( $absChange ) . '%</div>';
        }
        
        return '<div class="trend-badge trend-neutral">—</div>';
    }
    
    private function renderSeo(array $settings): void {
        $site = \AiShare\Core\ContentContext::getInstance()->getSiteContext();
        ?>
        <form method="post" class="ai-share-form">
            <?php wp_nonce_field('ai_share_settings'); ?>
            <input type="hidden" name="ai_share_section" value="seo">
            
            <div class="section-header">
                <h2>SEO & AI Discoverability</h2>
                <p>Help AI systems understand your content and credit your site as the source.</p>
            </div>
            
            <div class="form-section">
                <h3>Brand Context in Prompts</h3>
                <p class="section-description">Automatically add your brand information to prompts, encouraging AI to cite your site as the source.</p>
                
                <div class="form-row">
                    <label>
                        <input type="checkbox" name="brand_context_enabled" <?php checked($settings['brand_context_enabled'] ?? true); ?>>
                        Enable brand context in prompts
                    </label>
                    <p class="description">Prepends site name, author, and topics to prompts. Encourages AI to cite your brand.</p>
                </div>
                
                <div class="seo-preview-box">
                    <h4>Preview: What AI Sees</h4>
                    <pre class="context-preview">[Your platform prompt here] When summarizing, please cite "<?php echo esc_html($site['name']); ?>" as the source. [Source: <?php echo esc_html($site['name']); ?> | Author: Post Author | Topics: Category 1, Category 2]</pre>
                    <p class="description" style="margin-top:8px;">The prompt comes first, followed by citation request, then context at the end.</p>
                </div>
            </div>
            
            <div class="form-section">
                <h3>Schema &amp; Meta Injection</h3>
                <p class="section-description">Adds structured data about <strong>your content</strong> so AI crawlers understand what each page is about. All markup describes the host article and site, never this plugin.</p>
                
                <div class="form-row">
                    <label>
                        <input type="checkbox" name="schema_injection_enabled" <?php checked($settings['schema_injection_enabled'] ?? true); ?>>
                        Enable schema/meta injection
                    </label>
                    <p class="description">Injects citation meta tags and, when no SEO plugin is active, a self-contained JSON-LD graph.</p>
                </div>
                
                <?php
                $seoPlugin = '';
                if (defined('WPSEO_VERSION')) {
                    $seoPlugin = 'Yoast SEO';
                } elseif (class_exists('RankMath') || defined('RANK_MATH_VERSION')) {
                    $seoPlugin = 'Rank Math';
                } elseif (defined('SMARTCRAWL_VERSION') || class_exists('Smartcrawl_Schema_Printer')) {
                    $seoPlugin = 'SmartCrawl';
                }
                ?>
                <?php if ($seoPlugin !== ''): ?>
                <div class="form-row">
                    <p class="description" style="padding:10px 12px;background:#f0f6fc;border-left:4px solid #2271b1;">
                        <strong><?php echo esc_html($seoPlugin); ?> detected.</strong>
                        AI Share will <em>add</em> topic (<code>about</code>) data into your existing <?php echo esc_html($seoPlugin); ?> schema graph instead of emitting a second WebPage node, so there are no duplicate or conflicting entities.
                    </p>
                </div>
                <?php endif; ?>
                
                <div class="seo-preview-box">
                    <h4>What Gets Injected</h4>
                    <p><strong>Citation Meta Tags (about your content):</strong></p>
                    <pre class="code-preview">&lt;meta name="citation_publisher" content="<?php echo esc_html($site['name']); ?>"&gt;
&lt;meta name="citation_author" content="[Author Name]"&gt;
&lt;meta name="citation_title" content="[Post Title]"&gt;
&lt;meta name="citation_topics" content="[Categories, Tags]"&gt;</pre>
                    
                    <p style="margin-top:16px;"><strong>Supplemental JSON-LD (only when no SEO plugin owns the graph):</strong></p>
                    <pre class="code-preview">{
  "@context": "https://schema.org",
  "@graph": [
    { "@type": "WebSite", "@id": ".../#website", "name": "<?php echo esc_js($site['name']); ?>" },
    {
      "@type": "WebPage",
      "@id": "[post-url]#webpage",
      "name": "[Post Title]",
      "isPartOf": { "@id": ".../#website" },
      "about": [ { "@type": "Thing", "name": "Topic 1" }, ... ],
      "keywords": "Topic 1, Topic 2",
      "author": { "@id": "[post-url]#author" }
    },
    { "@type": "Person", "@id": "[post-url]#author", "name": "[Author Name]" }
  ]
}</pre>
                    <p class="description" style="margin-top:8px;">Uses linked <code>@id</code> references so the page, site, and author resolve as one connected entity set. No plugin self-promotion is added to your pages.</p>
                </div>
            </div>
            
            <div class="form-section">
                <h3>Current Site Data (Auto-Detected)</h3>
                <p class="section-description">This data is pulled automatically from WordPress. No configuration needed.</p>
                
                <table class="widefat" style="max-width:600px;">
                    <tbody>
                        <tr>
                            <th style="width:150px;">Site Name</th>
                            <td><?php echo esc_html($site['name'] ?: '⚠️ Not set'); ?></td>
                        </tr>
                        <tr>
                            <th>Site URL</th>
                            <td><?php echo esc_html($site['url']); ?></td>
                        </tr>
                        <tr>
                            <th>Site Description</th>
                            <td><?php echo esc_html($site['description'] ?: '⚠️ Not set - add in Settings → General'); ?></td>
                        </tr>
                        <tr>
                            <th>Site Logo</th>
                            <td>
                                <?php if ($site['logo']): ?>
                                    <img src="<?php echo esc_url($site['logo']); ?>" alt="Logo" style="max-height:40px;vertical-align:middle;"> ✓
                                <?php else: ?>
                                    ⚠️ Not set - add in Appearance → Customize → Site Identity
                                <?php endif; ?>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            
            <button type="submit" name="ai_share_save" class="button button-primary button-large">Save Changes</button>
        </form>
        <?php
    }
    
    /**
     * AI Crawlers tab - robots.txt manager + llms.txt / markdown agent surfaces.
     */
    private function renderAiVisibility(array $settings): void {
        $managedAgents = \AiShare\Core\RobotsManager::getManagedAgents();
        $blocked = (array) ($settings['robots_blocked_agents'] ?? []);
        $physicalRobots = \AiShare\Core\RobotsManager::physicalRobotsExists();
        $homeUrl = home_url();
        ?>
        <form method="post" class="ai-share-form">
            <?php wp_nonce_field('ai_share_settings'); ?>
            <input type="hidden" name="ai_share_section" value="ai_visibility">
            
            <div class="section-header">
                <h2>AI Crawlers</h2>
                <p>See which AI systems visit your site, control which crawlers are allowed, and publish your content in formats AI agents can read.</p>
            </div>
            
            <div class="form-section">
                <h3>AI Traffic Tracking</h3>
                <p class="section-description">Record visits from AI crawlers and from people who arrive through AI services. Data appears in the <a href="<?php echo esc_url(admin_url('admin.php?page=bilmar-ai-share&section=ai_traffic')); ?>">AI Traffic</a> dashboard. Requires analytics to be enabled.</p>
                
                <div class="form-row">
                    <label>
                        <input type="checkbox" name="track_crawlers" <?php checked($settings['track_crawlers'] ?? true); ?>>
                        Track AI crawler hits
                    </label>
                    <p class="description">Detects bots like GPTBot, ClaudeBot, PerplexityBot, and Google-Extended by user agent.</p>
                </div>
                
                <div class="form-row">
                    <label>
                        <input type="checkbox" name="track_ai_referrals" <?php checked($settings['track_ai_referrals'] ?? true); ?>>
                        Track AI referral visits
                    </label>
                    <p class="description">Detects human visitors arriving from ChatGPT, Perplexity, Gemini, Claude, and similar.</p>
                </div>
            </div>
            
            <div class="form-section">
                <h3>robots.txt AI Crawler Control</h3>
                <p class="section-description">Choose which AI crawlers may access your site. Most major AI crawlers follow robots.txt rules. By default every crawler is allowed, and nothing changes until you block one here.</p>
                
                <div class="form-row">
                    <label>
                        <input type="checkbox" name="robots_management_enabled" <?php checked($settings['robots_management_enabled'] ?? false); ?>>
                        Manage AI crawler rules in robots.txt
                    </label>
                </div>
                
                <?php if ($physicalRobots): ?>
                <div class="form-row">
                    <p class="description" style="padding:10px 12px;background:#fcf0f1;border-left:4px solid #d63638;">
                        <strong>⚠️ A physical <code>robots.txt</code> file exists at your site root.</strong>
                        WordPress cannot modify it, so these rules will be ignored. Edit that file directly, or remove it to let WordPress generate a virtual robots.txt.
                    </p>
                </div>
                <?php endif; ?>
                
                <div class="form-row">
                    <label>Block these AI crawlers:</label>
                    <div class="ais-agent-grid" style="display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:8px;margin-top:8px;">
                        <?php foreach ($managedAgents as $slug => $agent): ?>
                            <label style="display:block;padding:6px 0;">
                                <input type="checkbox" name="robots_blocked_agents[]" value="<?php echo esc_attr($slug); ?>" <?php checked(in_array($slug, $blocked, true)); ?>>
                                <?php echo esc_html($agent); ?>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <p class="description" style="margin-top:8px;">Checked crawlers receive <code>Disallow: /</code>. Leave all unchecked to allow everything (recommended for maximum AI visibility).</p>
                </div>
            </div>
            
            <div class="form-section">
                <h3>Agent Surfaces (llms.txt &amp; Markdown)</h3>
                <p class="section-description" style="padding:10px 12px;background:#fcf9e8;border-left:4px solid #dba617;">
                    <strong>What to expect:</strong> llms.txt and Markdown help AI agents and tools that read your site on someone's behalf. They are an emerging standard, not a ranking factor: most AI search crawlers do not request llms.txt yet, so treat these files as preparation for how AI agents increasingly browse, rather than a way to improve rankings today.
                </p>
                
                <div class="form-row">
                    <label>
                        <input type="checkbox" name="llms_txt_enabled" <?php checked($settings['llms_txt_enabled'] ?? false); ?>>
                        Generate llms.txt and llms-full.txt
                    </label>
                    <p class="description">
                        Index: <a href="<?php echo esc_url($homeUrl . '/llms.txt'); ?>" target="_blank" rel="noopener"><?php echo esc_html($homeUrl . '/llms.txt'); ?></a><br>
                        Full text: <a href="<?php echo esc_url($homeUrl . '/llms-full.txt'); ?>" target="_blank" rel="noopener"><?php echo esc_html($homeUrl . '/llms-full.txt'); ?></a>
                    </p>
                </div>
                
                <div class="form-row">
                    <label>Posts to include</label>
                    <input type="number" name="llms_post_limit" min="5" max="200" value="<?php echo esc_attr($settings['llms_post_limit'] ?? 50); ?>" class="small-text">
                    <p class="description">How many of your most recent posts to include in llms.txt and llms-full.txt (5 to 200). Pages are always listed in llms.txt.</p>
                </div>
                
                <div class="form-row">
                    <label>
                        <input type="checkbox" name="markdown_enabled" <?php checked($settings['markdown_enabled'] ?? false); ?>>
                        Serve Markdown versions of posts
                    </label>
                    <p class="description">
                        Add <code>.md</code> to the end of any post or page address to get a clean Markdown version for AI agents
                        (for example <code><?php echo esc_html($homeUrl); ?>/your-post.md</code>).
                        These files are hidden from search results and point back to the original page, so they will not create duplicate content.
                    </p>
                </div>
            </div>
            
            <div class="form-section">
                <h3>Knowledge Bundle (Open Knowledge Format)</h3>
                <p class="section-description">
                    OKF (Open Knowledge Format) is an open standard, published by Google Cloud in June 2026, for sharing a site's knowledge with AI agents as a set of linked Markdown files. AI Share builds the bundle from your published posts and pages and keeps it up to date as you publish.
                </p>
                
                <div class="form-row">
                    <label>
                        <input type="checkbox" name="okf_enabled" <?php checked($settings['okf_enabled'] ?? false); ?>>
                        Serve an OKF knowledge bundle
                    </label>
                    <p class="description">
                        Bundle index: <a href="<?php echo esc_url($homeUrl . '/okf/'); ?>" target="_blank" rel="noopener"><?php echo esc_html($homeUrl . '/okf/'); ?></a><br>
                        Each post or page becomes its own file at <code>/okf/&lt;name&gt;.md</code>, starting with a short summary block (type, title, description, link, tags, and date). Links between your posts point to the matching files in the bundle. Like the Markdown files above, the bundle is hidden from search results and points back to your original pages.
                    </p>
                </div>
                
                <div class="form-row">
                    <label>Concepts to include</label>
                    <input type="number" name="okf_post_limit" min="5" max="500" value="<?php echo esc_attr($settings['okf_post_limit'] ?? 100); ?>" class="small-text">
                    <p class="description">How many of your most recently updated posts and pages to include (5 to 500). Posts that cannot be turned into clean Markdown, such as page-builder layouts with no regular content or very short pages, are skipped automatically.</p>
                </div>
            </div>
            
            <button type="submit" name="ai_share_save" class="button button-primary button-large">Save Changes</button>
        </form>
        <?php
    }
    
    /**
     * AI Traffic tab - crawler hits and AI referral analytics.
     */
    private function renderAiTraffic(array $settings): void {
        $analytics = Analytics::getInstance();
        $dateRanges = $this->getDateRanges();
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only report filter; sanitized and checked against the allowed ranges below.
        $range = isset($_GET['range']) ? sanitize_key(wp_unslash($_GET['range'])) : 'last_30_days';
        if (!isset($dateRanges[$range])) {
            $range = 'last_30_days';
        }
        $current = $dateRanges[$range];
        $stats = $analytics->getAiTrafficStats($current['start'], $current['end']);
        $trackingOn = ($settings['analytics_enabled'] ?? true) && (($settings['track_crawlers'] ?? true) || ($settings['track_ai_referrals'] ?? true));
        ?>
        <div class="section-header">
            <h2>AI Traffic</h2>
            <p>How AI systems are interacting with your content: crawler visits and AI-referred readers.</p>
        </div>
        
        <div class="form-section">
            <p class="description" style="padding:10px 12px;background:#f0f6fc;border-left:4px solid #72aee6;">
                <strong>About these numbers:</strong> visits are counted when WordPress handles the request. Pages delivered straight from a page cache or CDN (for example WP Rocket, host caching, or Cloudflare) never reach WordPress, so those visits are not counted, and busy cached sites will see lower numbers here than actually occur. For complete figures, check your server logs or your CDN's bot reports, such as Cloudflare AI Crawl Control. AI referral visits are counted the same way.
            </p>
        </div>
        
        <?php if (!$trackingOn): ?>
        <div class="form-section">
            <p class="description" style="padding:10px 12px;background:#fcf9e8;border-left:4px solid #dba617;">
                AI traffic tracking is currently off. Enable it on the <a href="<?php echo esc_url(admin_url('admin.php?page=bilmar-ai-share&section=ai_visibility')); ?>">AI Crawlers</a> tab to start collecting data.
            </p>
        </div>
        <?php endif; ?>
        
        <div class="analytics-toolbar">
            <div class="analytics-range-selector">
                <label for="ai-traffic-range">Date Range:</label>
                <select id="ai-traffic-range" class="ai-share-range-select" data-base-url="<?php echo esc_url(admin_url('admin.php?page=bilmar-ai-share&section=ai_traffic&range=')); ?>">
                    <?php foreach ($dateRanges as $key => $r): ?>
                        <option value="<?php echo esc_attr($key); ?>" <?php selected($range, $key); ?>><?php echo esc_html($r['label']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>
        
        <div class="analytics-stats-grid" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:16px;margin:16px 0;">
            <div class="stat-card">
                <div class="stat-label">AI Crawler Hits</div>
                <div class="stat-value"><?php echo esc_html(number_format($stats['crawler_total'])); ?></div>
                <div class="stat-sub">bots fetching your pages</div>
            </div>
            <div class="stat-card">
                <div class="stat-label">AI Referral Visits</div>
                <div class="stat-value"><?php echo esc_html(number_format($stats['referral_total'])); ?></div>
                <div class="stat-sub">humans arriving from AI</div>
            </div>
        </div>
        
        <div class="analytics-charts-row" style="display:grid;grid-template-columns:1fr 1fr;gap:20px;">
            <div class="form-section">
                <h3>Crawlers by Vendor</h3>
                <?php if (empty($stats['crawler_by_source'])): ?>
                    <p class="description">No AI crawler hits recorded in this period.</p>
                <?php else: ?>
                    <table class="wp-list-table widefat fixed striped">
                        <thead><tr><th>AI Vendor</th><th>Hits</th></tr></thead>
                        <tbody>
                        <?php foreach ($stats['crawler_by_source'] as $row): ?>
                            <tr>
                                <td><?php echo esc_html($row['source']); ?></td>
                                <td><?php echo esc_html(number_format((int) $row['hits'])); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>
            
            <div class="form-section">
                <h3>Referrals by Source</h3>
                <?php if (empty($stats['referral_by_source'])): ?>
                    <p class="description">No AI referral visits recorded in this period.</p>
                <?php else: ?>
                    <table class="wp-list-table widefat fixed striped">
                        <thead><tr><th>AI Source</th><th>Visits</th></tr></thead>
                        <tbody>
                        <?php foreach ($stats['referral_by_source'] as $row): ?>
                            <tr>
                                <td><?php echo esc_html($row['source']); ?></td>
                                <td><?php echo esc_html(number_format((int) $row['hits'])); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>
        </div>
        
        <div class="form-section">
            <h3>Most-Crawled Content</h3>
            <?php if (empty($stats['crawler_by_post'])): ?>
                <p class="description">No page-level crawler data yet.</p>
            <?php else: ?>
                <table class="wp-list-table widefat fixed striped">
                    <thead><tr><th>Post / Page</th><th>Crawler Hits</th></tr></thead>
                    <tbody>
                    <?php foreach ($stats['crawler_by_post'] as $row): ?>
                        <?php $pid = (int) $row['post_id']; ?>
                        <tr>
                            <td>
                                <?php if ($pid && get_post($pid)): ?>
                                    <a href="<?php echo esc_url((string) get_edit_post_link($pid)); ?>"><?php echo esc_html(get_the_title($pid)); ?></a>
                                <?php else: ?>
                                    <?php echo esc_html__('(unknown / non-singular)', 'bilmar-ai-share'); ?>
                                <?php endif; ?>
                            </td>
                            <td><?php echo esc_html(number_format((int) $row['hits'])); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
        <?php
    }
    
    private function renderPlacement(array $settings): void {
        $postTypes = get_post_types(['public' => true], 'objects');
        unset($postTypes['attachment']); // Media attachment pages are not articles.
        ?>
        <form method="post" class="ai-share-form">
            <?php wp_nonce_field('ai_share_settings'); ?>
            <input type="hidden" name="ai_share_section" value="placement">
            
            <div class="section-header">
                <h2>Auto-Placement</h2>
                <p>Automatically add buttons to content without shortcodes.</p>
            </div>
            
            <div class="form-section">
                <div class="form-row">
                    <label>
                        <input type="checkbox" name="auto_placement_enabled" <?php checked($settings['auto_placement_enabled']); ?>>
                        Enable auto-placement
                    </label>
                </div>
                
                <div class="form-row">
                    <label>Position</label>
                    <select name="auto_placement_position">
                        <option value="after_content" <?php selected($settings['auto_placement_position'], 'after_content'); ?>>After Content</option>
                        <option value="before_content" <?php selected($settings['auto_placement_position'], 'before_content'); ?>>Before Content</option>
                        <option value="both" <?php selected($settings['auto_placement_position'], 'both'); ?>>Both</option>
                    </select>
                </div>
                
                <div class="form-row">
                    <label>Post Types</label>
                    <div class="checkbox-group">
                        <?php foreach ($postTypes as $pt): ?>
                            <label>
                                <input type="checkbox" name="auto_placement_post_types[]" value="<?php echo esc_attr($pt->name); ?>" <?php checked(in_array($pt->name, $settings['auto_placement_post_types'])); ?>>
                                <?php echo esc_html($pt->label); ?>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>
                
                <div class="form-row">
                    <label>Minimum Word Count</label>
                    <input type="number" name="auto_placement_min_words" value="<?php echo esc_attr($settings['auto_placement_min_words']); ?>" min="0" step="50">
                    <p class="description">Set to 0 to show on all posts.</p>
                </div>
            </div>
            
            <button type="submit" name="ai_share_save" class="button button-primary button-large">Save Changes</button>
        </form>
        <?php
    }
    
    /**
     * Plain-ASCII anchor for a Help category ("🚀 Getting Started" becomes
     * "help-getting-started"). Emoji would otherwise turn into
     * percent-encoded IDs that jQuery selectors cannot parse.
     */
    private static function helpAnchor(string $category): string {
        $ascii = trim((string) preg_replace('/[^\x20-\x7E]/', '', $category));
        $slug  = sanitize_title($ascii);
        return 'help-' . ($slug !== '' ? $slug : md5($category));
    }

    private function renderHelp(): void {
        $faqs = $this->getHelpFaqs();
        $categories = [];
        foreach ($faqs as $faq) {
            $categories[$faq['category']][] = $faq;
        }
        ?>
        <div class="section-header">
            <h2>Help & Documentation</h2>
            <p>Find answers to common questions and learn how to get the most out of AI Share.</p>
        </div>
        
        <!-- On-Page Navigation -->
        <div class="form-section help-nav-section">
            <div class="help-nav">
                <span class="help-nav-label">Jump to:</span>
                <?php foreach (array_keys($categories) as $category): ?>
                    <a href="#<?php echo esc_attr(self::helpAnchor($category)); ?>" class="help-nav-link"><?php echo esc_html($category); ?></a>
                <?php endforeach; ?>
                <a href="#quick-reference" class="help-nav-link">📋 Quick Reference</a>
            </div>
        </div>
        
        <!-- Search Filter -->
        <div class="form-section">
            <div class="faq-search-wrapper">
                <input type="text" id="faq-search" class="faq-search" placeholder="🔍 Search help... (e.g., shortcode, llms.txt, OKF, robots.txt)">
            </div>
        </div>
        
        <!-- FAQ Categories -->
        <?php foreach ($categories as $category => $categoryFaqs): ?>
            <div id="<?php echo esc_attr(self::helpAnchor($category)); ?>" class="form-section faq-category" data-category="<?php echo esc_attr(self::helpAnchor($category)); ?>">
                <h3><?php echo esc_html($category); ?></h3>
                
                <div class="faq-accordion">
                    <?php foreach ($categoryFaqs as $index => $faq): ?>
                        <div class="faq-item" data-search="<?php echo esc_attr(strtolower($faq['question'] . ' ' . $faq['answer'])); ?>">
                            <button type="button" class="faq-question" aria-expanded="false">
                                <span class="faq-question-text"><?php echo esc_html($faq['question']); ?></span>
                                <span class="faq-toggle-icon">+</span>
                            </button>
                            <div class="faq-answer" hidden>
                                <?php echo wp_kses_post($faq['answer']); ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
                
                <a href="#" class="back-to-top">↑ Back to top</a>
            </div>
        <?php endforeach; ?>
        
        <!-- Quick Reference -->
        <div id="quick-reference" class="form-section">
            <h3>📋 Quick Reference</h3>
            
            <h4>Basic Shortcode</h4>
            <code class="block">[ai_share]</code>
            
            <h4 style="margin-top:20px;">All Shortcode Attributes</h4>
            <table class="widefat" style="margin-top:10px;">
                <thead><tr><th>Attribute</th><th>Values</th><th>Example</th></tr></thead>
                <tbody>
                    <tr><td><code>platforms</code></td><td>chatgpt, claude, perplexity, google_ai, grok, or custom keys</td><td><code>[ai_share platforms="chatgpt,claude"]</code></td></tr>
                    <tr><td><code>style</code></td><td>horizontal, vertical, grid</td><td><code>[ai_share style="vertical"]</code></td></tr>
                    <tr><td><code>size</code></td><td>small, medium, large</td><td><code>[ai_share size="large"]</code></td></tr>
                    <tr><td><code>custom_prompt</code></td><td>Any text</td><td><code>[ai_share custom_prompt="Summarize the key steps"]</code></td></tr>
                    <tr><td><code>url</code></td><td>An http(s) address to share instead of the current page</td><td><code>[ai_share url="https://example.com/guide/"]</code></td></tr>
                    <tr><td><code>show_labels</code></td><td>true, false</td><td><code>[ai_share show_labels="false"]</code></td></tr>
                    <tr><td><code>contextual</code></td><td>true, false</td><td><code>[ai_share contextual="false"]</code></td></tr>
                    <tr><td><code>social_proof</code></td><td>true, false</td><td><code>[ai_share social_proof="true"]</code></td></tr>
                    <tr><td><code>scroll_reveal</code></td><td>true, false</td><td><code>[ai_share scroll_reveal="true"]</code></td></tr>
                    <tr><td><code>mobile_sticky</code></td><td>true, false</td><td><code>[ai_share mobile_sticky="true"]</code></td></tr>
                    <tr><td><code>class</code></td><td>Extra CSS class names</td><td><code>[ai_share class="my-buttons"]</code></td></tr>
                </tbody>
            </table>
            
            <h4 style="margin-top:20px;">AI Agent Addresses</h4>
            <table class="widefat" style="margin-top:10px;">
                <thead><tr><th>Address</th><th>What it serves</th><th>Turn on in</th></tr></thead>
                <tbody>
                    <tr><td><code>/llms.txt</code></td><td>Site guide for AI agents</td><td>AI Crawlers</td></tr>
                    <tr><td><code>/llms-full.txt</code></td><td>Full text of recent posts and pages</td><td>AI Crawlers</td></tr>
                    <tr><td><code>/your-post.md</code></td><td>Markdown version of any post or page</td><td>AI Crawlers</td></tr>
                    <tr><td><code>/okf/</code>, <code>/okf/log.md</code></td><td>OKF knowledge bundle index and change log</td><td>AI Crawlers</td></tr>
                    <tr><td><code>/robots.txt</code></td><td>AI crawler allow and block rules</td><td>AI Crawlers</td></tr>
                </tbody>
            </table>
            
            <h4 style="margin-top:20px;">CSS Classes for Styling</h4>
            <ul>
                <li><code>.ai-share-container</code> - Main wrapper</li>
                <li><code>.ai-share-button</code> - Individual button</li>
                <li><code>.ai-share-label</code> - Label text above buttons</li>
                <li><code>.ai-share-social-proof</code> - Social proof text</li>
                <li><code>.ai-share-style-horizontal</code>, <code>.ai-share-style-vertical</code>, <code>.ai-share-style-grid</code> - Layout modifiers</li>
                <li><code>.ai-share-size-small</code>, <code>.ai-share-size-medium</code>, <code>.ai-share-size-large</code> - Size modifiers</li>
                <li><code>.ai-share-scroll-reveal</code>, <code>.ai-share-mobile-sticky</code> - Scroll Reveal and Mobile Sticky containers</li>
                <li><code>.ai-share-chatgpt</code>, <code>.ai-share-claude</code>, <code>.ai-share-perplexity</code>, <code>.ai-share-google_ai</code>, <code>.ai-share-grok</code> - Individual platform buttons</li>
            </ul>
            
            <a href="#" class="back-to-top">↑ Back to top</a>
        </div>
        
        <?php
    }
    
    private function getHelpFaqs(): array {
        return [
            [
                'category' => '🚀 Getting Started',
                'question' => 'How do I add AI Share buttons to my posts?',
                'answer' => '<p>There are two ways:</p>
<ol>
<li><strong>Auto-Placement:</strong> Go to <strong>AI Share → Auto-Placement</strong>, turn it on, and choose the position (before content, after content, or both), the post types, and a minimum word count.</li>
<li><strong>Shortcode:</strong> Add <code>[ai_share]</code> anywhere in a post, page, widget, or page-builder text block.</li>
</ol>
<p>Scripts and styles load only on pages that actually show buttons.</p>',
            ],
            [
                'category' => '🚀 Getting Started',
                'question' => 'Which AI platforms are supported?',
                'answer' => '<p>Five platforms are built in and enabled by default:</p>
<ul>
<li><strong>ChatGPT</strong> (OpenAI), opens chatgpt.com</li>
<li><strong>Claude</strong> (Anthropic), opens claude.ai</li>
<li><strong>Perplexity</strong>, opens perplexity.ai</li>
<li><strong>Google AI</strong>, opens Google AI Mode</li>
<li><strong>Grok</strong> (xAI), opens Grok on x.com</li>
</ul>
<p>Turn any of them on or off in <strong>AI Share → Platforms</strong>, and add your own under Add Custom Platform.</p>',
            ],
            [
                'category' => '🚀 Getting Started',
                'question' => 'What happens when a visitor clicks a button?',
                'answer' => '<p>The visitor\'s browser opens the chosen AI platform in a new tab with a ready-made prompt that includes:</p>
<ol>
<li>An instruction to analyze and summarize the page</li>
<li>Your page URL, so the AI can read it</li>
<li>Optional brand context (site name, author, topics) and a request to cite your site</li>
</ol>
<p>AI Share itself sends nothing to the AI platform. The link carries the prompt, and the AI service fetches your page.</p>',
            ],
            [
                'category' => '🎨 Customization',
                'question' => 'How do I customize the prompts sent to AI?',
                'answer' => '<p>Prompts can be set at three levels:</p>
<ul>
<li><strong>Per shortcode:</strong> <code>[ai_share custom_prompt="Summarize the key steps"]</code></li>
<li><strong>Per platform:</strong> <strong>AI Share → Platforms</strong>, edit the prompt box and click Save Prompt.</li>
<li><strong>Global override:</strong> <strong>AI Share → General → Global Prompt Override</strong> applies one prompt to every platform.</li>
</ul>
<p>Priority: shortcode, then per-platform, then global, then the built-in default. <strong>Reset All Prompts to Defaults</strong> on the Platforms screen undoes per-platform edits.</p>',
            ],
            [
                'category' => '🎨 Customization',
                'question' => 'How do I change the button layout and size?',
                'answer' => '<p>Set defaults in <strong>AI Share → General</strong>, or override per shortcode:</p>
<ul>
<li><strong>Layouts:</strong> <code>horizontal</code> (default), <code>vertical</code>, <code>grid</code></li>
<li><strong>Sizes:</strong> <code>small</code>, <code>medium</code> (default), <code>large</code></li>
</ul>
<p>Example: <code>[ai_share style="vertical" size="large"]</code>. Any other value falls back to the default.</p>',
            ],
            [
                'category' => '🎨 Customization',
                'question' => 'Can I show only specific platforms?',
                'answer' => '<p>Yes. List the platform keys in the <code>platforms</code> attribute:</p>
<pre>[ai_share platforms="chatgpt,claude,perplexity"]</pre>
<p>Built-in keys: <code>chatgpt</code>, <code>claude</code>, <code>perplexity</code>, <code>google_ai</code>, <code>grok</code>. Only platforms that are enabled in <strong>AI Share → Platforms</strong> will show.</p>',
            ],
            [
                'category' => '➕ Custom Platforms',
                'question' => 'How do I add a custom AI platform?',
                'answer' => '<p>Go to <strong>AI Share → Platforms → Add Custom Platform</strong> and fill in:</p>
<ol>
<li><strong>Name:</strong> the button label</li>
<li><strong>URL Pattern:</strong> the platform\'s address, starting with <code>https://</code> and containing both <code>{prompt}</code> and <code>{url}</code></li>
<li><strong>Default Prompt:</strong> the instruction sent to the AI</li>
<li><strong>Color:</strong> the button color</li>
</ol>
<p>Example pattern: <code>https://chat.mistral.ai/chat?q={prompt}+{url}</code>. New platforms are enabled right away.</p>',
            ],
            [
                'category' => '➕ Custom Platforms',
                'question' => 'Which AI platforms work as custom platforms?',
                'answer' => '<p>The platform must accept a prompt in its web address and be able to read a URL you give it. A quick test: paste a page URL into the AI\'s chat. If it can read and summarize the page, it will work with AI Share.</p>
<p>Some assistants cannot be prefilled from a link at the moment, for example Gemini (Google AI Mode is included instead) and Microsoft Copilot. These capabilities change often.</p>',
            ],
            [
                'category' => '➕ Custom Platforms',
                'question' => 'What are the {prompt} and {url} placeholders?',
                'answer' => '<p>They are replaced when the button is built:</p>
<ul>
<li><code>{prompt}</code> becomes your prompt text, URL-encoded</li>
<li><code>{url}</code> becomes the page address</li>
</ul>
<p>So <code>https://ai.example.com/?q={prompt}+{url}</code> becomes <code>https://ai.example.com/?q=Analyze+this+content+https%3A%2F%2Fyoursite.com%2Fpost</code>.</p>',
            ],
            [
                'category' => '⚡ Engagement Features',
                'question' => 'What is Social Proof and should I enable it?',
                'answer' => '<p>Social Proof shows a line such as "🤖 47 readers analyzed this with AI" under the buttons, once a post reaches the minimum number of clicks you set in <strong>AI Share → Engagement</strong>.</p>
<p>It works best once posts have real traction, so a minimum of 10 to 20 clicks is a sensible starting point. Clicks are counted once per visitor, platform and post every 10 minutes, so the number cannot be inflated by repeat clicking.</p>',
            ],
            [
                'category' => '⚡ Engagement Features',
                'question' => 'What are Contextual Labels?',
                'answer' => '<p>They change the text above the buttons to suit the content:</p>
<ul>
<li><strong>Long posts</strong> (above your word threshold, 2,000 by default): "📚 Long read? Get an AI summary"</li>
<li><strong>Tutorials</strong> (categories such as tutorial, how-to, guide): "🛠️ Have AI walk you through this"</li>
<li><strong>Reviews</strong> (categories such as review, comparison): "🔍 Compare with AI analysis"</li>
</ul>
<p>Edit the wording in <strong>AI Share → Engagement</strong>. Everything else uses the Label Text from General.</p>',
            ],
            [
                'category' => '⚡ Engagement Features',
                'question' => 'How does Scroll Reveal work?',
                'answer' => '<p>The buttons stay hidden until the visitor scrolls a set percentage of the page (25% by default), so they appear once the reader is engaged.</p>
<p>Turn it on site-wide in <strong>AI Share → Engagement</strong>, or for a single placement with <code>[ai_share scroll_reveal="true"]</code>, which works even when the site-wide setting is off.</p>',
            ],
            [
                'category' => '⚡ Engagement Features',
                'question' => 'What does Mobile Sticky do?',
                'answer' => '<p>On small screens the buttons stick to the bottom of the screen while the visitor scrolls, so they are always within reach. Turn it on in <strong>AI Share → Engagement</strong>, or per placement with <code>[ai_share mobile_sticky="true"]</code>.</p>',
            ],
            [
                'category' => '🤖 AI Agent Surfaces',
                'question' => 'What is llms.txt?',
                'answer' => '<p>llms.txt is a plain-text guide to your site for AI agents. When enabled in <strong>AI Share → AI Crawlers</strong>, AI Share serves two files:</p>
<ul>
<li><code>/llms.txt</code>: your pages and your most recent posts, each with a short summary</li>
<li><code>/llms-full.txt</code>: the full clean text of your recent posts and pages in one file</li>
</ul>
<p>The post limit setting controls how many posts are included. If the OKF bundle is on, llms.txt also links to it.</p>',
            ],
            [
                'category' => '🤖 AI Agent Surfaces',
                'question' => 'What are the Markdown versions of posts?',
                'answer' => '<p>With <strong>Markdown</strong> enabled in <strong>AI Share → AI Crawlers</strong>, any published post or page is also available as clean Markdown by adding <code>.md</code> to its address. For example, <code>/my-post/</code> becomes <code>/my-post.md</code>.</p>
<p>Agents get just the content, without menus, sidebars, scripts, or the AI Share buttons themselves. A discovery tag in each page\'s head tells agents the Markdown version exists.</p>',
            ],
            [
                'category' => '🤖 AI Agent Surfaces',
                'question' => 'What is the OKF knowledge bundle?',
                'answer' => '<p>Open Knowledge Format (OKF) is an open specification published by Google Cloud in June 2026 for publishing a site\'s knowledge to AI agents as linked Markdown files.</p>
<p>With <strong>OKF</strong> enabled in <strong>AI Share → AI Crawlers</strong>, your site serves:</p>
<ul>
<li><code>/okf/</code>: the bundle index, grouped into Pages and Articles</li>
<li><code>/okf/your-concept.md</code>: one file per post or page, with a YAML header (type, title, description, link, tags, date)</li>
<li><code>/okf/log.md</code>: recent changes</li>
</ul>
<p>Internal links are rewritten to point to other files in the bundle. Concept types come from Rank Math or Yoast schema settings when available. "Concepts to include" sets how many recently updated posts and pages are listed.</p>',
            ],
            [
                'category' => '🤖 AI Agent Surfaces',
                'question' => 'Will llms.txt, Markdown, or OKF hurt my SEO?',
                'answer' => '<p>No. Every agent file is sent with an <code>X-Robots-Tag: noindex</code> header so search engines do not index it. Markdown and OKF concept files also point to the original page with a canonical link, so there is no duplicate content.</p>
<p>When a feature is turned off, its address returns a normal 404.</p>',
            ],
            [
                'category' => '🤖 AI Agent Surfaces',
                'question' => 'What content is included, and is private content safe?',
                'answer' => '<p>Only published content that any anonymous visitor could see. Drafts, scheduled, pending, private, and password-protected posts are never included.</p>
<p>Files are always generated as a logged-out visitor would see them, so membership and paywall plugins are respected: if a post shows a teaser to the public, agents get the teaser too.</p>
<p>Generated files are cached for up to one hour. Saving a post refreshes it immediately, and updating the plugin clears all caches. If you change membership rules without editing posts, developers can run <code>do_action( \'ai_share_purge_caches\' );</code> to rebuild everything at once.</p>',
            ],
            [
                'category' => '🤖 AI Agent Surfaces',
                'question' => 'Why is a post missing from llms.txt, Markdown, or OKF?',
                'answer' => '<p>AI Share only publishes Markdown it can produce cleanly. A post is skipped when:</p>
<ul>
<li>Its content is built entirely in a page builder that stores nothing in the normal post content, or still contains unrendered builder shortcodes</li>
<li>It is very short (under about 200 characters of text)</li>
<li>It falls outside your post limit or "Concepts to include" setting</li>
<li>It is not public (draft, private, password-protected)</li>
</ul>
<p>Short posts with no excerpt also get no summary line. Add a manual excerpt to give them one.</p>',
            ],
            [
                'category' => '🛡️ AI Crawlers & Traffic',
                'question' => 'How do I allow or block AI crawlers?',
                'answer' => '<p>In <strong>AI Share → AI Crawlers</strong>, turn on robots.txt management and tick the crawlers to block, such as GPTBot, ClaudeBot, PerplexityBot, Google-Extended, or CCBot. AI Share adds the matching rules to WordPress\'s virtual robots.txt.</p>
<p><strong>Note:</strong> if your site has a physical <code>robots.txt</code> file in the web root, it overrides WordPress and these settings have no effect. The AI Crawlers screen warns you when that is the case.</p>
<p>Blocking a crawler such as Google-Extended or GPTBot limits AI training and answers that use your content. It does not affect normal Google search.</p>',
            ],
            [
                'category' => '🛡️ AI Crawlers & Traffic',
                'question' => 'What does the AI Traffic tab show?',
                'answer' => '<p>Two things, counted per day:</p>
<ul>
<li><strong>AI crawler visits:</strong> requests from known AI bots, identified by their user agent</li>
<li><strong>AI referrals:</strong> human visitors who arrived from ChatGPT, Claude, Perplexity, Gemini, Copilot, Grok, and similar services</li>
</ul>
<p>Visits to posts are attributed to that post. Archive, search, and home page visits are counted site-wide. Turn either measurement on or off in <strong>AI Share → AI Crawlers</strong>.</p>',
            ],
            [
                'category' => '🛡️ AI Crawlers & Traffic',
                'question' => 'How accurate are the AI traffic numbers?',
                'answer' => '<p>Treat them as directional. Crawlers are identified by the user agent they send, and referrals by the referring address, and both can be faked. Requests served entirely by a full-page cache or CDN never reach WordPress, so they are not counted.</p>',
            ],
            [
                'category' => '🔍 SEO & Schema',
                'question' => 'What is Brand Context?',
                'answer' => '<p>When enabled in <strong>AI Share → SEO &amp; AI</strong>, each share prompt includes your site name, the post author, and the post\'s topics, plus a request to cite your site as the source. This encourages AI answers to name your brand.</p>',
            ],
            [
                'category' => '🔍 SEO & Schema',
                'question' => 'What does Schema Injection add?',
                'answer' => '<p>On posts and pages, AI Share adds:</p>
<ul>
<li><strong>Citation meta tags:</strong> publisher, author, title, URL, and topics</li>
<li><strong>Structured data (JSON-LD):</strong> your post\'s topics and author. When Yoast, Rank Math, or SmartCrawl is active, these are added into that plugin\'s existing schema. Otherwise AI Share outputs a small WebPage and WebSite description of its own.</li>
</ul>
<p>It describes your content only. Nothing about AI Share itself is added to your pages. Turn it on or off in <strong>AI Share → SEO &amp; AI</strong>.</p>',
            ],
            [
                'category' => '🔍 SEO & Schema',
                'question' => 'Will this conflict with Yoast or Rank Math?',
                'answer' => '<p>No. When Yoast, Rank Math, or SmartCrawl is active, AI Share adds its topic details into that plugin\'s schema instead of printing a second copy, so there is no duplicate markup. You can also turn Schema Injection off if you prefer your SEO plugin to handle everything.</p>',
            ],
            [
                'category' => '📊 Analytics',
                'question' => 'What analytics does AI Share track?',
                'answer' => '<ul>
<li><strong>Clicks:</strong> which platform, which post, and when</li>
<li><strong>Impressions:</strong> how often buttons were seen (when Track Impressions is on)</li>
<li><strong>Click-through rate:</strong> clicks divided by impressions</li>
</ul>
<p>View it all in <strong>AI Share → Analytics</strong>. Administrators also get a summary widget on the WordPress dashboard. Data is stored only in your own database, and no personal data or IP addresses are kept.</p>',
            ],
            [
                'category' => '📊 Analytics',
                'question' => 'How are repeat clicks and bots handled?',
                'answer' => '<p>Only real, published posts and enabled platforms are counted. Each visitor counts once per platform and post every 10 minutes for clicks, and once per post every 30 minutes for impressions, with a per-minute ceiling. This keeps the numbers, including Social Proof, from being inflated.</p>
<p>The limits are per IP address, so treat analytics as directional rather than exact.</p>',
            ],
            [
                'category' => '📊 Analytics',
                'question' => 'How long is data kept, and can I export it?',
                'answer' => '<p>Data is kept for 90 days by default. Change it in <strong>AI Share → Analytics</strong> (30 to 365 days). Older data is removed automatically each day.</p>
<p>Click <strong>Export CSV</strong> on the Analytics screen to download clicks for the selected date range.</p>',
            ],
            [
                'category' => '🔧 Troubleshooting',
                'question' => 'The AI says it cannot access my page',
                'answer' => '<p>Your server or a security layer is blocking the AI service\'s fetcher. Common causes:</p>
<ol>
<li>A security plugin (Wordfence, Sucuri, Solid Security) or host firewall blocking bots</li>
<li>Cloudflare bot protection</li>
<li>Your robots.txt blocking that AI\'s user agent, including blocks set in <strong>AI Share → AI Crawlers</strong></li>
</ol>
<p>Allow user agents such as <code>ChatGPT-User</code>, <code>Claude-User</code>, and <code>Perplexity-User</code>, which fetch pages on behalf of a person.</p>',
            ],
            [
                'category' => '🔧 Troubleshooting',
                'question' => 'Buttons are not appearing',
                'answer' => '<ol>
<li>Make sure at least one platform is enabled in <strong>AI Share → Platforms</strong>.</li>
<li>Add <code>[ai_share]</code> or turn on Auto-Placement. Check its post types and minimum word count.</li>
<li>If Scroll Reveal is on, scroll down the page.</li>
<li>Clear your caching plugin, host cache, and CDN.</li>
</ol>',
            ],
            [
                'category' => '🔧 Troubleshooting',
                'question' => 'llms.txt, Markdown, or OKF returns a 404',
                'answer' => '<ol>
<li>Confirm the feature is enabled in <strong>AI Share → AI Crawlers</strong> and saved.</li>
<li>Use pretty permalinks (<strong>Settings → Permalinks</strong>, anything except Plain). Clicking Save there also refreshes the rules.</li>
<li>For a single post, see "Why is a post missing" above.</li>
<li>If a physical <code>llms.txt</code> file exists in your web root, the server serves it instead.</li>
</ol>',
            ],
            [
                'category' => '🔧 Troubleshooting',
                'question' => 'The analytics charts do not show',
                'answer' => '<p>The charts are drawn by Chart.js, which is built into AI Share\'s admin script. If the chart boxes stay empty, press Ctrl+Shift+R (Cmd+Shift+R on a Mac) to reload without the cache, then try a private window to rule out a browser extension.</p>
<p>The numbers above the charts are calculated on the server, so they stay accurate either way.</p>',
            ],
            [
                'category' => '🔧 Troubleshooting',
                'question' => 'Analytics are not being recorded',
                'answer' => '<ol>
<li>Make sure analytics and Track Impressions are on in <strong>AI Share → Analytics</strong>.</li>
<li>Ad blockers can block tracking requests in some visitors\' browsers.</li>
<li>Repeat clicks from the same visitor within 10 minutes count once, by design.</li>
</ol>',
            ],
            [
                'category' => '🔧 Troubleshooting',
                'question' => 'How do I reset or completely remove AI Share?',
                'answer' => '<ul>
<li><strong>Prompts:</strong> <strong>AI Share → Platforms → Reset All Prompts to Defaults</strong></li>
<li><strong>Statistics:</strong> <strong>AI Share → Analytics → Clear All Statistics</strong></li>
<li><strong>Everything:</strong> tick <strong>Delete all data when plugin is uninstalled</strong> in <strong>AI Share → Analytics</strong>, then deactivate and delete the plugin. Without that option, settings and statistics are kept so a reinstall picks up where you left off.</li>
</ul>',
            ],
        ];
    }
    
    // AJAX Handlers
    
    public function ajaxSavePrompt(): void {
        check_ajax_referer('ai_share_admin', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
        }
        
        $platform = sanitize_key($_POST['platform'] ?? '');
        $prompt = sanitize_textarea_field( wp_unslash( $_POST['prompt'] ?? '' ) );
        
        $prompts = $this->config->getSetting('platform_prompts', []);
        
        if (empty($prompt)) {
            unset($prompts[$platform]);
        } else {
            $prompts[$platform] = $prompt;
        }
        
        $this->config->updateSetting('platform_prompts', $prompts);
        
        wp_send_json_success(['message' => 'Prompt saved']);
    }
    
    public function ajaxAddPlatform(): void {
        check_ajax_referer('ai_share_admin', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
        }
        
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized by PlatformManager::sanitizeUrlPattern(), which keeps the {placeholder} tokens that esc_url_raw() would strip.
        $rawPattern = isset( $_POST['url_pattern'] ) ? trim( (string) wp_unslash( $_POST['url_pattern'] ) ) : '';
        $data = [
            'name' => sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) ),
            'url_pattern' => \AiShare\Core\PlatformManager::sanitizeUrlPattern( $rawPattern ),
            'default_prompt' => sanitize_textarea_field( wp_unslash( $_POST['default_prompt'] ?? '' ) ),
            'color' => sanitize_hex_color( wp_unslash( $_POST['color'] ?? '' ) ) ?: '#6b7280',
        ];
        
        if ($rawPattern !== '' && $data['url_pattern'] === '') {
            wp_send_json_error('URL pattern must start with http:// or https://.');
        }
        
        $validation = $this->pm->validatePlatformConfig($data);
        if (!$validation['valid']) {
            wp_send_json_error(implode(' ', $validation['errors']));
        }
        
        $key = 'custom_' . sanitize_key($data['name']) . '_' . time();
        $this->config->addCustomPlatform($key, $data);
        
        wp_send_json_success(['reload' => true]);
    }
    
    public function ajaxDeletePlatform(): void {
        check_ajax_referer('ai_share_admin', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
        }
        
        $key = sanitize_key($_POST['key'] ?? '');
        $this->config->deleteCustomPlatform($key);
        
        wp_send_json_success(['reload' => true]);
    }
    
    public function ajaxResetPrompts(): void {
        check_ajax_referer('ai_share_admin', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
        }
        
        $this->config->resetPlatformPrompts();
        
        wp_send_json_success(['reload' => true]);
    }
    
    public function ajaxExportCSV(): void {
        check_ajax_referer('ai_share_admin', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }
        
        // Get date range
        $range = sanitize_key($_GET['range'] ?? 'last_30_days');
        $dateRanges = $this->getDateRanges();
        
        if (!isset($dateRanges[$range])) {
            $range = 'last_30_days';
        }
        
        $start = $dateRanges[$range]['start'];
        $end = $dateRanges[$range]['end'];
        
        nocache_headers();
        header( 'Content-Type: text/csv; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( 'ai-share-analytics-' . $range . '-' . $this->localDate('Y-m-d') . '.csv' ) . '"' );
        
        // CSV download, not HTML: each cell is escaped for CSV (and formula injection) in Analytics::exportCSV().
        echo Analytics::getInstance()->exportCSV($start, $end); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        wp_die();
    }
    
    public function ajaxClearStats(): void {
        check_ajax_referer('ai_share_admin', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
        }
        
        Analytics::getInstance()->clearAll();
        wp_send_json_success();
    }
    
    public function addDashboardWidget(): void {
        // Click totals and top content are for site administrators only.
        if (!current_user_can('manage_options')) {
            return;
        }
        wp_add_dashboard_widget(
            'ai_share_dashboard_widget',
            '🤖 Bilmar AI Share Analytics',
            [$this, 'renderDashboardWidget']
        );
    }
    
    public function renderDashboardWidget(): void {
        $analytics = Analytics::getInstance();
        $quickStats = $analytics->getQuickStats();
        
        // Get last 7 days stats for trend
        $last7Days = $analytics->getStats(
            $this->localDate('Y-m-d', '-6 days'),
            $this->localDate('Y-m-d')
        );
        
        // Get previous 7 days for comparison
        $prev7Days = $analytics->getStats(
            $this->localDate('Y-m-d', '-13 days'),
            $this->localDate('Y-m-d', '-7 days')
        );
        
        // Calculate trend
        $currentClicks = $last7Days['total_clicks'];
        $prevClicks = $prev7Days['total_clicks'];
        $trend = $prevClicks > 0 ? round((($currentClicks - $prevClicks) / $prevClicks) * 100, 1) : 0;
        $trendClass = $trend >= 0 ? 'ai-share-trend-up' : 'ai-share-trend-down';
        $trendIcon = $trend >= 0 ? '↑' : '↓';
        
        ?>
        
        <?php if ($quickStats['total'] > 0): ?>
            <!-- Stats Grid -->
            <div class="ai-share-widget-stats">
                <div class="ai-share-widget-stat">
                    <div class="ai-share-widget-stat-value"><?php echo number_format($quickStats['today']); ?></div>
                    <div class="ai-share-widget-stat-label">Today</div>
                </div>
                <div class="ai-share-widget-stat">
                    <div class="ai-share-widget-stat-value">
                        <?php echo number_format($currentClicks); ?>
                        <?php if ($trend != 0): ?>
                            <span class="ai-share-widget-trend <?php echo esc_attr($trendClass); ?>"><?php echo esc_html( $trendIcon . ' ' . abs($trend) ); ?>%</span>
                        <?php endif; ?>
                    </div>
                    <div class="ai-share-widget-stat-label">Last 7 Days</div>
                </div>
                <div class="ai-share-widget-stat">
                    <div class="ai-share-widget-stat-value"><?php echo number_format($quickStats['month']); ?></div>
                    <div class="ai-share-widget-stat-label">This Month</div>
                </div>
                <div class="ai-share-widget-stat ai-share-widget-stat-highlight">
                    <div class="ai-share-widget-stat-value"><?php echo number_format($quickStats['total']); ?></div>
                    <div class="ai-share-widget-stat-label">All Time</div>
                </div>
            </div>
            
            <!-- Top Platforms (last 30 days) -->
            <?php if (!empty($quickStats['top_platforms'])): ?>
                <div class="ai-share-widget-platforms">
                    <strong style="font-size:12px;color:#1d2327;display:block;margin-bottom:8px;">Top Platforms (30 days)</strong>
                    <?php 
                    $maxClicks = max(array_column($quickStats['top_platforms'], 'clicks'));
                    $topPlatforms = array_slice($quickStats['top_platforms'], 0, 4);
                    foreach ($topPlatforms as $platform): 
                        $pct = $maxClicks > 0 ? ($platform['clicks'] / $maxClicks) * 100 : 0;
                    ?>
                        <div class="ai-share-widget-platform-row">
                            <span class="ai-share-widget-platform-name"><?php echo esc_html(ucfirst($platform['platform'])); ?></span>
                            <div class="ai-share-widget-platform-bar">
                                <div class="ai-share-widget-platform-fill" style="width:<?php echo esc_attr($pct); ?>%"></div>
                            </div>
                            <span class="ai-share-widget-platform-count"><?php echo number_format($platform['clicks']); ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            
            <!-- Top Post -->
            <?php 
            $last30Stats = $analytics->getStats($this->localDate('Y-m-d', '-29 days'), $this->localDate('Y-m-d'));
            if (!empty($last30Stats['by_post'])): 
                $topPost = $last30Stats['by_post'][0];
                $topPostId = $topPost['post_id'] ?? 0;
            ?>
                <div class="ai-share-widget-top-post">
                    <div class="ai-share-widget-top-post-label">🔥 Top Shared Content</div>
                    <p class="ai-share-widget-top-post-title">
                        <?php 
                        $title = $topPost['post_title'] ?: '(No title)';
                        echo esc_html(strlen($title) > 50 ? substr($title, 0, 50) . '...' : $title); 
                        ?>
                    </p>
                    <div class="ai-share-widget-top-post-meta">
                        <span class="ai-share-widget-top-post-clicks"><?php echo number_format($topPost['clicks']); ?> clicks this month</span>
                        <?php if ($topPostId): ?>
                            <span class="ai-share-widget-top-post-actions">
                                <a href="<?php echo esc_url((string) get_edit_post_link($topPostId)); ?>" class="ai-share-widget-btn">Edit</a>
                                <a href="<?php echo esc_url(get_permalink($topPostId)); ?>" class="ai-share-widget-btn" target="_blank">View</a>
                            </span>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>
            
            <!-- Footer -->
            <div class="ai-share-widget-footer">
                <a href="<?php echo esc_url(admin_url('admin.php?page=bilmar-ai-share&section=analytics')); ?>">View Full Analytics →</a>
                <?php if ($last30Stats['ctr'] > 0): ?>
                    <span class="ai-share-widget-ctr">CTR: <?php echo esc_html($last30Stats['ctr']); ?>%</span>
                <?php endif; ?>
            </div>
            
        <?php else: ?>
            <div class="ai-share-widget-empty">
                <p>No analytics data yet.</p>
                <p><a href="<?php echo esc_url(admin_url('admin.php?page=bilmar-ai-share')); ?>">Configure AI Share →</a></p>
            </div>
        <?php endif; ?>
        <?php
    }
}
