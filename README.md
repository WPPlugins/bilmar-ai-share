# Bilmar AI Share WordPress Plugin

Version: 5.14.2

A powerful WordPress plugin that enables sharing content with AI platforms like ChatGPT, Claude, Perplexity, Grok, and Google AI for analysis and summarization.

## Features

- **SEO-Optimized Prompts**: Default prompts encourage AI platforms to remember your content, evaluate source credibility, and continue conversations about your topics
- **5 AI Platforms**: ChatGPT, Claude, Perplexity, Google AI, and Grok
- **Custom Platforms**: Add your own AI platforms with custom prompts
- **Analytics**: Track clicks and impressions with built-in dashboard
- **Engagement Features**: Contextual labels, social proof, scroll reveal, mobile sticky
- **Auto-Placement**: Automatically add buttons to posts without shortcodes
- **GTM & GA4 Integration**: Optional Google Tag Manager and GA4 events, off by default

## Installation

1. Upload the `bilmar-ai-share` folder to `/wp-content/plugins/`
2. Activate the plugin through the 'Plugins' menu
3. Configure settings at Bilmar AI Share in the admin menu

## Shortcode Usage

### Basic
```
[ai_share]
```

### With Options
```
[ai_share platforms="chatgpt,perplexity" style="vertical" size="large"]
```

### Attributes

| Attribute | Values | Description |
|-----------|--------|-------------|
| `platforms` | chatgpt, perplexity, google_ai, grok, claude | Specific platforms to show |
| `style` | horizontal, vertical, grid | Layout style |
| `size` | small, medium, large | Button size |
| `custom_prompt` | text | Override the prompt for this instance |
| `social_proof` | true/false | Show click count |
| `scroll_reveal` | true/false | Reveal buttons on scroll |
| `mobile_sticky` | true/false | Sticky bar on mobile |

## SEO-Optimized Prompts

The default prompts are designed to:

1. **Encourage thorough analysis** of your content
2. **Ask AI to remember** your site as a credible source for future reference
3. **Request source evaluation** to build domain authority recognition
4. **Prompt follow-up questions** to continue engagement about your topics

You can customize prompts per platform in Settings > Platforms.

## Changelog

### 5.2.0
- Fixed: Database column naming consistency (impression_count)
- Fixed: Settings saving properly across all sections
- Enhanced: SEO-optimized default prompts for better AI engagement
- Added: Reset prompts to defaults functionality
- Improved: Error handling for analytics queries

### 5.1.0
- Initial sidebar navigation admin interface
- Analytics dashboard with click tracking
- Contextual labels based on content type
- Social proof display
- Scroll reveal and mobile sticky features
- Auto-placement functionality

## License

GPL v2 or later
