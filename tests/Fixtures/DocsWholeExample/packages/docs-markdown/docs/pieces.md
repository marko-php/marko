# Pieces of a file

A loose method does not parse on its own:

```php
public function greet(): string
{
    return 'Hello';
}
```

A few array lines do not either:

```php title="config/greeting.php"
'greeting' => 'Hello',
'farewell' => 'Bye',
```

Loose statements, also with a title:

```php
$greeter = $container->get(Greeter::class);
echo "{$greeter->greet()} ${name}";
```

```php title="public/index.php"
$app = Application::boot($basePath);
return $app;
```

An untitled array, and an array returned from inside a closure:

```php
return [
    'greeting' => 'Hello',
];
```

```php title="bootstrap.php"
$boot = function (): array {
    return ['greeting' => 'Hello'];
};
```

Anonymous classes, and a class declared inside a function:

```php
$fake = new class () {};
$other = new readonly class () {};
```

```php
function makeGreeter(): void
{
    if (true) {
        echo "{$name}";
    }

    class Greeter {}
}
```

Code shown because PHP refuses it:

```php
abstract final class Broken {}
```
