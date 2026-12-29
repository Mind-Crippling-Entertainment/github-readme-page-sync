<?php
/**
 * GitHub REST API v3 Client with ETag / Commit-SHA caching support.
 *
 * @package GHRPS
 */

if (!defined('ABSPATH')) {
    exit;
}

class GHRPS_GitHub_Client {

    /**
     * Parse a GitHub URL or "owner/repo" string into ['owner' => ..., 'repo' => ..., 'branch' => ...].
     *
     * Supports:
     *   - https://github.com/owner/repo
     *   - https://github.com/owner/repo.git
     *   - https://github.com/owner/repo/tree/branch-name
     *   - owner/repo
     *
     * @return array|WP_Error
     */
    public static function parse_repo_url(string $input, string $branch_override = '') {
        $raw = trim($input);
        if ($raw === '') {
            return new WP_Error('ghrps_empty_url', __('Please enter a GitHub repository URL.', 'github-readme-page-sync'));
        }

        $owner  = '';
        $repo   = '';
        $branch = trim($branch_override);

        if (preg_match('#^https?://(?:www\.)?github\.com/([^/\s]+)/([^/\s#?]+)(?:/tree/([^/\s#?]+))?#i', $raw, $m)) {
            $owner = $m[1];
            $repo  = preg_replace('/\.git$/i', '', $m[2]);
            if ($branch === '' && !empty($m[3])) {
                $branch = $m[3];
            }
        } elseif (preg_match('#^([A-Za-z0-9_.-]+)/([A-Za-z0-9_.-]+)$#', $raw, $m)) {
            $owner = $m[1];
            $repo  = preg_replace('/\.git$/i', '', $m[2]);
        } else {
            return new WP_Error('ghrps_invalid_url', __('Invalid GitHub URL. Expected https://github.com/owner/repo or owner/repo.', 'github-readme-page-sync'));
        }

        return [
            'owner'  => sanitize_text_field($owner),
            'repo'   => sanitize_text_field($repo),
            'full'   => sanitize_text_field($owner . '/' . $repo),
            'branch' => sanitize_text_field($branch),
        ];
    }

    /**
     * Perform an authenticated or public GET request to GitHub REST API.
     *
     * @return array{status:int, body:mixed, etag:string, not_modified:bool}|WP_Error
     */
    public static function api_get(string $endpoint, string $etag = '') {
        $settings = ghrps_get_settings();
        $token    = trim((string) ($settings['github_token'] ?? ''));

        $headers = [
            'Accept'               => 'application/vnd.github+json',
            'X-GitHub-Api-Version' => '2022-11-28',
            'User-Agent'           => 'WordPress-GitHub-README-Page-Sync/' . GHRPS_VERSION,
        ];
        if ($token !== '') {
            $headers['Authorization'] = 'Bearer ' . $token;
        }
        if ($etag !== '') {
            $headers['If-None-Match'] = $etag;
        }

        $url  = 'https://api.github.com' . $endpoint;
        $resp = wp_remote_get($url, [
            'timeout' => 20,
            'headers' => $headers,
        ]);

        if (is_wp_error($resp)) {
            return $resp;
        }

        $code = (int) wp_remote_retrieve_response_code($resp);
        $new_etag = (string) wp_remote_retrieve_header($resp, 'etag');

        if ($code === 304) {
            return [
                'status'       => 304,
                'body'         => null,
                'etag'         => $etag,
                'not_modified' => true,
            ];
        }

        $raw_body = (string) wp_remote_retrieve_body($resp);
        $decoded  = json_decode($raw_body, true);

        if ($code < 200 || $code >= 300) {
            $msg = is_array($decoded) && !empty($decoded['message'])
                ? (string) $decoded['message']
                : ('HTTP ' . $code);
            return new WP_Error('ghrps_api_error', sprintf('GitHub API error (%s): %s', $endpoint, $msg), ['status' => $code]);
        }

        return [
            'status'       => $code,
            'body'         => $decoded,
            'etag'         => $new_etag,
            'not_modified' => false,
        ];
    }

    /**
     * Lightweight check of the branch HEAD commit SHA (supports ETag 304 for zero rate-limit cost).
     *
     * @return array{not_modified:bool, sha:string, etag:string, commit:array}|WP_Error
     */
    public static function fetch_branch_head(string $owner, string $repo, string $branch, string $etag = '') {
        $ep  = sprintf('/repos/%s/%s/commits/%s', rawurlencode($owner), rawurlencode($repo), rawurlencode($branch));
        $res = self::api_get($ep, $etag);
        if (is_wp_error($res)) {
            return $res;
        }
        if ($res['not_modified']) {
            return [
                'not_modified' => true,
                'sha'          => '',
                'etag'         => $res['etag'],
                'commit'       => [],
            ];
        }
        $body = is_array($res['body']) ? $res['body'] : [];
        return [
            'not_modified' => false,
            'sha'          => (string) ($body['sha'] ?? ''),
            'etag'         => $res['etag'],
            'commit'       => [
                'sha'     => (string) ($body['sha'] ?? ''),
                'message' => self::first_line((string) ($body['commit']['message'] ?? '')),
                'author'  => (string) ($body['commit']['author']['name'] ?? ($body['author']['login'] ?? '')),
                'date'    => (string) ($body['commit']['author']['date'] ?? ''),
                'url'     => (string) ($body['html_url'] ?? ''),
            ],
        ];
    }

    /**
     * Fetch full repository snapshot: metadata, README.md, recent commits on branch, and latest release.
     *
     * @return array|WP_Error
     */
    public static function fetch_full_snapshot(string $owner, string $repo, string $branch = '', int $commit_limit = 10) {
        $repo_res = self::api_get(sprintf('/repos/%s/%s', rawurlencode($owner), rawurlencode($repo)));
        if (is_wp_error($repo_res)) {
            return $repo_res;
        }
        $r = is_array($repo_res['body']) ? $repo_res['body'] : [];

        $resolved_branch = $branch !== '' ? $branch : (string) ($r['default_branch'] ?? 'main');
        $commit_limit    = max(1, min(30, $commit_limit));

        // 1. Recent commits on tracked branch
        $commits_ep  = sprintf('/repos/%s/%s/commits?sha=%s&per_page=%d', rawurlencode($owner), rawurlencode($repo), rawurlencode($resolved_branch), $commit_limit);
        $commits_res = self::api_get($commits_ep);
        $recent_commits = [];
        $latest_commit  = [
            'sha'     => '',
            'message' => '',
            'author'  => '',
            'date'    => '',
            'url'     => '',
        ];
        if (!is_wp_error($commits_res) && is_array($commits_res['body'])) {
            foreach ($commits_res['body'] as $idx => $c) {
                if (!is_array($c)) {
                    continue;
                }
                $item = [
                    'sha'     => (string) ($c['sha'] ?? ''),
                    'message' => self::first_line((string) ($c['commit']['message'] ?? '')),
                    'author'  => (string) ($c['commit']['author']['name'] ?? ($c['author']['login'] ?? '')),
                    'date'    => (string) ($c['commit']['author']['date'] ?? ''),
                    'url'     => (string) ($c['html_url'] ?? ''),
                ];
                if ($idx === 0) {
                    $latest_commit = $item;
                }
                $recent_commits[] = $item;
            }
        }

        // 2. README.md from tracked branch
        $readme_md   = '';
        $readme_html = '';
        $readme_res  = self::api_get(sprintf('/repos/%s/%s/readme?ref=%s', rawurlencode($owner), rawurlencode($repo), rawurlencode($resolved_branch)));
        if (!is_wp_error($readme_res) && is_array($readme_res['body']) && !empty($readme_res['body']['content'])) {
            $decoded_md = base64_decode(str_replace(["\r", "\n"], '', (string) $readme_res['body']['content']), true);
            if ($decoded_md !== false) {
                $readme_md   = $decoded_md;
                $readme_html = GHRPS_Markdown::to_html($readme_md, $owner, $repo, $resolved_branch);
            }
        }

        // 3. Latest release (optional — 404 is normal if repo has no releases)
        $latest_release = [];
        $rel_res = self::api_get(sprintf('/repos/%s/%s/releases/latest', rawurlencode($owner), rawurlencode($repo)));
        if (!is_wp_error($rel_res) && is_array($rel_res['body'])) {
            $rel = $rel_res['body'];
            $assets = [];
            if (!empty($rel['assets']) && is_array($rel['assets'])) {
                foreach ($rel['assets'] as $a) {
                    if (!is_array($a)) {
                        continue;
                    }
                    $assets[] = [
                        'name'           => (string) ($a['name'] ?? ''),
                        'download_url'   => (string) ($a['browser_download_url'] ?? ''),
                        'size'           => (int) ($a['size'] ?? 0),
                        'download_count' => (int) ($a['download_count'] ?? 0),
                    ];
                }
            }
            $latest_release = [
                'tag_name'     => (string) ($rel['tag_name'] ?? ''),
                'name'         => (string) ($rel['name'] ?? ($rel['tag_name'] ?? '')),
                'html_url'     => (string) ($rel['html_url'] ?? ''),
                'published_at' => (string) ($rel['published_at'] ?? ''),
                'assets'       => $assets,
            ];
        }

        // 4. Head ETag for future lightweight 304 polling
        $head_etag = '';
        $head_res  = self::fetch_branch_head($owner, $repo, $resolved_branch);
        if (!is_wp_error($head_res)) {
            $head_etag = (string) $head_res['etag'];
            if ($latest_commit['sha'] === '' && !empty($head_res['sha'])) {
                $latest_commit = $head_res['commit'];
            }
        }

        return [
            'owner'          => $owner,
            'repo'           => $repo,
            'full_name'      => (string) ($r['full_name'] ?? ($owner . '/' . $repo)),
            'name'           => (string) ($r['name'] ?? $repo),
            'description'    => (string) ($r['description'] ?? ''),
            'html_url'       => (string) ($r['html_url'] ?? ('https://github.com/' . $owner . '/' . $repo)),
            'homepage'       => (string) ($r['homepage'] ?? ''),
            'branch'         => $resolved_branch,
            'language'       => (string) ($r['language'] ?? ''),
            'license'        => (string) ($r['license']['spdx_id'] ?? ($r['license']['name'] ?? '')),
            'topics'         => is_array($r['topics'] ?? null) ? array_map('strval', $r['topics']) : [],
            'stars'          => (int) ($r['stargazers_count'] ?? 0),
            'forks'          => (int) ($r['forks_count'] ?? 0),
            'open_issues'    => (int) ($r['open_issues_count'] ?? 0),
            'updated_at'     => (string) ($r['pushed_at'] ?? ($r['updated_at'] ?? '')),
            'latest_commit'  => $latest_commit,
            'recent_commits' => $recent_commits,
            'latest_release' => $latest_release,
            'readme_html'    => $readme_html,
            'head_etag'      => $head_etag,
            'fetched_at'     => gmdate('c'),
        ];
    }

    private static function first_line(string $text): string {
        $lines = preg_split('/\r\n|\r|\n/', trim($text));
        return isset($lines[0]) ? trim($lines[0]) : '';
    }
}
