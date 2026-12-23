=== WP Critical CSS ===
Contributors: solarssk
Tags: performance, critical-css, page-speed, core-web-vitals, self-hosted
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.3.2
License: MIT
License URI: https://opensource.org/licenses/MIT

Self-hosted critical CSS generator: inlines above-the-fold CSS per post/page and defers the rest, via a companion Node/Puppeteer service.

== Description ==

WP Critical CSS generates first-screen styles on your own infrastructure and retains the full stylesheet for later loading. A real headless browser renders each URL and extracts the above-the-fold CSS for mobile and desktop viewports; this plugin stores that CSS per post/page (or, for the homepage, as site options - see below) and inlines it into `<style id="wpcc-critical-css">` on the matching request, deferring the theme's regular stylesheets via the standard `media="print"` + `onload` swap.

This is **not distributed through the WordPress.org plugin directory** - it's installed manually from a GitHub Release zip (`Plugins > Add New Plugin > Upload Plugin` in wp-admin). See the [project README](https://github.com/solarssk/wp-critical-css) for the full architecture and [docs/DEPLOYMENT.md](https://github.com/solarssk/wp-critical-css/blob/main/docs/DEPLOYMENT.md) for the deployment walkthrough, including the companion `critical-css-service` container this plugin talks to.

= External services =

Optional release checks are off by default. When enabled in Settings, WordPress requests public release information from api.github.com during plugin update checks. GitHub receives the server IP and a generic plugin user agent. The request contains no site URL, posts or generator credentials. See [GitHub terms](https://docs.github.com/en/site-policy/github-terms/github-terms-of-service) and [privacy statement](https://docs.github.com/en/site-policy/privacy-policies/github-general-privacy-statement).

The generator runs on your infrastructure. It receives page URLs and the shared secret to generate CSS and report status.

= Requirements =

* The matching generator secret, stored through the dashboard (requires PHP Sodium) or configured with `WPCC_SHARED_SECRET` in `wp-config.php`.
* The companion `critical-css-service` container reachable from WordPress - see [docs/DEPLOYMENT.md](https://github.com/solarssk/wp-critical-css/blob/main/docs/DEPLOYMENT.md).

== Installation ==

1. Download `wp-critical-css-X.Y.Z.zip` from a [GitHub Release](https://github.com/solarssk/wp-critical-css/releases).
2. In wp-admin, go to `Plugins > Add New Plugin > Upload Plugin` and select the zip.
3. Activate the plugin.
4. Deploy the companion service. Once the generator is running and the plugin is active, open **Settings → Critical CSS**. Enter the final URL ending in `/generate` and the matching `SHARED_SECRET`, then choose **Test and save**. To change either value later, open **Connection** and enter both again.

5. Open Settings > Critical CSS, check the connection, then select a published page and choose Regenerate. Use Settings to tune automatic requests, Diagnostics to inspect scheduling and delivery, and Help to review an environment summary before reporting a bug. A queued status confirms admission. Ready indicates that both styles are available.

== Frequently Asked Questions ==

= Why isn't this on the WordPress.org plugin directory? =

It's a small, self-hosted companion to a specific Node/Puppeteer service (also in this repo) rather than a general-purpose plugin meant for the broader WordPress.org audience - see the main project README for the full architecture.

= What does the shared secret protect? =

The REST route this plugin registers (`wpcc/v1/critical-css`) is how the companion service delivers generated CSS back to WordPress. The configured shared secret is the sole authentication gate on that route (checked with a timing-safe comparison); see [docs/SECURITY-CONTROLS.md](https://github.com/solarssk/wp-critical-css/blob/main/docs/SECURITY-CONTROLS.md) for the full threat model.

== Changelog ==

= 0.3.2 =
* Enable optional GitHub release notifications in Settings and review changes in Plugins.
* Check the generator version in Diagnostics and see when it differs from the plugin.

= 0.3.1 =
* WordPress admin notices appear above the logo during setup and on all dashboard tabs.
* Update the generator to 0.3.1 for Chrome startup on read-only containers.

= 0.3.0 =
* Adds setup, page status, bulk actions and an activity log under Settings > Critical CSS.
* Tracks each render request, migrates pending WP-Cron jobs and retries temporary queue failures.
* Requires final endpoint URLs without redirects. Update the generator to 0.3.0 before the plugin.

See [CHANGELOG.md](https://github.com/solarssk/wp-critical-css/blob/main/CHANGELOG.md) in the main repository.
