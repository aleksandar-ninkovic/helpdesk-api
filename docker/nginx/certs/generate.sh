#!/usr/bin/env bash
# Regenerates the local dev TLS certificate for helpdesk.test using mkcert.
# Requires mkcert to be installed and its local CA trusted (`mkcert -install`).
set -euo pipefail
cd "$(dirname "$0")"

mkcert -cert-file helpdesk.test.pem -key-file helpdesk.test-key.pem \
    "helpdesk.test" "*.helpdesk.test"
