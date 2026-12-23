# Official Node LTS base, pinned by digest. No preinstalled browser or compiler
# toolchain: Docker and npm updates no longer carry competing Chrome versions.
FROM node:24.24.0-bookworm-slim@sha256:115c0283a4266dd3efe6c0cd3841738842d8fd66fb8b4fd2eebbaee2ff7d27b8

USER root
WORKDIR /app

# Keep the existing runtime user/UID, production mode and DNS thread budget.
ENV NODE_ENV=production
ENV UV_THREADPOOL_SIZE=16

# Single source of truth for the browser: Chrome for Testing Stable.
# Renovate proposes this pin only; Dependabot manages npm and the Node base.
# The separate freshness workflow still alerts if Stable is >7 days ahead.
# Keep the ENV assignment on its own line for the independent CI assertion.
ENV PUPPETEER_CHROME_VERSION=159.0.8154.112
ENV PUPPETEER_CACHE_DIR=/home/pptruser/.cache/puppeteer \
	PUPPETEER_CHROME_HEADLESS_SHELL_SKIP_DOWNLOAD=true

RUN groupadd --system pptruser \
	&& useradd --uid 10042 --gid pptruser --groups audio,video --create-home --system pptruser \
	&& mkdir -p "$PUPPETEER_CACHE_DIR"

COPY --chown=pptruser:pptruser package.json package-lock.json ./

# No dependency lifecycle scripts. The explicit upstream Puppeteer CLI downloads
# exactly the full Chrome version above and installs the browser's own Debian
# dependencies from its deb.deps manifest (--install-deps). Fonts match the
# former upstream Puppeteer image; wget is used by HEALTHCHECK and unzip by
# Chrome's archive extractor. There is no second bundled browser to purge.
#
# APT_REFRESH must be directly above the apt layer, without a default. Publish
# uses the same run-specific value for its scan and push, refreshing Debian
# packages once. Upgrade the remaining installed packages now that the base is
# slim and the compiler/toolchain packages are absent; retain the Trivy gate.
# Chrome for Testing publishes no archive checksum; the download uses TLS
# and the binary hash is logged. Fail if the manifest or exact binary is absent,
# any dynamic library is missing, or its reported version does not match.
ARG APT_REFRESH
RUN apt-get update \
	&& apt-get install -y --no-install-recommends \
		ca-certificates unzip wget dbus dbus-x11 \
		fonts-ipafont-gothic fonts-wqy-zenhei fonts-thai-tlwg fonts-khmeros \
		fonts-kacst fonts-freefont-ttf \
	&& npm ci --omit=dev --ignore-scripts \
	&& node node_modules/puppeteer/lib/puppeteer/node/cli.js browsers install "chrome@${PUPPETEER_CHROME_VERSION}" --install-deps \
	&& apt-get upgrade -y --no-install-recommends \
	&& CHROME_BIN="$PUPPETEER_CACHE_DIR/chrome/linux-$PUPPETEER_CHROME_VERSION/chrome-linux64/chrome" \
	&& test -s "$(dirname "$CHROME_BIN")/deb.deps" \
	&& test -x "$CHROME_BIN" \
	&& test "$(find "$PUPPETEER_CACHE_DIR/chrome" -mindepth 1 -maxdepth 1 -type d -print)" = "$PUPPETEER_CACHE_DIR/chrome/linux-$PUPPETEER_CHROME_VERSION" \
	&& test ! -d "$PUPPETEER_CACHE_DIR/chrome-headless-shell" \
	&& ldd "$CHROME_BIN" > /tmp/wpcc-chrome-ldd \
	&& { ! grep -F 'not found' /tmp/wpcc-chrome-ldd || { cat /tmp/wpcc-chrome-ldd >&2; exit 1; }; } \
	&& rm -f /tmp/wpcc-chrome-ldd \
	&& "$CHROME_BIN" --version | grep -F "$PUPPETEER_CHROME_VERSION" \
	&& sha256sum "$CHROME_BIN" \
	&& rm -rf /var/lib/apt/lists/* /root/.npm \
		/usr/local/lib/node_modules/npm /usr/local/bin/npm /usr/local/bin/npx \
		/usr/local/bin/yarn /usr/local/bin/yarnpkg /opt/yarn-*

COPY --chown=pptruser:pptruser server.js lib.js ssrf-chromium.js ssrf-proxy.js stylesheets.js rebase.js page-fetch.js critical-css.js shared-css.js ./

# Chrome needs writable Crashpad and cache directories even with a temporary profile.
# Keep the installed browser in PUPPETEER_CACHE_DIR on the read-only root.
ENV XDG_CONFIG_HOME=/tmp/cc-config
ENV XDG_CACHE_HOME=/tmp/cc-cache

USER pptruser

EXPOSE 3939

# A plain Docker run also gets a health check, including a custom PORT.
HEALTHCHECK --interval=30s --timeout=10s --retries=3 \
	CMD wget -qO- "http://localhost:${PORT:-3939}/health" || exit 1

CMD ["node", "server.js"]
