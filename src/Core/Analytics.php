<?php
/**
 * Analytics - Click and impression tracking
 * Fixed: Consistent column naming (impression_count)
 */

namespace AiShare\Core;

if (!defined('ABSPATH')) {
    exit;
}

/*
 * This class owns the plugin's custom analytics tables (clicks, impressions,
 * AI traffic). WordPress has no API for custom tables, so direct queries are
 * required. Every query with variable input goes through $wpdb->prepare() or
 * $wpdb->insert(). Results are live counters and reports, so object caching
 * would show stale numbers; schema changes run only in createTables(),
 * dropTables() and the one-time column migration.
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
class Analytics {
    
    private static ?Analytics $instance = null;
    private const CLICKS_TABLE = 'ai_share_clicks';
    private const IMPRESSIONS_TABLE = 'ai_share_impressions';
    private const AI_TRAFFIC_TABLE = 'ai_share_ai_traffic';
    
    public static function getInstance(): Analytics {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    /**
     * Check if analytics tables exist
     */
    public function tablesExist(): bool {
        global $wpdb;
        
        $clicks_table = $wpdb->prefix . self::CLICKS_TABLE;
        $impressions_table = $wpdb->prefix . self::IMPRESSIONS_TABLE;
        $ai_traffic_table = $wpdb->prefix . self::AI_TRAFFIC_TABLE;

        $clicks_exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($clicks_table))) === $clicks_table;
        $impressions_exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($impressions_table))) === $impressions_table;
        $ai_traffic_exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($ai_traffic_table))) === $ai_traffic_table;

        return $clicks_exists && $impressions_exists && $ai_traffic_exists;
    }
    
    /**
     * Drop all analytics tables (for clean uninstall)
     */
    public function dropTables(): bool {
        global $wpdb;
        
        $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $wpdb->prefix . self::CLICKS_TABLE));
        $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $wpdb->prefix . self::IMPRESSIONS_TABLE));
        $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $wpdb->prefix . self::AI_TRAFFIC_TABLE));
        
        return true;
    }
    
    /**
     * Create analytics tables
     * Uses 'impression_count' consistently for impressions column
     */
    public function createTables(): bool {
        global $wpdb;
        $charset = $wpdb->get_charset_collate();
        
        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');

        // Migrate a legacy impressions table ('count' column) before dbDelta()
        // runs, otherwise dbDelta() adds an empty impression_count column and
        // the historical counts are stranded in the old column.
        $this->migrateOldColumnIfNeeded();
        
        // dbDelta() needs plain "CREATE TABLE" (no IF NOT EXISTS) and two
        // spaces after PRIMARY KEY to compare and upgrade existing tables.
        // Clicks table
        $clicks = $wpdb->prefix . self::CLICKS_TABLE;
        dbDelta("CREATE TABLE {$clicks} (
            id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            platform varchar(50) NOT NULL,
            post_id bigint(20) UNSIGNED DEFAULT NULL,
            post_title text DEFAULT NULL,
            url text NOT NULL,
            clicked_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY platform (platform),
            KEY post_id (post_id),
            KEY clicked_at (clicked_at)
        ) {$charset};");
        
        // Impressions table - using impression_count for consistency
        $impressions = $wpdb->prefix . self::IMPRESSIONS_TABLE;
        dbDelta("CREATE TABLE {$impressions} (
            id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            platform varchar(50) NOT NULL,
            post_id bigint(20) UNSIGNED DEFAULT NULL,
            impression_date date NOT NULL,
            impression_count int UNSIGNED DEFAULT 1,
            PRIMARY KEY  (id),
            UNIQUE KEY unique_imp (platform, post_id, impression_date),
            KEY impression_date (impression_date)
        ) {$charset};");
        
        // AI traffic table - daily-aggregated crawler hits and AI referrals
        $aiTraffic = $wpdb->prefix . self::AI_TRAFFIC_TABLE;
        dbDelta("CREATE TABLE {$aiTraffic} (
            id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            traffic_type varchar(20) NOT NULL,
            source varchar(80) NOT NULL,
            post_id bigint(20) UNSIGNED DEFAULT NULL,
            traffic_date date NOT NULL,
            hit_count int UNSIGNED DEFAULT 1,
            PRIMARY KEY  (id),
            UNIQUE KEY unique_traffic (traffic_type, source, post_id, traffic_date),
            KEY traffic_type (traffic_type),
            KEY traffic_date (traffic_date)
        ) {$charset};");
        
        return true;
    }
    
    /**
     * Migrate the legacy 'count' column to 'impression_count'.
     *
     * Runs before dbDelta(). Handles two cases:
     * - Only 'count' exists: rename it, keeping every stored total.
     * - Both exist (an earlier version let dbDelta() add impression_count
     *   first): both columns default to 1 and each new hit only incremented
     *   impression_count, so the true total is count + impression_count - 1.
     *   Merge, then drop the old column.
     */
    private function migrateOldColumnIfNeeded(): void {
        global $wpdb;
        $table = $wpdb->prefix . self::IMPRESSIONS_TABLE;

        $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
        if ($exists !== $table) {
            return;
        }

        $columns = $wpdb->get_col($wpdb->prepare('SHOW COLUMNS FROM %i', $table));
        if (!in_array('count', $columns, true)) {
            return;
        }

        if (!in_array('impression_count', $columns, true)) {
            $wpdb->query($wpdb->prepare('ALTER TABLE %i CHANGE `count` `impression_count` int UNSIGNED DEFAULT 1', $table));
            return;
        }

        $wpdb->query($wpdb->prepare(
            'UPDATE %i SET impression_count = GREATEST(COALESCE(`count`, 1) + COALESCE(impression_count, 1) - 1, 1)',
            $table
        ));
        $wpdb->query($wpdb->prepare('ALTER TABLE %i DROP COLUMN `count`', $table));
    }
    
    /**
     * Track a click
     */
    public function trackClick(string $platform, ?int $postId, string $url): bool {
        global $wpdb;
        
        $postTitle = $postId ? get_the_title($postId) : null;
        
        $inserted = $wpdb->insert(
            $wpdb->prefix . self::CLICKS_TABLE,
            [
                'platform' => sanitize_key($platform),
                'post_id' => $postId,
                'post_title' => $postTitle,
                'url' => esc_url_raw($url),
                'clicked_at' => current_time('mysql')
            ],
            ['%s', '%d', '%s', '%s', '%s']
        ) !== false;
        
        if ($inserted && $postId) {
            delete_transient('ai_share_clicks_' . $postId);
        }
        
        return $inserted;
    }
    
    /**
     * Track an impression (daily aggregated). Single upsert on the unique key,
     * so concurrent hits can't race into duplicate-key failures.
     */
    public function trackImpression(string $platform, ?int $postId): bool {
        global $wpdb;
        $table = $wpdb->prefix . self::IMPRESSIONS_TABLE;
        $today = current_time('Y-m-d');
        
        return $wpdb->query($wpdb->prepare(
            'INSERT INTO %i (platform, post_id, impression_date, impression_count)
             VALUES (%s, %d, %s, 1)
             ON DUPLICATE KEY UPDATE impression_count = impression_count + 1',
            $table, sanitize_key($platform), $postId ?? 0, $today
        )) !== false;
    }
    
    /**
     * Track an AI crawler hit or AI referral (daily aggregated).
     *
     * @param string   $type   'crawler' or 'referral'
     * @param string   $source Vendor/engine label (e.g. 'OpenAI', 'Perplexity')
     * @param int|null $postId Resolved post ID, or null for non-singular requests
     */
    public function trackAiTraffic(string $type, string $source, ?int $postId): bool {
        global $wpdb;
        $table = $wpdb->prefix . self::AI_TRAFFIC_TABLE;
        $today = current_time('Y-m-d');

        $type   = substr(sanitize_key($type), 0, 20);
        $source = substr(sanitize_text_field($source), 0, 80);
        $pid    = $postId ?? 0;

        // Single efficient upsert keyed on the unique index.
        return $wpdb->query($wpdb->prepare(
            'INSERT INTO %i (traffic_type, source, post_id, traffic_date, hit_count)
             VALUES (%s, %s, %d, %s, 1)
             ON DUPLICATE KEY UPDATE hit_count = hit_count + 1',
            $table, $type, $source, $pid, $today
        )) !== false;
    }

    /**
     * Get AI traffic stats (crawler hits + AI referrals) for a date range.
     */
    public function getAiTrafficStats(string $start, string $end): array {
        global $wpdb;
        $table = $wpdb->prefix . self::AI_TRAFFIC_TABLE;

        $wpdb->suppress_errors(true);

        $crawler_total = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COALESCE(SUM(hit_count), 0) FROM %i WHERE traffic_type = 'crawler' AND traffic_date BETWEEN %s AND %s",
            $table, $start, $end
        ));

        $referral_total = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COALESCE(SUM(hit_count), 0) FROM %i WHERE traffic_type = 'referral' AND traffic_date BETWEEN %s AND %s",
            $table, $start, $end
        ));

        $crawler_by_source = $wpdb->get_results($wpdb->prepare(
            "SELECT source, SUM(hit_count) as hits FROM %i WHERE traffic_type = 'crawler' AND traffic_date BETWEEN %s AND %s GROUP BY source ORDER BY hits DESC",
            $table, $start, $end
        ), ARRAY_A);

        $referral_by_source = $wpdb->get_results($wpdb->prepare(
            "SELECT source, SUM(hit_count) as hits FROM %i WHERE traffic_type = 'referral' AND traffic_date BETWEEN %s AND %s GROUP BY source ORDER BY hits DESC",
            $table, $start, $end
        ), ARRAY_A);

        $crawler_by_post = $wpdb->get_results($wpdb->prepare(
            "SELECT post_id, SUM(hit_count) as hits FROM %i WHERE traffic_type = 'crawler' AND post_id > 0 AND traffic_date BETWEEN %s AND %s GROUP BY post_id ORDER BY hits DESC LIMIT 10",
            $table, $start, $end
        ), ARRAY_A);

        $by_day = $wpdb->get_results($wpdb->prepare(
            "SELECT traffic_date as date, traffic_type, SUM(hit_count) as hits FROM %i WHERE traffic_date BETWEEN %s AND %s GROUP BY traffic_date, traffic_type ORDER BY traffic_date",
            $table, $start, $end
        ), ARRAY_A);

        $wpdb->suppress_errors(false);

        return [
            'crawler_total'      => $crawler_total,
            'referral_total'     => $referral_total,
            'crawler_by_source'  => $crawler_by_source ?: [],
            'referral_by_source' => $referral_by_source ?: [],
            'crawler_by_post'    => $crawler_by_post ?: [],
            'by_day'             => $by_day ?: [],
        ];
    }

    /**
     * Get a quick crawler-hit count for the current day (dashboard widget).
     * Uses the WordPress-local date so it agrees with how rows are written.
     */
    public function getCrawlerCountToday(): int {
        global $wpdb;
        $table = $wpdb->prefix . self::AI_TRAFFIC_TABLE;
        $wpdb->suppress_errors(true);
        $count = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COALESCE(SUM(hit_count), 0) FROM %i WHERE traffic_type = 'crawler' AND traffic_date = %s",
            $table, current_time('Y-m-d')
        ));
        $wpdb->suppress_errors(false);
        return $count;
    }

    /**
     * Get click count for a specific post. Cached briefly because social proof
     * renders this on every page view when enabled.
     */
    public function getPostClickCount(int $postId): int {
        $key = 'ai_share_clicks_' . $postId;
        $cached = get_transient($key);
        if ($cached !== false) {
            return (int) $cached;
        }
        
        global $wpdb;
        $count = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM %i WHERE post_id = %d",
            $wpdb->prefix . self::CLICKS_TABLE, $postId
        ));
        set_transient($key, $count, 5 * MINUTE_IN_SECONDS);
        return $count;
    }
    
    /**
     * Get quick stats for dashboard
     */
    public function getQuickStats(): array {
        global $wpdb;
        $clicks = $wpdb->prefix . self::CLICKS_TABLE;
        $impressions = $wpdb->prefix . self::IMPRESSIONS_TABLE;
        
        // Suppress errors for missing tables
        $wpdb->suppress_errors(true);
        
        // Boundaries in WordPress-local time, matching how rows are written
        // (current_time). Avoids drift when the DB server timezone differs.
        // current_time('timestamp') is already shifted to the site timezone, so
        // format it with gmdate() (no second shift) to get local wall-clock strings.
        $now        = current_time('timestamp');
        $todayStart = gmdate('Y-m-d 00:00:00', $now);
        $weekStart  = gmdate('Y-m-d 00:00:00', strtotime('monday this week', $now));
        $monthStart = gmdate('Y-m-01 00:00:00', $now);
        $todayDate  = gmdate('Y-m-d', $now);
        
        $today = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE clicked_at >= %s", $clicks, $todayStart));
        $week  = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE clicked_at >= %s", $clicks, $weekStart));
        $month = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE clicked_at >= %s", $clicks, $monthStart));
        $total = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $clicks));
        
        // Use impression_count (the correct column name)
        $today_impressions = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COALESCE(SUM(impression_count), 0) FROM %i WHERE impression_date = %s", $impressions, $todayDate
        ));
        
        // "Top Platforms (30 days)" in the dashboard widget: last 30 days only.
        $thirtyStart   = gmdate('Y-m-d 00:00:00', $now - 29 * DAY_IN_SECONDS);
        $top_platforms = $wpdb->get_results($wpdb->prepare(
            "SELECT platform, COUNT(*) as clicks FROM %i WHERE clicked_at >= %s GROUP BY platform ORDER BY clicks DESC LIMIT 5",
            $clicks, $thirtyStart
        ), ARRAY_A);
        
        $wpdb->suppress_errors(false);
        
        return [
            'today' => $today,
            'week' => $week,
            'month' => $month,
            'total' => $total,
            'today_impressions' => $today_impressions,
            'top_platforms' => $top_platforms ?: []
        ];
    }
    
    /**
     * Get detailed stats for a date range
     */
    public function getStats(string $start, string $end): array {
        global $wpdb;
        $clicks = $wpdb->prefix . self::CLICKS_TABLE;
        $impressions = $wpdb->prefix . self::IMPRESSIONS_TABLE;
        
        $wpdb->suppress_errors(true);
        
        $total_clicks = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM %i WHERE DATE(clicked_at) BETWEEN %s AND %s", $clicks, $start, $end
        ));
        
        // Use impression_count (the correct column name)
        $total_impressions = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COALESCE(SUM(impression_count), 0) FROM %i WHERE impression_date BETWEEN %s AND %s", $impressions, $start, $end
        ));
        
        $by_platform = $wpdb->get_results($wpdb->prepare(
            "SELECT platform, COUNT(*) as clicks FROM %i WHERE DATE(clicked_at) BETWEEN %s AND %s GROUP BY platform ORDER BY clicks DESC",
            $clicks, $start, $end
        ), ARRAY_A);
        
        $by_post = $wpdb->get_results($wpdb->prepare(
            "SELECT post_id, post_title, COUNT(*) as clicks FROM %i WHERE DATE(clicked_at) BETWEEN %s AND %s AND post_id IS NOT NULL GROUP BY post_id, post_title ORDER BY clicks DESC LIMIT 10",
            $clicks, $start, $end
        ), ARRAY_A);
        
        $by_day = $wpdb->get_results($wpdb->prepare(
            "SELECT DATE(clicked_at) as date, COUNT(*) as clicks FROM %i WHERE DATE(clicked_at) BETWEEN %s AND %s GROUP BY DATE(clicked_at) ORDER BY date",
            $clicks, $start, $end
        ), ARRAY_A);
        
        $wpdb->suppress_errors(false);
        
        return [
            'total_clicks' => $total_clicks,
            'total_impressions' => $total_impressions,
            'ctr' => $total_impressions > 0 ? round(($total_clicks / $total_impressions) * 100, 2) : 0,
            'by_platform' => $by_platform ?: [],
            'by_post' => $by_post ?: [],
            'by_day' => $by_day ?: []
        ];
    }
    
    /**
     * Cleanup old data
     */
    public function cleanupOldData(int $days): int {
        global $wpdb;
        $deleted = 0;
        
        // Cutoffs in WordPress-local time to match how rows are written.
        // current_time('timestamp') is already site-local; gmdate() avoids a second shift.
        $cutoffTs   = current_time('timestamp') - ($days * DAY_IN_SECONDS);
        $cutoffDt   = gmdate('Y-m-d H:i:s', $cutoffTs);
        $cutoffDate = gmdate('Y-m-d', $cutoffTs);
        
        $deleted += (int) $wpdb->query($wpdb->prepare(
            "DELETE FROM %i WHERE clicked_at < %s", $wpdb->prefix . self::CLICKS_TABLE, $cutoffDt
        ));
        
        $deleted += (int) $wpdb->query($wpdb->prepare(
            "DELETE FROM %i WHERE impression_date < %s", $wpdb->prefix . self::IMPRESSIONS_TABLE, $cutoffDate
        ));
        
        $deleted += (int) $wpdb->query($wpdb->prepare(
            "DELETE FROM %i WHERE traffic_date < %s", $wpdb->prefix . self::AI_TRAFFIC_TABLE, $cutoffDate
        ));
        
        return $deleted;
    }
    
    /**
     * Clear all stats
     */
    public function clearAll(): bool {
        global $wpdb;
        $wpdb->query($wpdb->prepare('TRUNCATE TABLE %i', $wpdb->prefix . self::CLICKS_TABLE));
        $wpdb->query($wpdb->prepare('TRUNCATE TABLE %i', $wpdb->prefix . self::IMPRESSIONS_TABLE));
        $wpdb->query($wpdb->prepare('TRUNCATE TABLE %i', $wpdb->prefix . self::AI_TRAFFIC_TABLE));
        return true;
    }
    
    /**
     * Export to CSV
     */
    public function exportCSV(string $start, string $end): string {
        global $wpdb;
        
        $results = $wpdb->get_results($wpdb->prepare(
            "SELECT platform, post_id, post_title, url, clicked_at FROM %i WHERE DATE(clicked_at) BETWEEN %s AND %s ORDER BY clicked_at DESC",
            $wpdb->prefix . self::CLICKS_TABLE, $start, $end
        ), ARRAY_A);
        
        $csv = "Platform,Post ID,Post Title,URL,Date\n";
        foreach ($results as $row) {
            $csv .= sprintf('"%s","%s","%s","%s","%s"' . "\n",
                self::csvCell($row['platform']),
                self::csvCell($row['post_id'] ?? ''),
                self::csvCell($row['post_title'] ?? ''),
                self::csvCell($row['url']),
                self::csvCell($row['clicked_at'])
            );
        }
        
        return $csv;
    }

    /**
     * Escape a CSV cell: double internal quotes and neutralize leading
     * formula characters so exported data can't execute in spreadsheets.
     */
    private static function csvCell($value): string {
        $value = (string) $value;
        if ($value !== '' && strpbrk($value[0], "=+-@\t\r") !== false) {
            $value = "'" . $value;
        }
        return str_replace('"', '""', $value);
    }
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
