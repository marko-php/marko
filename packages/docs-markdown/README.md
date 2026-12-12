# marko/docs-markdown

Canonical Marko documentation as a Composer package — provides `MarkdownRepository` for content access by docs search drivers.

## Overview

`marko/docs-markdown` ships the raw Markdown source of the Marko documentation tree. It is not a search package; it is a data package. The `MarkdownRepository` class exposes the doc files so that a driver package (`marko/docs-fts`) can index them without bundling its own copy of the content. This ensures the search index always reflects the same canonical documentation.

## Installation

```bash
composer require marko/docs-markdown
```

The docs search driver (`marko/docs-fts`) requires this automatically — you typically do not need to install it directly.

## Usage

```php
use Marko\DocsMarkdown\MarkdownRepository;

$repo = $container->get(MarkdownRepository::class);

foreach ($repo->listAllPages() as $id) {
    echo $id; // Page id, e.g. "getting-started/installation"
}

$markdown = $repo->getRawMarkdown('getting-started/installation');
```

## API Reference

- `MarkdownRepository::listAllPages()` — Return every page id (relative path without `.md` extension)
- `MarkdownRepository::getRawMarkdown(string $id)` — Return a page's raw Markdown; throws `DocsMarkdownException` when the page does not exist
- `MarkdownRepository::getDocsPath()` — Absolute path to the package's `docs/` directory

## Documentation

Full usage: [marko/docs-markdown](https://marko.build/docs/packages/docs-markdown/)
