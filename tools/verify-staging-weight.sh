#!/usr/bin/env bash
# No production fallback. The PHP checks independently assert staging and sandbox mode.
set -euo pipefail
cd "$(dirname "$0")"
host="${REMOTE_HOST:-u595644545@46.202.156.109}"
port="${REMOTE_PORT:-65002}"
remote=(ssh -o BatchMode=yes -o ConnectTimeout=12 -p "$port" "$host")
stage='cd domains/ruskyobchod.sk/public_html/staging-gastronom'
verify_isolation() {
    "${remote[@]}" "$stage && php -- ." < staging/verify-staging-safety.php
}
verify_isolation
"${remote[@]}" "$stage && bash -se" < staging/prove-weight-checkout.sh
verify_isolation
