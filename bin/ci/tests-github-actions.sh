#!/bin/bash

set -eu

if [ -z "${CHUNK_COUNT:-}" ]; then echo "Did not find env var CHUNK_COUNT."; exit 1; fi
if [ -z "${CHUNK_NUMBER:-}" ]; then echo "Did not find env var CHUNK_NUMBER."; exit 1; fi

# One testsuite per runner, balanced by how long each test file takes (see generate_testsuites.php).
php bin/ci/generate_testsuites.php "$CHUNK_COUNT"

mkdir -p build/phpunit

# The workers share their scans of the stubs (see tests/Internal/Scanner/MemoizedStubScanner.php).
PSALM_STUB_SCANS_DIR="$(mktemp -d)"
export PSALM_STUB_SCANS_DIR

# Runs the chunk's test files in parallel on every core, each in a fresh worker (--max-batch-size=1):
# test files leave global state behind, such as the classes of the plugins they load.
# --order-by=default keeps the longest-first order of the chunk, so no long file starts last; ParaTest's
# random order only shuffles which file runs next, not the tests within a file.
vendor/bin/paratest \
    --max-batch-size=1 \
    --processes="$(nproc)" \
    --order-by=default \
    --testsuite="chunk_$CHUNK_NUMBER" \
    --log-junit=build/phpunit/junit.xml \
    --colors=always
