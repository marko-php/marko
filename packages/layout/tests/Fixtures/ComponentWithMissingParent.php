<?php

declare(strict_types=1);

namespace Marko\Layout\Tests\Fixtures;

use Marko\Layout\Attributes\Component;
use Marko\Nope\Components\Base;

#[Component(template: 'reports/summary.phtml')]
class ComponentWithMissingParent extends Base {}
