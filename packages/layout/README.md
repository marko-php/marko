# marko/layout

Composable layout system with slot-based injection---define layouts and components with attributes, not configuration files.

## Installation

```bash
composer require marko/layout
```

Note: You also need a view driver, `marko/view-latte` or `marko/view-twig`.

## Quick Example

Define a layout component with named slots:

```php title="app/theme/src/Component/DefaultLayout.php"
<?php

declare(strict_types=1);

namespace App\Theme\Component;

use Marko\Layout\Attributes\Component;

#[Component(
    template: 'blog::layout/default',
    slots: ['content', 'sidebar'],
)]
class DefaultLayout {}
```

Point a controller action at that layout:

```php title="app/blog/src/Controller/PostController.php"
<?php

declare(strict_types=1);

namespace App\Blog\Controller;

use App\Theme\Component\DefaultLayout;
use Marko\Layout\Attributes\Layout;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;

class PostController
{
    #[Get('/posts/{id}')]
    #[Layout(DefaultLayout::class)]
    public function show(int $id): Response
    {
        return new Response();
    }
}
```

Inject a page component into a slot from any module:

```php title="app/blog/src/Component/PostBodyComponent.php"
<?php

declare(strict_types=1);

namespace App\Blog\Component;

use Marko\Layout\Attributes\Component;

#[Component(
    template: 'blog::post/body',
    handle: 'posts_post_show',
    slot: 'content',
)]
class PostBodyComponent {}
```

The layout middleware assembles all components targeting the current handle and renders the final page---no wiring required.

## Documentation

Full usage, API reference, and examples: [marko/layout](https://marko.build/docs/packages/layout/)
