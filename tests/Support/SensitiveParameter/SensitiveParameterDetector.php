<?php

declare(strict_types=1);

namespace Marko\Tests\Support\SensitiveParameter;

use ReflectionClass;
use ReflectionException;
use ReflectionMethod;
use ReflectionParameter;
use SensitiveParameter;

readonly class SensitiveParameterDetector
{
    /**
     * Parameter names that always hold a credential.
     */
    private const array CREDENTIAL_NAMES = [
        'password',
        'plainPassword',
        'newPassword',
        'currentPassword',
        'secret',
        'passphrase',
        'credentials',
    ];

    /**
     * Parameters with a generic name that still carry a plaintext credential:
     * the hashing and encryption packages name the plaintext `$value`, so no
     * name rule can catch it. Keyed by `Class::method`.
     */
    private const array PLAINTEXT_VALUE_PARAMETERS = [
        'Marko\Hashing\Contracts\HasherInterface::hash' => ['value'],
        'Marko\Hashing\Contracts\HasherInterface::verify' => ['value'],
        'Marko\Hashing\Hash\BcryptHasher::hash' => ['value'],
        'Marko\Hashing\Hash\BcryptHasher::verify' => ['value'],
        'Marko\Hashing\Hash\BcryptHasher::verifyDummy' => ['value'],
        'Marko\Hashing\Hash\Argon2Hasher::hash' => ['value'],
        'Marko\Hashing\Hash\Argon2Hasher::verify' => ['value'],
        'Marko\Hashing\HashManager::hash' => ['value'],
        'Marko\Hashing\HashManager::verify' => ['value'],
        'Marko\Encryption\Contracts\EncryptorInterface::encrypt' => ['value'],
        'Marko\Encryption\OpenSsl\OpenSslEncryptor::encrypt' => ['value'],
        'Marko\Testing\Fake\FakeEncryptor::encrypt' => ['value'],
    ];

    /**
     * @param array<string, list<string>> $explicitParameters
     */
    public function __construct(
        private array $explicitParameters = self::PLAINTEXT_VALUE_PARAMETERS,
    ) {}

    /**
     * @param list<class-string> $classes
     * @return list<string>
     *
     * @throws ReflectionException
     */
    public function scan(
        array $classes,
    ): array {
        $violations = [];

        foreach ($classes as $class) {
            $reflection = new ReflectionClass($class);

            foreach ($reflection->getMethods() as $method) {
                if ($method->getDeclaringClass()->getName() !== $reflection->getName()) {
                    continue;
                }

                foreach ($method->getParameters() as $parameter) {
                    if (
                        (
                            $this->isCredential($parameter)
                            || $this->isOnExplicitList($method, $parameter)
                            || $this->prototypeMarksPosition($method, $parameter->getPosition())
                        )
                        && !$this->isMarked($parameter)
                    ) {
                        $violations[] = sprintf(
                            '%s::%s() $%s (%s:%d)',
                            $reflection->getName(),
                            $method->getName(),
                            $parameter->getName(),
                            $method->getFileName(),
                            $method->getStartLine(),
                        );
                    }
                }
            }
        }

        return $violations;
    }

    private function isCredential(
        ReflectionParameter $parameter,
    ): bool {
        $name = $parameter->getName();

        return in_array($name, self::CREDENTIAL_NAMES, true)
            || str_ends_with($name, 'Password')
            || str_ends_with($name, 'Secret');
    }

    private function isOnExplicitList(
        ReflectionMethod $method,
        ReflectionParameter $parameter,
    ): bool {
        $key = $method->getDeclaringClass()->getName() . '::' . $method->getName();

        return in_array($parameter->getName(), $this->explicitParameters[$key] ?? [], true);
    }

    /**
     * Attributes are not inherited, so an implementation (even one that renames
     * the parameter) must repeat the attribute its interface or parent declares.
     */
    private function prototypeMarksPosition(
        ReflectionMethod $method,
        int $position,
    ): bool {
        while (true) {
            try {
                $method = $method->getPrototype();
            } catch (ReflectionException) {
                return false;
            }

            $parameter = $method->getParameters()[$position] ?? null;

            if (
                $parameter !== null
                && $this->isMarked($parameter)
            ) {
                return true;
            }
        }
    }

    private function isMarked(
        ReflectionParameter $parameter,
    ): bool {
        return $parameter->getAttributes(SensitiveParameter::class) !== [];
    }
}
