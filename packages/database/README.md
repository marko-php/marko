# marko/database

Entity-driven schema definition with the Data Mapper pattern for the Marko framework.

## Installation

```bash
composer require marko/database
```

You typically install a driver package (like `marko/database-pgsql` or `marko/database-sqlite`) which requires this automatically.

## Quick Example

```php title="app/blog/src/Entity/Post.php"
<?php

declare(strict_types=1);

namespace App\Blog\Entity;

use Marko\Database\Attributes\Column;
use Marko\Database\Attributes\Table;
use Marko\Database\Entity\Entity;

#[Table('posts')]
class Post extends Entity
{
    #[Column(primaryKey: true, autoIncrement: true)]
    public int $id;

    #[Column(length: 255)]
    public string $title;

    #[Column(type: 'json')]
    public array $metadata = [];
}
```

```php title="app/blog/src/Repository/PostRepository.php"
<?php

declare(strict_types=1);

namespace App\Blog\Repository;

use App\Blog\Entity\Post;
use Marko\Database\Repository\Repository;

class PostRepository extends Repository
{
    protected const string ENTITY_CLASS = Post::class;
}
```

## Documentation

Full usage, API reference, and examples: [marko/database](https://marko.build/docs/packages/database/)
