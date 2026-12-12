<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Tests\PackageApps\PackageCase;
use Marko\Validation\Contracts\ValidatorInterface;
use Marko\Validation\Exceptions\ValidationException;
use Marko\Validation\Validation\Validator;

return new PackageCase(
    use: function (Application $app): void {
        $validator = $app->container->get(ValidatorInterface::class);
        $rules = [
            'name' => 'required|string|max:10',
            'email' => 'required|email',
            'age' => 'nullable|integer|min:18',
        ];

        $valid = $validator->validate(['name' => 'Ada', 'email' => 'ada@example.com', 'age' => null], $rules);
        $errors = $validator->validate(
            ['name' => str_repeat('a', 11), 'email' => 'not-an-email', 'age' => 12],
            $rules,
        );

        expect($validator)->toBeInstanceOf(Validator::class)
            ->and($valid->isEmpty())->toBeTrue()
            ->and($errors->keys())->toBe(['name', 'email', 'age'])
            ->and($errors->first('email'))->toBe('The email field must be a valid email address.')
            ->and($errors->count())->toBe(3)
            ->and($validator->passes(['name' => 'Ada', 'email' => 'ada@example.com'], $rules))->toBeTrue()
            ->and($validator->fails(['name' => 'Ada'], $rules))->toBeTrue();

        try {
            $validator->validateOrFail(['name' => 'Ada'], $rules);
            $failed = null;
        } catch (ValidationException $exception) {
            $failed = $exception;
        }

        expect($failed)->toBeInstanceOf(ValidationException::class)
            ->and($failed->errors()->keys())->toBe(['email'])
            ->and($failed->errors()->has('name'))->toBeFalse();
    },
);
