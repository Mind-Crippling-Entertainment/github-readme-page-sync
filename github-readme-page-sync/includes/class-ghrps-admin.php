<?php
/**
 * WordPress Admin UI for GitHub README Page Sync.
 *
 * @package GHRPS
 */

if (!defined('ABSPATH')) {
    exit;
}

class GHRPS_Admin {

    public static function init(): void {
        add_action('admin_menu', [__CLASS__, 'add_menu']);
        add_action('admin_post_ghrps_import_repo', [__CLASS__, 'handle_import_repo']);
        add_action('admin_post_ghrps_sync_page', [__CLASS__, 'handle_sync_page']);
        add_action('admin_post_ghrps_sync_all', [__CLASS__, 'handle_sync_all']);
        add_action('admin_post_ghrps_delete_page', [__CLASS__, 'handle_delete_page']);
        add_action('admin_post_ghrps_save_settings', [__CLASS__, 'handle_save_settings']);
    }

    public static function add_menu(): void {
        add_menu_page(
            __('GitHub Projects', 'github-readme-page-sync'),
            __('GitHub Projects', 'github-readme-page-sync'),
            'manage_options',
            'ghrps-projects',
            [__CLASS__, 'render_page'],
            'dashicons-media-code',
            58
        );
    }

    public static function handle_import_repo(): void {
        check_admin_referer('ghrps_import_repo');
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Permission denied.', 'github-readme-page-sync'));
        }

        $url      = sanitize_text_field(wp_unslash($_POST['github_url'] ?? ''));
        $branch   = sanitize_text_field(wp_unslash($_POST['branch'] ?? ''));
        $title    = sanitize_text_field(wp_unslash($_POST['page_title'] ?? ''));
        $template = sanitize_text_field(wp_unslash($_POST['page_template'] ?? ''));
        $status   = sanitize_text_field(wp_unslash($_POST['post_status'] ?? 'publish'));

        $res = GHRPS_Sync_Manager::import_or_update_repo($url, $branch, $title, $template, $status);
        if (is_wp_error($res)) {
            self::redirect_with_notice('error', $res->get_error_message());
        }

        $msg = $res['created']
            ? sprintf(__('Created page for repository (commit %s).', 'github-readme-page-sync'), substr($res['sha'], 0, 7))
            : sprintf(__('Updated existing project page (commit %s).', 'github-readme-page-sync'), substr($res['sha'], 0, 7));
        self::redirect_with_notice('success', $msg);
    }

    public static function handle_sync_page(): void {
        check_admin_referer('ghrps_sync_page');
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Permission denied.', 'github-readme-page-sync'));
        }
        $post_id = (int) ($_POST['post_id'] ?? 0);
        $force   = !empty($_POST['force']);
        $res     = GHRPS_Sync_Manager::sync_page($post_id, $force);
        if (is_wp_error($res)) {
            self::redirect_with_notice('error', $res->get_error_message());
        }
        self::redirect_with_notice('success', $res['message'] . ' (' . substr($res['sha'], 0, 7) . ')');
    }

    public static function handle_sync_all(): void {
        check_admin_referer('ghrps_sync_all');
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Permission denied.', 'github-readme-page-sync'));
        }
        $force   = !empty($_POST['force']);
        $results = GHRPS_Sync_Manager::sync_all_projects($force);
        $updated = 0;
        foreach ($results as $r) {
            if (!is_wp_error($r) && !empty($r['changed'])) {
                $updated++;
            }
        }
        self::redirect_with_notice('success', sprintf(__('Checked %d project(s); %d updated with new commits.', 'github-readme-page-sync'), count($results), $updated));
    }

    public static function handle_delete_page(): void {
        check_admin_referer('ghrps_delete_page');
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Permission denied.', 'github-readme-page-sync'));
        }
        $post_id = (int) ($_POST['post_id'] ?? 0);
        if ($post_id > 0) {
            wp_trash_post($post_id);
            GHRPS_Sync_Manager::flush_all_relevant_caches($post_id);
            do_action('ghrps_project_deleted', $post_id);
        }
        self::redirect_with_notice('success', __('Project page moved to Trash.', 'github-readme-page-sync'));
    }

    public static function handle_save_settings(): void {
        check_admin_referer('ghrps_save_settings');
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Permission denied.', 'github-readme-page-sync'));
        }
        $allowed_intervals = ['ghrps_15min', 'ghrps_30min', 'hourly', 'twicedaily', 'daily', 'manual'];
        $interval = sanitize_text_field(wp_unslash($_POST['sync_interval'] ?? 'hourly'));
        if (!in_array($interval, $allowed_intervals, true)) {
            $interval = 'hourly';
        }

        $settings = [
            'github_token'   => sanitize_text_field(wp_unslash($_POST['github_token'] ?? '')),
            'sync_interval'  => $interval,
            'commit_limit'   => max(1, min(25, (int) ($_POST['commit_limit'] ?? 10))),
            'webhook_secret' => sanitize_text_field(wp_unslash($_POST['webhook_secret'] ?? '')),
            'show_meta_bar'  => !empty($_POST['show_meta_bar']) ? 1 : 0,
            'show_releases'  => !empty($_POST['show_releases']) ? 1 : 0,
            'show_commits'   => !empty($_POST['show_commits']) ? 1 : 0,
        ];
        update_option(GHRPS_OPTION_SETTINGS, $settings);
        ghrps_reschedule_cron();
        self::redirect_with_notice('success', __('Settings saved.', 'github-readme-page-sync'));
    }

    private static function redirect_with_notice(string $type, string $msg): void {
        wp_safe_redirect(add_query_arg([
            'page'         => 'ghrps-projects',
            'ghrps_notice' => $type,
            'ghrps_msg'    => rawurlencode($msg),
        ], admin_url('admin.php')));
        exit;
    }

    public static function render_page(): void {
        if (!current_user_can('manage_options')) {
            return;
        }
        $settings  = ghrps_get_settings();
        $pages     = GHRPS_Sync_Manager::get_all_synced_pages();
        $templates = wp_get_theme()->get_page_templates(null, 'page');
        $webhook   = rest_url('ghrps/v1/webhook');
        $notice    = sanitize_text_field(wp_unslash($_GET['ghrps_notice'] ?? ''));
        $msg       = sanitize_text_field(rawurldecode((string) ($_GET['ghrps_msg'] ?? '')));
        ?>
        <div class="wrap">
          <h1><?php esc_html_e('GitHub README Page Sync', 'github-readme-page-sync'); ?></h1>
          <p><?php esc_html_e('Import any GitHub repository URL to create a WordPress page with its rendered README, recent commits, and release assets. Commit SHAs are tracked automatically to refresh both project and front-page caches when new commits land.', 'github-readme-page-sync'); ?></p>

          <?php if ($notice !== '' && $msg !== ''): ?>
            <div class="notice notice-<?php echo $notice === 'error' ? 'error' : 'success'; ?> is-dismissible"><p><?php echo esc_html($msg); ?></p></div>
          <?php endif; ?>

          <!-- Import Form -->
          <div class="card" style="max-width: 920px; padding: 16px 20px; margin-bottom: 20px;">
            <h2><?php esc_html_e('Import GitHub Repository', 'github-readme-page-sync'); ?></h2>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
              <?php wp_nonce_field('ghrps_import_repo'); ?>
              <input type="hidden" name="action" value="ghrps_import_repo" />
              <table class="form-table" role="presentation">
                <tr>
                  <th scope="row"><label for="ghrps_url"><?php esc_html_e('GitHub Repository URL', 'github-readme-page-sync'); ?></label></th>
                  <td>
                    <input id="ghrps_url" name="github_url" type="text" class="regular-text" required placeholder="https://github.com/owner/repository" style="width: 100%; max-width: 480px;" />
                    <p class="description"><?php esc_html_e('Accepts https://github.com/owner/repo, https://github.com/owner/repo/tree/branch, or owner/repo.', 'github-readme-page-sync'); ?></p>
                  </td>
                </tr>
                <tr>
                  <th scope="row"><label for="ghrps_branch"><?php esc_html_e('Branch (optional)', 'github-readme-page-sync'); ?></label></th>
                  <td><input id="ghrps_branch" name="branch" type="text" class="regular-text" placeholder="Leave blank for repo default branch (e.g. main)" /></td>
                </tr>
                <tr>
                  <th scope="row"><label for="ghrps_title"><?php esc_html_e('Custom Page Title (optional)', 'github-readme-page-sync'); ?></label></th>
                  <td><input id="ghrps_title" name="page_title" type="text" class="regular-text" placeholder="Defaults to repository name" /></td>
                </tr>
                <tr>
                  <th scope="row"><label for="ghrps_tpl"><?php esc_html_e('Page Template', 'github-readme-page-sync'); ?></label></th>
                  <td>
                    <select id="ghrps_tpl" name="page_template">
                      <option value=""><?php esc_html_e('Default Theme Page Template', 'github-readme-page-sync'); ?></option>
                      <?php foreach ($templates as $file => $label): ?>
                        <option value="<?php echo esc_attr($file); ?>" <?php selected($file, 'page-project.php'); ?>><?php echo esc_html($label); ?></option>
                      <?php endforeach; ?>
                    </select>
                    <p class="description"><?php esc_html_e('Works with ANY template in your active theme. You can also drop [github_project repo="owner/repo"] or the "GitHub Project" block into any existing page.', 'github-readme-page-sync'); ?></p>
                  </td>
                </tr>
              </table>
              <?php submit_button(__('Import & Create/Update Page', 'github-readme-page-sync')); ?>
            </form>
          </div>

          <!-- Synced Projects Table -->
          <div style="display:flex; justify-content:space-between; align-items:center; max-width: 1120px; margin-bottom: 8px;">
            <h2 style="margin:0;"><?php printf(esc_html__('Synced GitHub Projects (%d)', 'github-readme-page-sync'), count($pages)); ?></h2>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline-flex; gap:8px;">
              <?php wp_nonce_field('ghrps_sync_all'); ?>
              <input type="hidden" name="action" value="ghrps_sync_all" />
              <button type="submit" class="button button-secondary"><?php esc_html_e('Check All for New Commits', 'github-readme-page-sync'); ?></button>
              <button type="submit" name="force" value="1" class="button"><?php esc_html_e('Force Rebuild All', 'github-readme-page-sync'); ?></button>
            </form>
          </div>

          <table class="widefat striped" style="max-width: 1120px; margin-bottom: 26px;">
            <thead>
              <tr>
                <th><?php esc_html_e('Page / Repository', 'github-readme-page-sync'); ?></th>
                <th><?php esc_html_e('Branch', 'github-readme-page-sync'); ?></th>
                <th><?php esc_html_e('Cached Commit SHA', 'github-readme-page-sync'); ?></th>
                <th><?php esc_html_e('Last Checked', 'github-readme-page-sync'); ?></th>
                <th><?php esc_html_e('Shortcode', 'github-readme-page-sync'); ?></th>
                <th><?php esc_html_e('Actions', 'github-readme-page-sync'); ?></th>
              </tr>
            </thead>
            <tbody>
              <?php if (empty($pages)): ?>
                <tr><td colspan="6"><?php esc_html_e('No GitHub projects imported yet.', 'github-readme-page-sync'); ?></td></tr>
              <?php else: ?>
                <?php foreach ($pages as $p):
                    $repo    = (string) get_post_meta($p->ID, GHRPS_Sync_Manager::META_REPO, true);
                    $branch  = (string) get_post_meta($p->ID, GHRPS_Sync_Manager::META_BRANCH, true);
                    $sha     = (string) get_post_meta($p->ID, GHRPS_Sync_Manager::META_COMMIT_SHA, true);
                    $checked = (string) get_post_meta($p->ID, GHRPS_Sync_Manager::META_LAST_CHECKED, true);
                    $data    = get_post_meta($p->ID, GHRPS_Sync_Manager::META_CACHED_DATA, true);
                    $cmsg    = is_array($data) ? (string) ($data['latest_commit']['message'] ?? '') : '';
                    ?>
                    <tr>
                      <td>
                        <strong><a href="<?php echo esc_url(get_permalink($p->ID)); ?>" target="_blank"><?php echo esc_html(get_the_title($p->ID)); ?></a></strong><br />
                        <code><?php echo esc_html($repo); ?></code>
                      </td>
                      <td><code><?php echo esc_html($branch); ?></code></td>
                      <td>
                        <code><?php echo esc_html(substr($sha, 0, 7)); ?></code><br />
                        <small><?php echo esc_html(wp_trim_words($cmsg, 10)); ?></small>
                      </td>
                      <td><?php echo $checked !== '' ? esc_html(human_time_diff(strtotime($checked), time()) . ' ago') : '—'; ?></td>
                      <td><code>[github_project page_id="<?php echo (int) $p->ID; ?>"]</code></td>
                      <td style="white-space: nowrap;">
                        <a class="button button-small" href="<?php echo esc_url(get_edit_post_link($p->ID)); ?>"><?php esc_html_e('Edit', 'github-readme-page-sync'); ?></a>
                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline;">
                          <?php wp_nonce_field('ghrps_sync_page'); ?>
                          <input type="hidden" name="action" value="ghrps_sync_page" />
                          <input type="hidden" name="post_id" value="<?php echo (int) $p->ID; ?>" />
                          <button type="submit" class="button button-small"><?php esc_html_e('Sync', 'github-readme-page-sync'); ?></button>
                          <button type="submit" name="force" value="1" class="button button-small"><?php esc_html_e('Rebuild', 'github-readme-page-sync'); ?></button>
                        </form>
                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline;" onsubmit="return confirm('Move this project page to Trash?');">
                          <?php wp_nonce_field('ghrps_delete_page'); ?>
                          <input type="hidden" name="action" value="ghrps_delete_page" />
                          <input type="hidden" name="post_id" value="<?php echo (int) $p->ID; ?>" />
                          <button type="submit" class="button button-small button-link-delete"><?php esc_html_e('Trash', 'github-readme-page-sync'); ?></button>
                        </form>
                      </td>
                    </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>

          <!-- Settings & Webhook -->
          <div class="card" style="max-width: 920px; padding: 16px 20px;">
            <h2><?php esc_html_e('Sync, Cache & Webhook Settings', 'github-readme-page-sync'); ?></h2>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
              <?php wp_nonce_field('ghrps_save_settings'); ?>
              <input type="hidden" name="action" value="ghrps_save_settings" />
              <table class="form-table" role="presentation">
                <tr>
                  <th scope="row"><label for="ghrps_tok"><?php esc_html_e('GitHub Personal Access Token (optional)', 'github-readme-page-sync'); ?></label></th>
                  <td>
                    <input id="ghrps_tok" name="github_token" type="password" class="regular-text" value="<?php echo esc_attr((string) $settings['github_token']); ?>" autocomplete="new-password" />
                    <p class="description"><?php esc_html_e('Optional. Raises GitHub API limit from 60/hr to 5,000/hr and enables private repo imports.', 'github-readme-page-sync'); ?></p>
                  </td>
                </tr>
                <tr>
                  <th scope="row"><label for="ghrps_int"><?php esc_html_e('Auto-Sync Schedule', 'github-readme-page-sync'); ?></label></th>
                  <td>
                    <select id="ghrps_int" name="sync_interval">
                      <option value="ghrps_15min" <?php selected($settings['sync_interval'], 'ghrps_15min'); ?>>Every 15 Minutes</option>
                      <option value="ghrps_30min" <?php selected($settings['sync_interval'], 'ghrps_30min'); ?>>Every 30 Minutes</option>
                      <option value="hourly" <?php selected($settings['sync_interval'], 'hourly'); ?>>Hourly</option>
                      <option value="twicedaily" <?php selected($settings['sync_interval'], 'twicedaily'); ?>>Twice Daily</option>
                      <option value="daily" <?php selected($settings['sync_interval'], 'daily'); ?>>Daily</option>
                      <option value="manual" <?php selected($settings['sync_interval'], 'manual'); ?>>Manual / Webhook Only</option>
                    </select>
                  </td>
                </tr>
                <tr>
                  <th scope="row"><label for="ghrps_lim"><?php esc_html_e('Recent Commits Displayed', 'github-readme-page-sync'); ?></label></th>
                  <td><input id="ghrps_lim" name="commit_limit" type="number" min="1" max="25" class="small-text" value="<?php echo (int) $settings['commit_limit']; ?>" /></td>
                </tr>
                <tr>
                  <th scope="row"><?php esc_html_e('Default Sections', 'github-readme-page-sync'); ?></th>
                  <td>
                    <label><input type="checkbox" name="show_meta_bar" value="1" <?php checked($settings['show_meta_bar'], 1); ?> /> <?php esc_html_e('Show Repository Meta Bar (Branch, Commit SHA, Stars)', 'github-readme-page-sync'); ?></label><br />
                    <label><input type="checkbox" name="show_releases" value="1" <?php checked($settings['show_releases'], 1); ?> /> <?php esc_html_e('Show Latest Release & Asset Downloads', 'github-readme-page-sync'); ?></label><br />
                    <label><input type="checkbox" name="show_commits" value="1" <?php checked($settings['show_commits'], 1); ?> /> <?php esc_html_e('Show Recent Changes (Commits) List', 'github-readme-page-sync'); ?></label>
                  </td>
                </tr>
                <tr>
                  <th scope="row"><label for="ghrps_wh"><?php esc_html_e('Instant Push Webhook URL', 'github-readme-page-sync'); ?></label></th>
                  <td>
                    <input id="ghrps_wh" type="text" readonly class="large-text code" value="<?php echo esc_attr($webhook); ?>" />
                    <p class="description"><?php esc_html_e('Optional: Add this URL under GitHub Repo -> Settings -> Webhooks (Content type: application/json, Event: Just the push event) for instant updates on every push.', 'github-readme-page-sync'); ?></p>
                  </td>
                </tr>
                <tr>
                  <th scope="row"><label for="ghrps_whs"><?php esc_html_e('Webhook Secret (optional)', 'github-readme-page-sync'); ?></label></th>
                  <td><input id="ghrps_whs" name="webhook_secret" type="password" class="regular-text" value="<?php echo esc_attr((string) $settings['webhook_secret']); ?>" autocomplete="new-password" /></td>
                </tr>
              </table>
              <?php submit_button(__('Save Settings', 'github-readme-page-sync')); ?>
            </form>
          </div>
        </div>
        <?php
    }
}
