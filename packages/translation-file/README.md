# marko/translation-file

File-based translation loader--reads translation arrays from PHP files organized by locale and group.

## Installation

```bash
composer require marko/translation-file
```

This package provides the file-based implementation for `marko/translation`.

## Quick Example

```php title="lang/en/messages.php"
<?php

declare(strict_types=1);

// lang/en/messages.php
return [
    'welcome' => 'Welcome to our site!',
    'hello' => 'Hello, :name!',
];
```

## Documentation

Full usage, API reference, and examples: [marko/translation-file](https://marko.build/docs/packages/translation-file/)
