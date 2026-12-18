<?php

declare(strict_types=1);

namespace Marko\Core\Attributes;

use Attribute;

/**
 * Keeps a property out of JSON.
 *
 * ```php
 * class User extends Entity
 * {
 *     #[Hidden]
 *     public string $password;
 * }
 * ```
 *
 * The property is left out wherever its object is written as JSON. Reading, saving,
 * casting and change detection do not change. A subclass that redeclares the property
 * keeps it hidden. Only public properties are ever written as JSON, so the attribute on a
 * protected, private or static property is an error.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
readonly class Hidden {}
