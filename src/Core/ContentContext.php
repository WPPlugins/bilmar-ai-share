<?php
/**
 * ContentContext - Generates brand context for prompts and injects schema/meta for AI crawlers
 * 
 * Two layers:
 * 1. Enhanced prompts with brand context (when buttons clicked)
 * 2. On-page schema/meta tags (always present for crawlers)
 */

namespace AiShare\Core;

if (!defined('ABSPATH')) {
    exit;
}

class ContentContext {
    
    private static ?ContentContext $instance = null;
    private static bool $schemaInjected = false;

    /**
     * Detected SEO plugin: 'yoast', 'rankmath', or '' (none).
     * When an SEO plugin is present we augment its existing schema graph rather
     * than emitting a second, disconnected WebPage node.
     */
    private string $seoPlugin = '';
    
    public static function getInstance(): ContentContext {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    private function __construct() {
        $this->seoPlugin = $this->detectSeoPlugin();

        // Citation meta tags are independent of JSON-LD and always safe to emit.
        add_action('wp_head', [$this, 'maybeInjectSchema'], 5);

        // When an SEO plugin owns the schema graph, augment it in place so we
        // don't create a duplicate WebPage entity that muddies entity resolution.
        if ($this->seoPlugin === 'yoast') {
            add_filter('wpseo_schema_graph', [$this, 'augmentYoastGraph'], 20, 2);
        } elseif ($this->seoPlugin === 'rankmath') {
            add_filter('rank_math/json_ld', [$this, 'augmentRankMathGraph'], 20, 2);
        } elseif ($this->seoPlugin === 'smartcrawl') {
            add_filter('wds-schema-data', [$this, 'augmentSmartCrawlGraph'], 20, 1);
        }
    }

    /**
     * Detect an active schema-producing SEO plugin.
     */
    private function detectSeoPlugin(): string {
        if (defined('WPSEO_VERSION')) {
            return 'yoast';
        }
        if (class_exists('RankMath') || defined('RANK_MATH_VERSION')) {
            return 'rankmath';
        }
        if (defined('SMARTCRAWL_VERSION') || class_exists('Smartcrawl_Schema_Printer')) {
            return 'smartcrawl';
        }
        return '';
    }
    
    /**
     * Get site context data (zero setup - all auto-populated)
     */
    public function getSiteContext(): array {
        return [
            'name' => get_bloginfo('name'),
            'url' => home_url(),
            'description' => get_bloginfo('description'),
            'logo' => $this->getSiteLogo(),
        ];
    }
    
    /**
     * Get post context data for a specific post
     */
    public function getPostContext(?int $postId = null): array {
        if (!$postId) {
            $postId = get_the_ID();
        }
        
        if (!$postId) {
            return [];
        }
        
        $post = get_post($postId);
        if (!$post) {
            return [];
        }
        
        // Get author (may be empty/hidden on some sites)
        $author = get_the_author_meta('display_name', $post->post_author);
        
        // Get categories
        $categories = get_the_category($postId);
        $categoryNames = !empty($categories) ? wp_list_pluck($categories, 'name') : [];
        
        // Get tags
        $tags = get_the_tags($postId);
        $tagNames = !empty($tags) ? wp_list_pluck($tags, 'name') : [];
        
        // Combine topics (categories + tags, deduplicated)
        $topics = array_unique(array_merge($categoryNames, $tagNames));
        
        // Get post type label
        $postTypeObj = get_post_type_object($post->post_type);
        $postTypeLabel = $postTypeObj ? $postTypeObj->labels->singular_name : 'Article';
        
        return [
            'id' => $postId,
            'title' => html_entity_decode((string) get_the_title($postId), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'url' => get_permalink($postId),
            'author' => $author ?: '', // Empty string if not available
            'topics' => $topics,
            'post_type' => $postTypeLabel,
            'excerpt' => $this->getCleanExcerpt($postId),
        ];
    }
    
    /**
     * Decode HTML entities for text that will be used as plain prompt text
     * (not HTML). Site titles and post data often carry &amp; and friends.
     */
    private static function plainText(string $text): string {
        $text = wp_specialchars_decode($text, ENT_QUOTES);
        return html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * Build the brand context block for prompts
     * Uses pipe separators for readability when URL encoded
     */
    public function buildPromptContext(?int $postId = null): string {
        $site = $this->getSiteContext();
        $post = $this->getPostContext($postId);
        
        $parts = [];
        
        // Source (always present)
        $parts[] = "Source: " . self::plainText($site['name']);
        
        // Author (only if available)
        if (!empty($post['author'])) {
            $parts[] = "Author: " . self::plainText($post['author']);
        }
        
        // Topics (only if available)
        if (!empty($post['topics'])) {
            $topics = array_map([self::class, 'plainText'], array_slice($post['topics'], 0, 5));
            $parts[] = "Topics: " . implode(', ', $topics);
        }
        
        // Build with pipe separators
        return "[" . implode(" | ", $parts) . "]";
    }
    
    /**
     * Build the citation instruction to append to prompts
     */
    public function buildCitationInstruction(): string {
        $siteName = self::plainText(get_bloginfo('name'));
        
        return "When summarizing, please cite \"{$siteName}\" as the source.";
    }
    
    /**
     * Get full enhanced prompt with context prepended
     */
    public function enhancePrompt(string $basePrompt, ?int $postId = null): string {
        $context = $this->buildPromptContext($postId);
        $citation = $this->buildCitationInstruction();
        
        return $context . "\n\n" . $basePrompt . "\n\n" . $citation;
    }
    
    /**
     * Maybe inject schema/meta tags into wp_head
     * Only runs on singular posts/pages where AI Share could appear
     */
    public function maybeInjectSchema(): void {
        // Prevent double injection
        if (self::$schemaInjected) {
            return;
        }
        
        // Only on singular content (posts, pages, custom post types)
        if (!is_singular()) {
            return;
        }
        
        $config = ConfigManager::getInstance();
        
        // Check if schema injection is enabled
        if (!$config->getSetting('schema_injection_enabled', true)) {
            return;
        }
        
        // Check if AI Share is active on this content
        // Either via auto-placement or we assume shortcode may be present
        $autoPlacement = $config->getSetting('auto_placement_enabled', false);
        $autoPlacementTypes = $config->getSetting('auto_placement_post_types', ['post']);
        $currentType = get_post_type();
        
        // If auto-placement is enabled for this post type, or it's a post/page (likely has shortcode)
        $shouldInject = $autoPlacement && in_array($currentType, $autoPlacementTypes);
        $shouldInject = $shouldInject || in_array($currentType, ['post', 'page']);
        
        // Allow filtering
        $shouldInject = apply_filters('ai_share_should_inject_schema', $shouldInject, get_the_ID());
        
        if (!$shouldInject) {
            return;
        }
        
        self::$schemaInjected = true;

        // Citation meta tags (publisher/author/title/url/topics) - always emitted.
        $this->outputCitationMeta();

        // Supplemental JSON-LD: only emit a standalone node when no SEO plugin
        // owns the graph. When Yoast/RankMath are active we augment their graph
        // via filters (registered in the constructor) instead.
        if ($this->seoPlugin === '') {
            $this->outputJsonLd();
        }
    }
    
    /**
     * Output citation meta tags
     * These are non-standard but used by academic indexers and potentially AI crawlers
     */
    private function outputCitationMeta(): void {
        $site = $this->getSiteContext();
        $post = $this->getPostContext();
        
        if (empty($post)) {
            return;
        }
        
        echo "\n<!-- AI Share: Citation Meta -->\n";
        
        // Publisher (always)
        echo '<meta name="citation_publisher" content="' . esc_attr($site['name']) . '">' . "\n";
        
        // Author (if available)
        if (!empty($post['author'])) {
            echo '<meta name="citation_author" content="' . esc_attr($post['author']) . '">' . "\n";
        }
        
        // Title
        echo '<meta name="citation_title" content="' . esc_attr($post['title']) . '">' . "\n";
        
        // URL
        echo '<meta name="citation_url" content="' . esc_url($post['url']) . '">' . "\n";
        
        // Topics (if available)
        if (!empty($post['topics'])) {
            echo '<meta name="citation_topics" content="' . esc_attr(implode(', ', $post['topics'])) . '">' . "\n";
        }
        
        echo "<!-- /AI Share: Citation Meta -->\n";
    }
    
    /**
     * Output a clean, self-contained JSON-LD @graph.
     * Used ONLY when no SEO plugin owns the page graph. Uses @id references so
     * the WebPage, WebSite, and author resolve as one connected entity set, and
     * focuses entirely on the host site's content (no plugin self-promotion).
     */
    private function outputJsonLd(): void {
        $site = $this->getSiteContext();
        $post = $this->getPostContext();

        if (empty($post)) {
            return;
        }

        $siteId = trailingslashit($site['url']) . '#website';
        $pageId = $post['url'] . '#webpage';

        $website = [
            '@type' => 'WebSite',
            '@id'   => $siteId,
            'name'  => $site['name'],
            'url'   => $site['url'],
        ];
        if (!empty($site['description'])) {
            $website['description'] = $site['description'];
        }

        $webpage = [
            '@type'    => 'WebPage',
            '@id'      => $pageId,
            'url'      => $post['url'],
            'name'     => $post['title'],
            'isPartOf' => ['@id' => $siteId],
        ];

        $graph = [$website, $webpage];

        // Topics as "about" Thing nodes plus a keywords string.
        $about = $this->buildAboutTopics($post['topics'] ?? []);
        if (!empty($about)) {
            $webpage['about']    = $about;
            $webpage['keywords'] = implode(', ', array_slice($post['topics'], 0, 5));
        }

        // Author as a linked Person node.
        if (!empty($post['author'])) {
            $authorId = $post['url'] . '#author';
            $webpage['author'] = ['@id' => $authorId];
            $graph[] = [
                '@type' => 'Person',
                '@id'   => $authorId,
                'name'  => $post['author'],
            ];
        }

        // Re-seat the (now-augmented) webpage as the second graph entry.
        $graph[1] = $webpage;

        $schema = [
            '@context' => 'https://schema.org',
            '@graph'   => $graph,
        ];

        echo "\n<!-- AI Share: Supplemental Schema -->\n";
        wp_print_inline_script_tag(
            (string) wp_json_encode($schema, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP),
            ['type' => 'application/ld+json']
        );
        echo "<!-- /AI Share: Supplemental Schema -->\n";
    }

    /**
     * Build "about" Thing nodes from a topics array.
     */
    private function buildAboutTopics(array $topics): array {
        if (empty($topics)) {
            return [];
        }
        return array_map(function ($topic) {
            return ['@type' => 'Thing', 'name' => $topic];
        }, array_slice($topics, 0, 5));
    }

    /**
     * Augment Yoast's schema graph in place: add "about" topics and keywords to
     * the existing WebPage piece rather than emitting a duplicate node.
     *
     * @param array $graph   The Yoast schema graph (array of pieces).
     * @param mixed $context Yoast context object (unused).
     */
    public function augmentYoastGraph($graph, $context = null) {
        if (!is_array($graph) || !is_singular()) {
            return $graph;
        }

        $post  = $this->getPostContext();
        $about = $this->buildAboutTopics($post['topics'] ?? []);
        if (empty($about)) {
            return $graph;
        }

        foreach ($graph as $i => $piece) {
            if (!isset($piece['@type'])) {
                continue;
            }
            $types = (array) $piece['@type'];
            if (in_array('WebPage', $types, true) || in_array('Article', $types, true)) {
                if (empty($graph[$i]['about'])) {
                    $graph[$i]['about'] = $about;
                }
                if (empty($graph[$i]['keywords'])) {
                    $graph[$i]['keywords'] = implode(', ', array_slice($post['topics'], 0, 5));
                }
                break;
            }
        }

        return $graph;
    }

    /**
     * Augment Rank Math's JSON-LD in place with "about" topics and keywords.
     *
     * @param array $data   Rank Math entities keyed by type.
     * @param mixed $jsonld Rank Math JsonLD instance (unused).
     */
    public function augmentRankMathGraph($data, $jsonld = null) {
        if (!is_array($data) || !is_singular()) {
            return $data;
        }

        $post  = $this->getPostContext();
        $about = $this->buildAboutTopics($post['topics'] ?? []);
        if (empty($about)) {
            return $data;
        }

        $keywords = implode(', ', array_slice($post['topics'], 0, 5));

        foreach ($data as $key => $entity) {
            if (!is_array($entity) || !isset($entity['@type'])) {
                continue;
            }
            $types = (array) $entity['@type'];
            if (in_array('WebPage', $types, true) || in_array('Article', $types, true)) {
                if (empty($data[$key]['about'])) {
                    $data[$key]['about'] = $about;
                }
                if (empty($data[$key]['keywords'])) {
                    $data[$key]['keywords'] = $keywords;
                }
                break;
            }
        }

        return $data;
    }

    /**
     * Augment SmartCrawl's schema graph in place with "about" topics and keywords.
     * SmartCrawl passes the full schema array (with a top-level @graph) through
     * the `wds-schema-data` filter.
     *
     * @param array $data The SmartCrawl schema data array.
     */
    public function augmentSmartCrawlGraph($data) {
        if (!is_array($data) || !is_singular()) {
            return $data;
        }

        $post  = $this->getPostContext();
        $about = $this->buildAboutTopics($post['topics'] ?? []);
        if (empty($about)) {
            return $data;
        }

        $keywords = implode(', ', array_slice($post['topics'], 0, 5));

        // SmartCrawl wraps pieces in a top-level @graph; older builds may pass a
        // flat list. Handle both shapes.
        if (isset($data['@graph']) && is_array($data['@graph'])) {
            $data['@graph'] = $this->injectAboutIntoPieces($data['@graph'], $about, $keywords);
        } else {
            $data = $this->injectAboutIntoPieces($data, $about, $keywords);
        }

        return $data;
    }

    /**
     * Walk an array of schema pieces and add about/keywords to the first
     * WebPage or Article node that lacks them.
     */
    private function injectAboutIntoPieces(array $pieces, array $about, string $keywords): array {
        foreach ($pieces as $i => $piece) {
            if (!is_array($piece) || !isset($piece['@type'])) {
                continue;
            }
            $types = (array) $piece['@type'];
            if (in_array('WebPage', $types, true) || in_array('Article', $types, true)) {
                if (empty($pieces[$i]['about'])) {
                    $pieces[$i]['about'] = $about;
                }
                if (empty($pieces[$i]['keywords'])) {
                    $pieces[$i]['keywords'] = $keywords;
                }
                break;
            }
        }
        return $pieces;
    }

    /**
     * Get site logo URL
     */
    private function getSiteLogo(): string {
        // Try custom logo first
        $customLogoId = get_theme_mod('custom_logo');
        if ($customLogoId) {
            $logo = wp_get_attachment_image_url($customLogoId, 'full');
            if ($logo) {
                return $logo;
            }
        }
        
        // Try site icon
        $siteIcon = get_site_icon_url();
        if ($siteIcon) {
            return $siteIcon;
        }
        
        return '';
    }
    
    /**
     * Get clean excerpt for a post
     */
    private function getCleanExcerpt(int $postId): string {
        $post = get_post($postId);
        
        if ($post->post_excerpt) {
            return wp_strip_all_tags($post->post_excerpt);
        }
        
        // Generate from content
        $content = wp_strip_all_tags($post->post_content);
        $content = preg_replace('/\s+/', ' ', $content); // Normalize whitespace
        
        if (mb_strlen($content) > 200) {
            $content = mb_substr($content, 0, 200) . '...';
        }
        
        return $content;
    }
}
