<?php
/**
 * PlatformManager - Platform operations and URL building
 * Enhanced: Brand context injection for better AI citations
 */

namespace AiShare\Core;

if (!defined('ABSPATH')) {
    exit;
}

class PlatformManager {
    
    private ConfigManager $config;
    
    public function __construct(?ConfigManager $config = null) {
        $this->config = $config ?? ConfigManager::getInstance();
    }
    
    /**
     * Build share URL for a platform
     * Now includes brand context for better citations
     */
    public function buildShareUrl(string $platformKey, string $url, string $customPrompt = '', ?int $postId = null): string|false {
        $settings = $this->config->getAllSettings();
        $platforms = $settings['platforms'] ?? [];
        
        if (!isset($platforms[$platformKey])) {
            return false;
        }
        
        $platform = $platforms[$platformKey];
        $prompt = $this->getEffectivePrompt($platformKey, $platform, $customPrompt, $postId);
        
        // Replace {url} placeholder in prompt if present
        $prompt = str_replace('{url}', $url, $prompt);
        
        return str_replace(
            ['{prompt}', '{url}'],
            [urlencode($prompt), urlencode($url)],
            $platform['url_pattern']
        );
    }
    
    /**
     * Get effective prompt with priority:
     * 1. Shortcode custom_prompt
     * 2. Saved platform-specific prompt (from admin)
     * 3. Global override
     * 4. Platform default
     * 
     * Then enhance with brand context if enabled
     */
    private function getEffectivePrompt(string $key, array $platform, string $custom, ?int $postId = null): string {
        // 1. Shortcode custom prompt takes highest priority
        if (!empty($custom)) {
            $basePrompt = trim($custom);
        }
        // 2. Check for saved platform-specific prompt
        elseif (!empty($saved = $this->config->getSetting('platform_prompts', [])) && !empty($saved[$key])) {
            $basePrompt = trim($saved[$key]);
        }
        // 3. Check for global override
        elseif (!empty($global = $this->config->getSetting('global_prompt_override', ''))) {
            $basePrompt = trim($global);
        }
        // 4. Use platform default
        else {
            $basePrompt = trim($platform['default_prompt'] ?? 'Summarize this content:');
        }
        
        // Enhance with brand context if enabled
        if ($this->config->getSetting('brand_context_enabled', true)) {
            $basePrompt = $this->addBrandContext($basePrompt, $postId);
        }
        
        return $basePrompt;
    }
    
    /**
     * Add brand context to prompt for better AI citations
     * Context goes at END so main prompt comes first
     */
    private function addBrandContext(string $prompt, ?int $postId = null): string {
        $context = ContentContext::getInstance();
        
        // Build context block and citation
        $contextBlock = $context->buildPromptContext($postId);
        $citationInstruction = $context->buildCitationInstruction();
        
        // Main prompt first, then citation request, then context at the end
        return $prompt . " " . $citationInstruction . " " . $contextBlock;
    }
    
    /**
     * Get all available platforms
     */
    public function getAvailablePlatforms(): array {
        return $this->config->getAllSettings()['platforms'] ?? [];
    }
    
    /**
     * Get enabled platforms, optionally filtered
     */
    public function getEnabledPlatforms(array $filter = []): array {
        $enabled = $this->config->getEnabledPlatforms();
        
        if (!empty($filter)) {
            return array_intersect_key($enabled, array_flip($filter));
        }
        
        return $enabled;
    }
    
    /**
     * Sanitize a custom platform URL pattern without destroying its
     * {prompt} and {url} placeholders (esc_url_raw() strips braces).
     * Only http and https patterns are accepted; anything else returns ''.
     */
    public static function sanitizeUrlPattern(string $pattern): string {
        $tokens  = ['{prompt}' => 'AISHAREPROMPTTOKEN', '{url}' => 'AISHAREURLTOKEN'];
        $masked  = str_replace(array_keys($tokens), array_values($tokens), trim($pattern));
        $clean   = esc_url_raw($masked, ['http', 'https']);
        if ($clean === '') {
            return '';
        }
        return str_replace(array_values($tokens), array_keys($tokens), $clean);
    }
    
    /**
     * Validate platform configuration
     */
    public function validatePlatformConfig(array $config): array {
        $errors = [];
        
        if (empty($config['name'])) {
            $errors[] = 'Name is required.';
        }
        
        if (empty($config['url_pattern'])) {
            $errors[] = 'URL pattern is required.';
        } elseif (strpos($config['url_pattern'], '{url}') === false || strpos($config['url_pattern'], '{prompt}') === false) {
            $errors[] = 'URL pattern must contain {url} and {prompt} placeholders.';
        }
        
        if (empty($config['default_prompt'])) {
            $errors[] = 'Default prompt is required.';
        }
        
        return ['valid' => empty($errors), 'errors' => $errors];
    }
    
    /**
     * Get platform color
     */
    public function getPlatformColor(array $platform): string {
        return $platform['color'] ?? '#6b7280';
    }
}
