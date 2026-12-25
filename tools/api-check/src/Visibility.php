<?php

declare(strict_types=1);

namespace Marko\Tools\ApiCheck;

enum Visibility: string
{
    case Public = 'public';
    case Protected = 'protected';
    case Private = 'private';
}
