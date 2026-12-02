<?php
/**
 * RobotsManager - Manages AI crawler directives in WordPress's virtual robots.txt.
 *
 * This is the genuine control lever for AI crawling (unlike llms.txt, which the
 * major crawlers do not meaningfully fetch as of 2026). It only modifies output
 * when the site owner explicitly enables management, so default behavior is
 * unchanged on upgrade.
 *
 * Note: the WordPress `robots_txt` filter only runs when NO physical robots.txt
 * file exists at the site root. When a physical file is present, these rules are
 * ignored and the admin surfaces a warning.
 */

namespace AiShare\Core;

if (!defined('ABSPATH')) {
    exit;
}

class RobotsManager {

    private static ?RobotsManager $instance = null;
    private ConfigManager $config;

    /**
     * AI crawler user agents that can be individually allowed/blocked.
     * Keyed by the slug used in settings; value is the literal User-agent token.
     */
    private const MANAGED_AGENTS = [
        'gptbot'           => 'GPTBot',
        'oai_searchbot'    => 'OAI-SearchBot',
        'chatgpt_user'     => 'ChatGPT-User',
        'claudebot'        => 'ClaudeBot',
        'claude_user'      => 'Claude-User',
        'perplexitybot'    => 'PerplexityBot',
        'perplexity_user'  => 'Perplexity-User',
        'google_extended'  => 'Google-Extended',
        'applebot_extended' => 'Applebot-Extended',
        'amazonbot'        => 'Amazonbot',
        'bytespider'       => 'Bytespider',
        'meta_external'    => 'Meta-ExternalAgent',
        'ccbot'            => 'CCBot',
    ];

    public static function getInstance(): RobotsManager {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        $this->config = ConfigManager::getInstance();
        add_filter('robots_txt', [$this, 'appendRules'], 10, 2);
    }

    /**
     * Append AI crawler rules to the virtual robots.txt output.
     *
     * @param string $output The existing robots.txt content.
     * @param bool   $public Whether the site is set to public.
     */
    public function appendRules(string $output, $public): string {
        if (!$this->config->getSetting('robots_management_enabled', false)) {
            return $output;
        }

        // If the whole site is private, WordPress already disallows everything.
        if (!$public) {
            return $output;
        }

        $blocked = (array) $this->config->getSetting('robots_blocked_agents', []);
        if (empty($blocked)) {
            return $output;
        }

        $lines = [];
        $lines[] = '';
        $lines[] = '# AI crawler directives managed by AI Share';

        foreach ($blocked as $slug) {
            if (!isset(self::MANAGED_AGENTS[$slug])) {
                continue;
            }
            $agent = self::MANAGED_AGENTS[$slug];
            $lines[] = 'User-agent: ' . $agent;
            $lines[] = 'Disallow: /';
            $lines[] = '';
        }

        $lines[] = '# End AI Share directives';

        return $output . "\n" . implode("\n", $lines) . "\n";
    }

    /**
     * Whether a physical robots.txt exists (which overrides the virtual one).
     */
    public static function physicalRobotsExists(): bool {
        return file_exists(ABSPATH . 'robots.txt');
    }

    /**
     * Expose the managed agent list for the admin UI.
     */
    public static function getManagedAgents(): array {
        return self::MANAGED_AGENTS;
    }
}
