<?php
/**
 * Commit-SHA Cache Tracker, WordPress Page Synchronizer, Multi-Plugin Cache Flusher, and Webhook Handler.
 *
 * @package GHRPS
 */

if (!defined('ABSPATH')) {
    exit;
}

class GHRPS_Sync_Manager {

    const META_REPO         = '_ghrps_repo';
    const META_BRANCH       = '_ghrps_branch';
    const META_COMMIT_SHA   = '_ghrps_commit_sha';
    const META_HEAD_ETAG    = '_ghrps_head_etag';
    const META_CACHED_DATA  = '_ghrps_cached_data';
    const META_LAST_CHECKED = '_ghrps_last_checked';
    const META_LAST_SYNCED  = '_ghrps_last_synced';

    public static function init(): void {
        add_action(GHRPS_CRON_HOOK, [__CLASS__, 'sync_all_projects']);
        add_action('rest_api_init', [__CLASS__, 'register_webhook_route']);
    }

    /**
     * Import a GitHub URL and create (or update) its WordPress page.
     *
     * @return array{post_id:int, created:bool, updated:bool, sha:string, url:string}|WP_Error
     */
    public static function import_or_update_repo(
        string $github_url,
        string $branch = '',
        string $page_title = '',
        string $page_template = '',
        string $post_status = 'publish'
    ) {
        $parsed = GHRPS_GitHub_Client::parse_repo_url($github_url, $branch);
        if (is_wp_error($parsed)) {
            return $parsed;
        }

        $settings = ghrps_get_settings();
        $snapshot = GHRPS_GitHub_Client::fetch_full_snapshot(
            $parsed['owner'],
            $parsed['repo'],
            $parsed['branch'],
            (int) ($settings['commit_limit'] ?? 10)
        );
        if (is_wp_error($snapshot)) {
            return $snapshot;
        }

        $existing_id = self::find_page_by_repo($snapshot['full_name']);
        $created     = false;

        $title = trim($page_title) !== '' ? sanitize_text_field($page_title) : $snapshot['name'];
        $shortcode_content = '[github_project]';

        if ($existing_id > 0) {
            $post_id = $existing_id;
            $update_args = ['ID' => $post_id];
            if (trim($page_title) !== '') {
                $update_args['post_title'] = $title;
            }
            wp_update_post($update_args);
        } else {
            $post_id = wp_insert_post([
                'post_type'    => 'page',
                'post_status'  => in_array($post_status, ['publish', 'draft', 'private'], true) ? $post_status : 'publish',
                'post_title'   => $title,
                'post_content' => $shortcode_content,
            ], true);
            if (is_wp_error($post_id)) {
                return $post_id;
            }
            $created = true;
        }

        if ($page_template !== '') {
            update_post_meta($post_id, '_wp_page_template', sanitize_text_field($page_template));
        }

        self::store_snapshot_meta($post_id, $snapshot);
        self::flush_all_relevant_caches($post_id);

        /**
         * Fires after a GitHub project page is created or updated with a new commit snapshot.
         *
         * @param int   $post_id  WordPress Page ID.
         * @param array $snapshot Full GitHub snapshot array.
         */
        do_action('ghrps_project_updated', $post_id, $snapshot);

        return [
            'post_id' => $post_id,
            'created' => $created,
            'updated' => true,
            'sha'     => (string) ($snapshot['latest_commit']['sha'] ?? ''),
            'url'     => (string) get_permalink($post_id),
        ];
    }

    /**
     * Check a single synced project page against its tracked branch commit SHA.
     * Only re-fetches README & commits when the commit SHA has changed (or $force = true).
     *
     * @return array{changed:bool, sha:string, message:string}|WP_Error
     */
    public static function sync_page(int $post_id, bool $force = false) {
        $repo_full = (string) get_post_meta($post_id, self::META_REPO, true);
        $branch    = (string) get_post_meta($post_id, self::META_BRANCH, true);
        $old_sha   = (string) get_post_meta($post_id, self::META_COMMIT_SHA, true);
        $old_etag  = (string) get_post_meta($post_id, self::META_HEAD_ETAG, true);

        if ($repo_full === '' || !str_contains($repo_full, '/')) {
            return new WP_Error('ghrps_not_synced', __('This page is not linked to a GitHub repository.', 'github-readme-page-sync'));
        }
        [$owner, $repo] = explode('/', $repo_full, 2);

        update_post_meta($post_id, self::META_LAST_CHECKED, gmdate('c'));

        if (!$force && $branch !== '' && $old_sha !== '') {
            $head = GHRPS_GitHub_Client::fetch_branch_head($owner, $repo, $branch, $old_etag);
            if (is_wp_error($head)) {
                return $head;
            }
            if ($head['not_modified'] || ($head['sha'] !== '' && $head['sha'] === $old_sha)) {
                if (!empty($head['etag'])) {
                    update_post_meta($post_id, self::META_HEAD_ETAG, $head['etag']);
                }
                return [
                    'changed' => false,
                    'sha'     => $old_sha,
                    'message' => __('Up to date (commit SHA unchanged).', 'github-readme-page-sync'),
                ];
            }
        }

        $settings = ghrps_get_settings();
        $snapshot = GHRPS_GitHub_Client::fetch_full_snapshot(
            $owner,
            $repo,
            $branch,
            (int) ($settings['commit_limit'] ?? 10)
        );
        if (is_wp_error($snapshot)) {
            return $snapshot;
        }

        self::store_snapshot_meta($post_id, $snapshot);

        // Touch post_modified so themes/queries sorted by modified date reflect the new commit
        wp_update_post([
            'ID'                => $post_id,
            'post_modified'     => current_time('mysql'),
            'post_modified_gmt' => current_time('mysql', true),
        ]);

        self::flush_all_relevant_caches($post_id);
        do_action('ghrps_project_updated', $post_id, $snapshot);

        return [
            'changed' => true,
            'sha'     => (string) ($snapshot['latest_commit']['sha'] ?? ''),
            'message' => __('Updated from new commit.', 'github-readme-page-sync'),
        ];
    }

    /**
     * Sync all tracked GitHub project pages (invoked by WP-Cron or Admin "Sync All").
     */
    public static function sync_all_projects(bool $force = false): array {
        $pages   = self::get_all_synced_pages();
        $results = [];
        foreach ($pages as $p) {
            $results[$p->ID] = self::sync_page($p->ID, $force);
        }
        return $results;
    }

    /**
     * Fetch/cache an ad-hoc repo dropped via `[github_project repo="owner/repo" branch="main"]`
     * on ANY page without needing to pre-import it in Admin.
     *
     * @return array|WP_Error
     */
    public static function get_inline_cached_snapshot(string $repo_input, string $branch = '') {
        $parsed = GHRPS_GitHub_Client::parse_repo_url($repo_input, $branch);
        if (is_wp_error($parsed)) {
            return $parsed;
        }

        $t_key  = 'ghrps_inline_' . md5(strtolower($parsed['full'] . '@' . $parsed['branch']));
        $cached = get_transient($t_key);
        if (is_array($cached) && !empty($cached['latest_commit']['sha'])) {
            return $cached;
        }

        $settings = ghrps_get_settings();
        $snapshot = GHRPS_GitHub_Client::fetch_full_snapshot(
            $parsed['owner'],
            $parsed['repo'],
            $parsed['branch'],
            (int) ($settings['commit_limit'] ?? 10)
        );
        if (is_wp_error($snapshot)) {
            return $snapshot;
        }

        set_transient($t_key, $snapshot, 15 * MINUTE_IN_SECONDS);
        return $snapshot;
    }

    public static function get_all_synced_pages(): array {
        return get_posts([
            'post_type'      => 'page',
            'post_status'    => ['publish', 'draft', 'private'],
            'posts_per_page' => 200,
            'meta_key'       => self::META_REPO,
            'orderby'        => 'modified',
            'order'          => 'DESC',
        ]);
    }

    public static function find_page_by_repo(string $full_name): int {
        $found = get_posts([
            'post_type'      => 'page',
            'post_status'    => ['publish', 'draft', 'private'],
            'posts_per_page' => 1,
            'fields'         => 'ids',
            'meta_key'       => self::META_REPO,
            'meta_value'     => $full_name,
        ]);
        return !empty($found) ? (int) $found[0] : 0;
    }

    private static function store_snapshot_meta(int $post_id, array $snapshot): void {
        $sha = (string) ($snapshot['latest_commit']['sha'] ?? '');
        update_post_meta($post_id, self::META_REPO, (string) $snapshot['full_name']);
        update_post_meta($post_id, self::META_BRANCH, (string) $snapshot['branch']);
        update_post_meta($post_id, self::META_COMMIT_SHA, $sha);
        update_post_meta($post_id, self::META_HEAD_ETAG, (string) ($snapshot['head_etag'] ?? ''));
        update_post_meta($post_id, self::META_CACHED_DATA, $snapshot);
        update_post_meta($post_id, self::META_LAST_CHECKED, gmdate('c'));
        update_post_meta($post_id, self::META_LAST_SYNCED, gmdate('c'));
        set_transient('ghrps_page_' . $post_id, $snapshot, DAY_IN_SECONDS);
    }

    /**
     * Flush WordPress object/post caches and popular page-caching plugins for both
     * the updated project page AND the site's main/front page.
     */
    public static function flush_all_relevant_caches(int $post_id): void {
        delete_transient('ghrps_page_' . $post_id);
        clean_post_cache($post_id);

        $front_id = (int) get_option('page_on_front');
        if ($front_id > 0) {
            clean_post_cache($front_id);
        }

        // WP Super Cache
        if (function_exists('wp_cache_post_change')) {
            wp_cache_post_change($post_id);
            if ($front_id > 0) {
                wp_cache_post_change($front_id);
            }
        }
        // W3 Total Cache
        if (function_exists('w3tc_flush_post')) {
            w3tc_flush_post($post_id);
            if ($front_id > 0) {
                w3tc_flush_post($front_id);
            }
        }
        // WP Rocket
        if (function_exists('rocket_clean_post')) {
            rocket_clean_post($post_id);
            if (function_exists('rocket_clean_home')) {
                rocket_clean_home();
            }
        }
        // LiteSpeed Cache
        if (has_action('litespeed_purge_post')) {
            do_action('litespeed_purge_post', $post_id);
            do_action('litespeed_purge_url', home_url('/'));
        }
        // Nginx Helper
        if (has_action('rt_nginx_helper_purge_all')) {
            do_action('rt_nginx_helper_purge_all');
        }
    }

    /**
     * Register optional GitHub Push Webhook: POST /wp-json/ghrps/v1/webhook
     */
    public static function register_webhook_route(): void {
        register_rest_route('ghrps/v1', '/webhook', [
            'methods'             => 'POST',
            'permission_callback' => '__return_true',
            'callback'            => [__CLASS__, 'handle_webhook'],
        ]);
    }

    public static function handle_webhook(WP_REST_Request $req): WP_REST_Response {
        $settings = ghrps_get_settings();
        $secret   = trim((string) ($settings['webhook_secret'] ?? ''));
        $raw_body = (string) $req->get_body();

        if ($secret !== '') {
            $sig = (string) $req->get_header('x-hub-signature-256');
            $expected = 'sha256=' . hash_hmac('sha256', $raw_body, $secret);
            if ($sig === '' || !hash_equals($expected, $sig)) {
                return new WP_REST_Response(['ok' => false, 'error' => 'Invalid signature'], 403);
            }
        }

        $payload = json_decode($raw_body, true);
        if (!is_array($payload) || empty($payload['repository']['full_name'])) {
            return new WP_REST_Response(['ok' => false, 'error' => 'Missing repository payload'], 400);
        }

        $full_name = sanitize_text_field((string) $payload['repository']['full_name']);
        $post_id   = self::find_page_by_repo($full_name);
        if ($post_id <= 0) {
            return new WP_REST_Response(['ok' => true, 'ignored' => true], 200);
        }

        $res = self::sync_page($post_id, true);
        if (is_wp_error($res)) {
            return new WP_REST_Response(['ok' => false, 'error' => $res->get_error_message()], 500);
        }

        return new WP_REST_Response(['ok' => true, 'post_id' => $post_id, 'result' => $res], 200);
    }
}
