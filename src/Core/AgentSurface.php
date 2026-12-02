<?php
/**
 * AgentSurface - Machine-readable surfaces for AI agents.
 *
 * Ships three opt-in surfaces, positioned honestly as agent-readiness /
 * Lighthouse "Agentic Browsing" compliance, NOT as a ranking or citation booster
 * (the major answer-engine crawlers do not meaningfully fetch llms.txt as of 2026):
 *
 *   /llms.txt        - Markdown index of the site and key pages.
 *   /llms-full.txt   - Full-text Markdown dump of recent content for deep ingestion.
 *   {permalink}.md   - On-the-fly Markdown of a single post, served at the canonical
 *                      URL + ".md", sent with X-Robots-Tag: noindex and a canonical
 *                      pointer back to the HTML page to avoid duplicate-content issues.
 *
 * Output is cached in transients so repeat bot hits do not regenerate.
 */

namespace AiShare\Core;

if (!defined('ABSPATH')) {
    exit;
}

class AgentSurface {

    private static ?AgentSurface $instance = null;
    private ConfigManager $config;

    private const CACHE_INDEX = 'ai_share_llms_index';
    private const CACHE_FULL  = 'ai_share_llms_full';
    private const CACHE_TTL   = 12 * HOUR_IN_SECONDS;

    /** Minimum converted-text length (chars) before a post earns a markdown surface. */
    private const MIN_CONTENT_CHARS = 200;

    public static function getInstance(): AgentSurface {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        $this->config = ConfigManager::getInstance();

        // Register rewrite rules + query var for the llms files.
        add_action('init', [$this, 'registerRewrites']);
        add_filter('query_vars', [$this, 'registerQueryVars']);

        // Handle all agent-surface requests before the template loads.
        add_action('template_redirect', [$this, 'maybeServe'], 0);

        // Advertise the per-post markdown surface for discovery (gated, cached).
        add_action('wp_head', [$this, 'maybePrintAlternateLink'], 5);
    }

    /**
     * Register rewrite rules for /llms.txt and /llms-full.txt.
     */
    /**
     * Turn the current request into a genuine 404. Our rewrite rules map to
     * index.php, so without this WordPress would render the homepage with a
     * 200, and redirect_canonical would bounce unknown .md paths around.
     */
    public static function sendNotFound(): void {
        global $wp_query;
        if ($wp_query instanceof \WP_Query) {
            $wp_query->set_404();
        }
        status_header(404);
        nocache_headers();
        remove_action('template_redirect', 'redirect_canonical');
    }

    public function registerRewrites(): void {
        add_rewrite_rule('^llms\.txt$', 'index.php?ai_share_agent=index', 'top');
        add_rewrite_rule('^llms-full\.txt$', 'index.php?ai_share_agent=full', 'top');
    }

    public function registerQueryVars(array $vars): array {
        $vars[] = 'ai_share_agent';
        return $vars;
    }

    /**
     * Dispatch agent-surface requests.
     */
    public function maybeServe(): void {
        // llms.txt / llms-full.txt via query var.
        $agent = get_query_var('ai_share_agent');
        if ($agent === 'index' || $agent === 'full') {
            if (!$this->config->getSetting('llms_txt_enabled', false)) {
                self::sendNotFound(); // Feature off: a real 404, not the homepage.
                return;
            }
            if ($agent === 'index') {
                $this->serveLlmsIndex();
            } else {
                $this->serveLlmsFull();
            }
        }

        // Markdown: any request whose path ends in ".md".
        if ($this->config->getSetting('markdown_enabled', false)) {
            $this->maybeServeMarkdown();
        }
    }

    /* ---------------------------------------------------------------------
     * llms.txt (index)
     * ------------------------------------------------------------------- */

    private function serveLlmsIndex(): void {
        $cached = get_transient(self::CACHE_INDEX);
        if ($cached === false) {
            $cached = $this->buildLlmsIndex();
            set_transient(self::CACHE_INDEX, $cached, self::CACHE_TTL);
        }
        $this->outputPlainText($cached, 'text/plain', true);
    }

    private function buildLlmsIndex(): string {
        $name = html_entity_decode((string) get_bloginfo('name'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $desc = get_bloginfo('description');

        $out  = '# ' . $name . "\n\n";
        if ($desc !== '') {
            $out .= '> ' . $desc . "\n\n";
        }
        $out .= 'This file lists key pages on ' . $name
              . ' in a machine-readable format for AI agents.' . "\n\n";

        // Pages.
        $pages = get_posts([
            'post_type'      => 'page',
            'post_status'    => 'publish',
            'has_password'   => false, // Never expose password-protected content.
            'numberposts'    => 50,
            'orderby'        => 'menu_order title',
            'order'          => 'ASC',
            'suppress_filters' => false,
        ]);
        if (!empty($pages)) {
            $out .= "## Pages\n\n";
            foreach ($pages as $p) {
                $out .= $this->indexLine($p);
            }
            $out .= "\n";
        }

        // Recent posts.
        $limit = (int) $this->config->getSetting('llms_post_limit', 50);
        $posts = get_posts([
            'post_type'      => 'post',
            'post_status'    => 'publish',
            'has_password'   => false, // Never expose password-protected content.
            'numberposts'    => $limit,
            'orderby'        => 'date',
            'order'          => 'DESC',
            'suppress_filters' => false,
        ]);
        if (!empty($posts)) {
            $out .= "## Posts\n\n";
            foreach ($posts as $p) {
                $out .= $this->indexLine($p);
            }
        }

        // Cross-link the OKF bundle so agents discovering llms.txt find the
        // structured knowledge surface too.
        if ($this->config->getSetting('okf_enabled', false) && class_exists('AiShare\\Core\\OkfSurface')) {
            $out .= "\n## Knowledge Bundle\n\n"
                  . '- [Open Knowledge Format bundle](' . OkfSurface::bundleUrl() . '): '
                  . 'structured, linked Markdown concepts for AI agents (OKF v0.1).' . "\n";
        }

        return apply_filters('ai_share_llms_index', $out);
    }

    private function indexLine(\WP_Post $post): string {
        $title   = self::plainTitle($post);
        $url     = get_permalink($post);
        $excerpt = $this->plainExcerpt($post, 30);
        $line    = '- [' . $title . '](' . $url . ')';
        if ($excerpt !== '') {
            $line .= ': ' . $excerpt;
        }
        return $line . "\n";
    }

    /* ---------------------------------------------------------------------
     * llms-full.txt (full text)
     * ------------------------------------------------------------------- */

    private function serveLlmsFull(): void {
        $cached = get_transient(self::CACHE_FULL);
        if ($cached === false) {
            $cached = $this->buildLlmsFull();
            set_transient(self::CACHE_FULL, $cached, self::CACHE_TTL);
        }
        $this->outputPlainText($cached, 'text/plain', true);
    }

    private function buildLlmsFull(): string {
        $name = html_entity_decode((string) get_bloginfo('name'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $out  = '# ' . $name . " - Full Content Export\n\n";

        $limit = (int) $this->config->getSetting('llms_post_limit', 50);
        $posts = get_posts([
            'post_type'      => ['post', 'page'],
            'post_status'    => 'publish',
            'has_password'   => false, // Never expose password-protected content.
            'numberposts'    => $limit,
            'orderby'        => 'date',
            'order'          => 'DESC',
            'suppress_filters' => false,
        ]);

        foreach ($posts as $post) {
            $md = $this->extractMarkdown($post);
            if ($md === null) {
                continue; // Skip anything we cannot convert cleanly.
            }
            $out .= '## ' . self::plainTitle($post) . "\n\n";
            $out .= 'Source: ' . get_permalink($post) . "\n\n";
            $out .= $md . "\n\n---\n\n";
        }

        return apply_filters('ai_share_llms_full', $out);
    }

    /* ---------------------------------------------------------------------
     * Per-post Markdown via {permalink}.md
     * ------------------------------------------------------------------- */

    private function maybeServeMarkdown(): void {
        $uri = isset($_SERVER['REQUEST_URI'])
            ? esc_url_raw(wp_unslash($_SERVER['REQUEST_URI']))
            : '';
        if ($uri === '') {
            return;
        }

        $path = wp_parse_url($uri, PHP_URL_PATH) ?: '';
        if (substr($path, -3) !== '.md') {
            return;
        }

        // Resolve the underlying post from the path minus ".md".
        $cleanPath = substr($path, 0, -3);
        $cleanUrl  = home_url($cleanPath);
        $postId    = url_to_postid($cleanUrl);

        if (!$postId) {
            // Try with a trailing slash (common permalink shape).
            $postId = url_to_postid(trailingslashit($cleanUrl));
        }
        if (!$postId) {
            return; // Not ours; let WordPress 404 normally.
        }

        $post = get_post($postId);
        if (!$post || $post->post_status !== 'publish' || $post->post_password !== '') {
            return;
        }

        // Gate: only serve markdown we can produce cleanly. extractMarkdown
        // caches the heavy conversion per-post (keyed by modified time).
        $md = $this->extractMarkdown($post);
        if ($md === null) {
            return; // Not servable; let WordPress 404 normally.
        }

        $body  = '# ' . self::plainTitle($post) . "\n\n";
        $body .= 'Source: ' . get_permalink($post) . "\n\n";
        $body .= $md . "\n";

        // Serve as markdown, explicitly non-indexable, canonical to the HTML page.
        if (!headers_sent()) {
            header('X-Robots-Tag: noindex, nofollow', true);
            header('Link: <' . get_permalink($post) . '>; rel="canonical"', false);
        }
        $this->outputPlainText($body, 'text/markdown');
    }

    /* ---------------------------------------------------------------------
     * Helpers
     * ------------------------------------------------------------------- */

    /**
     * Convert a post's rendered content to lightweight Markdown.
     * Intentionally dependency-free and conservative.
     */
    /**
     * Back-compat wrapper. Returns gated markdown, or '' when the post is not
     * cleanly convertible. Prefer extractMarkdown() internally.
     */
    public function postToMarkdown(\WP_Post $post): string {
        return (string) $this->extractMarkdown($post);
    }

    /**
     * Produce clean Markdown for a post, or null when it cannot be converted
     * cleanly (empty body, unresolved page-builder shortcodes, or too little
     * real text). Result is cached per-post, keyed by modified time, so the
     * head-link check and the .md serve path share one computation.
     */
    public function extractMarkdown(\WP_Post $post): ?string {
        $key = 'ai_share_md_' . self::cacheGeneration() . '_' . $post->ID . '_' . get_post_modified_time('U', true, $post);
        $cached = get_transient($key);
        if (is_array($cached) && array_key_exists('ok', $cached)) {
            return $cached['ok'] ? (string) $cached['md'] : null;
        }

        $result = $this->buildMarkdown($post);
        set_transient($key, ['ok' => $result !== null, 'md' => $result ?? ''], self::postCacheTtl());
        return $result;
    }

    /**
     * The actual gate + conversion (uncached).
     */
    private function buildMarkdown(\WP_Post $source): ?string {
        $raw = (string) $source->post_content;
        if (trim($raw) === '') {
            return null; // Builder-only post with empty post_content, etc.
        }

        // Render content with our own auto-placement suspended, so the share
        // block is never injected into the source in the first place. The
        // strip below remains as a safety net for shortcode-placed buttons.
        $hadAutoPlacement = has_filter('the_content', 'ai_share_auto_placement');
        if ($hadAutoPlacement !== false) {
            remove_filter('the_content', 'ai_share_auto_placement', 99);
        }
        // Render exactly what an anonymous visitor would see. Membership and
        // paywall plugins gate the_content on the current user and the global
        // post, so both are switched for the render and restored afterwards.
        // The result is cached and served to everyone, so it must never
        // contain content rendered for a logged-in user.
        global $post;
        $prevPost   = $post;
        $prevUserId = get_current_user_id();
        if ($prevUserId !== 0) {
            wp_set_current_user(0);
        }
        $post = $source; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restored below.
        setup_postdata($source);
        // Core filter, intentionally applied so shortcodes and blocks render as on the page.
        $html = apply_filters('the_content', $raw); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
        $post = $prevPost; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restoring the original.
        if ($prevPost instanceof \WP_Post) {
            setup_postdata($prevPost);
        } else {
            wp_reset_postdata();
        }
        if ($prevUserId !== 0) {
            wp_set_current_user($prevUserId);
        }
        if ($hadAutoPlacement !== false) {
            add_filter('the_content', 'ai_share_auto_placement', 99);
        }

        // Remove any remaining AI Share button block(s) before measuring or
        // converting, so they never pollute the generated surface.
        $html = self::stripAiShareBlocks($html);

        // Gate: residual page-builder shortcodes mean the_content did not render
        // cleanly (e.g. a Fusion/Elementor/WPBakery post with the builder inactive).
        if (self::hasUnresolvedShortcodes($html)) {
            return null;
        }

        $md = self::htmlToMarkdown($html);

        // Gate: too little real text to be a useful agent surface.
        if (mb_strlen(trim($md)) < self::MIN_CONTENT_CHARS) {
            return null;
        }

        return $md;
    }

    /**
     * Strip the plugin's own .ai-share-container blocks (label + button row)
     * from content HTML. Matches our known markup: a container div whose body
     * holds a single .ai-share-buttons div of anchors.
     */
    public static function stripAiShareBlocks(string $html): string {
        $pattern = '#<div\b[^>]*\bai-share-container\b[^>]*>.*?'
                 . '<div\b[^>]*\bai-share-buttons\b[^>]*>.*?</div>\s*</div>#is';
        $stripped = preg_replace($pattern, '', $html);
        return $stripped === null ? $html : $stripped;
    }

    /**
     * Detect page-builder shortcodes that survived the_content, which signals
     * the body did not resolve to clean HTML and should not be served.
     */
    public static function hasUnresolvedShortcodes(string $html): bool {
        // Known builder prefixes (opening or closing form).
        if (preg_match('#\[/?(?:fusion_|et_pb_|vc_|et_pb|fusion_builder)#i', $html)) {
            return true;
        }
        // Generic closing-tag shortcode token (e.g. [/something_else]) that
        // prose effectively never contains but unresolved builders do.
        if (preg_match('#\[/[a-z][a-z0-9_]*\]#i', $html)) {
            return true;
        }
        return false;
    }

    /**
     * Canonical {permalink}.md URL for a post.
     */
    private function markdownUrlFor(\WP_Post $post): string {
        $permalink = get_permalink($post);
        $parts     = wp_parse_url($permalink);
        $path      = isset($parts['path']) ? untrailingslashit($parts['path']) : '';
        if ($path === '') {
            return ''; // Root/front page: no sensible .md target.
        }
        return home_url($path) . '.md';
    }

    /**
     * Print <link rel="alternate" type="text/markdown"> on singular views,
     * but only when the post actually passes the gate.
     */
    public function maybePrintAlternateLink(): void {
        if (!$this->config->getSetting('markdown_enabled', false)) {
            return;
        }
        if (!is_singular()) {
            return;
        }
        $post = get_post();
        if (!$post instanceof \WP_Post || $post->post_status !== 'publish' || $post->post_password !== '') {
            return;
        }
        if ($this->extractMarkdown($post) === null) {
            return; // Gated out; don't advertise a surface we won't serve.
        }
        $mdUrl = $this->markdownUrlFor($post);
        if ($mdUrl === '') {
            return;
        }
        echo '<link rel="alternate" type="text/markdown" href="'
           . esc_url($mdUrl) . '" />' . "\n";
    }

    /**
     * Minimal HTML-to-Markdown conversion covering the common block/inline tags.
     */
    public static function htmlToMarkdown(string $html): string {
        // Normalize newlines and drop scripts/styles entirely.
        $html = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', '', $html);

        // Tables first, so cell text survives the later tag-stripping passes.
        $html = self::convertTables($html);

        // Headings.
        for ($i = 1; $i <= 6; $i++) {
            $hashes = str_repeat('#', $i);
            $html = preg_replace_callback(
                '#<h' . $i . '\b[^>]*>(.*?)</h' . $i . '>#is',
                function ($m) use ($hashes) {
                    return "\n\n" . $hashes . ' ' . trim(wp_strip_all_tags($m[1])) . "\n\n";
                },
                $html
            );
        }

        // Bold / strong and italic / em.
        $html = preg_replace('#<(strong|b)\b[^>]*>(.*?)</\1>#is', '**$2**', $html);
        $html = preg_replace('#<(em|i)\b[^>]*>(.*?)</\1>#is', '*$2*', $html);

        // Links.
        $html = preg_replace_callback(
            '#<a\b[^>]*href=["\']([^"\']*)["\'][^>]*>(.*?)</a>#is',
            function ($m) {
                $text = trim(wp_strip_all_tags($m[2]));
                $href = trim($m[1]);
                if ($text === '') {
                    return $href;
                }
                return '[' . $text . '](' . $href . ')';
            },
            $html
        );

        // Images.
        $html = preg_replace_callback(
            '#<img\b[^>]*>#is',
            function ($m) {
                $alt = '';
                if (preg_match('#alt=["\']([^"\']*)["\']#i', $m[0], $a)) {
                    $alt = $a[1];
                }
                $src = '';
                if (preg_match('#src=["\']([^"\']*)["\']#i', $m[0], $s)) {
                    $src = $s[1];
                }
                if ($src === '') {
                    return '';
                }
                return '![' . $alt . '](' . $src . ')';
            },
            $html
        );

        // List items.
        $html = preg_replace('#<li\b[^>]*>(.*?)</li>#is', "- $1\n", $html);

        // Blockquotes.
        $html = preg_replace_callback(
            '#<blockquote\b[^>]*>(.*?)</blockquote>#is',
            function ($m) {
                $inner = trim(wp_strip_all_tags($m[1]));
                $lines = preg_split('/\n+/', $inner);
                return "\n" . implode("\n", array_map(function ($l) {
                    return '> ' . trim($l);
                }, $lines)) . "\n";
            },
            $html
        );

        // Code blocks and inline code.
        $html = preg_replace('#<pre\b[^>]*>(.*?)</pre>#is', "\n```\n$1\n```\n", $html);
        $html = preg_replace('#<code\b[^>]*>(.*?)</code>#is', '`$1`', $html);

        // Paragraph and break boundaries.
        $html = preg_replace('#</p>#i', "\n\n", $html);
        $html = preg_replace('#<br\s*/?>#i', "\n", $html);

        // Strip any remaining tags.
        $text = wp_strip_all_tags($html);

        // Decode entities and collapse excess whitespace.
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("/[ \t]+/", ' ', $text);
        $text = preg_replace("/\n{3,}/", "\n\n", $text);

        return trim($text);
    }

    /**
     * Convert <table> elements to GitHub-style Markdown tables. Cell contents
     * are reduced to plain text (no inline markup) and any literal pipes are
     * escaped, which keeps output valid even on messy markup. Falls back to
     * stripped text if a table has no parseable rows/cells.
     */
    public static function convertTables(string $html): string {
        $out = preg_replace_callback('#<table\b[^>]*>(.*?)</table>#is', function ($m) {
            $tableHtml = $m[1];

            if (!preg_match_all('#<tr\b[^>]*>(.*?)</tr>#is', $tableHtml, $rowMatches)) {
                return "\n" . trim(wp_strip_all_tags($m[0])) . "\n";
            }

            $rows = [];
            foreach ($rowMatches[1] as $rowHtml) {
                if (!preg_match_all('#<(?:th|td)\b[^>]*>(.*?)</(?:th|td)>#is', $rowHtml, $cellMatches)) {
                    continue;
                }
                $cells = [];
                foreach ($cellMatches[1] as $cell) {
                    $text = wp_strip_all_tags($cell);
                    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    $text = preg_replace('/\s+/', ' ', trim($text));
                    $text = str_replace('|', '\|', $text);
                    $cells[] = $text;
                }
                if (!empty($cells)) {
                    $rows[] = $cells;
                }
            }

            if (empty($rows)) {
                return "\n" . trim(wp_strip_all_tags($m[0])) . "\n";
            }

            $cols = max(array_map('count', $rows));
            $fmtRow = function (array $cells) use ($cols) {
                $cells = array_pad($cells, $cols, '');
                return '| ' . implode(' | ', $cells) . ' |';
            };

            $md  = "\n\n" . $fmtRow($rows[0]) . "\n";
            $md .= '| ' . implode(' | ', array_fill(0, $cols, '---')) . " |\n";
            $count = count($rows);
            for ($i = 1; $i < $count; $i++) {
                $md .= $fmtRow($rows[$i]) . "\n";
            }
            return $md . "\n";
        }, $html);

        return $out === null ? $html : $out;
    }

    private function plainExcerpt(\WP_Post $post, int $words = 30): string {
        return self::publicExcerpt($post, $words);
    }

    /**
     * Excerpt safe for public agent surfaces. A hand-written excerpt is used
     * as-is (WordPress already shows it publicly). Otherwise the text comes
     * from the anonymous-visitor rendering, never from raw post_content, so
     * gated content and unrendered builder shortcodes cannot leak.
     */
    /**
     * Post title as plain text for Markdown and text surfaces, with HTML
     * entities (&#8220;, &amp;) decoded. These responses are served as
     * text with nosniff, never as HTML.
     */
    public static function plainTitle(\WP_Post $post): string {
        return html_entity_decode((string) get_the_title($post), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    public static function publicExcerpt(\WP_Post $post, int $words = 30): string {
        if ($post->post_excerpt !== '') {
            $text = wp_strip_all_tags($post->post_excerpt);
        } else {
            $md = self::getInstance()->extractMarkdown($post);
            if ($md === null) {
                return '';
            }
            // Drop markdown syntax: images, link targets, emphasis, headings, tables.
            $text = preg_replace('/!\[[^\]]*\]\([^)]*\)/', ' ', $md);
            $text = preg_replace('/\[([^\]]*)\]\([^)]*\)/', '$1', (string) $text);
            $text = preg_replace('/[#*_>`|]+/', ' ', (string) $text);
        }
        $text = preg_replace('/\s+/', ' ', html_entity_decode((string) $text, ENT_QUOTES, 'UTF-8'));
        return wp_trim_words(trim((string) $text), $words, '...');
    }

    private function outputPlainText(string $body, string $contentType = 'text/plain', bool $noindex = false): void {
        if (!headers_sent()) {
            if ($noindex) {
                // llms.txt is for agents, not search results.
                header('X-Robots-Tag: noindex', true);
            }
            // .md paths match no rewrite rule, so WordPress has already
            // flagged the request as a 404. Reset it before serving.
            global $wp_query;
            if ($wp_query instanceof \WP_Query) {
                $wp_query->is_404 = false;
            }
            status_header(200);
            header('Content-Type: ' . $contentType . '; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
            nocache_headers();
        }
        // Body is plugin-generated plain text/markdown, already escaped where needed.
        echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        exit;
    }

    /**
     * Clear cached agent-surface output (called on content save).
     */
    /**
     * Cache generation, part of every per-post cache key. Bumping it retires
     * all per-post Markdown/OKF caches at once on any cache backend
     * (database transients or a persistent object cache).
     */
    public static function cacheGeneration(): int {
        return (int) get_option('ai_share_cache_gen', 1);
    }

    public static function bumpCacheGeneration(): void {
        update_option('ai_share_cache_gen', self::cacheGeneration() + 1, false);
    }

    /**
     * Lifetime of per-post Markdown caches. Kept short (1 hour) because
     * membership plugins can change who may read a post without editing it.
     * Filter: ai_share_surface_cache_ttl.
     */
    public static function postCacheTtl(): int {
        return max(60, (int) apply_filters('ai_share_surface_cache_ttl', HOUR_IN_SECONDS));
    }

    public static function flushCache(): void {
        delete_transient(self::CACHE_INDEX);
        delete_transient(self::CACHE_FULL);
    }
}
