---
title: marko/docs-fts
description: Lightweight lexical documentation search driver backed by SQLite FTS5.
---

Lightweight lexical search driver for Marko documentation, implementing [`DocsSearchInterface`](/docs/packages/docs/) with SQLite FTS5 (BM25 ranking). Zero model, zero external services — it builds a single SQLite file from the [`marko/docs-markdown`](/docs/packages/docs-markdown/) content and queries it. It's the recommended docs search driver: fast keyword search with no machine-learning dependencies.

`docs-fts` is a driver for the `marko/docs` contract. Install one docs driver; binding two implementations of `DocsSearchInterface` at once is a binding conflict, the same as installing two database drivers.

## Installation

```bash
composer require marko/docs-fts
```

Requires `ext-pdo_sqlite`.

## Usage

### Build the index

```bash
marko docs-fts:build
```

Reads every page from `marko/docs-markdown` and writes an FTS5 index to `resources/docs.sqlite` inside the installed `marko/docs-fts` package (a `docs_fts` virtual table with `porter unicode61` tokenizer, plus a `docs_meta` companion table). Rebuilds idempotently. If the index directory cannot be created, the build throws a `DocsException` that names the operating system's reason.

### Search

`module.php` binds `DocsSearchInterface` to `FtsSearch`, so inject the contract:

```php
use Marko\Docs\Contract\DocsSearchInterface;
use Marko\Docs\ValueObject\DocsQuery;

$results = $search->search(new DocsQuery('routing middleware', limit: 10));
```

## API

Implements the full `DocsSearchInterface`: `search()` (BM25-ranked `DocsResult` list with highlighted excerpts), `getPage()`, `listNav()`, and `driverName()` (`docs-fts`). `search()` clamps the query limit to `DocsQuery::MIN_LIMIT` (1) through `DocsQuery::MAX_LIMIT` (50), and `FtsQueryBuilder::MAX_TERMS` (32) caps the number of OR terms built from a query. Throws `DocsException` when the SQLite file is missing or the source has zero pages.

## Related Packages

- [`marko/docs`](/docs/packages/docs/) — the search contract
- [`marko/docs-markdown`](/docs/packages/docs-markdown/) — the content it indexes
