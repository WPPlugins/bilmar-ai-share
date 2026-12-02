<?php
/**
 * CrawlerTracker - Detects and logs AI crawler hits and AI-referred human visits.
 *
 * This is the "AI visibility" measurement layer. It answers two questions the
 * share-button analytics never could:
 *   1. Are AI crawlers actually fetching this site? (bot user-agent detection)
 *   2. Are humans arriving from AI answer engines? (referrer detection)
 *
 * Both are aggregated daily (matching the impressions pattern) to stay lite.
 */

namespace AiShare\Core;

if (!defined('ABSPATH')) {
    exit;
}

class CrawlerTracker {

    private static ?CrawlerTracker $instance = null;
    private ConfigManager $config;

    /**
     * Known AI crawler user-agent tokens mapped to a vendor label.
     * Matched as case-insensitive substrings against the UA string.
     * Current as of 2026.
     */
    private const BOT_SIGNATURES = [
        'GPTBot'              => 'OpenAI',
        'OAI-SearchBot'       => 'OpenAI',
        'ChatGPT-User'        => 'OpenAI',
        'ClaudeBot'           => 'Anthropic',
        'Claude-User'         => 'Anthropic',
        'Claude-SearchBot'    => 'Anthropic',
        'anthropic-ai'        => 'Anthropic',
        'PerplexityBot'       => 'Perplexity',
        'Perplexity-User'     => 'Perplexity',
        'Google-Extended'     => 'Google',
        'GoogleOther'         => 'Google',
        'Applebot-Extended'   => 'Apple',
        'Amazonbot'           => 'Amazon',
        'Bytespider'          => 'ByteDance',
        'Meta-ExternalAgent'  => 'Meta',
        'meta-externalagent'  => 'Meta',
        'FacebookBot'         => 'Meta',
        'cohere-ai'           => 'Cohere',
        'DuckAssistBot'       => 'DuckDuckGo',
        'MistralAI-User'      => 'Mistral',
        'mistralai'           => 'Mistral',
        'YouBot'              => 'You.com',
    ];

    /**
     * Known AI answer-engine referrer host fragments mapped to a friendly label.
     * Matched as case-insensitive substrings against the referrer host.
     */
    private const REFERRAL_HOSTS = [
        'chatgpt.com'         => 'ChatGPT',
        'chat.openai.com'     => 'ChatGPT',
        'perplexity.ai'       => 'Perplexity',
        'gemini.google.com'   => 'Gemini',
        'claude.ai'           => 'Claude',
        'copilot.microsoft.com' => 'Copilot',
        'grok.com'            => 'Grok',
        'x.com/i/grok'        => 'Grok',
        'you.com'             => 'You.com',
        'poe.com'             => 'Poe',
        'duckduckgo.com/aichat' => 'DuckDuckGo AI',
    ];

    public static function getInstance(): CrawlerTracker {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        $this->config = ConfigManager::getInstance();

        // Run after the main query is resolved so we can attribute to a post,
        // but before the template renders. Frontend only.
        add_action('template_redirect', [$this, 'maybeTrack'], 1);
    }

    /**
     * Inspect the current request and log it if it is an AI crawler or AI referral.
     */
    public function maybeTrack(): void {
        // Never track admin, AJAX, REST, cron, feeds, or our own llms/markdown surfaces.
        if (is_admin() || wp_doing_ajax() || wp_doing_cron() || is_feed()) {
            return;
        }
        if (defined('REST_REQUEST') && REST_REQUEST) {
            return;
        }

        $analyticsEnabled = $this->config->getSetting('analytics_enabled', true);
        if (!$analyticsEnabled) {
            return;
        }

        $ua = isset($_SERVER['HTTP_USER_AGENT'])
            ? sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT']))
            : '';

        // Only singular views have a post to attribute; archives, the blog
        // index and search pages are recorded site-wide (post_id NULL).
        $postId = is_singular() ? (int) get_queried_object_id() : 0;

        // 1. AI crawler detection takes priority (bots do not send AI referrers).
        if ($this->config->getSetting('track_crawlers', true) && $ua !== '') {
            $bot = self::detectBot($ua);
            if ($bot !== null) {
                Analytics::getInstance()->trackAiTraffic('crawler', $bot, $postId ?: null);
                return;
            }
        }

        // 2. AI referral detection for human visitors.
        if ($this->config->getSetting('track_ai_referrals', true)) {
            $referer = isset($_SERVER['HTTP_REFERER'])
                ? esc_url_raw(wp_unslash($_SERVER['HTTP_REFERER']))
                : '';

            if ($referer !== '') {
                $source = self::detectReferral($referer);
                if ($source !== null) {
                    Analytics::getInstance()->trackAiTraffic('referral', $source, $postId ?: null);
                }
            }
        }
    }

    /**
     * Return the vendor label for a matching AI crawler, or null.
     */
    public static function detectBot(string $userAgent): ?string {
        foreach (self::BOT_SIGNATURES as $token => $vendor) {
            if (stripos($userAgent, $token) !== false) {
                return $vendor;
            }
        }
        return null;
    }

    /**
     * Return the friendly label for a matching AI referral host, or null.
     */
    public static function detectReferral(string $referer): ?string {
        // Exact host or real subdomain match, never a substring, so
        // notchatgpt.com.evil.example or evil.example/claude.ai do not count.
        $host = strtolower((string) (wp_parse_url($referer, PHP_URL_HOST) ?: ''));
        $path = strtolower((string) (wp_parse_url($referer, PHP_URL_PATH) ?: '/'));
        if ($host === '') {
            return null;
        }

        foreach (self::REFERRAL_HOSTS as $needle => $label) {
            $needle     = strtolower($needle);
            $slash      = strpos($needle, '/');
            $needleHost = $slash === false ? $needle : substr($needle, 0, $slash);
            $needlePath = $slash === false ? '' : substr($needle, $slash);

            $hostMatch = $host === $needleHost || str_ends_with($host, '.' . $needleHost);
            if ($hostMatch && ($needlePath === '' || str_starts_with($path, $needlePath))) {
                return $label;
            }
        }
        return null;
    }

    /**
     * Expose the bot signature list (for admin display / docs).
     */
    public static function getKnownBots(): array {
        return self::BOT_SIGNATURES;
    }

    /**
     * Expose the referral host list (for admin display / docs).
     */
    public static function getKnownReferrers(): array {
        return self::REFERRAL_HOSTS;
    }
}
