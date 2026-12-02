<?php
/**
 * ShortcodeRenderer - Renders AI Share buttons
 */

namespace AiShare\Core;

if (!defined('ABSPATH')) {
    exit;
}

class ShortcodeRenderer {
    
    private static array $defaults = [
        'platforms' => '',
        'style' => '',
        'size' => '',
        'custom_prompt' => '',
        'url' => '',
        'show_labels' => '',
        'class' => '',
        'social_proof' => '',
        'scroll_reveal' => '',
        'mobile_sticky' => '',
        'contextual' => '',
    ];
    
    public static function render($atts = []): string {
        $atts = shortcode_atts(self::$defaults, $atts, 'ai_share');
        
        $config = ConfigManager::getInstance();
        $pm = new PlatformManager($config);
        $settings = $config->getAllSettings();
        
        // Get platforms
        $platforms = !empty($atts['platforms']) 
            ? $pm->getEnabledPlatforms(array_map('trim', explode(',', $atts['platforms'])))
            : $pm->getEnabledPlatforms();
        
        if (empty($platforms)) {
            return '<!-- AI Share: No platforms enabled -->';
        }
        
        // Guarantee assets load wherever buttons render (widgets, templates,
        // page builders), even if the head-time check didn't catch this page.
        if (function_exists('ai_share_enqueue_public_assets')) {
            ai_share_enqueue_public_assets();
        }
        
        // Settings with shortcode overrides
        // Shortcode attributes come from post authors without unfiltered_html,
        // so every value that reaches markup is whitelisted or escaped.
        $style = sanitize_key($atts['style'] ?: $settings['default_style']);
        if (!isset(self::getAvailableStyles()[$style])) {
            $style = 'horizontal';
        }
        $size = sanitize_key($atts['size'] ?: $settings['default_size']);
        if (!isset(self::getAvailableSizes()[$size])) {
            $size = 'medium';
        }
        $showLabels = $atts['show_labels'] !== '' ? filter_var($atts['show_labels'], FILTER_VALIDATE_BOOLEAN) : $settings['show_labels'];
        $openNew = $settings['open_in_new_window'];
        $socialProof = $atts['social_proof'] !== '' ? filter_var($atts['social_proof'], FILTER_VALIDATE_BOOLEAN) : $settings['social_proof_enabled'];
        $scrollReveal = $atts['scroll_reveal'] !== '' ? filter_var($atts['scroll_reveal'], FILTER_VALIDATE_BOOLEAN) : $settings['scroll_reveal_enabled'];
        $mobileSticky = $atts['mobile_sticky'] !== '' ? filter_var($atts['mobile_sticky'], FILTER_VALIDATE_BOOLEAN) : $settings['mobile_sticky_enabled'];
        $contextual = $atts['contextual'] !== '' ? filter_var($atts['contextual'], FILTER_VALIDATE_BOOLEAN) : $settings['contextual_labels_enabled'];
        
        // URL
        $shareUrl = $atts['url'] !== '' ? esc_url_raw($atts['url'], ['http', 'https']) : '';
        if ($shareUrl === '') {
            $shareUrl = get_permalink() ?: home_url();
        }
        $postId = get_the_ID();
        
        // Classes
        $classes = ['ai-share-container', "ai-share-style-{$style}", "ai-share-size-{$size}"];
        if ($scrollReveal) $classes[] = 'ai-share-scroll-reveal';
        if ($mobileSticky) $classes[] = 'ai-share-mobile-sticky';
        if ($atts['class']) {
            foreach (preg_split('/\s+/', (string) $atts['class']) as $extra) {
                $extra = sanitize_html_class($extra);
                if ($extra !== '') {
                    $classes[] = $extra;
                }
            }
        }
        
        $dataAttrs = $scrollReveal ? ' data-scroll-percent="' . esc_attr((string) absint($settings['scroll_reveal_percent'])) . '"' : '';
        
        $html = '<div class="' . esc_attr(implode(' ', $classes)) . '"' . $dataAttrs . '>';
        
        // Label
        if ($showLabels) {
            $label = $contextual && $postId ? $config->getContextualLabel($postId) : $settings['share_label_text'];
            $html .= '<span class="ai-share-label">' . esc_html($label) . '</span>';
        }
        
        // Buttons
        $html .= '<div class="ai-share-buttons">';
        
        foreach ($platforms as $key => $platform) {
            $url = $pm->buildShareUrl($key, $shareUrl, $atts['custom_prompt'], $postId);
            if (!$url) continue;
            
            $target = $openNew ? ' target="_blank" rel="noopener noreferrer"' : '';
            $color = $pm->getPlatformColor($platform);
            $trackAttrs = ' data-platform="' . esc_attr($key) . '" data-url="' . esc_attr($shareUrl) . '" data-post-id="' . esc_attr($postId) . '"';
            $gtmAttrs = $settings['gtm_enabled'] ? ' data-gtm-category="ai-share" data-gtm-action="click" data-gtm-label="' . esc_attr($key) . '"' : '';
            
            $html .= sprintf(
                '<a href="%s" class="ai-share-button ai-share-%s" title="%s" style="background-color:%s;border-color:%s"%s%s%s><span class="ai-share-text">%s</span></a>',
                esc_url($url),
                esc_attr($key),
                esc_attr('Analyze with ' . $platform['name']),
                esc_attr($color),
                esc_attr($color),
                $target,
                $trackAttrs,
                $gtmAttrs,
                esc_html($platform['name'])
            );
        }
        
        $html .= '</div>';
        
        // Social proof
        if ($socialProof && $postId) {
            $analytics = Analytics::getInstance();
            $clicks = $analytics->getPostClickCount($postId);
            $minClicks = $settings['social_proof_min_clicks'];
            
            if ($clicks >= $minClicks) {
                $text = str_replace('{count}', number_format($clicks), $settings['social_proof_text']);
                $html .= '<div class="ai-share-social-proof">' . esc_html($text) . '</div>';
            }
        }
        
        $html .= '</div>';
        
        return $html;
    }
    
    public static function getAvailableStyles(): array {
        return ['horizontal' => 'Horizontal', 'vertical' => 'Vertical', 'grid' => 'Grid'];
    }
    
    public static function getAvailableSizes(): array {
        return ['small' => 'Small', 'medium' => 'Medium', 'large' => 'Large'];
    }
}
