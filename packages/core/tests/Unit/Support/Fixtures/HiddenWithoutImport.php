<?php

declare(strict_types=1);

namespace Marko\Core\Tests\Unit\Support\Fixtures;

class HiddenWithoutImport
{
    public string $name = 'Ada';

    #[Hidden]
    public string $token = 'abc';
}

class HiddenLowerCaseWithoutImport
{
    #[hidden]
    public string $token = 'abc';
}
