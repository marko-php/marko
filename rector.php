<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\Assign\RemoveUnusedVariableAssignRector;
use Rector\DeadCode\Rector\Cast\RecastingRemovalRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUnusedPrivateMethodParameterRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUselessParamTagRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUselessReturnTagRector;
use Rector\DeadCode\Rector\Closure\RemoveUnusedClosureVariableUseRector;
use Rector\DeadCode\Rector\Concat\RemoveConcatAutocastRector;
use Rector\DeadCode\Rector\Foreach_\RemoveUnusedForeachKeyRector;
use Rector\DeadCode\Rector\MethodCall\RemoveNullNamedArgOnNullDefaultParamRector;
use Rector\DeadCode\Rector\Node\RemoveNonExistingVarAnnotationRector;
use Rector\DeadCode\Rector\Property\RemoveUselessVarTagRector;
use Rector\DeadCode\Rector\PropertyProperty\RemoveNullPropertyInitializationRector;
use Rector\DeadCode\Rector\TryCatch\RemoveDeadCatchRector;
use Rector\Php71\Rector\FuncCall\RemoveExtraParametersRector;
use Rector\Php80\Rector\Class_\ClassPropertyAssignToConstructorPromotionRector;
use Rector\Php80\Rector\Identical\StrEndsWithRector;
use Rector\Php80\Rector\Identical\StrStartsWithRector;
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
        // The worker test checks that the #[SensitiveParameter] argument is masked in the trace
        RemoveUnusedPrivateMethodParameterRector::class => [
            __DIR__ . '/packages/queue/tests/WorkerLimitsTest.php',
        ],
    ])
    ->withRules([
        ClassPropertyAssignToConstructorPromotionRector::class,
        StrStartsWithRector::class,
        StrEndsWithRector::class,
        StrContainsRector::class,
        RemoveNullNamedArgOnNullDefaultParamRector::class,
        RemoveConcatAutocastRector::class,
        RemoveUnusedClosureVariableUseRector::class,
        RecastingRemovalRector::class,
        RemoveUnusedPrivateMethodParameterRector::class,
        RemoveDeadCatchRector::class,
        RemoveNonExistingVarAnnotationRector::class,
        RemoveNullPropertyInitializationRector::class,
        RemoveUnusedForeachKeyRector::class,
        RemoveUnusedVariableAssignRector::class,
        RemoveExtraParametersRector::class,
        RemoveUselessParamTagRector::class,
        RemoveUselessReturnTagRector::class,
        RemoveUselessVarTagRector::class,
    ]);
