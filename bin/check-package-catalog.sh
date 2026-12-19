#!/usr/bin/env bash
#
# check-package-catalog.sh
#
# Asserts that the "All Packages" docs page is in sync with the
# `packages/` directory. Every Composer package with `type: marko-module`
# under `packages/` must have a row in the catalog, and every catalog row
# must reference a real package directory.
#
# Exits 0 on success. Exits 1 with a human-readable diff on drift.
#
# Run locally:   bin/check-package-catalog.sh
# Run in CI:     same — invoked from .github/workflows/package-catalog-check.yml
#
set -euo pipefail

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$REPO_ROOT"

CATALOG="packages/docs-markdown/docs/packages/index.md"
PACKAGES_DIR="packages"

if [[ ! -f "$CATALOG" ]]; then
    echo "Error: $CATALOG not found at repo root." >&2
    exit 2
fi

if [[ ! -d "$PACKAGES_DIR" ]]; then
    echo "Error: $PACKAGES_DIR/ directory not found at repo root." >&2
    exit 2
fi

if ! command -v jq >/dev/null 2>&1; then
    echo "Error: jq is required. Install with: brew install jq" >&2
    exit 2
fi

# Collect every package basename under packages/ that is not a project template.
# `type: project` (currently just marko/skeleton) is the only kind that legitimately
# stays out of the catalog — everything else is a module of some flavor
# (type: library, marko-module, metapackage, or unset).
mapfile -t MODULE_PKGS < <(
    for composer in "$PACKAGES_DIR"/*/composer.json; do
        [[ -f "$composer" ]] || continue
        type=$(jq -r '.type // ""' "$composer")
        if [[ "$type" != "project" ]]; then
            basename "$(dirname "$composer")"
        fi
    done | sort -u
)

# Scrape the catalog entries: the link text in the first column of each table row.
mapfile -t CATALOG_PKGS < <(
    grep -oE '^\| \[[a-z0-9][a-z0-9-]*\]\(' "$CATALOG" \
        | sed -E 's/^\| \[([^]]+)\]\(/\1/' \
        | sort -u
)

# Diff both directions.
missing_from_catalog=()
for pkg in "${MODULE_PKGS[@]}"; do
    if ! printf '%s\n' "${CATALOG_PKGS[@]}" | grep -qxF "$pkg"; then
        missing_from_catalog+=("$pkg")
    fi
done

stale_in_catalog=()
for pkg in "${CATALOG_PKGS[@]}"; do
    if ! printf '%s\n' "${MODULE_PKGS[@]}" | grep -qxF "$pkg"; then
        stale_in_catalog+=("$pkg")
    fi
done

if [[ ${#missing_from_catalog[@]} -eq 0 && ${#stale_in_catalog[@]} -eq 0 ]]; then
    echo "The package catalog is aligned with packages/ (${#MODULE_PKGS[@]} modules)."
    exit 0
fi

echo "The package catalog is out of sync with packages/." >&2
echo >&2

if [[ ${#missing_from_catalog[@]} -gt 0 ]]; then
    echo "Packages present under packages/ but missing from $CATALOG:" >&2
    for pkg in "${missing_from_catalog[@]}"; do
        echo "  - $pkg" >&2
    done
    echo >&2
    echo "  Fix: add a row to the right section of that page, e.g." >&2
    echo "       | [${missing_from_catalog[0]}](/docs/packages/${missing_from_catalog[0]}/) | <description> |" >&2
    echo >&2
fi

if [[ ${#stale_in_catalog[@]} -gt 0 ]]; then
    echo "Packages listed in $CATALOG but not present under packages/ (or type: project):" >&2
    for pkg in "${stale_in_catalog[@]}"; do
        echo "  - $pkg" >&2
    done
    echo >&2
    echo "  Fix: remove the stale row, or restore the package." >&2
    echo >&2
fi

exit 1
