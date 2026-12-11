#!/usr/bin/env bash
#
# Fails when a dependency Marko declares has a published security advisory or a
# newer major version. Run from the repository root (`composer deps:check`).
set -euo pipefail

for tool in composer jq; do
    if ! command -v "$tool" >/dev/null 2>&1; then
        echo "deps-check: '$tool' is required but was not found on PATH." >&2
        exit 1
    fi
done

if ! composer audit; then
    echo "deps-check: composer audit reported security advisories (see above)." >&2
    exit 1
fi

# Third-party names declared by the root and every package, minus php, extensions and marko/*.
declared=$(jq -r '(.require // {}, .["require-dev"] // {}) | keys[]' composer.json packages/*/composer.json \
    | grep -Ev '^(php|ext-.*|marko/.*)$' | sort -u | jq -R . | jq -s .)

outdated=$(composer outdated --major-only --format=json \
    | jq -r --argjson declared "$declared" \
        '.installed[] | select(.name as $name | $declared | index($name)) | "\(.name) \(.version) -> \(.latest)"')

if [ -n "$outdated" ]; then
    echo "$outdated"
    echo "deps-check: the dependencies above have a newer major version. Raise the constraint, or record why not." >&2
    exit 1
fi

echo "Every declared dependency is on its latest major version."
