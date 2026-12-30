# Examples that have an opening tag

```php
<?php

$app = Application::boot($basePath);
$app->handleRequest();
```

A comment above the tag would be printed as text:

```php
// src/Greeter.php
<?php

declare(strict_types=1);

namespace App;

class Greeter {}
```
