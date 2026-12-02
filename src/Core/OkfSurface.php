<?php
/**
 * OkfSurface - Serves an Open Knowledge Format (OKF v0.1) bundle at /okf/.
 *
 * OKF is an open spec published by Google Cloud (v0.1, June 2026) representing site knowledge as
 * Markdown concepts with YAML frontmatter, linked into a bundle that AI
 * agents can navigate. Spec: https://github.com/GoogleCloudPlatform/knowledge-catalog
 *
 * DESIGN CONTRACT (modularity):
 * Everything OKF-specific lives in this one class. The rest of the plugin
 * touches OKF in exactly four places: the bootstrap init call, the
 * `okf_enabled` / `okf_post_limit` settings, the save_post cache flush, and
 * the optional llms.txt cross-link. If the OKF spec changes, edit this file
 * and nothing else. All format decisions (frontmatter fields, type mapping,
 * index layout, concept IDs) are also filterable so future spec revisions or
 * a curated-concepts add-on can adjust output without editing this class.
 *
 * Reuses AgentSurface::extractMarkdown() so all three agent surfaces
 * (llms.txt, per-page .md, OKF bundle) share one conversion pipeline and one
 * quality gate.
 *
 * @package AiShare
 */

namespace AiShare\Core;

if (!defined('ABSPATH')) {
    exit;
}

class OkfSurface {

    private static ?OkfSurface $instance = null;
    private ConfigManager $config;

    /** OKF spec version this module targets. */
    public const OKF_SPEC_VERSION = '0.1';

    /** Transient keys (all prefixed for WP.org compliance). */
    private const CACHE_INDEX = 'ai_share_okf_index';
    private const CACHE_LOG   = 'ai_share_okf_log';
    private const CACHE_MAP   = 'ai_share_okf_map';
    private const CACHE_TTL   = 12 * HOUR_IN_SECONDS;

    /** Filenames reserved by the OKF spec at bundle root. */
    private const RESERVED_IDS = ['index', 'log'];

    public static function getInstance(): OkfSurface {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        $this->config = ConfigManager::getInstance();

        add_action('init', [$this, 'registerRewrites']);
        add_filter('query_vars', [$this, 'registerQueryVars']);
        add_action('template_redirect', [$this, 'maybeServe'], 0);

        // Advertise the bundle for discovery on the front page only.
        add_action('wp_head', [$this, 'maybePrintDiscoveryLink'], 5);
    }

    /* ---------------------------------------------------------------------
     * Routing
     * ------------------------------------------------------------------- */

    public function registerRewrites(): void {
        add_rewrite_rule('^okf/?$', 'index.php?ai_share_okf=index', 'top');
        add_rewrite_rule(
            '^okf/([a-z0-9\-]+)\.md$',
            'index.php?ai_share_okf=file&ai_share_okf_id=$matches[1]',
            'top'
        );
    }

    public function registerQueryVars(array $vars): array {
        $vars[] = 'ai_share_okf';
        $vars[] = 'ai_share_okf_id';
        return $vars;
    }

    public function maybeServe(): void {
        $view = get_query_var('ai_share_okf');
        if ($view === '') {
            return;
        }

        if (!$this->config->getSetting('okf_enabled', false)) {
            AgentSurface::sendNotFound(); // Feature off: a real 404, not the homepage.
            return;
        }

        $id = sanitize_key(get_query_var('ai_share_okf_id'));

        if ($view === 'index' || $id === 'index') {
            $this->serve($this->getIndex());
        }
        if ($id === 'log') {
            $this->serve($this->getLog());
        }
        if ($view === 'file' && $id !== '') {
            $body = $this->getConcept($id);
            if ($body === null) {
                AgentSurface::sendNotFound(); // Unknown or gated concept.
                return;
            }
            $this->serve($body, $this->canonicalFor($id));
        }
    }

    /* ---------------------------------------------------------------------
     * Concept map (id <-> post), the bundle's table of contents
     * ------------------------------------------------------------------- */

    /**
     * Build (or fetch cached) map of concept-id => post ID plus reverse
     * lookup of permalink path => concept-id for internal link rewriting.
     *
     * @return array{ids: array<string,int>, paths: array<string,string>}
     */
    private function getMap(): array {
        $cached = get_transient(self::CACHE_MAP);
        if (is_array($cached) && isset($cached['ids'])) {
            return $cached;
        }

        $limit = (int) $this->config->getSetting('okf_post_limit', 100);

        /**
         * Filter the query args used to select bundle concepts.
         * A curated-concepts add-on can widen post_type here.
         */
        $args = apply_filters('ai_share_okf_query_args', [
            'post_type'        => ['page', 'post'],
            'post_status'      => 'publish',
            'has_password'     => false, // Never expose password-protected content.
            'numberposts'      => min(500, max(5, $limit)),
            'orderby'          => 'modified',
            'order'            => 'DESC',
            'suppress_filters' => false,
        ]);

        $ids   = [];
        $paths = [];
        $used  = array_fill_keys(self::RESERVED_IDS, true);

        $agent = AgentSurface::getInstance();
        foreach (get_posts($args) as $post) {
            // List only concepts the bundle can actually serve, so index.md
            // and log.md never link to a file that 404s.
            if ($post->post_password !== '' || $agent->extractMarkdown($post) === null) {
                continue;
            }
            $conceptId = $this->conceptIdFor($post, $used);
            if ($conceptId === '') {
                continue;
            }
            $used[$conceptId]  = true;
            $ids[$conceptId]   = (int) $post->ID;
            $path              = $this->permalinkPath($post);
            if ($path !== '') {
                $paths[$path] = $conceptId;
            }
        }

        $map = ['ids' => $ids, 'paths' => $paths];
        set_transient(self::CACHE_MAP, $map, self::CACHE_TTL);
        return $map;
    }

    /**
     * Derive a stable, collision-free concept id from the permalink path,
     * e.g. /services/seo/ becomes "services-seo".
     */
    private function conceptIdFor(\WP_Post $post, array $used): string {
        $path = $this->permalinkPath($post);
        $raw  = $path !== '' ? str_replace('/', '-', trim($path, '/')) : 'post-' . $post->ID;
        // Concept IDs must match the /okf/<id>.md route exactly: lowercase
        // ASCII letters, digits and hyphens. Non-ASCII slugs fall back to post-ID.
        $id   = strtolower(rawurldecode(sanitize_title($raw)));
        $id   = trim((string) preg_replace('/[^a-z0-9-]+/', '-', $id), '-');
        $id   = (string) preg_replace('/-{2,}/', '-', $id);

        if ($id === '') {
            $id = 'post-' . $post->ID;
        }
        if (isset($used[$id])) {
            $id .= '-' . $post->ID; // Deterministic de-dupe.
        }

        /** Filter a single concept's id (string) for a given post. */
        $id = (string) apply_filters('ai_share_okf_concept_id', $id, $post);
        return preg_match('/^[a-z0-9-]+$/', $id) ? $id : 'post-' . $post->ID;
    }

    private function permalinkPath(\WP_Post $post): string {
        $parts = wp_parse_url(get_permalink($post));
        return isset($parts['path']) ? untrailingslashit((string) $parts['path']) : '';
    }

    /* ---------------------------------------------------------------------
     * Concept documents
     * ------------------------------------------------------------------- */

    /**
     * Full markdown document for one concept, or null when unknown/gated.
     * Cached per post, validated against modified time (self-invalidating).
     */
    private function getConcept(string $conceptId): ?string {
        $map = $this->getMap();
        if (!isset($map['ids'][$conceptId])) {
            return null;
        }

        $post = get_post($map['ids'][$conceptId]);
        if (!$post instanceof \WP_Post || $post->post_status !== 'publish' || $post->post_password !== '') {
            return null;
        }

        $mtime  = (string) get_post_modified_time('U', true, $post);
        $key    = 'ai_share_okf_c_' . AgentSurface::cacheGeneration() . '_' . $post->ID;
        $cached = get_transient($key);
        if (is_array($cached) && ($cached['mtime'] ?? '') === $mtime) {
            return $cached['ok'] ? (string) $cached['body'] : null;
        }

        $body   = $this->buildConcept($post, $conceptId, $map['paths']);
        set_transient($key, ['mtime' => $mtime, 'ok' => $body !== null, 'body' => $body ?? ''], AgentSurface::postCacheTtl());
        return $body;
    }

    private function buildConcept(\WP_Post $post, string $conceptId, array $pathMap): ?string {
        // One conversion pipeline for all agent surfaces (shared gate included).
        $md = AgentSurface::getInstance()->extractMarkdown($post);
        if ($md === null) {
            return null; // Empty/builder-only/too-thin content is not servable.
        }

        $md = $this->rewriteInternalLinks($md, $conceptId, $pathMap);

        $frontmatter = $this->frontmatter($post);

        // Ensure the document opens with an H1; skip when the converted body
        // already begins with any markdown heading.
        $heading = '';
        if (!str_starts_with(ltrim($md), '#')) {
            $heading = '# ' . AgentSurface::plainTitle($post) . "\n\n";
        }

        /** Filter the finished concept body (below the frontmatter). */
        $body = (string) apply_filters('ai_share_okf_concept_body', $heading . $md, $post, $conceptId);

        return $frontmatter . "\n" . $body . "\n";
    }

    /**
     * YAML frontmatter per OKF v0.1: `type` is required; title, description,
     * resource, tags, timestamp are the spec's recommended fields.
     */
    private function frontmatter(\WP_Post $post): string {
        $fields = [
            'type'        => $this->typeFor($post),
            'title'       => AgentSurface::plainTitle($post),
            'description' => $this->descriptionFor($post),
            'resource'    => get_permalink($post),
            'tags'        => $this->tagsFor($post),
            'timestamp'   => (string) get_post_modified_time('c', true, $post),
        ];

        /**
         * Filter the frontmatter field array before serialization.
         * This is the primary hook for adapting to future OKF spec changes.
         */
        $fields = (array) apply_filters('ai_share_okf_frontmatter', $fields, $post);

        $out = "---\n";
        foreach ($fields as $keyName => $value) {
            if ($value === '' || $value === [] || $value === null) {
                continue;
            }
            if (is_array($value)) {
                $out .= $keyName . ': [' . implode(', ', array_map([$this, 'yaml'], $value)) . "]\n";
            } else {
                $out .= $keyName . ': ' . $this->yaml((string) $value) . "\n";
            }
        }
        return $out . "---\n";
    }

    /**
     * Map the post to an OKF `type`. Reads the SEO plugin's schema intent
     * when present (Rank Math rich snippet, Yoast page type), otherwise
     * falls back to Page/Article. Fully filterable.
     */
    private function typeFor(\WP_Post $post): string {
        $type = ($post->post_type === 'page') ? 'Page' : 'Article';

        $schemaMap = apply_filters('ai_share_okf_type_map', [
            // Rank Math rich snippet values.
            'article'    => 'Article',
            'news'       => 'News Article',
            'service'    => 'Service',
            'product'    => 'Product',
            'faq'        => 'FAQ',
            'howto'      => 'How-To',
            'local'      => 'Local Business',
            'event'      => 'Event',
            'recipe'     => 'Recipe',
            'review'     => 'Review',
            // Yoast schema page types.
            'AboutPage'   => 'About Page',
            'ContactPage' => 'Contact Page',
            'FAQPage'     => 'FAQ',
            'ProfilePage' => 'Profile',
        ]);

        $rankMath = (string) get_post_meta($post->ID, 'rank_math_rich_snippet', true);
        $yoast    = (string) get_post_meta($post->ID, '_yoast_wpseo_schema_page_type', true);

        if ($rankMath !== '' && isset($schemaMap[$rankMath])) {
            $type = $schemaMap[$rankMath];
        } elseif ($yoast !== '' && isset($schemaMap[$yoast])) {
            $type = $schemaMap[$yoast];
        }

        /** Filter the final OKF type string for a post. */
        return (string) apply_filters('ai_share_okf_type', $type, $post);
    }

    /** Description chain: Rank Math meta, Yoast meta, then trimmed excerpt. */
    private function descriptionFor(\WP_Post $post): string {
        $desc = (string) get_post_meta($post->ID, 'rank_math_description', true);
        if ($desc === '') {
            $desc = (string) get_post_meta($post->ID, '_yoast_wpseo_metadesc', true);
        }
        if ($desc === '') {
            $desc = AgentSurface::publicExcerpt($post, 30);
        }
        return $desc;
    }

    /** @return string[] */
    private function tagsFor(\WP_Post $post): array {
        $terms = get_the_terms($post, 'post_tag');
        if (!is_array($terms)) {
            return [];
        }
        return array_map(static fn($t) => sanitize_title($t->name), $terms);
    }

    /**
     * Quote a YAML scalar. YAML flow scalars are a superset of JSON strings,
     * so JSON encoding yields a valid, safely escaped YAML value.
     */
    private function yaml(string $s): string {
        return (string) wp_json_encode($s, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Rewrite same-site markdown links to bundle-relative sibling files so
     * the bundle is self-contained, per spec. Links to pages outside the
     * bundle and all external links pass through untouched.
     */
    private function rewriteInternalLinks(string $md, string $selfId, array $pathMap): string {
        $home = wp_parse_url(home_url());
        $host = $home['host'] ?? '';

        return (string) preg_replace_callback(
            '/\]\((https?:\/\/[^)\s]+)\)/i',
            static function (array $m) use ($host, $pathMap, $selfId) {
                $parts = wp_parse_url($m[1]);
                if (($parts['host'] ?? '') !== $host) {
                    return $m[0];
                }
                $path = untrailingslashit((string) ($parts['path'] ?? ''));
                if (!isset($pathMap[$path]) || $pathMap[$path] === $selfId) {
                    return $m[0];
                }
                return '](' . $pathMap[$path] . '.md)';
            },
            $md
        );
    }

    /* ---------------------------------------------------------------------
     * index.md and log.md
     * ------------------------------------------------------------------- */

    private function getIndex(): string {
        $cached = get_transient(self::CACHE_INDEX);
        if ($cached !== false) {
            return $cached;
        }

        $map     = $this->getMap();
        $name    = html_entity_decode((string) get_bloginfo('name'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $desc    = get_bloginfo('description');
        $entries = ['Pages' => [], 'Articles' => []];

        foreach ($map['ids'] as $conceptId => $postId) {
            $post = get_post($postId);
            if (!$post instanceof \WP_Post) {
                continue;
            }
            $bucket = ($post->post_type === 'page') ? 'Pages' : 'Articles';
            $entries[$bucket][] = '* [' . AgentSurface::plainTitle($post) . '](' . $conceptId . '.md) - '
                . $this->descriptionFor($post);
        }

        $out = '# ' . $name . " Knowledge Bundle\n\n";
        if ($desc !== '') {
            $out .= '> ' . $desc . "\n\n";
        }
        $out .= 'This is an Open Knowledge Format (OKF v' . self::OKF_SPEC_VERSION . ') bundle of '
              . $name . '. Each concept is a Markdown file with YAML frontmatter. '
              . "See [log.md](log.md) for recent changes.\n\n";

        foreach ($entries as $section => $lines) {
            if (empty($lines)) {
                continue;
            }
            $out .= '# ' . $section . "\n\n" . implode("\n", $lines) . "\n\n";
        }

        /** Filter the rendered index.md. */
        $out = (string) apply_filters('ai_share_okf_index', $out);
        set_transient(self::CACHE_INDEX, $out, self::CACHE_TTL);
        return $out;
    }

    private function getLog(): string {
        $cached = get_transient(self::CACHE_LOG);
        if ($cached !== false) {
            return $cached;
        }

        $map = $this->getMap();
        $out = "# Change Log\n\n";
        $n   = 0;

        foreach ($map['ids'] as $conceptId => $postId) { // Map is already modified-DESC.
            if ($n++ >= 50) {
                break;
            }
            $post = get_post($postId);
            if (!$post instanceof \WP_Post) {
                continue;
            }
            $out .= '- ' . get_post_modified_time('c', true, $post)
                  . ' - Updated: [' . AgentSurface::plainTitle($post) . '](' . $conceptId . ".md)\n";
        }

        $out = (string) apply_filters('ai_share_okf_log', $out);
        set_transient(self::CACHE_LOG, $out, self::CACHE_TTL);
        return $out;
    }

    /* ---------------------------------------------------------------------
     * Output, discovery, cache
     * ------------------------------------------------------------------- */

    private function canonicalFor(string $conceptId): string {
        $map = $this->getMap();
        return isset($map['ids'][$conceptId]) ? (string) get_permalink($map['ids'][$conceptId]) : '';
    }

    private function serve(string $body, string $canonical = ''): void {
        if (!headers_sent()) {
            header('Content-Type: text/markdown; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
            header('X-Robots-Tag: noindex, nofollow', true);
            if ($canonical !== '') {
                header('Link: <' . esc_url_raw($canonical) . '>; rel="canonical"', false);
            }
            nocache_headers();
        }
        // Plugin-generated markdown; escaping happens at field level above.
        echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        exit;
    }

    /** Public URL of the bundle index, used by llms.txt cross-linking too. */
    public static function bundleUrl(): string {
        return home_url('/okf/');
    }

    public function maybePrintDiscoveryLink(): void {
        if (!$this->config->getSetting('okf_enabled', false) || !is_front_page()) {
            return;
        }
        echo '<link rel="alternate" type="text/markdown" title="OKF Knowledge Bundle" href="'
           . esc_url(self::bundleUrl()) . '" />' . "\n";
    }

    /** Clear cached OKF output (wired to the existing save_post flush). */
    public static function flushCache(): void {
        delete_transient(self::CACHE_INDEX);
        delete_transient(self::CACHE_LOG);
        delete_transient(self::CACHE_MAP);
        // Per-concept caches self-invalidate via modified-time comparison.
    }
}
