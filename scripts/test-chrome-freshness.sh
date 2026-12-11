#!/usr/bin/env bash
# Offline regression tests for the exact Stable gate and existing daily policy.
set -euo pipefail
tmp="$(mktemp -d)"
trap 'rm -rf -- "$tmp"' EXIT
printf '%s\n' '{"channels":{"Stable":{"version":"159.0.8154.59"},"Beta":{"version":"160.0.8195.19"}}}' > "$tmp/cft.json"
printf '%s\n' '[{"version":"159.0.8154.59","time":1796947200000}]' > "$tmp/releases.json"
export DOCKERFILE="$tmp/Dockerfile"
export CFT_URL="file://$tmp/cft.json"
export RELEASES_URL="file://$tmp/releases.json"
export CURL_PROTO="=file"
export NOW=1796976000
export MAX_AGE_DAYS=7
export GITHUB_STEP_SUMMARY=""
check() {
  local name="$1" pin="$2" strict="$3" expected="$4" result=0
  printf 'ENV PUPPETEER_CHROME_VERSION=%s\n' "$pin" > "$DOCKERFILE"
  REQUIRE_CURRENT_STABLE="$strict" bash scripts/check-chrome-freshness.sh > "$tmp/output" 2>&1 || result=$?
  if [[ "$result" != "$expected" ]]; then
    cat "$tmp/output" >&2
    echo "FAIL: $name (expected $expected, got $result)" >&2
    exit 1
  fi
  echo "PASS: $name"
}
check "current Stable accepted" 159.0.8154.59 1 0
check "Beta rejected before merge" 160.0.8195.19 1 1
check "Beta rejected by daily check" 160.0.8195.19 0 1
check "older pin rejected on pin change" 159.0.8154.58 1 1
check "recently outdated pin retains daily grace" 159.0.8154.58 0 0
export NOW=1797800000
check "stale daily pin fails" 159.0.8154.58 0 1
export CFT_URL="file://$tmp/unavailable.json"
check "live feed unavailable fails closed for pin changes" 159.0.8154.59 1 1
check "daily check warns on upstream outage" 159.0.8154.59 0 0
