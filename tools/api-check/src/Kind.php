<?php

declare(strict_types=1);

namespace Marko\Tools\ApiCheck;

enum Kind: string
{
    case RegularClass = 'class';
    case Interface = 'interface';
    case Trait = 'trait';
    case Enum = 'enum';
}
