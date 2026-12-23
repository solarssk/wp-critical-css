# Install the Plugin

You can install and configure the plugin entirely in wp-admin.

## Install

1. Download `wp-critical-css-X.Y.Z.zip` from the [releases page](https://github.com/solarssk/wp-critical-css/releases). The file name has no `v`.
2. In wp-admin go to **Plugins > Add New Plugin > Upload Plugin**, choose the zip and click **Install Now**.
3. Click **Activate**.

Once the generator is running and the plugin is active, open **Settings → Critical CSS**. Enter the final URL ending in `/generate` and the matching `SHARED_SECRET`, then choose **Test and save**. To change either value later, open **Connection** and enter both again.

## What the plugin does

- Listens for a post or page being published or updated and asks the service to render it, through WP-Cron, so saving is never slowed down.
- Exposes the REST route `/wp-json/wpcc/v1/critical-css`, where the service delivers its result.
- Inlines the stored CSS into the page and defers the page's stylesheets.

Until configured, WordPress sends no generation requests and rejects deliveries. See [Configuration](Configuration#wordpress-settings) for file-based settings and credential storage.

## Verify the download (optional)

Releases from 0.2.7 on carry a keyless [Sigstore](https://www.sigstore.dev/) signature for the zip, attached to the same release as `wp-critical-css-X.Y.Z.zip.sigstore.json`. With [cosign](https://docs.sigstore.dev/cosign/system_config/installation/) v3, in the folder with both files:

```bash
VERSION=X.Y.Z   # the version you downloaded
cosign verify-blob \
  --bundle "wp-critical-css-${VERSION}.zip.sigstore.json" \
  --certificate-identity "https://github.com/solarssk/wp-critical-css/.github/workflows/publish-plugin.yml@refs/tags/v${VERSION}" \
  --certificate-oidc-issuer "https://token.actions.githubusercontent.com" \
  "wp-critical-css-${VERSION}.zip"
```

`Verified OK` means the zip is byte-identical to the one the release workflow signed for that tag.

- A release **without** a `.sigstore.json` asset is unsigned: every release before 0.2.7, and any release whose signing step failed (signing is deliberately best effort, so a Sigstore outage cannot stop a release).
- If the command fails with `none of the expected identities matched`, the zip was re-published from `main` instead of from the tag. The [deployment guide](https://github.com/solarssk/wp-critical-css/blob/main/docs/DEPLOYMENT.md#5-install-the-plugin) has the identity pattern for that case.
- Verification needs network access to the Sigstore trust root.

From 0.2.11 the plugin zip also has signed build provenance. Download its `wp-critical-css-X.Y.Z.zip.attestation.json` asset and verify it with the GitHub CLI:

```bash
VERSION=X.Y.Z
gh attestation verify "wp-critical-css-${VERSION}.zip" \
  --repo solarssk/wp-critical-css \
  --bundle "wp-critical-css-${VERSION}.zip.attestation.json" \
  --signer-workflow solarssk/wp-critical-css/.github/workflows/publish-plugin.yml \
  --source-ref "refs/tags/v${VERSION}" \
  --deny-self-hosted-runners
```

This verifies the artifact digest, the workflow, the source tag and the GitHub-hosted runner. The companion `.zip.intoto.jsonl` asset contains the same signed in-toto DSSE envelope; use the full `.attestation.json` bundle for the command above. Provenance is best effort, like signing: if the assets are absent, the release has no attached provenance. See the [deployment guide](https://github.com/solarssk/wp-critical-css/blob/main/docs/DEPLOYMENT.md#5-install-the-plugin) for retry constraints.

GitHub Artifact Attestations provides signed build provenance for the container image digest shared by GHCR and Docker Hub.

## Dashboard

On upgrade from 0.2.x, the plugin automatically tracks pending WordPress cron jobs at their original scheduled times. You do not need to resave posts or enable sitemap sweeps.

Open **Settings → Critical CSS** with an administrator account or use the Settings link beside the activated plugin. The first visit shows the connection form unless file settings are already active.

All dashboard tabs and setup share the same width and margins beside the admin menu. The URL and secret appear side by side when space allows. On small screens the settings stack in one column and buttons have larger touch targets. Action buttons follow the WordPress reading direction. They appear on the right in left-to-right interfaces and on the left in right-to-left interfaces.

**Check connection** tests the configured generator using its sibling /status endpoint. The queue reading expires after five minutes. Last delivery records the most recent receiver write since installing this version. Site Health also runs this check.

**Rows per page** shows 10, 15, 25 (default) or 50 entries in Overview and 15, 25 or 50 in Activity log. Changing the size returns to the first page with current filters. For more than five pages, enter a page number and choose **Go**. The checkbox beside **Posts and pages** selects only the visible rows. Selecting rows replaces search with bulk actions. Regeneration schedules groups of ten at 30-second intervals. A delayed WP-Cron runner can process several groups together. Moving to another page clears the selection. Choose Regenerate, Exclude, Include or Clear stored CSS. The editor sidebar links to a preselected row. Exclusion stops automatic requests and inline output for that post. A sweep can still refresh the stored copy. Clearing is not permanent if a render is already running. A partial result keeps regular stylesheets blocking. No confirmation means the request is over an hour old without a matching delivery.

## Settings and diagnostics

**Settings** controls automatic requests after a save. Limit them to posts or pages, or keep both (default). Start immediately by default or delay by 30 seconds, 2 minutes or 5 minutes to allow cache refresh. The first pending job keeps its schedule across repeated saves. Manual regeneration and sweeps ignore the automatic scope and delay. The response timeout for connection checks and queue admission is 3 seconds by default, with 5 and 10 seconds available. It does not change rendering time.

Under **Connection**, choose **Check connection** for a fresh HTTP status, response time and queue reading. The last delivery timestamp covers this site, including previous connections. Regenerate one page to confirm a new delivery. Use **Connection → Edit connection** to replace the URL and secret. Closing the editor discards unsaved input when JavaScript is enabled. The existing secret is never sent to the browser.

Open **Diagnostics** and run **Check connection**. Compare the generator queue with pending WordPress dispatches and retries. A job more than five minutes late warrants checking WP-Cron. If page-triggered cron is disabled, verify your external runner. A successful status check does not verify return delivery. Regenerate a page and check the last delivery time and Activity log. Diagnostics also shows receiver limits and detected integrations.

**Help** links to the GitHub bug template, existing issues, documentation and private reporting instructions. Review the environment summary before copying. It contains versions and integration availability only. If clipboard access is unavailable, copy the selected text manually. No report is sent by the plugin.

The settings let you pause save-triggered generation, keep stylesheets blocking for strict CSP, or disable automatic WP Rocket cache clearing. To keep specific styles blocking, enter up to 100 comma-separated WordPress stylesheet handles, such as `theme, forms`. Use the enqueue handle without the HTML ID suffix. Changing **Keep stylesheets blocking** or the set of blocking handles clears the WP Rocket page cache for the site once. Saving unchanged rules does not clear it. If automatic clearing is disabled or unavailable, the dashboard prompts you to clear the page cache manually. Clear any separate CDN cache of HTML as well. Elementor document saves use the same cron hook. Use **Save settings** below both cards to save all rules together.

In WPML’s **All languages** view, the list counts groups. Each published original is followed by its indented translations. Search matches any version and shows the whole group. **Groups per page** adapts to the number of active languages to keep the page within 50 rows (25 groups for two languages). Select individual rows to act on those versions only. If WPML does not supply its translation join, the list falls back to individual posts.

With WPML active, select the flag or code in **Language** to see published versions of one article. The original appears first, followed by its translations, each with its own CSS status and checkbox. **Back to posts and pages** restores the search, page and row count. The translation view shows up to 50 versions. The list covers published posts and pages, not an index of latest posts without a page ID.

## Activity log

Open **Settings → Critical CSS → Activity log** as an administrator. Filter by event and page title or #ID. Choose **Details** for guidance and retry options. Retry submits a fresh job for the current published page. A previous failure remains in the history. Check the latest event before retrying.

The success rate counts complete deliveries divided by complete, partial and failed outcomes over the past 24 hours. Intermediate retries are excluded. History covers at most 500 events over seven days. The label changes when the cap cuts the 24-hour window short. WordPress hides expired events immediately and removes them on writes and via WP-Cron. It stores IDs, timestamps, event types, predefined reasons or HTTP codes and render durations. Page titles come from WordPress when you open the log.

The log refreshes every 15 seconds while visible. Overview refreshes while listed jobs are pending. Open details, focused rows and selected items pause updates. **Check connection** still refreshes the queue reading separately. Install both 0.3.0 components together. If the receiver cannot be reached, check the generator container logs for delivery errors.
