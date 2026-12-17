<?php

declare(strict_types=1);

use Marko\Testing\Exceptions\AssertionFailedException;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeRateLimiter;
use Time\Duration;

it('allows attempts up to the maximum and refuses the next', function (): void {
    $limiter = new FakeRateLimiter();
    $decay = Duration::fromSeconds(60);

    $first = $limiter->attempt('login:ada', 2, $decay);
    $second = $limiter->attempt('login:ada', 2, $decay);
    $third = $limiter->attempt('login:ada', 2, $decay);

    expect($first->allowed())->toBeTrue()
        ->and($first->remaining())->toBe(1)
        ->and($second->allowed())->toBeTrue()
        ->and($second->remaining())->toBe(0)
        ->and($third->allowed())->toBeFalse()
        ->and($third->remaining())->toBe(0)
        ->and($third->retryAfter())->not->toBeNull()
        ->and($limiter->attempts)->toHaveCount(3);
});

it('allows attempts again after the window on its clock', function (): void {
    $clock = new FakeClock('2026-01-01 12:00:00');
    $limiter = new FakeRateLimiter($clock);
    $decay = Duration::fromSeconds(60);

    $limiter->attempt('login:ada', 1, $decay);
    $refused = $limiter->attempt('login:ada', 1, $decay);
    $clock->travel('+61 seconds');
    $again = $limiter->attempt('login:ada', 1, $decay);

    expect($refused->allowed())->toBeFalse()
        ->and($again->allowed())->toBeTrue()
        ->and($again->remaining())->toBe(0);
});

it('reports too many attempts without counting one', function (): void {
    $limiter = new FakeRateLimiter();
    $decay = Duration::fromSeconds(60);

    $limiter->attempt('login:ada', 2, $decay);
    $before = $limiter->tooManyAttempts('login:ada', 2);
    $limiter->attempt('login:ada', 2, $decay);
    $atMaximum = $limiter->tooManyAttempts('login:ada', 2);
    $limiter->tooManyAttempts('login:ada', 2);
    $limiter->limit('login:grace');

    expect($before)->toBeFalse()
        ->and($atMaximum)->toBeTrue()
        ->and($limiter->tooManyAttempts('login:grace', 2))->toBeTrue()
        ->and($limiter->tooManyAttempts('login:other', 2))->toBeFalse()
        ->and($limiter->attempts)->toHaveCount(2);
});

it('passes assertAttempted for a key and an exact count', function (): void {
    $limiter = new FakeRateLimiter();
    $decay = Duration::fromSeconds(60);

    $limiter->attempt('login:ada', 5, $decay);
    $limiter->attempt('login:ada', 5, $decay);
    $limiter->attempt('login:grace', 5, $decay);

    $limiter->assertAttempted('login:ada');
    $limiter->assertAttempted('login:ada', 2);
    $limiter->assertAttempted('login:grace', 1);
    $limiter->assertNotAttempted('login:other');
    $limiter->assertAttempted('login:other', 0);

    expect($limiter->attempts)->toHaveCount(3);
});

it('fails assertAttempted and assertNotAttempted with what was attempted', function (): void {
    $limiter = new FakeRateLimiter();
    $decay = Duration::fromSeconds(60);
    $limiter->attempt('login:ada', 5, $decay);
    $limiter->attempt('login:ada', 5, $decay);
    $limiter->attempt('login:grace', 5, $decay);

    $failures = [];

    foreach ([
        fn () => $limiter->assertAttempted('login:other'),
        fn () => $limiter->assertAttempted('login:ada', 3),
        fn () => $limiter->assertNotAttempted('login:ada'),
    ] as $assertion) {
        try {
            $assertion();
        } catch (AssertionFailedException $caught) {
            $failures[] = $caught;
        }
    }

    expect($failures)->toHaveCount(3)
        ->and($failures[0]->getMessage())->toContain('login:other')
        ->and($failures[0]->getContext())->toContain('login:ada')
        ->toContain('login:grace')
        ->and($failures[1]->getMessage())->toContain('login:ada')
        ->toContain('3')
        ->toContain('2')
        ->and($failures[2]->getMessage())->toContain('login:ada')
        ->toContain('2')
        ->and($failures[2]->getContext())->toContain('login:grace');
});

it('refuses a key that was limited until it is cleared', function (): void {
    $limiter = new FakeRateLimiter();
    $decay = Duration::fromSeconds(60);
    $retryAfter = Duration::fromSeconds(300);

    $limiter->limit('login:ada', $retryAfter);
    $refused = $limiter->attempt('login:ada', 10, $decay);
    $other = $limiter->attempt('login:grace', 10, $decay);
    $limiter->clear('login:ada');
    $cleared = $limiter->attempt('login:ada', 10, $decay);

    expect($refused->allowed())->toBeFalse()
        ->and($refused->remaining())->toBe(0)
        ->and($refused->retryAfter())->toBe($retryAfter)
        ->and($other->allowed())->toBeTrue()
        ->and($cleared->allowed())->toBeTrue()
        ->and($limiter->attempts[0]->allowed)->toBeFalse();
});
