<?php

declare(strict_types=1);

namespace Marko\Config\Tests\Fixtures;

enum Mode: string
{
    case Fast = 'fast';
    case Safe = 'safe';
}
