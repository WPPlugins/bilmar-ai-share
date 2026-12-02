/**
 * AI Share Frontend JavaScript
 * Click tracking, batched impressions, scroll reveal, GA4/GTM.
 * Dependency-free (no jQuery).
 */

(function () {
    'use strict';

    var config = window.aiShareConfig || {};

    function ready(fn) {
        if (document.readyState !== 'loading') {
            fn();
        } else {
            document.addEventListener('DOMContentLoaded', fn);
        }
    }

    ready(function () {
        initClickTracking();
        initImpressionTracking();
        initScrollReveal();
        initMobileSticky();
    });

    /**
     * Send tracking data without blocking navigation.
     */
    function send(data) {
        if (!config.ajaxUrl) {
            return;
        }
        // URL-encoded, not multipart: keeps tracking off PHP's upload parser.
        var body = new URLSearchParams();
        Object.keys(data).forEach(function (k) {
            body.append(k, data[k] == null ? '' : data[k]);
        });
        if (navigator.sendBeacon) {
            navigator.sendBeacon(config.ajaxUrl, body);
            return;
        }
        try {
            var xhr = new XMLHttpRequest();
            xhr.open('POST', config.ajaxUrl, true);
            xhr.timeout = 3000;
            xhr.send(body);
        } catch (e) { /* fire and forget */ }
    }

    /**
     * Track button clicks (delegated, so late-rendered buttons work).
     */
    function initClickTracking() {
        document.addEventListener('click', function (e) {
            var btn = e.target.closest ? e.target.closest('.ai-share-button') : null;
            if (!btn) {
                return;
            }

            var platform = btn.getAttribute('data-platform');
            var url = btn.getAttribute('data-url');
            var postId = btn.getAttribute('data-post-id');

            btn.classList.add('loading');
            setTimeout(function () { btn.classList.remove('loading'); }, 1000);

            send({
                action: 'ai_share_track_click',
                nonce: config.nonce,
                platform: platform,
                url: url,
                post_id: postId || ''
            });

            if (config.ga4Enabled && typeof window.gtag === 'function') {
                window.gtag('event', 'ai_share_click', {
                    platform_name: platform,
                    shared_url: url,
                    post_id: postId
                });
            }

            if (config.gtmEnabled && typeof window.dataLayer !== 'undefined') {
                window.dataLayer.push({
                    event: 'ai_share_click',
                    ai_share_platform: platform,
                    ai_share_url: url,
                    ai_share_post_id: postId
                });
            }

            document.dispatchEvent(new CustomEvent('ai_share_button_clicked', {
                detail: { platform: platform, url: url, postId: postId }
            }));
        });
    }

    /**
     * Track impressions: one beacon per container, carrying every platform in
     * it, sent the first time the container is at least half visible.
     */
    function initImpressionTracking() {
        if (!config.trackImpressions || !('IntersectionObserver' in window)) {
            return;
        }

        var containers = document.querySelectorAll('.ai-share-container');
        if (!containers.length) {
            return;
        }

        var observer = new IntersectionObserver(function (entries) {
            entries.forEach(function (entry) {
                if (!entry.isIntersecting) {
                    return;
                }
                var el = entry.target;
                observer.unobserve(el);

                var buttons = el.querySelectorAll('.ai-share-button[data-platform]');
                var platforms = [];
                var postId = '';
                buttons.forEach(function (b) {
                    var p = b.getAttribute('data-platform');
                    if (p && platforms.indexOf(p) === -1) {
                        platforms.push(p);
                    }
                    if (!postId) {
                        postId = b.getAttribute('data-post-id') || '';
                    }
                });
                if (!platforms.length) {
                    return;
                }

                send({
                    action: 'ai_share_track_impression',
                    nonce: config.nonce,
                    platforms: platforms.join(','),
                    post_id: postId || config.postId || ''
                });
            });
        }, { threshold: 0.5 });

        containers.forEach(function (c) { observer.observe(c); });
    }

    /**
     * Scroll reveal animation
     */
    function initScrollReveal() {
        // Driven by the markup, not only the global setting, so a shortcode's
        // scroll_reveal="true" works even when the site-wide option is off.
        var containers = document.querySelectorAll('.ai-share-scroll-reveal');
        if (!containers.length) {
            return;
        }

        var attrPercent = parseFloat(containers[0].getAttribute('data-scroll-percent'));
        var revealPercent = attrPercent || parseFloat(config.scrollRevealPercent) || 25;
        var done = false;

        function checkScroll() {
            if (done) {
                return;
            }
            var max = document.documentElement.scrollHeight - window.innerHeight;
            var pct = max > 0 ? (window.scrollY / max) * 100 : 100;
            if (pct >= revealPercent) {
                containers.forEach(function (c) { c.classList.add('revealed'); });
                done = true;
                window.removeEventListener('scroll', onScroll);
            }
        }

        var ticking = false;
        function onScroll() {
            if (!ticking) {
                window.requestAnimationFrame(function () {
                    checkScroll();
                    ticking = false;
                });
                ticking = true;
            }
        }

        window.addEventListener('scroll', onScroll, { passive: true });
        checkScroll();
    }

    /**
     * Mobile sticky bar
     */
    function initMobileSticky() {
        if (document.querySelector('.ai-share-mobile-sticky')) {
            document.body.classList.add('has-ai-share-sticky');
        }
    }

    // Public API
    window.AiShare = {
        trackClick: function (platform, url) {
            send({
                action: 'ai_share_track_click',
                nonce: config.nonce,
                platform: platform,
                url: url,
                post_id: config.postId || ''
            });
        }
    };
})();
