# Configuration

Everything you can set, with its default. The tables below are checked against the code on every pull request, so a setting that is added, removed or re-defaulted without updating this page fails CI.

The service is configured with environment variables: the `.env` next to your `docker-compose.yml`, copied from [`.env.example`](https://github.com/solarssk/wp-critical-css/blob/main/.env.example). Docker reads it when the container is created, so apply a change with `docker compose up -d`; a plain `docker restart` does not re-read it. Configure the plugin in wp-admin or by file.

## Service settings

| Variable | Required | Default | What it does |
|---|---|---|---|
| `PORT` | no | `3939` | Port the service listens on. The image's built-in health check follows it. |
| `SHARED_SECRET` | yes | - | The secret that authenticates both directions: callers of `/generate` and `/sweep` must send it as `X-WPCC-Secret`, and the service sends it to WordPress when it delivers CSS. Use `openssl rand -hex 32`. Match the active WordPress secret saved in Connection, or `WPCC_SHARED_SECRET` in `wp-config.php` when no dashboard override exists. Compared in constant time. |
| `WP_RECEIVER_URL` | yes | - | Where the generated CSS is delivered: your WordPress REST endpoint, normally `http://wordpress:80/wp-json/wpcc/v1/critical-css` over the internal Docker network. A private address is fine here, it is trusted configuration. A network error or a 5xx answer is retried (3 attempts); a 4xx answer is not. |
| `ALLOWED_HOSTNAME` | yes | - | Your site's hostname, no scheme. Only URLs on exactly this hostname are rendered; anything else is refused. This is what stops a leaked secret from turning the service into an open proxy. |
| `SITE_SITEMAP_URL` | for the sweep | - | Your sitemap index. Without it the daily sweep does not run and `POST /sweep` finds nothing. |
| `SWEEP_CRON` | no | `0 3 * * *` | When the daily sweep runs, in cron syntax and the container's local time. |
| `SWEEP_ENABLED` | no | `true` | Set to `false` to switch off the scheduled sweep. `POST /sweep` still works. |
| `SWEEP_DELAY_MS` | no | `5000` | Pause between URLs the sweep adds to the queue, in milliseconds. Keeps Chrome from processing a whole back catalogue in one burst. |
| `MAX_QUEUE_LENGTH` | no | `500` | Ceiling for the in-memory queue. Must be a positive integer; anything else stops the service at start. When the queue is full, `POST /generate` answers `503` with `Retry-After: 30` and a sweep stops early (the rest is picked up by the next sweep). |

## Set by the image

These are baked into the image. Leave them alone unless you know why.

| Variable | Required | Default | What it does |
|---|---|---|---|
| `NODE_ENV` | no | `production` | Puts Express in production mode. The service also never returns a stack trace on its own, whatever this is set to. |
| `UV_THREADPOOL_SIZE` | no | `16` | Sizes the thread pool that the service's name lookups share. The local network proxy (see [Security Overview](Security-Overview)) uses at most half of it, so lowering it only makes its lookups queue for longer. |
| `XDG_CONFIG_HOME` | no | `/tmp/cc-config` | Chrome writes its Crashpad data here. Keep this directory writable when the root filesystem is read-only. |
| `XDG_CACHE_HOME` | no | `/tmp/cc-cache` | Writable Chrome runtime cache. The installed browser stays in the image. |
| `PUPPETEER_CHROME_VERSION` | no | the pinned Stable build | The Chrome build the image carries. It changes only with a release; see [Upgrading and Releases](Upgrading-and-Releases). The other `PUPPETEER_*` variables in the image belong to the same pin. |

## WordPress settings

Once the generator is running and the plugin is active, open **Settings → Critical CSS**. Enter the final URL ending in `/generate` and the matching `SHARED_SECRET`, then choose **Test and save**. To change either value later, open **Connection → Edit connection** and enter both again. See [Settings and diagnostics](Install-the-Plugin#settings-and-diagnostics) for automatic request scope, scheduling delay and response timeout.

After rotating WordPress salts, re-enter the connection if the saved credentials cannot be decrypted. Due jobs retry twice. A generator callback that exhausted its retries during the interruption cannot be replayed by reconnecting. Check **Overview** and regenerate affected versions marked **Failed** or **No confirmation** (shown after one hour).

The form requires an administrator (network administrator on multisite) and PHP Sodium. Use HTTPS. On trusted networks, HTTP accepts a private IPv4 address or a single-label Docker service name. Before each check or job, WordPress queries the absolute service name for A and AAAA records. It requires a private IPv4 address and rejects public addresses, including public IPv6. The HTTP request uses the checked IP directly. For name-based virtual hosts, IPv6-only services or hosts without PHP DNS support, use HTTPS. Use 16–512 printable ASCII characters without spaces. WordPress checks the sibling `/status` endpoint before saving. A failed test leaves the previous pair active. Configure the generator separately, including its receiver URL.

The saved pair overrides both connection constants for this site. WordPress stores it encrypted in a non-autoloaded option. If authentication salts change, re-enter the pair. **Restore wp-config.php** removes the override. Without a file secret, **Disconnect** returns to setup.

To configure by file, define these constants in `wp-config.php` above the stop editing line.

| Constant | Required | Default | What it does |
|---|---|---|---|
| `WPCC_SHARED_SECRET` | no | - | Required for file configuration only. Match `SHARED_SECRET`. Without either configuration, the receiver answers 503 and existing CSS stays available. |
| `WPCC_GENERATOR_URL` | no | `http://critical-css-service:3939/generate` | Where the plugin sends "render this URL". Change it if your service container has another name or port. Plain HTTP is intentional: this call stays on the internal Docker network. |
| `WPCC_RECEIVER_MAX_CSS_BYTES` | no | `524288` | Largest accepted size of each CSS field (512 KB). A bigger delivery is refused with `413`; the response reports both sizes and the limit. |
| `WPCC_RECEIVER_RATE_LIMIT` | no | `60` | Requests allowed per window. Applies twice: to failed secret checks per caller IP (brute-force throttle) and, as one global cap, to every authenticated delivery, accepted or not. Over the limit answers `429`. |
| `WPCC_RECEIVER_RATE_WINDOW` | no | `60` | Length of that window in seconds. |
| `WPCC_BREAKPOINT` | no | `782` | Width in pixels where mobile CSS ends and desktop CSS starts: mobile CSS is wrapped in `max-width: 782px`, desktop CSS in `min-width: 783px`. 782 is WordPress core's own admin breakpoint; the service renders and prunes media queries for exactly the ranges 0-782 px and 783 px and up, and cannot see this constant. If you change it, queries that are needed between 783 px and your breakpoint can be dropped from the critical CSS, so pages may flash unstyled content. Change it only if you accept that. |

## Endpoints

| Method | Path | Served by | What it does |
|---|---|---|---|
| `GET` | `/health` | service | Liveness and queue state: `status`, `queueLength`, `queueFull`, `processing`. No secret needed, it carries nothing sensitive. |
| `POST` | `/status` | service | Authenticated connection check. Send `X-WPCC-Secret` to read the generator version, queue length, capacity and processing state without starting work. |
| `POST` | `/generate` | service | Queue one URL for rendering. Body `{"url": "..."}`, header `X-WPCC-Secret`. Answers `202` (`queued` or `already queued`), `400` (URL missing or not on `ALLOWED_HOSTNAME`), `403` (wrong secret) or `503` (queue full, retry after 30 seconds). |
| `POST` | `/sweep` | service | Start a sitemap sweep now. Header `X-WPCC-Secret`. Answers `202` immediately and works in the background; `403` for a wrong secret. |
| `POST` | `/wp-json/wpcc/v1/critical-css` | WordPress plugin | Where the service delivers CSS. Authenticated by the shared secret, size-capped and rate-limited. Anyone on the internet can reach it like any WordPress REST route, so see [Security Overview](Security-Overview). |

## Limits are not settings

The sizes, counts and times the service holds a page and its stylesheets to (10 MiB for the page, 2 MiB for a stylesheet, 100 stylesheets, 5 redirects, 60 seconds for the whole load, ...) are fixed in the code. No environment variable changes them; they are listed under [How a page is loaded](How-It-Works#how-a-page-is-loaded).
