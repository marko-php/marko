<?php

declare(strict_types=1);

namespace Marko\Core\Module;

/**
 * The driver a status command reports: its real class and the package that ships it.
 */
readonly class BoundDriver
{
    public function __construct(
        public string $class,
        public ?string $package,
    ) {}

    public function label(): string
    {
        // An anonymous class name continues with a null byte and the file path.
        $name = explode("\0", $this->class)[0];

        if ($this->package === null) {
            return $name;
        }

        return "$this->package ($name)";
    }
}
