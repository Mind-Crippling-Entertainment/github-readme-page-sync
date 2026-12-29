# GitHub README Page Sync (WordPress Plugin)

Open-source WordPress plugin (GPL-2.0-or-later) that imports any GitHub repository URL into a WordPress page—rendering its `README.md`, recent commits/changes, and latest GitHub Release downloads—while using the tracked branch's **commit SHA** (+ HTTP `ETag`) as a lightweight cache tracker.

## Highlights
- **Theme-Agnostic:** Works with *any* WordPress theme (light, dark, classic, or block themes) using semantic HTML and `currentColor`-based styling.
- **Drop Into Any Page or Template:**
  - Shortcode: `[github_project]` (on imported pages) or `[github_project repo="owner/repo" branch="main"]` on any page.
  - Gutenberg Block: **GitHub Project (README & Changes)** (`github-readme-page-sync/project`).
- **Commit-SHA Cache Tracker:** Polls `GET /repos/{owner}/{repo}/commits/{branch}` with `If-None-Match` ETags on WP-Cron (15 min / 30 min / Hourly / Daily / Manual) or via instant GitHub Push Webhook (`/wp-json/ghrps/v1/webhook`).
- **Automatic Cache Refresh:** When a new commit SHA is detected, updates the cached README, recent commits list, and release assets, flushes both the project page and the site's front-page cache (WP Super Cache, W3TC, WP Rocket, LiteSpeed, Nginx Helper), and fires `do_action('ghrps_project_updated', $post_id, $snapshot)` for custom theme integrations.
- **Relative Markdown Asset Rewriting:** Relative images and links in `README.md` are automatically rewritten to `raw.githubusercontent.com` and `github.com/blob/...`.

## Packaging for Release
Run:
```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File .\package_plugin.ps1
```
Produces `dist/github-readme-page-sync.zip` ready to upload in **WordPress Admin → Plugins → Add New → Upload Plugin** or publish on GitHub Releases / WordPress.org.
