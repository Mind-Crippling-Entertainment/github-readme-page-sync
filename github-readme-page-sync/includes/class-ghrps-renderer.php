<?php
/**
 * Theme-Agnostic Shortcode `[github_project]` & Gutenberg Block `github-readme-page-sync/project`.
 * Adapts automatically to ANY WordPress theme (light, dark, classic, or block theme).
 *
 * @package GHRPS
 */

if (!defined('ABSPATH')) {
    exit;
}

class GHRPS_Renderer {

    public static function init(): void {
        add_shortcode('github_project', [__CLASS__, 'render_shortcode']);
        add_action('wp_enqueue_scripts', [__CLASS__, 'register_assets']);
        add_action('init', [__CLASS__, 'register_block']);
    }

    public static function register_assets(): void {
        wp_register_style(
            'ghrps-frontend',
            GHRPS_PLUGIN_URL . 'assets/css/ghrps-frontend.css',
            [],
            GHRPS_VERSION
        );
    }

    public static function register_block(): void {
        if (!function_exists('register_block_type')) {
            return;
        }
        wp_register_script(
            'ghrps-block-editor',
            GHRPS_PLUGIN_URL . 'assets/js/ghrps-block.js',
            ['wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components'],
            GHRPS_VERSION,
            true
        );

        register_block_type('github-readme-page-sync/project', [
            'editor_script'   => 'ghrps-block-editor',
            'render_callback' => [__CLASS__, 'render_shortcode'],
            'attributes'      => [
                'repo'          => ['type' => 'string', 'default' => ''],
                'branch'        => ['type' => 'string', 'default' => ''],
                'show_meta'     => ['type' => 'boolean', 'default' => true],
                'show_releases' => ['type' => 'boolean', 'default' => true],
                'show_commits'  => ['type' => 'boolean', 'default' => true],
                'show_readme'   => ['type' => 'boolean', 'default' => true],
            ],
        ]);
    }

    /**
     * Render a synced GitHub project or an inline `[github_project repo="owner/repo" branch="main"]`.
     */
    public static function render_shortcode($atts = []): string {
        $settings = ghrps_get_settings();
        $a = shortcode_atts([
            'repo'          => '',
            'branch'        => '',
            'page_id'       => 0,
            'show_meta'     => !empty($settings['show_meta_bar']) ? '1' : '0',
            'show_releases' => !empty($settings['show_releases']) ? '1' : '0',
            'show_commits'  => !empty($settings['show_commits']) ? '1' : '0',
            'show_readme'   => '1',
        ], is_array($atts) ? $atts : [], 'github_project');

        wp_enqueue_style('ghrps-frontend');

        $snapshot = null;
        $repo_arg = trim((string) $a['repo']);
        $branch   = trim((string) $a['branch']);
        $page_id  = (int) $a['page_id'];

        if ($repo_arg !== '') {
            // Check if this repo is already a synced WP page first
            $parsed = GHRPS_GitHub_Client::parse_repo_url($repo_arg, $branch);
            if (!is_wp_error($parsed)) {
                $existing_id = GHRPS_Sync_Manager::find_page_by_repo($parsed['full']);
                if ($existing_id > 0) {
                    $meta = get_post_meta($existing_id, GHRPS_Sync_Manager::META_CACHED_DATA, true);
                    if (is_array($meta)) {
                        $snapshot = $meta;
                    }
                }
            }
            if ($snapshot === null) {
                $res = GHRPS_Sync_Manager::get_inline_cached_snapshot($repo_arg, $branch);
                if (is_wp_error($res)) {
                    return '<div class="ghrps-notice">' . esc_html($res->get_error_message()) . '</div>';
                }
                $snapshot = $res;
            }
        } else {
            $target_id = $page_id > 0 ? $page_id : get_the_ID();
            if ($target_id > 0) {
                $meta = get_post_meta($target_id, GHRPS_Sync_Manager::META_CACHED_DATA, true);
                if (is_array($meta)) {
                    $snapshot = $meta;
                }
            }
        }

        if (!is_array($snapshot) || empty($snapshot['full_name'])) {
            return '<div class="ghrps-notice">' . esc_html__('No GitHub repository linked yet. Pass repo="owner/repo" or import this page via GitHub Projects.', 'github-readme-page-sync') . '</div>';
        }

        $show_meta     = self::is_truthy($a['show_meta']);
        $show_releases = self::is_truthy($a['show_releases']);
        $show_commits  = self::is_truthy($a['show_commits']);
        $show_readme   = self::is_truthy($a['show_readme']);

        $latest_commit  = is_array($snapshot['latest_commit'] ?? null) ? $snapshot['latest_commit'] : [];
        $recent_commits = is_array($snapshot['recent_commits'] ?? null) ? $snapshot['recent_commits'] : [];
        $release        = is_array($snapshot['latest_release'] ?? null) ? $snapshot['latest_release'] : [];

        ob_start();
        ?>
        <div class="ghrps-project" data-repo="<?php echo esc_attr((string) $snapshot['full_name']); ?>" data-sha="<?php echo esc_attr((string) ($latest_commit['sha'] ?? '')); ?>">

          <?php if ($show_meta): ?>
            <div class="ghrps-meta-bar">
              <div class="ghrps-meta-pills">
                <a class="ghrps-pill ghrps-pill-link" href="<?php echo esc_url((string) $snapshot['html_url']); ?>" target="_blank" rel="noopener noreferrer">
                  <?php echo esc_html((string) $snapshot['full_name']); ?> &nearr;
                </a>
                <?php if (!empty($snapshot['branch'])): ?>
                  <span class="ghrps-pill">Branch: <strong><?php echo esc_html((string) $snapshot['branch']); ?></strong></span>
                <?php endif; ?>
                <?php if (!empty($latest_commit['sha'])): ?>
                  <span class="ghrps-pill">Commit: <code><?php echo esc_html(substr((string) $latest_commit['sha'], 0, 7)); ?></code></span>
                <?php endif; ?>
                <?php if (!empty($snapshot['language'])): ?>
                  <span class="ghrps-pill"><?php echo esc_html((string) $snapshot['language']); ?></span>
                <?php endif; ?>
                <?php if (!empty($snapshot['license'])): ?>
                  <span class="ghrps-pill"><?php echo esc_html((string) $snapshot['license']); ?></span>
                <?php endif; ?>
                <span class="ghrps-pill">&#9733; <?php echo (int) ($snapshot['stars'] ?? 0); ?></span>
              </div>
              <?php if (!empty($snapshot['description'])): ?>
                <p class="ghrps-description"><?php echo esc_html((string) $snapshot['description']); ?></p>
              <?php endif; ?>
            </div>
          <?php endif; ?>

          <?php if ($show_releases && !empty($release['tag_name'])): ?>
            <section class="ghrps-section ghrps-release-box">
              <div class="ghrps-section-head">
                <h3><?php printf(esc_html__('Latest Release: %s', 'github-readme-page-sync'), esc_html((string) $release['tag_name'])); ?></h3>
                <?php if (!empty($release['html_url'])): ?>
                  <a class="ghrps-btn" href="<?php echo esc_url((string) $release['html_url']); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('View Release on GitHub', 'github-readme-page-sync'); ?> &nearr;</a>
                <?php endif; ?>
              </div>
              <?php if (!empty($release['assets']) && is_array($release['assets'])): ?>
                <div class="ghrps-asset-list">
                  <?php foreach ($release['assets'] as $asset): ?>
                    <a class="ghrps-asset-btn" href="<?php echo esc_url((string) $asset['download_url']); ?>" target="_blank" rel="noopener noreferrer">
                      <span><?php echo esc_html((string) $asset['name']); ?></span>
                      <?php if (!empty($asset['size'])): ?>
                        <small><?php echo esc_html(size_format((int) $asset['size'], 1)); ?></small>
                      <?php endif; ?>
                    </a>
                  <?php endforeach; ?>
                </div>
              <?php endif; ?>
            </section>
          <?php endif; ?>

          <?php if ($show_readme && !empty($snapshot['readme_html'])): ?>
            <section class="ghrps-section ghrps-readme">
              <?php echo wp_kses_post((string) $snapshot['readme_html']); ?>
            </section>
          <?php endif; ?>

          <?php if ($show_commits && !empty($recent_commits)): ?>
            <section class="ghrps-section ghrps-commits">
              <h3><?php printf(esc_html__('Recent Changes (%s)', 'github-readme-page-sync'), esc_html((string) ($snapshot['branch'] ?? 'main'))); ?></h3>
              <ul class="ghrps-commit-list">
                <?php foreach ($recent_commits as $c): ?>
                  <li>
                    <a class="ghrps-sha" href="<?php echo esc_url((string) ($c['url'] ?? '#')); ?>" target="_blank" rel="noopener noreferrer">
                      <code><?php echo esc_html(substr((string) ($c['sha'] ?? ''), 0, 7)); ?></code>
                    </a>
                    <span class="ghrps-commit-msg"><?php echo esc_html((string) ($c['message'] ?? '')); ?></span>
                    <span class="ghrps-commit-meta">
                      <?php echo esc_html((string) ($c['author'] ?? '')); ?>
                      <?php if (!empty($c['date'])): ?>
                        &bull; <?php echo esc_html(date_i18n(get_option('date_format'), strtotime((string) $c['date']))); ?>
                      <?php endif; ?>
                    </span>
                  </li>
                <?php endforeach; ?>
              </ul>
            </section>
          <?php endif; ?>

        </div>
        <?php
        return (string) ob_get_clean();
    }

    private static function is_truthy($val): bool {
        if (is_bool($val)) {
            return $val;
        }
        return in_array(strtolower(trim((string) $val)), ['1', 'true', 'yes', 'on'], true);
    }
}
