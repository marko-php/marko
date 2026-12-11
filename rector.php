<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\ClassMethod\RemoveUselessParamTagRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUselessReturnTagRector;
use Rector\DeadCode\Rector\Property\RemoveUselessVarTagRector;
use Rector\Php80\Rector\Class_\ClassPropertyAssignToConstructorPromotionRector;
use Rector\Php80\Rector\Identical\StrEndsWithRector;
use Rector\Php80\Rector\Identical\StrStartsWithRector;
use Rector\CodeQuality\Rector\ClassMethod\LocallyCalledStaticMethodToNonStaticRector;
use Rector\CodeQuality\Rector\Isset_\IssetOnPropertyObjectToPropertyExistsRector;
use Rector\Php56\Rector\FuncCall\PowToExpRector;
use Rector\Php70\Rector\FunctionLike\ExceptionHandlerTypehintRector;
use Rector\Php71\Rector\TryCatch\MultiExceptionCatchRector;
use Rector\Php85\Rector\Property\AddOverrideAttributeToOverriddenPropertiesRector;
use Rector\TypeDeclaration\Rector\ClassMethod\ReturnTypeFromReturnDirectArrayRector;
use Rector\TypeDeclaration\Rector\ClassMethod\StringReturnTypeFromStrictStringReturnsRector;
use Rector\TypeDeclaration\Rector\StmtsAwareInterface\SafeDeclareStrictTypesRector;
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
        LocallyCalledStaticMethodToNonStaticRector::class,
        AddOverrideAttributeToOverriddenPropertiesRector::class,
        SafeDeclareStrictTypesRector::class,
        StringReturnTypeFromStrictStringReturnsRector::class,
        ReturnTypeFromReturnDirectArrayRector::class,
        ExceptionHandlerTypehintRector::class,
        IssetOnPropertyObjectToPropertyExistsRector::class,
        MultiExceptionCatchRector::class,
        PowToExpRector::class,
    ]);
