<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\ClassMethod\RemoveUselessParamTagRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUselessReturnTagRector;
use Rector\DeadCode\Rector\Property\RemoveUselessVarTagRector;
use Rector\Php80\Rector\Class_\ClassPropertyAssignToConstructorPromotionRector;
use Rector\Php80\Rector\Identical\StrEndsWithRector;
use Rector\Php80\Rector\Identical\StrStartsWithRector;
use Rector\CodeQuality\Rector\BooleanNot\NegatedAndsToPositiveOrsRector;
use Rector\CodeQuality\Rector\BooleanNot\SimplifyDeMorganBinaryRector;
use Rector\CodeQuality\Rector\Expression\InlineIfToExplicitIfRector;
use Rector\CodeQuality\Rector\FuncCall\InlineIsAInstanceOfRector;
use Rector\CodeQuality\Rector\Identical\StrlenZeroToIdenticalEmptyStringRector;
use Rector\CodeQuality\Rector\If_\ExplicitNullableObjectInstanceRector;
use Rector\CodeQuality\Rector\If_\SimplifyIfReturnBoolRector;
use Rector\Instanceof_\Rector\Ternary\FlipNegatedTernaryInstanceofRector;
use Rector\Php74\Rector\If_\IfToNullCoalescingAssignRector;
use Rector\Php80\Rector\NotIdentical\StrContainsRector;

return RectorConfig::configure()
    ->withPaths([
        __DIR__ . '/packages',
    ])
    ->withSkip([
        // Dependencies installed inside a package (a local `composer install` there), never project code
        __DIR__ . '/packages/*/vendor/*',
        // Deliberate syntax errors, also excluded in .php-cs-fixer.php
        __DIR__ . '/packages/config/tests/Unit/fixtures/syntax-error.php',
        __DIR__ . '/packages/codeindexer/tests/Fixtures/AttributeFixtures/src/Broken/SyntaxError.php',
        __DIR__ . '/packages/codeindexer/tests/Fixtures/ConfigFixtures/module-d/config/broken.php',
    ])
    ->withRules([
        ClassPropertyAssignToConstructorPromotionRector::class,
        StrStartsWithRector::class,
        StrEndsWithRector::class,
        StrContainsRector::class,
        RemoveUselessParamTagRector::class,
        RemoveUselessReturnTagRector::class,
        RemoveUselessVarTagRector::class,
        ExplicitNullableObjectInstanceRector::class,
        IfToNullCoalescingAssignRector::class,
        FlipNegatedTernaryInstanceofRector::class,
        InlineIfToExplicitIfRector::class,
        SimplifyIfReturnBoolRector::class,
        SimplifyDeMorganBinaryRector::class,
        NegatedAndsToPositiveOrsRector::class,
        InlineIsAInstanceOfRector::class,
        StrlenZeroToIdenticalEmptyStringRector::class,
    ]);
