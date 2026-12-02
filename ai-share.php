<?php
/**
 * Plugin Name:       Bilmar AI Share
 * Plugin URI:        https://bilmartech.com/ai-share/
 * Description:       Your content: readable by humans, shareable to AI, and structured for agents. One-click sharing to ChatGPT, Claude, Perplexity, Grok, and Google AI, plus llms.txt, per-page Markdown, and an Open Knowledge Format (OKF) bundle so AI systems can crawl, cite, and understand your site.
 * Version:           5.14.3
 * Requires at least: 6.2
 * Requires PHP:      8.0
 * Author:            Bilmar Technologies
 * Author URI:        https://bilmartech.com/
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       bilmar-ai-share
 * Domain Path:       /languages
 */

if (!defined('ABSPATH')) {
    exit;
}

define('AI_SHARE_VERSION', '5.14.3');
define('AI_SHARE_PLUGIN_FILE', __FILE__);
define('AI_SHARE_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('AI_SHARE_PLUGIN_URL', plugin_dir_url(__FILE__));
define('AI_SHARE_PLUGIN_BASENAME', plugin_basename(__FILE__));

// PSR-4 Autoloader
spl_autoload_register(function ($class) {
    $prefix = 'AiShare\\';
    $base_dir = AI_SHARE_PLUGIN_DIR . 'src/';
    
    $len = strlen($prefix);
    if (strncmp($prefix, $class, $len) !== 0) {
        return;
    }
    
    $relative_class = substr($class, $len);
    $file = $base_dir . str_replace('\\', '/', $relative_class) . '.php';
    
    if (file_exists($file)) {
        require_once $file;
    }
});

/**
 * Initialize plugin
 */
function ai_share_init(): void {
    if (!class_exists('AiShare\\Core\\ConfigManager')) {
        return;
    }
    
    \AiShare\Core\ConfigManager::getInstance();
    
    // Initialize ContentContext for schema injection (runs on frontend)
    if (!is_admin() && class_exists('AiShare\\Core\\ContentContext')) {
        \AiShare\Core\ContentContext::getInstance();
    }
    
    // AI crawler + referral tracking (frontend page requests only)
    if (!is_admin() && class_exists('AiShare\\Core\\CrawlerTracker')) {
        \AiShare\Core\CrawlerTracker::getInstance();
    }
    
    // robots.txt AI crawler manager (filter is global; class self-gates on settings)
    if (class_exists('AiShare\\Core\\RobotsManager')) {
        \AiShare\Core\RobotsManager::getInstance();
    }
    
    // Agent surfaces: llms.txt / llms-full.txt / markdown (registers rewrites + handlers)
    if (class_exists('AiShare\\Core\\AgentSurface')) {
        \AiShare\Core\AgentSurface::getInstance();
    }
    
    // OKF bundle surface at /okf/ (self-contained module; see OkfSurface docblock)
    if (class_exists('AiShare\\Core\\OkfSurface')) {
        \AiShare\Core\OkfSurface::getInstance();
    }
    
    if (is_admin()) {
        if (class_exists('AiShare\\Admin\\AdminInterface')) {
            \AiShare\Admin\AdminInterface::getInstance();
        }
        
        // Run self-healing check on admin pages
        add_action('admin_init', 'ai_share_self_heal_check');
    }
    
    // Register AJAX handlers for BOTH admin and frontend
    ai_share_register_ajax_handlers();
    
    if (class_exists('AiShare\\Core\\ShortcodeRenderer')) {
        add_shortcode('ai_share', [\AiShare\Core\ShortcodeRenderer::class, 'render']);
    }
    
    add_action('wp_enqueue_scripts', 'ai_share_enqueue_assets');
    add_filter('the_content', 'ai_share_auto_placement', 99);
    
    do_action('ai_share_plugin_initialized');
}

/**
 * Register AJAX handlers - must be available for both logged-in and non-logged-in users
 */
function ai_share_register_ajax_handlers(): void {
    // Click tracking
    add_action('wp_ajax_ai_share_track_click', 'ai_share_ajax_track_click');
    add_action('wp_ajax_nopriv_ai_share_track_click', 'ai_share_ajax_track_click');
    
    // Impression tracking
    add_action('wp_ajax_ai_share_track_impression', 'ai_share_ajax_track_impression');
    add_action('wp_ajax_nopriv_ai_share_track_impression', 'ai_share_ajax_track_impression');
}

/**
 * Verify a tracking request.
 *
 * These endpoints only increment anonymous analytics counters (non-sensitive,
 * non-mutating to user data). A strict nonce check breaks on full-page-cached
 * sites because the nonce is frozen in cached HTML and expires with the cache.
 *
 * Strategy: accept a valid nonce when present; otherwise fall back to a
 * same-origin check so tracking keeps working behind page caches while still
 * rejecting cross-origin/automated abuse.
 */
function ai_share_is_same_origin_request(): bool {
    // Same-origin fallback for cached pages whose nonce has expired. Origin/Referer are
    // client-controlled, so this only filters casual cross-site posts; the
    // real abuse controls are the target validation and per-visitor limits.
    $home = ai_share_origin_of(home_url());

    $origin = '';
    if (!empty($_SERVER['HTTP_ORIGIN'])) {
        $origin = ai_share_origin_of(esc_url_raw(wp_unslash($_SERVER['HTTP_ORIGIN'])));
    } elseif (!empty($_SERVER['HTTP_REFERER'])) {
        $origin = ai_share_origin_of(esc_url_raw(wp_unslash($_SERVER['HTTP_REFERER'])));
    }

    return $origin !== '' && $home !== '' && strcasecmp($origin, $home) === 0;
}

/**
 * Normalised "host:port" for a URL (default ports filled in), or ''.
 */
function ai_share_origin_of(string $url): string {
    $parts = wp_parse_url($url);
    if (empty($parts['host'])) {
        return '';
    }
    $scheme = strtolower($parts['scheme'] ?? 'http');
    $port   = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);
    return strtolower($parts['host']) . ':' . $port;
}

/**
 * AJAX handler for click tracking
 */
function ai_share_ajax_track_click(): void {
    // A valid nonce is always accepted; cached pages can carry an expired one,
    // so a same-origin request is accepted as a fallback.
    $nonce_valid = check_ajax_referer('ai_share_tracking', 'nonce', false);
    if (!$nonce_valid && !ai_share_is_same_origin_request()) {
        wp_send_json_error('Request verification failed');
    }
    
    $platform = isset($_POST['platform']) ? sanitize_key(wp_unslash($_POST['platform'])) : '';
    $postId   = isset($_POST['post_id']) ? (int) sanitize_text_field(wp_unslash($_POST['post_id'])) : 0; // Negative IDs are rejected, not flipped.
    $rawUrl   = isset($_POST['url']) ? esc_url_raw(wp_unslash($_POST['url'])) : '';
    
    $target = ai_share_validate_tracking_target($platform, $postId, $rawUrl);
    if ($target === null) {
        wp_send_json_error('Invalid tracking target');
    }
    
    // One counted click per visitor, platform and post per window, plus a
    // per-visitor ceiling. Over-limit requests succeed silently so scripts
    // get no signal, but nothing is recorded.
    if (!ai_share_tracking_allowed('click', $platform, $postId)) {
        wp_send_json_success(['tracked' => false]);
    }
    
    if (class_exists('AiShare\\Core\\Analytics')) {
        $result = \AiShare\Core\Analytics::getInstance()->trackClick($platform, $postId, $target['url']);
        if ($result) {
            wp_send_json_success(['tracked' => true]);
        }
    }
    
    wp_send_json_error('Failed to track click');
}

/**
 * Validate a tracking target against real site data.
 *
 * The platform must be enabled, the post must be published and not password
 * protected, and the URL must be on this site. A foreign or missing URL is
 * replaced with the post's permalink rather than stored.
 *
 * @return array{url:string}|null
 */
function ai_share_validate_tracking_target(string $platform, int $postId, string $url = ''): ?array {
    if ($platform === '' || !ai_share_is_trackable_post($postId)) {
        return null;
    }
    
    $enabled = \AiShare\Core\ConfigManager::getInstance()->getEnabledPlatforms();
    if (!isset($enabled[$platform])) {
        return null;
    }
    
    $home = wp_parse_url(home_url(), PHP_URL_HOST);
    $host = $url !== '' ? wp_parse_url($url, PHP_URL_HOST) : '';
    if (!$host || !$home || strcasecmp($host, $home) !== 0) {
        $url = (string) get_permalink($postId);
    }
    
    return ['url' => $url];
}

/**
 * True when the post exists, is published, and is not password protected.
 */
function ai_share_is_trackable_post(int $postId): bool {
    if ($postId <= 0) {
        return false;
    }
    $post = get_post($postId);
    return $post instanceof \WP_Post && $post->post_status === 'publish' && $post->post_password === '';
}

/**
 * Per-visitor dedupe and rate ceiling for click tracking.
 *
 * Keyed on REMOTE_ADDR only; forwarded headers are client-controlled.
 * Sites behind a proxy that does not restore the visitor IP can supply it
 * through the ai_share_client_ip filter. Transients use the ai_share_ prefix
 * so uninstall cleanup removes them.
 */
function ai_share_tracking_allowed(string $type, string $platform, int $postId): bool {
    $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
    $ip = (string) apply_filters('ai_share_client_ip', $ip);
    if ($ip === '') {
        return true;
    }
    
    if ($type === 'impression') {
        $window = (int) apply_filters('ai_share_impression_dedupe_window', 30 * MINUTE_IN_SECONDS);
        $limit  = (int) apply_filters('ai_share_impression_rate_limit', 60);
    } else {
        $window = (int) apply_filters('ai_share_click_dedupe_window', 10 * MINUTE_IN_SECONDS);
        $limit  = (int) apply_filters('ai_share_click_rate_limit', 30);
    }
    
    // wp_hash() is a keyed HMAC using the site's secret salts, so the stored
    // key cannot be reversed to an IP address by brute force.
    $dedupeKey = 'ai_share_dd_' . substr(wp_hash($type . '|' . $ip . '|' . $platform . '|' . $postId), 0, 32);
    if (get_transient($dedupeKey)) {
        return false;
    }
    
    $rateKey = 'ai_share_rl_' . substr(wp_hash($type . '|' . $ip . '|' . floor(time() / MINUTE_IN_SECONDS)), 0, 32);
    $count   = (int) get_transient($rateKey);
    if ($count >= $limit) {
        return false;
    }
    
    set_transient($rateKey, $count + 1, MINUTE_IN_SECONDS);
    set_transient($dedupeKey, 1, $window);
    return true;
}

/**
 * AJAX handler for impression tracking. Accepts a batched `platforms`
 * list (comma-separated or array) so one beacon per container covers every
 * button; still accepts the legacy single `platform` field.
 */
function ai_share_ajax_track_impression(): void {
    $nonce_valid = check_ajax_referer('ai_share_tracking', 'nonce', false);
    if (!$nonce_valid && !ai_share_is_same_origin_request()) {
        wp_send_json_error('Request verification failed');
    }
    
    $postId = isset($_POST['post_id']) ? (int) sanitize_text_field(wp_unslash($_POST['post_id'])) : 0; // Negative IDs are rejected, not flipped.
    
    // Accepts a comma-separated string or an array; each entry is reduced to a key below.
    $field = isset($_POST['platforms']) ? 'platforms' : 'platform';
    $list  = [];
    if (isset($_POST[$field]) && is_array($_POST[$field])) {
        $list = map_deep(wp_unslash($_POST[$field]), 'sanitize_key');
    } elseif (isset($_POST[$field])) {
        $list = explode(',', sanitize_text_field(wp_unslash($_POST[$field])));
    }
    
    $platforms = [];
    foreach ($list as $p) {
        $p = sanitize_key($p);
        if ($p !== '') {
            $platforms[$p] = true;
        }
    }
    
    // Only enabled platforms on a published, non-protected post count.
    $enabled   = \AiShare\Core\ConfigManager::getInstance()->getEnabledPlatforms();
    $platforms = array_intersect_key($platforms, $enabled);
    
    if (empty($platforms) || !ai_share_is_trackable_post($postId)) {
        wp_send_json_error('Invalid tracking target');
    }
    
    // One counted impression per visitor and post per window (the batch
    // covers every button on the page), plus a per-visitor ceiling.
    if (!ai_share_tracking_allowed('impression', '', $postId)) {
        wp_send_json_success(['tracked' => 0]);
    }
    
    if (!class_exists('AiShare\\Core\\Analytics')) {
        wp_send_json_error('Failed to track impression');
    }
    
    $analytics = \AiShare\Core\Analytics::getInstance();
    $ok = true;
    foreach (array_keys($platforms) as $platform) {
        $ok = $analytics->trackImpression($platform, $postId) && $ok;
    }
    
    if ($ok) {
        wp_send_json_success(['tracked' => count($platforms)]);
    }
    wp_send_json_error('Failed to track impression');
}

/**
 * Self-healing check - verifies database tables exist
 */
function ai_share_self_heal_check(): void {
    // admin_init also fires on admin-ajax.php for logged-out visitors.
    // Only administrators on real admin screens may trigger this.
    if (wp_doing_ajax() || !current_user_can('manage_options')) {
        return;
    }
    
    // Only run once per day or when forced
    $last_check = get_option('ai_share_last_health_check', 0);
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Admin-only (manage_options) flag that re-runs the table health check early; the check only recreates missing plugin tables.
    $force_check = isset($_GET['ai_share_force_check']);
    
    if (!$force_check && (time() - $last_check) < DAY_IN_SECONDS) {
        return;
    }
    
    if (class_exists('AiShare\\Core\\Analytics')) {
        $analytics = \AiShare\Core\Analytics::getInstance();
        
        // Check if tables exist
        if (!$analytics->tablesExist()) {
            // Tables missing - recreate them
            $analytics->createTables();
            
            // Log the repair
            update_option('ai_share_last_repair', [
                'time' => current_time('mysql'),
                'action' => 'tables_created',
                'version' => AI_SHARE_VERSION
            ]);
        }
    }
    
    update_option('ai_share_last_health_check', time());
}

/**
 * Register frontend assets (does not enqueue). Safe to call more than once.
 */
function ai_share_register_assets(): void {
    if (wp_style_is('ai-share-public', 'registered')) {
        return;
    }
    
    $css_file = AI_SHARE_PLUGIN_DIR . 'assets/css/ai-share-public.css';
    $js_file = AI_SHARE_PLUGIN_DIR . 'assets/js/ai-share-public.js';
    
    $css_version = file_exists($css_file) ? AI_SHARE_VERSION . '.' . filemtime($css_file) : AI_SHARE_VERSION;
    $js_version = file_exists($js_file) ? AI_SHARE_VERSION . '.' . filemtime($js_file) : AI_SHARE_VERSION;
    
    wp_register_style('ai-share-public', AI_SHARE_PLUGIN_URL . 'assets/css/ai-share-public.css', [], $css_version);
    wp_register_script('ai-share-public', AI_SHARE_PLUGIN_URL . 'assets/js/ai-share-public.js', [], $js_version, true);
    
    $config = \AiShare\Core\ConfigManager::getInstance();
    
    wp_localize_script('ai-share-public', 'aiShareConfig', [
        'ajaxUrl' => admin_url('admin-ajax.php'),
        'nonce' => wp_create_nonce('ai_share_tracking'),
        'postId' => get_the_ID(),
        'trackImpressions' => $config->getSetting('track_impressions', true),
        'ga4Enabled' => (bool) $config->getSetting('ga4_enabled', false),
        'gtmEnabled' => (bool) $config->getSetting('gtm_enabled', false),
        'scrollReveal' => $config->getSetting('scroll_reveal_enabled', false),
        'scrollRevealPercent' => $config->getSetting('scroll_reveal_percent', 25),
    ]);
}

/**
 * Enqueue registered frontend assets. Called from the renderer as a fallback
 * so buttons placed in widgets or theme templates still get styled.
 */
function ai_share_enqueue_public_assets(): void {
    ai_share_register_assets();
    wp_enqueue_style('ai-share-public');
    wp_enqueue_script('ai-share-public');
}

/**
 * Whether the current request can render buttons (so assets belong in <head>).
 */
function ai_share_should_load_assets(): bool {
    if (!is_singular()) {
        return false;
    }
    
    $post = get_post();
    if (!$post instanceof WP_Post) {
        return false;
    }
    
    if (has_shortcode((string) $post->post_content, 'ai_share')) {
        return true;
    }
    
    $config = \AiShare\Core\ConfigManager::getInstance();
    if (!$config->getSetting('auto_placement_enabled', false)) {
        return false;
    }
    
    $allowed_types = (array) $config->getSetting('auto_placement_post_types', ['post']);
    if (!in_array($post->post_type, $allowed_types, true)) {
        return false;
    }
    
    $min_words = (int) $config->getSetting('auto_placement_min_words', 300);
    return str_word_count(wp_strip_all_tags((string) $post->post_content)) >= $min_words;
}

/**
 * Enqueue frontend assets in <head> only on pages that will render buttons.
 * Anything missed here is caught by the renderer's fallback enqueue.
 */
function ai_share_enqueue_assets(): void {
    ai_share_register_assets();
    
    if (apply_filters('ai_share_load_assets', ai_share_should_load_assets())) {
        ai_share_enqueue_public_assets();
    }
}

/**
 * Auto-placement in content
 */
function ai_share_auto_placement($content): string {
    if (!is_singular() || is_admin()) {
        return $content;
    }
    
    $config = \AiShare\Core\ConfigManager::getInstance();
    
    if (!$config->getSetting('auto_placement_enabled', false)) {
        return $content;
    }
    
    $post_type = get_post_type();
    $allowed_types = $config->getSetting('auto_placement_post_types', ['post']);
    
    if (!in_array($post_type, $allowed_types)) {
        return $content;
    }
    
    $min_words = $config->getSetting('auto_placement_min_words', 300);
    if (str_word_count(wp_strip_all_tags($content)) < $min_words) {
        return $content;
    }
    
    $shortcode = do_shortcode('[ai_share]');
    $position = $config->getSetting('auto_placement_position', 'after_content');
    
    switch ($position) {
        case 'before_content':
            return $shortcode . $content;
        case 'both':
            return $shortcode . $content . $shortcode;
        default:
            return $content . $shortcode;
    }
}

/**
 * Activation - runs on fresh install AND upgrades
 */
function ai_share_activate(): void {
    // Setup default settings
    if (class_exists('AiShare\\Core\\ConfigManager')) {
        \AiShare\Core\ConfigManager::getInstance()->setupDefaultSettings();
    }
    
    // Create or verify database tables
    if (class_exists('AiShare\\Core\\Analytics')) {
        \AiShare\Core\Analytics::getInstance()->createTables();
    }
    
    // Schedule daily cleanup
    if (!wp_next_scheduled('ai_share_daily_cleanup')) {
        wp_schedule_event(time(), 'daily', 'ai_share_daily_cleanup');
    }
    
    // Store activation info for diagnostics
    update_option('ai_share_last_activation', [
        'time' => current_time('mysql'),
        'version' => defined('AI_SHARE_VERSION') ? AI_SHARE_VERSION : 'unknown',
        'php_version' => PHP_VERSION,
        'wp_version' => get_bloginfo('version')
    ]);
    
    // Force health check on next admin load
    delete_option('ai_share_last_health_check');
    
    // Sites moving from the pre-rename "ai-share" folder: forget that copy's
    // uninstall callback. Deleting the old folder would otherwise load its
    // code next to this plugin (a fatal error) and, if "delete all data" was
    // on, erase the settings and analytics this plugin now shares.
    $uninstallable = get_option('uninstall_plugins');
    if (is_array($uninstallable) && AI_SHARE_PLUGIN_BASENAME !== 'ai-share/ai-share.php' && isset($uninstallable['ai-share/ai-share.php'])) {
        unset($uninstallable['ai-share/ai-share.php']);
        update_option('uninstall_plugins', $uninstallable);
    }
    
    // Defer rewrite flush until after AgentSurface registers its rules on init.
    // (A flush here would run before those rules exist and be wasted.)
    update_option('ai_share_flush_needed', 1);
}

/**
 * Deactivation
 */
function ai_share_deactivate(): void {
    wp_clear_scheduled_hook('ai_share_daily_cleanup');
    
    // Our rules were added on init and are still in memory here, so drop them
    // before flushing; otherwise /llms.txt and /okf/ outlive the plugin.
    global $wp_rewrite;
    if ($wp_rewrite instanceof \WP_Rewrite) {
        foreach (array_keys($wp_rewrite->extra_rules_top) as $regex) {
            if (in_array($regex, ['^llms\\.txt$', '^llms-full\\.txt$', '^okf/?$', '^okf/([a-z0-9\\-]+)\\.md$'], true)) {
                unset($wp_rewrite->extra_rules_top[$regex]);
            }
        }
    }
    flush_rewrite_rules();
}

/**
 * Uninstall - only runs when plugin is deleted
 * Checks if user opted to remove all data
 */
function ai_share_uninstall(): void {
    // Check if user wants to delete all data
    $settings = get_option('ai_share_settings', []);
    $delete_data = $settings['delete_data_on_uninstall'] ?? false;
    
    if ($delete_data) {
        global $wpdb;
        
        // One-time uninstall cleanup of the plugin's own tables and transients.
        // Table names are fixed and prefixed; no user input, no cache layer.
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
        
        // Drop all analytics tables (clicks, impressions, AI traffic)
        if (class_exists('AiShare\\Core\\Analytics')) {
            \AiShare\Core\Analytics::getInstance()->dropTables();
        } else {
            $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}ai_share_clicks");
            $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}ai_share_impressions");
            $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}ai_share_ai_traffic");
        }
        
        // Delete options
        delete_option('ai_share_settings');
        delete_option('ai_share_last_health_check');
        delete_option('ai_share_last_repair');
        delete_option('ai_share_last_activation');
        delete_option('ai_share_version');
        delete_option('ai_share_flush_needed');
        delete_option('ai_share_claude_enabled_once');
        delete_option('ai_share_cache_gen');
        
        // Delete all plugin transients (stats, llms, per-post markdown, click caches)
        delete_transient('ai_share_stats_cache');
        $wpdb->query(
            "DELETE FROM {$wpdb->options}
             WHERE option_name LIKE '\\_transient\\_ai\\_share\\_%'
                OR option_name LIKE '\\_transient\\_timeout\\_ai\\_share\\_%'"
        );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
    }
}

// Register hooks
add_action('plugins_loaded', 'ai_share_init');
register_activation_hook(__FILE__, 'ai_share_activate');
register_deactivation_hook(__FILE__, 'ai_share_deactivate');

// Register uninstall hook (must be static or global function)
register_uninstall_hook(__FILE__, 'ai_share_uninstall');

// Daily cleanup cron
add_action('ai_share_daily_cleanup', function() {
    if (class_exists('AiShare\\Core\\Analytics')) {
        $config = \AiShare\Core\ConfigManager::getInstance();
        $days = $config->getSetting('data_retention_days', 90);
        \AiShare\Core\Analytics::getInstance()->cleanupOldData($days);
    }
});

// Deferred rewrite flush - runs after AgentSurface registers its rules on init
add_action('init', function() {
    if (get_option('ai_share_flush_needed')) {
        flush_rewrite_rules(false);
        delete_option('ai_share_flush_needed');
    }
}, 20);

// Invalidate agent-surface (llms.txt) cache when content changes
/**
 * Delete every Markdown, OKF and llms cache the plugin has written.
 * Runs on version change and via the ai_share_purge_caches action, so site
 * owners (or a membership plugin) can force a rebuild after changing access rules.
 */
function ai_share_purge_surface_caches(): void {
    global $wpdb;
    foreach (['ai_share_md_', 'ai_share_okf_', 'ai_share_llms_'] as $prefix) {
        foreach (['_transient_', '_transient_timeout_'] as $kind) {
            // Bulk cache purge on upgrade or explicit request; no cache layer applies.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->query($wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
                $wpdb->esc_like($kind . $prefix) . '%'
            ));
        }
    }
    // Retire per-post caches on persistent object caches too, and drop the
    // aggregate surfaces (index, llms-full, OKF map/index/log).
    if (class_exists('AiShare\\Core\\AgentSurface')) {
        \AiShare\Core\AgentSurface::bumpCacheGeneration();
        \AiShare\Core\AgentSurface::flushCache();
    }
    if (class_exists('AiShare\\Core\\OkfSurface')) {
        \AiShare\Core\OkfSurface::flushCache();
    }
}
add_action('ai_share_purge_caches', 'ai_share_purge_surface_caches');

function ai_share_flush_agent_caches($post_id = 0): void {
    if ($post_id && (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id))) {
        return;
    }
    if (class_exists('AiShare\\Core\\AgentSurface')) {
        \AiShare\Core\AgentSurface::flushCache();
    }
    if (class_exists('AiShare\\Core\\OkfSurface')) {
        \AiShare\Core\OkfSurface::flushCache();
    }
}
// Saves, status changes (publish, private, trash) and permanent deletes
// refresh the agent surfaces. (Not clean_post_cache: it fires on every comment.)
add_action('save_post', 'ai_share_flush_agent_caches');
add_action('deleted_post', 'ai_share_flush_agent_caches');
add_action('transition_post_status', function ($new, $old, $post) {
    if ($new !== $old) {
        ai_share_flush_agent_caches($post instanceof \WP_Post ? $post->ID : 0);
    }
}, 10, 3);

// Settings link
add_filter('plugin_action_links_' . AI_SHARE_PLUGIN_BASENAME, function(array $links): array {
    array_unshift($links, '<a href="' . admin_url('admin.php?page=bilmar-ai-share') . '">' . __('Settings', 'bilmar-ai-share') . '</a>');
    return $links;
});

// Version upgrade check - runs on every page load to catch upgrades
add_action('plugins_loaded', function() {
    $stored_version = get_option('ai_share_version', '0');
    
    if (version_compare($stored_version, AI_SHARE_VERSION, '<')) {
        // Version changed - run activation routine
        ai_share_activate();
        // Purge every cached agent surface: output built by an older version
        // (possibly in a logged-in context) must never outlive the upgrade.
        ai_share_purge_surface_caches();
        update_option('ai_share_version', AI_SHARE_VERSION);
    }
}, 5); // Run early, before main init
