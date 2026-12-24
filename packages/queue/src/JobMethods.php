<?php

declare(strict_types=1);

namespace Marko\Queue;

use Closure;
use Marko\Queue\Exceptions\QueueException;
use ReflectionClass;
use ReflectionException;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;
use Throwable;

/**
 * What a valid handle() and failed() of a job look like, and the closures the container calls.
 *
 * JobInterface declares neither method, so a job can type-hint the services it needs. This is the one
 * place that finds them and checks them: the runner, the dispatch plugin and FakeQueue all use it.
 */
class JobMethods
{
    /**
     * @throws QueueException|ReflectionException
     */
    public static function handle(
        JobInterface $job,
    ): Closure {
        $problem = self::publicMethodProblem($job, 'handle');

        if ($problem !== null) {
            throw QueueException::missingHandleMethod(jobClass: $job::class, reason: $problem);
        }

        return new ReflectionMethod($job, 'handle')->getClosure($job);
    }

    /**
     * @throws QueueException|ReflectionException
     */
    public static function failed(
        FailableJobInterface&JobInterface $job,
    ): Closure {
        $problem = self::publicMethodProblem($job, 'failed');

        if ($problem !== null) {
            throw QueueException::invalidFailedMethod(jobClass: $job::class, reason: $problem);
        }

        $method = new ReflectionMethod($job, 'failed');
        $problem = self::firstParameterProblem($method);

        if ($problem !== null) {
            throw QueueException::invalidFailedMethod(jobClass: $job::class, reason: $problem);
        }

        return $method->getClosure($job);
    }

    /**
     * @throws QueueException|ReflectionException
     */
    public static function validate(
        JobInterface $job,
    ): void {
        self::handle($job);

        if ($job instanceof FailableJobInterface) {
            self::failed($job);
        }
    }

    /**
     * @throws ReflectionException
     */
    private static function publicMethodProblem(
        JobInterface $job,
        string $name,
    ): ?string {
        $class = new ReflectionClass($job);

        if (!$class->hasMethod($name)) {
            return "The class has no $name() method.";
        }

        return $class->getMethod($name)->isPublic()
            ? null
            : "$name() is not public.";
    }

    /**
     * The first parameter of failed() gets whatever Throwable failed the job, so every Throwable must fit its type.
     */
    private static function firstParameterProblem(
        ReflectionMethod $method,
    ): ?string {
        $parameter = $method->getParameters()[0] ?? null;

        if ($parameter === null) {
            return 'failed() takes no parameters, so it cannot receive the Throwable.';
        }

        return self::takesAnyThrowable($parameter->getType())
            ? null
            : "The first parameter of failed() is '{$parameter->getType()} \${$parameter->getName()}',"
                . ' which not every Throwable fits.';
    }

    private static function takesAnyThrowable(
        ?ReflectionType $type,
    ): bool {
        if ($type === null) {
            return true;
        }

        if ($type instanceof ReflectionUnionType) {
            return array_any(
                $type->getTypes(),
                fn (ReflectionType $member): bool => self::takesAnyThrowable($member),
            );
        }

        return $type instanceof ReflectionNamedType
            && (
                in_array($type->getName(), ['mixed', 'object'], true)
                || is_a(Throwable::class, $type->getName(), true)
            );
    }
}
