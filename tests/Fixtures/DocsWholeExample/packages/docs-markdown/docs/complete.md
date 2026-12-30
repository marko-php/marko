# Complete files

```php
<?php

declare(strict_types=1);

namespace App\Greeting;

class Greeter
{
    public function greet(string $name): string
    {
        return "Hello {$name}";
    }
}
```

```php title="config/greeting.php"
<?php

declare(strict_types=1);

return [
    'greeting' => 'Hello',
];
```

- An indented block in a longer fence:

  ````php
  <?php

  declare(strict_types=1);

  namespace App\Greeting;

  enum Tone
  {
      case Warm;
  }
  ````
