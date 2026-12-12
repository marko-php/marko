<?php

declare(strict_types=1);

namespace App\InferredTypes;

enum Level: int
{
    case Low = 1;
    case High = 2;
}
