#!/usr/bin/env bash
# Regenerates the local dev TLS certificate for laravel12.test using mkcert.
# Requires mkcert to be installed and its local CA trusted (`mkcert -install`).
set -euo pipefail
cd "$(dirname "$0")"

mkcert -cert-file laravel12.test.pem -key-file laravel12.test-key.pem \
    "laravel12.test" "*.laravel12.test"
