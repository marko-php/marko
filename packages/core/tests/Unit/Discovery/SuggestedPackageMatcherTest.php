<?php

declare(strict_types=1);

use Marko\Core\Discovery\SuggestedPackageMatcher;

it('matches the array cache driver to its package name', function (): void {
    expect(new SuggestedPackageMatcher()->matches('marko/cache-array', 'Marko\\Cache\\Memory\\X'))->toBeTrue();
});

it('matches a third-party class to the suggested package of its namespace', function (): void {
    expect(new SuggestedPackageMatcher()->matches('initech/loyalty', 'Initech\\Loyalty\\Plugin\\LoyaltyPlugin'))
        ->toBeTrue();
});

it('ignores hyphens and case when it matches a third-party package', function (): void {
    $matcher = new SuggestedPackageMatcher();

    expect($matcher->matches('acme/gift-wrap', 'Acme\\GiftWrap\\Plugin\\WrapPlugin'))->toBeTrue()
        ->and($matcher->matches('Acme/Gift-Wrap', 'ACME\\Giftwrap\\Plugin\\WrapPlugin'))->toBeTrue();
});

it('does not match a third-party class to another suggested package', function (): void {
    $matcher = new SuggestedPackageMatcher();

    expect($matcher->matches('initech/rewards', 'Initech\\Loyalty\\Plugin\\LoyaltyPlugin'))->toBeFalse()
        ->and($matcher->matches('globex/loyalty', 'Initech\\Loyalty\\Plugin\\LoyaltyPlugin'))->toBeFalse();
});
