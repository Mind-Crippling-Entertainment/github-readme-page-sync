<?php
/**
 * Plugin Name:       GitHub README Page Sync
 * Plugin URI:        https://github.com/Mind-Crippling-Entertainment/github-readme-page-sync
 * Description:       Import any GitHub repository URL to create and auto-sync a WordPress page with its rendered README, recent commits/changes, and latest release assets. Uses the branch's latest commit SHA as a lightweight cache tracker, flushes page caches on updates, and drops cleanly into any WordPress theme via shortcode or block.
 * Version:           1.0.0
 * Requires at least: 6.0
 * Requires PHP:      8.0
 * Author:            Mind Crippling Entertainment LLC
 * Author URI:        https://mce.llc
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       github-readme-page-sync
 *
 * @package GHRPS
 */

if (!defined('ABSPATH')) {
    exit;
}

define('GHRPS_VERSION', '1.0.0');
define('GHRPS_PLUGIN_FILE', __FILE__);
define('GHRPS_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('GHRPS_PLUGIN_URL', plugin_dir_url(__FILE__));
define('GHRPS_OPTION_SETTINGS', 'ghrps_settings');
define('GHRPS_CRON_HOOK', 'ghrps_cron_sync_all');

require_once GHRPS_PLUGIN_DIR . 'includes/class-ghrps-github-client.php';
require_once GHRPS_PLUGIN_DIR . 'includes/class-ghrps-markdown.php';
require_once GHRPS_PLUGIN_DIR . 'includes/class-ghrps-sync-manager.php';
require_once GHRPS_PLUGIN_DIR . 'includes/class-ghrps-renderer.php';
require_once GHRPS_PLUGIN_DIR . 'includes/class-ghrps-admin.php';

/**
 * Retrieve plugin settings with safe defaults.
 */
function ghrps_get_settings(): array {
    $saved = get_option(GHRPS_OPTION_SETTINGS, []);
    if (!is_array($saved)) {
        $saved = [];
    }
    return array_merge([
        'github_token'   => '',
        'sync_interval'  => 'hourly',
        'commit_limit'   => 10,
        'webhook_secret' => '',
        'show_commits'   => 1,
        'show_releases'  => 1,
        'show_meta_bar'  => 1,
    ], $saved);
}

/**
 * Add custom 15-minute and 30-minute WP-Cron intervals.
 */
add_filter('cron_schedules', static function (array $schedules): array {
    $schedules['ghrps_15min'] = [
        'interval' => 15 * MINUTE_IN_SECONDS,
        'display'  => __('Every 15 Minutes (GitHub Sync)', 'github-readme-page-sync'),
    ];
    $schedules['ghrps_30min'] = [
        'interval' => 30 * MINUTE_IN_SECONDS,
        'display'  => __('Every 30 Minutes (GitHub Sync)', 'github-readme-page-sync'),
    ];
    return $schedules;
});

/**
 * Reschedule WP-Cron according to saved interval.
 */
function ghrps_reschedule_cron(): void {
    $timestamp = wp_next_scheduled(GHRPS_CRON_HOOK);
    if ($timestamp) {
        wp_unschedule_event($timestamp, GHRPS_CRON_HOOK);
    }
    $settings = ghrps_get_settings();
    $interval = (string) ($settings['sync_interval'] ?? 'hourly');
    if ($interval !== 'manual') {
        wp_schedule_event(time() + 120, $interval, GHRPS_CRON_HOOK);
    }
}

register_activation_hook(__FILE__, static function (): void {
    ghrps_reschedule_cron();
});

register_deactivation_hook(__FILE__, static function (): void {
    $timestamp = wp_next_scheduled(GHRPS_CRON_HOOK);
    if ($timestamp) {
        wp_unschedule_event($timestamp, GHRPS_CRON_HOOK);
    }
});

add_action('plugins_loaded', static function (): void {
    GHRPS_Sync_Manager::init();
    GHRPS_Renderer::init();
    if (is_admin()) {
        GHRPS_Admin::init();
    }
});
