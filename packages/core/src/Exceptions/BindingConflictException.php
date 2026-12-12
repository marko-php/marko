<?php

declare(strict_types=1);

namespace Marko\Core\Exceptions;

class BindingConflictException extends MarkoException
{
    /**
     * @param string[] $modules
     */
    public static function multipleBindings(
        string $interface,
        array $modules,
    ): self {
        $moduleList = implode(', ', $modules);

        return new self(
            message: "Multiple modules bind the same interface '$interface': $moduleList",
            context: "While loading module bindings for '$interface'",
            suggestion: 'Resolve the conflict by binding the interface in a higher-priority module (app/ overrides modules/ overrides vendor/), or remove the duplicate binding',
        );
    }
}
