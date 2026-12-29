<?php
/**
 * Lightweight, zero-dependency GitHub Flavored Markdown -> sanitized HTML renderer.
 * Automatically rewrites relative README image and link paths to raw.githubusercontent.com / github.com.
 *
 * @package GHRPS
 */

if (!defined('ABSPATH')) {
    exit;
}

class GHRPS_Markdown {

    public static function to_html(string $markdown, string $owner, string $repo, string $branch): string {
        $md = str_replace(["\r\n", "\r"], "\n", $markdown);
        $lines = explode("\n", $md);
        $out = [];
        $in_code = false;
        $code_lang = '';
        $code_buf = [];
        $in_ul = false;
        $in_ol = false;
        $in_quote = false;
        $in_table = false;
        $table_rows = [];

        $flush_lists = static function () use (&$out, &$in_ul, &$in_ol, &$in_quote): void {
            if ($in_ul) {
                $out[] = '</ul>';
                $in_ul = false;
            }
            if ($in_ol) {
                $out[] = '</ol>';
                $in_ol = false;
            }
            if ($in_quote) {
                $out[] = '</blockquote>';
                $in_quote = false;
            }
        };

        $flush_table = static function () use (&$out, &$in_table, &$table_rows, $owner, $repo, $branch): void {
            if (!$in_table || empty($table_rows)) {
                $in_table = false;
                $table_rows = [];
                return;
            }
            $html = '<div class="ghrps-table-wrap"><table>';
            foreach ($table_rows as $idx => $cells) {
                if ($idx === 1 && self::is_table_divider($cells)) {
                    continue;
                }
                $tag = ($idx === 0) ? 'th' : 'td';
                if ($idx === 0) {
                    $html .= '<thead>';
                } elseif ($idx === 2 || ($idx === 1 && !self::is_table_divider($cells))) {
                    $html .= '<tbody>';
                }
                $html .= '<tr>';
                foreach ($cells as $cell) {
                    $html .= '<' . $tag . '>' . self::inline(trim($cell), $owner, $repo, $branch) . '</' . $tag . '>';
                }
                $html .= '</tr>';
                if ($idx === 0) {
                    $html .= '</thead>';
                }
            }
            $html .= '</tbody></table></div>';
            $out[] = $html;
            $in_table = false;
            $table_rows = [];
        };

        foreach ($lines as $line) {
            // Fenced code blocks
            if (preg_match('/^\s*```([A-Za-z0-9_+-]*)\s*$/', $line, $m)) {
                if (!$in_code) {
                    $flush_lists();
                    $flush_table();
                    $in_code = true;
                    $code_lang = $m[1] ?? '';
                    $code_buf = [];
                } else {
                    $cls = $code_lang !== '' ? ' class="language-' . esc_attr($code_lang) . '"' : '';
                    $out[] = '<pre><code' . $cls . '>' . esc_html(implode("\n", $code_buf)) . '</code></pre>';
                    $in_code = false;
                    $code_lang = '';
                    $code_buf = [];
                }
                continue;
            }
            if ($in_code) {
                $code_buf[] = $line;
                continue;
            }

            $trimmed = trim($line);

            // Blank line
            if ($trimmed === '') {
                $flush_lists();
                $flush_table();
                continue;
            }

            // Pipe table row
            if (str_contains($trimmed, '|') && preg_match('/^\|?.+\|.+\|?$/', $trimmed)) {
                $flush_lists();
                $in_table = true;
                $clean = trim($trimmed, '|');
                $table_rows[] = explode('|', $clean);
                continue;
            } elseif ($in_table) {
                $flush_table();
            }

            // Horizontal rule
            if (preg_match('/^(?:-{3,}|\*{3,}|_{3,})$/', $trimmed)) {
                $flush_lists();
                $out[] = '<hr />';
                continue;
            }

            // Headings (# to ######)
            if (preg_match('/^(#{1,6})\s+(.+)$/', $trimmed, $m)) {
                $flush_lists();
                $lvl = min(6, max(1, strlen($m[1])));
                // Shift H1 down to H2 inside WP page content for better SEO/accessibility
                $tag_lvl = min(6, $lvl + 1);
                $out[] = sprintf('<h%d>%s</h%d>', $tag_lvl, self::inline(trim($m[2]), $owner, $repo, $branch), $tag_lvl);
                continue;
            }

            // Blockquote
            if (preg_match('/^>\s?(.*)$/', $trimmed, $m)) {
                if ($in_ul) {
                    $out[] = '</ul>';
                    $in_ul = false;
                }
                if ($in_ol) {
                    $out[] = '</ol>';
                    $in_ol = false;
                }
                if (!$in_quote) {
                    $out[] = '<blockquote>';
                    $in_quote = true;
                }
                $out[] = '<p>' . self::inline($m[1], $owner, $repo, $branch) . '</p>';
                continue;
            } elseif ($in_quote) {
                $out[] = '</blockquote>';
                $in_quote = false;
            }

            // Unordered list
            if (preg_match('/^\s*[-*+]\s+(.+)$/', $line, $m)) {
                if ($in_ol) {
                    $out[] = '</ol>';
                    $in_ol = false;
                }
                if (!$in_ul) {
                    $out[] = '<ul>';
                    $in_ul = true;
                }
                $out[] = '<li>' . self::inline($m[1], $owner, $repo, $branch) . '</li>';
                continue;
            }

            // Ordered list
            if (preg_match('/^\s*\d+\.\s+(.+)$/', $line, $m)) {
                if ($in_ul) {
                    $out[] = '</ul>';
                    $in_ul = false;
                }
                if (!$in_ol) {
                    $out[] = '<ol>';
                    $in_ol = true;
                }
                $out[] = '<li>' . self::inline($m[1], $owner, $repo, $branch) . '</li>';
                continue;
            }

            $flush_lists();
            $out[] = '<p>' . self::inline($trimmed, $owner, $repo, $branch) . '</p>';
        }

        if ($in_code) {
            $out[] = '<pre><code>' . esc_html(implode("\n", $code_buf)) . '</code></pre>';
        }
        $flush_lists();
        $flush_table();

        return wp_kses_post(implode("\n", $out));
    }

    private static function is_table_divider(array $cells): bool {
        foreach ($cells as $c) {
            if (!preg_match('/^\s*:?-{2,}:?\s*$/', $c)) {
                return false;
            }
        }
        return true;
    }

    private static function inline(string $text, string $owner, string $repo, string $branch): string {
        $text = esc_html($text);

        // Inline code `code`
        $text = preg_replace_callback('/`([^`]+)`/', static fn($m) => '<code>' . $m[1] . '</code>', $text) ?? $text;

        // Images ![alt](url)
        $text = preg_replace_callback('/!\[([^\]]*)\]\(([^)\s]+)(?:\s+&quot;[^&]*&quot;)?\)/', static function ($m) use ($owner, $repo, $branch) {
            $alt = $m[1];
            $src = self::resolve_url(html_entity_decode($m[2], ENT_QUOTES, 'UTF-8'), $owner, $repo, $branch, true);
            return '<img src="' . esc_url($src) . '" alt="' . esc_attr($alt) . '" loading="lazy" />';
        }, $text) ?? $text;

        // Links [label](url)
        $text = preg_replace_callback('/\[([^\]]+)\]\(([^)\s]+)\)/', static function ($m) use ($owner, $repo, $branch) {
            $label = $m[1];
            $href  = self::resolve_url(html_entity_decode($m[2], ENT_QUOTES, 'UTF-8'), $owner, $repo, $branch, false);
            $ext   = str_starts_with($href, 'http') ? ' target="_blank" rel="noopener noreferrer"' : '';
            return '<a href="' . esc_url($href) . '"' . $ext . '>' . $label . '</a>';
        }, $text) ?? $text;

        // Bold **text** and Italic *text*
        $text = preg_replace('/\*\*([^*]+)\*\*/', '<strong>$1</strong>', $text) ?? $text;
        $text = preg_replace('/(?<!\*)\*([^*]+)\*(?!\*)/', '<em>$1</em>', $text) ?? $text;

        return $text;
    }

    private static function resolve_url(string $url, string $owner, string $repo, string $branch, bool $is_image): string {
        $u = trim($url);
        if ($u === '' || str_starts_with($u, '#') || preg_match('#^(?:https?:|mailto:)#i', $u)) {
            return $u;
        }
        $clean = ltrim(preg_replace('#^\./#', '', $u) ?? $u, '/');
        if ($is_image) {
            return sprintf('https://raw.githubusercontent.com/%s/%s/%s/%s', rawurlencode($owner), rawurlencode($repo), rawurlencode($branch), $clean);
        }
        return sprintf('https://github.com/%s/%s/blob/%s/%s', rawurlencode($owner), rawurlencode($repo), rawurlencode($branch), $clean);
    }
}
