<?php

declare(strict_types=1);

use Marko\Hashing\HashManager;
use Marko\Tests\Fixtures\SensitiveParameter\DroppedAttributeVerifier;
use Marko\Tests\Fixtures\SensitiveParameter\MarkedCredentialParameters;
use Marko\Tests\Fixtures\SensitiveParameter\UnmarkedHasher;
use Marko\Tests\Fixtures\SensitiveParameter\UnmarkedPasswordParameter;
use Marko\Tests\Fixtures\SensitiveParameter\UnmarkedPromotedSecret;
use Marko\Tests\Support\SensitiveParameter\SensitiveParameterDetector;
use Marko\Tests\Support\SensitiveParameter\SensitiveParameterDiscovery;

require_once __DIR__ . '/Support/SensitiveParameter/SensitiveParameterDetector.php';
require_once __DIR__ . '/Support/SensitiveParameter/SensitiveParameterDiscovery.php';

$packagesRoot = dirname(__DIR__) . '/packages';
$fixturesRoot = __DIR__ . '/Fixtures/SensitiveParameter';

it('flags a credential parameter without SensitiveParameter', function () use ($fixturesRoot): void {
    require_once $fixturesRoot . '/UnmarkedPasswordParameter.php';

    $violations = (new SensitiveParameterDetector())->scan([UnmarkedPasswordParameter::class]);

    expect($violations)->toHaveCount(1)
        ->and($violations[0])->toContain('UnmarkedPasswordParameter::login() $password');
});

it(
    'flags a constructor-promoted credential property without SensitiveParameter',
    function () use ($fixturesRoot): void {
        require_once $fixturesRoot . '/UnmarkedPromotedSecret.php';

        $violations = (new SensitiveParameterDetector())->scan([UnmarkedPromotedSecret::class]);

        expect($violations)->toHaveCount(1)
            ->and($violations[0])->toContain('UnmarkedPromotedSecret::__construct() $healthSecret');
    },
);

it(
    'flags an implementation that drops the SensitiveParameter of its interface parameter',
    function () use ($fixturesRoot): void {
        require_once $fixturesRoot . '/MarkedVerifierInterface.php';
        require_once $fixturesRoot . '/DroppedAttributeVerifier.php';

        $violations = (new SensitiveParameterDetector())->scan([DroppedAttributeVerifier::class]);

        expect($violations)->toHaveCount(1)
            ->and($violations[0])->toContain('DroppedAttributeVerifier::verify() $candidate');
    },
);

it(
    'flags a hasher value parameter on the explicit list without SensitiveParameter',
    function () use ($fixturesRoot): void {
        require_once $fixturesRoot . '/UnmarkedHasher.php';

        $violations = (new SensitiveParameterDetector(
            explicitParameters: [UnmarkedHasher::class . '::hash' => ['value']],
        ))->scan([UnmarkedHasher::class]);

        expect($violations)->toHaveCount(1)
            ->and($violations[0])->toContain('UnmarkedHasher::hash() $value');
    },
);

it('accepts a credential parameter marked SensitiveParameter', function () use ($fixturesRoot): void {
    require_once $fixturesRoot . '/MarkedVerifierInterface.php';
    require_once $fixturesRoot . '/MarkedCredentialParameters.php';

    $violations = (new SensitiveParameterDetector())->scan([MarkedCredentialParameters::class]);

    expect($violations)->toBeEmpty();
});

it(
    'finds no credential parameter without SensitiveParameter in package source',
    function () use ($packagesRoot): void {
        $classes = (new SensitiveParameterDiscovery())->discover($packagesRoot);
        $violations = (new SensitiveParameterDetector())->scan($classes);

        expect($classes)->toContain(HashManager::class)
            ->and($violations)->toBeEmpty(implode("\n", $violations));
    },
);
