=== GitHub README Page Sync ===
Contributors: mindcripplingentertainment
Tags: github, readme, markdown, documentation, portfolio
Requires at least: 6.0
Tested up to: 6.7
Requires PHP: 8.0
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Import any GitHub repository URL into a WordPress page with rendered README.md, recent commits, and release assets — tracked and cached by commit SHA.

== Description ==

**GitHub README Page Sync** connects any GitHub repository to WordPress:

* **One-Click Repository Import:** Paste a GitHub URL (`https://github.com/owner/repo` or `owner/repo`), pick an optional branch and any Page Template from your active theme, and create a synced WordPress page automatically.
* **Commit-SHA Cache Tracking:** Caches the rendered `README.md`, recent commits/changes list, and latest GitHub Release assets, tracking the branch's latest commit SHA (with HTTP `ETag` / `304 Not Modified` support so unchanged branches do not waste GitHub API quota).
* **Automatic Page & Front-Page Cache Flushing:** When a new commit lands on the tracked branch (via WP-Cron or the built-in GitHub Push Webhook), the plugin refreshes the project page, clears WordPress post/front-page caches, purges popular caching plugins (WP Super Cache, W3 Total Cache, WP Rocket, LiteSpeed Cache, Nginx Helper), and fires the `ghrps_project_updated` action hook.
* **Works with ANY WordPress Theme:** Uses minimal, theme-inheriting CSS (`currentColor` & `color-mix`) so it adapts seamlessly to light themes, dark themes, classic themes, and block themes.
* **Drop Into Any Page or Template:** Use the `[github_project]` shortcode (e.g. `[github_project repo="owner/repo" branch="main"]`) or the **GitHub Project (README & Changes)** Gutenberg block anywhere on your site.

== Installation ==

1. Upload `github-readme-page-sync.zip` via **Plugins → Add New → Upload Plugin**, or extract to `/wp-content/plugins/github-readme-page-sync/`.
2. Activate the plugin in **Plugins**.
3. Open **GitHub Projects** in the WordPress Admin sidebar, paste a GitHub repository URL, and click **Import & Create/Update Page**.
4. *(Optional)* Add a GitHub Personal Access Token under **Settings** to raise the API rate limit from 60/hr to 5,000/hr or sync private repositories, or configure the instant Push Webhook URL in your GitHub repository settings.

== Shortcode Usage ==

* On an imported project page: `[github_project]`
* Drop any repo into any page/template: `[github_project repo="owner/repo" branch="main"]`
* Toggle sections: `[github_project repo="owner/repo" show_meta="1" show_releases="1" show_commits="1" show_readme="1"]`

== Changelog ==

= 1.0.0 =
* Initial public release.
