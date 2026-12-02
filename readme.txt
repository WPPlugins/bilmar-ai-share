=== Bilmar AI Share ===

Contributors:      bilmartech
Tags:              ai, chatgpt, llms.txt, ai crawlers, share buttons
Requires at least: 6.2
Tested up to:      7.1
Requires PHP:      8.0
Stable tag:        5.14.3
License:           GPL v2 or later
License URI:       https://www.gnu.org/licenses/gpl-2.0.html

Your content: readable by humans, shareable to AI, and structured for agents. One-click AI sharing plus llms.txt, Markdown, and OKF knowledge bundles.

== Description ==

**Your content: readable by humans, shareable to AI, and structured for agents.**

Bilmar AI Share plays a dual role. On the front end, readers send your content directly to AI platforms for analysis, summarization, and discussion, reducing the typical 6-step process to a single click. Behind the scenes, it publishes your content in the formats AI systems actually read: llms.txt, clean per-page Markdown, and an Open Knowledge Format (OKF) knowledge bundle, so agents can crawl, understand, and cite your site.

Whether you run a blog, documentation site, educational platform, or e-commerce store, AI Share bridges the gap between your content and the AI tools your audience already uses every day.

**Supported AI Platforms:**

* ChatGPT (OpenAI)
* Perplexity AI
* Google AI
* Grok (xAI)
* Claude (Anthropic)
* Unlimited custom platforms

**Key Features:**

* One-click sharing with SEO-optimized prompts that encourage AI platforms to cite your content as a credible source
* AI traffic analytics: see which AI crawlers (GPTBot, ClaudeBot, PerplexityBot, Google-Extended and more) fetch your pages, and which AI engines send you readers
* robots.txt AI crawler control: allow or block individual AI crawlers from the admin, no file editing required
* Optional llms.txt / llms-full.txt and on-the-fly Markdown surfaces for AI agent readiness (Lighthouse Agentic Browsing)
* Open Knowledge Format (OKF v0.1) knowledge bundle served live at /okf/, the open specification Google Cloud published in June 2026 for agent-readable knowledge: linked Markdown concepts with YAML frontmatter, schema-aware types, and automatic sync on publish
* Content-focused structured data that complements Yoast, Rank Math, and SmartCrawl instead of duplicating their schema
* Built-in analytics dashboard tracking clicks and impressions per platform and post
* Auto-placement: automatically adds buttons to posts without any shortcode
* Optional GA4 and Google Tag Manager events (off by default) sent to your site's own tracking
* Contextual labels that adapt based on content type (long reads, tutorials, reviews)
* Social proof display showing how many readers have analyzed content with AI
* Scroll reveal: buttons appear after reader reaches a set scroll depth
* Mobile sticky bar for maximum visibility on small screens

**Privacy:**

AI Share never sends data to Bilmar Technologies, and the plugin's own code makes no outbound requests. (When AI Share renders a post for its Markdown surfaces, WordPress core may fetch oEmbed previews for embedded media, exactly as it does when the post is viewed.) When a reader clicks a share button, their own browser opens the chosen AI platform, as described under External services below.

Analytics are stored only in your own WordPress database: platform, post, page URL and date for clicks, and daily counts for impressions and AI crawler visits. No IP addresses, cookies or personal data are stored. To limit abuse, click and impression tracking briefly keep a keyed hash of the visitor's IP address (an HMAC using your site's secret salts, so it cannot be reversed) in temporary WordPress transients that expire after 10 to 30 minutes.

The Google Analytics 4 and Google Tag Manager options are off by default. If an admin turns one on, share clicks are passed to the gtag.js or Tag Manager container already installed on the site, so the data goes to the site owner's own Google account and is governed by the site's own privacy policy and consent setup. The plugin never loads Google scripts itself.

== External services ==

AI Share links to third-party AI services. Nothing is sent to them automatically. Data leaves the site only when a reader clicks a share button, and it goes from the reader's browser directly to the service they chose.

What is sent: the page URL and the share prompt (your platform prompt, plus optional site name, author and topic context) as part of the link. No personal data about the reader is added by the plugin. The service may also receive standard browser information, such as IP address and user agent, under its own policies.

* **ChatGPT** (OpenAI), chatgpt.com. [Terms of use](https://openai.com/policies/terms-of-use/), [Privacy policy](https://openai.com/policies/privacy-policy/)
* **Claude** (Anthropic), claude.ai. [Consumer terms](https://www.anthropic.com/legal/consumer-terms), [Privacy policy](https://www.anthropic.com/legal/privacy)
* **Perplexity** (Perplexity AI), perplexity.ai. [Terms of service](https://www.perplexity.ai/hub/legal/terms-of-service), [Privacy policy](https://www.perplexity.ai/hub/legal/privacy-policy)
* **Google AI Mode** (Google), google.com. [Terms of service](https://policies.google.com/terms), [Privacy policy](https://policies.google.com/privacy)
* **Grok** (xAI, via X), x.com. [Terms of service](https://x.com/en/tos), [Privacy policy](https://x.com/en/privacy)
* **Custom platforms** you add send the same data to the URL you configure. Review that service's terms before enabling it.

== Third-party libraries ==

* **Chart.js 4.4.1** (MIT License), bundled unmodified at the top of `assets/js/ai-share-admin.js` (license in `assets/js/chartjs-LICENSE.md`) and used only on the plugin's Analytics admin screen. Source: https://github.com/chartjs/Chart.js

== Installation ==

1. Upload the `bilmar-ai-share` folder to `/wp-content/plugins/`
2. Activate the plugin through the **Plugins** menu in WordPress
3. Go to **Bilmar AI Share** in the left admin menu to configure your settings
4. Add buttons using the `[ai_share]` shortcode or enable **Auto-Placement** to add buttons site-wide automatically

== Frequently Asked Questions ==

= Does this plugin send my content to third-party servers? =

No. The plugin's own code makes no outbound requests. A share button is a link: when a reader clicks it, their browser opens the AI platform with your page URL and prompt. See External services for details.

= What shortcode attributes are available? =

Use `[ai_share]` for defaults, or customize with attributes:

`[ai_share platforms="chatgpt,perplexity" style="vertical" size="large"]`

Available attributes:

* `platforms`: chatgpt, perplexity, google_ai, grok, claude (comma-separated)
* `style`: horizontal, vertical, grid
* `size`: small, medium, large
* `custom_prompt`: override the AI prompt for this instance
* `url`: share a different http(s) URL instead of the current page
* `class`: extra CSS classes for the container
* `show_labels`: true/false
* `contextual`: true/false, contextual label text
* `social_proof`: true/false
* `scroll_reveal`: true/false
* `mobile_sticky`: true/false

= Does it work with page builders? =

Yes. The `[ai_share]` shortcode works with any page builder that supports WordPress shortcodes, including Elementor, Divi, Beaver Builder, and Avada. Auto-Placement works site-wide without any shortcode.

= Can I add my own AI platforms? =

Yes. Go to **AI Share > Platforms** in your admin menu and use the Add Custom Platform form. You can define the platform name, URL pattern, default prompt, and brand color.

= Will this slow down my site? =

No. Front-end assets load only on pages that render buttons, the script has no jQuery dependency and loads in the footer, and analytics tracking uses `navigator.sendBeacon()`, which never blocks the page.

= How long is analytics data retained? =

By default, 90 days. You can adjust the retention period (30–365 days) under **AI Share > Analytics**. A daily cron job automatically cleans up old records.

= What is the OKF knowledge bundle? =

Open Knowledge Format (OKF) is an open, vendor-neutral specification published by Google Cloud on June 12, 2026 (v0.1, [announcement](https://cloud.google.com/blog/products/data-analytics/how-the-open-knowledge-format-can-improve-data-sharing), spec at github.com/GoogleCloudPlatform/knowledge-catalog) for representing website knowledge as a bundle of Markdown files with YAML frontmatter, designed for AI agents. When enabled, AI Share serves a live bundle at /okf/ built from your published posts and pages: an index of concepts, per-concept files with type, description, tags and timestamps, rewritten internal links, and a change log. It stays in sync automatically as you publish and is served noindex with canonical links back to your HTML pages. Password-protected posts are never included.

= Do llms.txt, Markdown, and OKF duplicate my content for search engines? =

No. Every agent surface is served with an X-Robots-Tag: noindex header. Per-post Markdown files and OKF concept files also send a canonical Link header pointing at the original HTML page. When a surface is turned off, its URL returns a normal 404.

= Does it respect membership and paywall plugins? =

Yes. Markdown, llms.txt, and OKF content is rendered the way an anonymous visitor would see it, never as the logged-in user who happened to trigger it. Summaries are built from that same public rendering, not from raw post content. Drafts, private posts, and password-protected posts are never included.

Rendered files are cached for up to one hour (filter: `ai_share_surface_cache_ttl`). If you change a post's access rules without editing the post, saving the post refreshes it immediately, or run `do_action( 'ai_share_purge_caches' );` to rebuild everything. Updating the plugin also clears all caches.

Posts too short to produce clean Markdown get no automatic summary in llms.txt and OKF; add a manual excerpt if you want one.

= Can visitors or bots inflate the click counts? =

Tracking accepts only enabled platforms and published, non-protected posts. Clicks count once per visitor, platform and post every 10 minutes, capped at roughly 30 per visitor per minute; impressions count once per visitor and post every 30 minutes. These limits are per IP address, so someone with many IP addresses can still add counts, and analytics should be treated as directional. AI crawler statistics rely on the user agent and referrer the visitor sends. Requests served entirely from a full-page cache are not counted.

== Screenshots ==

1. Frontend share buttons displayed after post content
2. Admin dashboard showing click and impression analytics
3. Platform settings with custom prompt configuration
4. Auto-placement settings
5. AI Traffic dashboard showing AI crawler visits and AI referrals
6. AI crawler tracking and robots.txt crawler controls
7. Engagement settings: contextual labels and social proof

== Changelog ==

= 5.14.3 =
* Changed: The admin sidebar menu now reads "AI Share" so the label fits on one line. The plugin name, settings and page titles are unchanged

= 5.14.2 =
* Changed: Google Analytics 4 and Google Tag Manager events are now opt-in and off by default on new installs (existing saved settings are kept). The Tag Manager data layer push now follows its setting too
* Fix: Upgrading from a very old version with a legacy impressions table now keeps historical impression totals, and tables already affected are repaired on activation

= 5.14.1 =
* Changed: The plugin is now named Bilmar AI Share (slug and text domain `bilmar-ai-share`), following WordPress.org review
* Removed: The Custom CSS setting. Add button styles in your theme's Additional CSS (Appearance, Customize) instead; the CSS classes are listed under Help, Quick Reference
* Changed: Admin scripts and the menu icon style now load as enqueued files instead of inline script and style blocks, and the date range menus no longer use inline event handlers
* Changed: Structured data is printed with WordPress's script-tag helper
* Fix: Deleting an old "ai-share" copy of the plugin after switching to Bilmar AI Share no longer causes a critical error or removes the shared settings and analytics

= 5.14.0 =
* Security: Every analytics database query now runs through $wpdb->prepare(), including table names
* Security: All request input is unslashed and sanitized where it is read; settings saves verify the nonce in each save routine
* Changed: Minimum WordPress version is now 6.2
* Changed: Translations load automatically from WordPress.org; the manual text domain loader was removed

= 5.13.9 =
* Updated: Admin screen copy rewritten in plain language; removed internal notes and jargon from the AI Crawlers screen, corrected overstated claims, and standardized spelling
* Updated: Help now explains that structured data is merged into Yoast, Rank Math, or SmartCrawl schema when one is active
* Changed: Media attachments are no longer offered as an Auto-Placement post type

= 5.13.8 =
* Fix: The Help page "Jump to" buttons now scroll to their sections (emoji in section names produced anchors the scroll script could not read), and land below the sticky navigation bar

= 5.13.7 =
* Updated: Help page rewritten for the current feature set, with new sections for llms.txt, Markdown, the OKF bundle, AI crawlers and AI traffic, tracking limits, membership-site behaviour, and chart troubleshooting; outdated and incorrect answers corrected
* Updated: Quick Reference lists every shortcode attribute, the AI agent addresses, and per-platform CSS classes
* Removed: Support contact section from the Help and Getting Started screens

= 5.13.6 =
* Fix: Chart.js is now bundled inside the admin script, so analytics charts no longer depend on a separate file that browser extensions, security rules or other admin scripts could block or intercept

= 5.13.5 =
* Fix: Analytics charts now load as a normally enqueued WordPress script, matching the page's protocol, so they work on HTTPS sites behind proxies or caching layers that report the site URL as http

= 5.13.4 =
* Fix: Analytics charts failed to load on hosts and security plugins that block web access to folders named "vendor". Chart.js now lives in assets/js/lib/chartjs/, and a clear message appears if the charts still cannot load

= 5.13.3 =
* Readme: Contributors set to the WordPress.org account bilmartech

= 5.13.2 =
* Security: Updating the plugin now purges every cached Markdown, OKF and llms file, so content cached by an earlier version (possibly while a member was logged in) cannot outlive the upgrade. Works with database transients and persistent object caches
* Security: Impression dedupe is keyed on the visitor and post only, so reordering the platform list no longer bypasses it
* Changed: Per-post Markdown and OKF caches last one hour instead of twelve, and a new ai_share_purge_caches action rebuilds everything on demand
* Fix: Agent caches no longer flush on every new comment
* Fix: Deactivation removes only AI Share's own rewrite rules
* Fix: Custom platform patterns that are not http(s) now get a clear error message
* Fix: Getting Started and Help list all five built-in platforms

= 5.13.1 =
* Security: Shortcode style and size values are whitelisted and every container class is escaped, closing a stored XSS that Author-level users could plant through shortcode attributes
* Security: Markdown, llms.txt, llms-full.txt and OKF content is always rendered as an anonymous visitor, so membership and paywall content can no longer reach logged-out visitors through cached agent surfaces; summaries now come from that public rendering instead of raw post content
* Security: Impressions are now limited per visitor; the same-origin check compares port as well as host; IP hashes use a keyed HMAC with the site's salts; negative post IDs are rejected
* Security: The dashboard analytics widget is shown only to administrators
* Fix: Custom platforms can be added again (the URL sanitizer was stripping the {prompt} and {url} placeholders)
* Fix: Shortcode scroll_reveal="true" now works when the site-wide setting is off
* Fix: The OKF index lists only concepts that can be served, concept IDs always match the /okf/ route, and unknown concepts return a real 404
* Fix: llms.txt, llms-full.txt and /okf/ return a real 404 when their feature is off, and their routes are removed when the plugin is deactivated
* Fix: Agent surfaces refresh when a post is permanently deleted or changes status
* Fix: llms.txt and llms-full.txt send X-Robots-Tag: noindex; all text surfaces send nosniff and show titles without HTML entities
* Fix: AI crawler hits on archives are no longer attributed to a post; AI referrals match exact hosts instead of substrings
* Fix: Dashboard "Top Platforms (30 days)" really covers 30 days, and admin date ranges use the site timezone
* Fix: Malformed settings submissions no longer crash the admin, deleted posts no longer trigger a PHP deprecation, and admin copy now reflects five built-in platforms and no prompt credit
* Fix: Table definitions are dbDelta-compatible so future schema upgrades apply
* Readme: Corrected the noindex, outbound-request and IP-hash statements; documented all shortcode attributes, membership-plugin behaviour and tracking limits

= 5.13.0 =
* Merged: Open Knowledge Format (OKF v0.1) bundle at /okf/ joins the 5.11.0 release line (Claude, chatgpt.com, conditional assets). Includes schema-aware concept types from Rank Math and Yoast, llms.txt cross-linking, and developer filters (ai_share_okf_frontmatter, ai_share_okf_type_map, ai_share_okf_query_args and more)
* Security: llms.txt, llms-full.txt, per-post .md, and the OKF bundle never expose password-protected posts
* Security: Click and impression tracking accept only enabled platforms and published, non-protected posts; off-site URLs are replaced with the post permalink
* Security: Click tracking counts one click per visitor, platform and post per 10 minutes, capped at 30 per minute, so social proof counts cannot be inflated by scripts. New filters: ai_share_client_ip, ai_share_click_dedupe_window, ai_share_click_rate_limit
* Security: JSON-LD output escapes < > & so a post title cannot break out of the script block
* Security: The table self-heal check runs only for administrators on admin screens, never for logged-out admin-ajax requests
* Hardening: Tracking requests are URL-encoded instead of multipart form data
* Fix: Per-post .md files now return HTTP 200 instead of 404
* Compliance: Chart.js is bundled with the plugin instead of loading from a CDN
* Compliance: All admin output is escaped; settings redirect uses wp_safe_redirect
* Readme: Added External services and Third-party libraries sections, corrected privacy notes, tested up to WordPress 7.1

= 5.11.0 =
* Added: Claude (Anthropic) as a built-in platform, enabled by default. Existing sites get it enabled once on upgrade; disabling it afterward is respected
* Changed: ChatGPT now opens on chatgpt.com in web-search mode (hints=search) so it fetches the shared URL, replacing the legacy chat.openai.com pattern. Sites with a customized ChatGPT URL pattern are left untouched
* Fixed: Custom CSS setting is now actually output on the front end (it was saved but never printed) and is sanitized as CSS rather than as text
* Fixed: Site name, author, and topics are entity-decoded before being placed in prompts, so titles containing & no longer reach the AI as &amp;
* Removed: "Shared via AI Share by Bilmar Technologies" attribution is no longer appended to visitors' prompts
* Changed: Front-end CSS and JS now load only on pages that render buttons (shortcode present or auto-placement eligible), with a fallback enqueue whenever buttons render anywhere. The readme's conditional-loading claim is now accurate
* Changed: Front-end script no longer depends on jQuery
* Improved: Impression tracking sends one request per button group instead of one per platform, cutting uncached admin-ajax hits per pageview by the number of enabled platforms
* Fixed: Impression counting uses a single atomic upsert (no more race on concurrent hits)
* Fixed: Dashboard and retention date math now uses the WordPress timezone consistently instead of mixing it with the database server's clock
* Fixed: Uninstall with "delete data" now removes the AI traffic table, migration flags, and all plugin transients
* Fixed: Excerpt truncation is multibyte-safe
* Fixed: CSV export neutralizes leading formula characters (spreadsheet injection)
* Improved: Per-post click counts used by social proof are cached briefly and invalidated on click
* Improved: Markdown generation suspends auto-placement during rendering instead of stripping the block afterward
* Added: AI Traffic tab now discloses that requests served by a full-page cache are not counted
* Cleanup: removed leftover promo description/FAQ constants; removed a redundant early rewrite flush on activation
* Updated: Tested up to WordPress 7.0; admin compatibility notes updated (Claude is supported; Gemini has no URL prefill)

= 5.10.3 =
* Fixed: The "Label Text" setting is now respected even when contextual labels are enabled. Previously, with contextual labels on, posts that did not match the long-read, tutorial, or review rules fell back to a hidden default ("Analyze with AI:") that no settings field could change, so the Label Text value was ignored. The Label Text field is now the base label in all cases, with the long/tutorial/review contextual labels layering on top only when their conditions match

= 5.10.2 =
* Fixed: Plugin updates no longer reset saved settings. The version-upgrade routine previously overwrote all settings with defaults on every version change, wiping customizations such as the share label text and contextual-label toggle. Default setup is now non-destructive — it backfills any newly added settings while preserving everything already configured, including custom platforms
* Note: Sites that updated to a prior 5.10.x build may need to re-enter customizations once; from this version forward settings persist across updates

= 5.10.1 =
* Improved: Per-post Markdown and llms-full.txt now run through a strict quality gate — posts whose content does not resolve to clean HTML (empty body, unresolved page-builder shortcodes such as Fusion/Elementor/WPBakery, or too little real text) are skipped entirely rather than served as broken output
* Added: HTML tables are now converted to proper Markdown tables in the .md and llms-full.txt surfaces
* Added: Gated <link rel="alternate" type="text/markdown"> discovery tag on singular views, printed only when the post passes the quality gate
* Fixed: The plugin's own AI Share button block is stripped from generated Markdown so it no longer pollutes the agent surfaces
* Improved: Converted Markdown is cached per-post (keyed by modified time) and shared between the discovery tag and the .md serve path

= 5.10.0 =
* Added: AI Traffic dashboard — tracks AI crawler hits (GPTBot, OAI-SearchBot, ChatGPT-User, ClaudeBot, Claude-User, PerplexityBot, Google-Extended, Applebot-Extended, Amazonbot, Bytespider, Meta-ExternalAgent and more) and AI referral visits (ChatGPT, Perplexity, Gemini, Claude, Copilot, Grok)
* Added: robots.txt AI Crawler Control — allow or block individual AI crawlers from the admin via WordPress's virtual robots.txt, with a warning when a physical robots.txt overrides it
* Added: Optional llms.txt and llms-full.txt generation for AI agent readiness, with honest in-admin guidance that these are forward-looking agent surfaces, not a ranking or citation booster
* Added: Optional on-the-fly Markdown for posts (append .md to any post URL), served with X-Robots-Tag: noindex and a canonical link to avoid duplicate content
* Changed: Schema injection is now content-focused. When Yoast SEO, Rank Math, or SmartCrawl is active, AI Share adds topic (about) data into the existing schema graph instead of emitting a second WebPage node; otherwise it outputs a clean self-contained @graph with linked @id references
* Removed: Plugin self-promotion in customer-page schema (FAQPage about the plugin, ShareAction/SoftwareApplication node, generator and ai-share-description meta tags). Structured data now describes the host site's content only — de-risks WordPress.org submission and improves entity clarity for AI crawlers
* Fixed: Click and impression tracking no longer silently fails on full-page-cached sites. Tracking endpoints accept a valid nonce or fall back to a same-origin check, so analytics stay accurate behind caching layers
* Improved: Analytics retention cleanup and clean-uninstall now cover the new AI traffic table

= 5.9.0 =
* Fixed: All PHP date() calls replaced with gmdate() / wp_date() for WordPress coding standards compliance
* Fixed: Inline JavaScript chart data moved to wp_localize_script() — eliminates inline script blocks
* Fixed: Unescaped AI_SHARE_VERSION constant now properly escaped with esc_html()
* Fixed: wp_redirect() now includes explicit 302 status code argument
* Fixed: CSV export uses nocache_headers() and wp_die() instead of raw header() and exit
* Fixed: Duplicate wp_dashboard_setup hook registration removed from constructor
* Fixed: Duplicate AJAX tracking handler registrations removed from AdminInterface
* Fixed: Custom CSS sanitization uses sanitize_textarea_field() instead of wp_strip_all_tags()
* Fixed: Stable tag in readme.txt updated to match plugin version


= 5.8.1 =
* Improved: Self-healing database check runs daily to ensure analytics tables are intact
* Improved: Version upgrade detection automatically runs activation routine on plugin updates
* Fixed: Settings cache cleared after every save to prevent stale option reads
* Enhanced: Brand context and citation instructions added to AI prompts for better source attribution

= 5.2.0 =
* Fixed: Database column naming consistency (impression_count)
* Fixed: Settings saving properly across all sections
* Enhanced: SEO-optimized default prompts for better AI engagement
* Added: Reset prompts to defaults functionality
* Improved: Error handling for analytics queries

= 5.1.0 =
* Added: Sidebar navigation admin interface
* Added: Analytics dashboard with click and impression tracking
* Added: Contextual labels based on content type
* Added: Social proof display
* Added: Scroll reveal and mobile sticky bar features
* Added: Auto-placement functionality
* Added: GTM and GA4 custom event integration

== Upgrade Notice ==

= 5.14.3 =
Shorter admin menu label. No settings or data changes.

= 5.14.2 =
New installs start with Google Analytics and Tag Manager events turned off. Existing sites keep their saved settings.

= 5.14.1 =
Renamed to Bilmar AI Share. The Custom CSS setting is removed, so move any button styles to your theme's Additional CSS before updating.

= 5.14.0 =
Plugin Check compliance and hardened database queries. Requires WordPress 6.2 or later.

= 5.13.9 =
Clearer admin wording. Includes all 5.13.x security fixes.

= 5.13.8 =
Fixes Help page navigation. Includes all 5.13.x security fixes.

= 5.13.7 =
Updated in-plugin Help. Includes all 5.13.x security fixes.

= 5.13.6 =
Fixes analytics charts not loading on some sites and browsers. Includes all 5.13.x security fixes.

= 5.13.5 =
Fixes analytics charts not loading on some HTTPS sites. Includes all 5.13.x security fixes.

= 5.13.4 =
Fixes analytics charts not loading on some hosts. Includes all 5.13.x security fixes.

= 5.13.3 =
Readme update only. Includes all 5.13.1 and 5.13.2 security fixes.

= 5.13.2 =
Security release. Includes the 5.13.1 fixes and clears all cached agent surfaces on update. Update promptly, especially on membership sites.

= 5.13.1 =
Security release. Fixes a stored XSS through shortcode attributes and prevents membership content from reaching logged-out visitors through Markdown, llms.txt and OKF. Update promptly.

= 5.13.0 =
Combines the OKF knowledge bundle with the Claude and chatgpt.com release, plus security and WordPress.org compliance fixes. Settings are preserved.

= 5.8.1 =
Recommended update. Improves settings reliability, database self-healing, and AI prompt quality. No breaking changes.
