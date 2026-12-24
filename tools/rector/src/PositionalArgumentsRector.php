<?php

declare(strict_types=1);

namespace Marko\Tools\Rector;

use Marko\Core\Exceptions\DetailedExceptionInterface;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\UnaryMinus;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\Float_;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\MagicConst;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ExtendedMethodReflection;
use PHPStan\Reflection\FunctionReflection;
use PHPStan\Reflection\ParameterReflection;
use PHPStan\Reflection\ParametersAcceptor;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\TypeCombinator;
use Rector\NodeTypeResolver\Node\AttributeKey;
use Rector\Rector\AbstractRector;
use Rector\RuleDoc\CodeSample\CodeSample;
use Rector\RuleDoc\RuleDefinition;
use Rector\StaticTypeMapper\ValueObject\Type\AliasedObjectType;
use Rector\StaticTypeMapper\ValueObject\Type\ShortenedObjectType;
use Rector\ValueObject\MethodName;
use Throwable;

/**
 * Rewrites named arguments to positional ones when the names carry no information PHP needs.
 */
class PositionalArgumentsRector extends AbstractRector
{
    public function __construct(
        private readonly ReflectionProvider $reflectionProvider,
    ) {}

    public function getRuleDefinition(): RuleDefinition
    {
        return new RuleDefinition(
            'Pass arguments by position',
            [
                new CodeSample(
                    'new Money(amount: 100, currency: $currency);',
                    'new Money(100, $currency);',
                ),
            ],
        );
    }

    public function getNodeTypes(): array
    {
        return [New_::class, MethodCall::class, NullsafeMethodCall::class, StaticCall::class, FuncCall::class];
    }

    public function refactor(
        Node $node,
    ): ?Node {
        /** @var New_|MethodCall|NullsafeMethodCall|StaticCall|FuncCall $node */
        // Partial applications and first-class callables keep their names, and `getArgs()` rejects them.
        if ($node->isPartialFunctionApplication()) {
            return null;
        }

        $args = $node->getArgs();

        // An unpacked argument fills an unknown number of parameters, so the names after it stay.
        if (array_any($args, fn (Arg $arg): bool => $arg->unpack)) {
            return null;
        }

        if (
            (
                $node instanceof New_
                || $node instanceof StaticCall
            )
            && $this->targetsExceptionTexts($node)
        ) {
            // `static` is the called class, which may be a subclass with other parameter names. Adding names,
            // or removing them, would rely on the signature written here, so the call stays as it is.
            if ($this->isStaticKeyword($node->class)) {
                return null;
            }

            // Exception texts are same-typed strings, so a call with several arguments names every one.
            if (count($args) > 1) {
                return $this->nameArguments($node, $args);
            }
        }

        if (!array_any($args, fn (Arg $arg): bool => $arg->name !== null)) {
            return null;
        }

        $positional = $this->agreedPositionalPrefix($args, $this->resolveReflections($node));

        // Nothing to do when no argument before the first skipped parameter has a name.
        if (!array_any($positional, fn (Arg $arg): bool => $arg->name !== null)) {
            return null;
        }

        // The arguments after a skipped parameter keep their names and the order they were written in.
        $named = array_filter($args, fn (Arg $arg): bool => !in_array($arg, $positional, true));

        $reordered = [...$positional, ...$named];

        if (
            $reordered !== $args
            && $this->mayDependOnEvaluationOrder($args)
        ) {
            return null;
        }

        foreach ($positional as $arg) {
            $arg->name = null;
        }

        $node->args = $reordered;

        return $node;
    }

    /**
     * Names every argument after the parameter it fills and, where that is safe, writes them in the order of
     * the signature.
     *
     * @param array<Arg> $args
     */
    private function nameArguments(
        New_|StaticCall $call,
        array $args,
    ): New_|StaticCall|null {
        $byName = $this->agreedArgumentsByName($args, $this->resolveReflections($call));
        $ordered = array_values($byName);

        if ($byName === []) {
            return null;
        }

        // Where moving an argument could change what runs first, the names are added and nothing moves.
        if (
            $ordered !== $args
            && $this->mayDependOnEvaluationOrder($args)
        ) {
            $ordered = $args;
        }

        if (
            $ordered === $args
            && array_all($args, fn (Arg $arg): bool => $arg->name !== null)
        ) {
            return null;
        }

        foreach ($byName as $name => $arg) {
            $arg->name = new Identifier($name);
        }

        $call->args = $ordered;

        return $call;
    }

    /**
     * Returns the arguments keyed by parameter name, in signature order, or nothing when the signatures the
     * call may reach do not agree or an argument has no name in one of them.
     *
     * @param array<Arg> $args
     * @param list<FunctionReflection|ExtendedMethodReflection> $reflections
     *
     * @return array<string, Arg>
     */
    private function agreedArgumentsByName(
        array $args,
        array $reflections,
    ): array {
        $candidates = [];

        foreach ($reflections as $reflection) {
            foreach ($reflection->getNamedArgumentsVariants() ?? $reflection->getVariants() as $variant) {
                $candidates[] = $this->argumentsByName($args, $variant->getParameters());
            }
        }

        $agreed = $candidates[0] ?? [];

        return array_all($candidates, fn (array $candidate): bool => $candidate === $agreed) ? $agreed : [];
    }

    /**
     * @param array<Arg> $args
     * @param array<ParameterReflection> $parameters
     *
     * @return array<string, Arg>
     */
    private function argumentsByName(
        array $args,
        array $parameters,
    ): array {
        $names = $this->namableParameterNames($parameters);
        $byParameter = $this->argumentsByParameter($args, $names);
        ksort($byParameter);
        $byName = [];

        foreach ($byParameter as $index => $arg) {
            // A positional argument past the last namable parameter is collected by a variadic.
            if (!isset($names[$index])) {
                return [];
            }

            $byName[$names[$index]] = $arg;
        }

        return $byName;
    }

    /**
     * The names a named argument can use. A variadic parameter is last and is never filled by name, so
     * leaving it out keeps the indexes of the others.
     *
     * @param array<ParameterReflection> $parameters
     *
     * @return array<string>
     */
    private function namableParameterNames(
        array $parameters,
    ): array {
        return array_map(
            fn (ParameterReflection $parameter): string => $parameter->getName(),
            array_filter($parameters, fn (ParameterReflection $parameter): bool => !$parameter->isVariadic()),
        );
    }

    /**
     * Whether the call reaches exactly the class it is written for, and that call takes exception texts: any
     * such call on a Marko exception, or a constructor call on a class that carries the texts to one. A call
     * through a variable may reach a subclass with other parameter names. For `static` this checks the class
     * it is written in, and the caller leaves such a call alone.
     */
    private function targetsExceptionTexts(
        New_|StaticCall $call,
    ): bool {
        if ($call->class instanceof Expr) {
            return false;
        }

        $classNames = $this->receiverClassNames($call);

        return $classNames !== []
            && array_all(
                $classNames,
                fn (string $className): bool => $this->isMarkoException($className)
                    || (
                        $call instanceof New_
                        && $this->carriesExceptionTexts($className)
                    ),
            );
    }

    private function isStaticKeyword(
        Node $class,
    ): bool {
        return $class instanceof Name
            && $class->toLowerString() === 'static';
    }

    /**
     * A Marko exception implements DetailedExceptionInterface, or has its two methods without it, as in a
     * package that does not require marko/core.
     */
    private function isMarkoException(
        string $className,
    ): bool {
        if (!$this->reflectionProvider->hasClass($className)) {
            return false;
        }

        $class = $this->reflectionProvider->getClass($className);

        return $class->implementsInterface(DetailedExceptionInterface::class)
            || (
                $class->implementsInterface(Throwable::class)
                && $class->hasNativeMethod('getContext')
                && $class->hasNativeMethod('getSuggestion')
            );
    }

    /**
     * A class such as UnsupportedFeature, whose constructor takes the texts of an exception. Only that
     * constructor is affected, so the class's other methods are ordinary ones.
     */
    private function carriesExceptionTexts(
        string $className,
    ): bool {
        if (!$this->reflectionProvider->hasClass($className)) {
            return false;
        }

        $class = $this->reflectionProvider->getClass($className);

        if (!$class->hasNativeMethod(MethodName::CONSTRUCT)) {
            return false;
        }

        return array_any(
            $class->getNativeMethod(MethodName::CONSTRUCT)->getVariants(),
            function (ParametersAcceptor $variant): bool {
                $names = $this->namableParameterNames($variant->getParameters());

                return in_array('context', $names, true)
                    && in_array('suggestion', $names, true);
            },
        );
    }

    /**
     * PHP evaluates arguments as written, so moving them is only safe when every named one is a plain value.
     * All of them count, also one that keeps its place: it still moves before or after the others.
     *
     * @param array<Arg> $args
     */
    private function mayDependOnEvaluationOrder(
        array $args,
    ): bool {
        return array_any(
            $args,
            fn (Arg $arg): bool => $arg->name !== null
                && !$this->isPlainValue($arg->value),
        );
    }

    /**
     * Whether evaluating the expression runs no code that another argument could notice.
     */
    private function isPlainValue(
        Expr $value,
    ): bool {
        return match (true) {
            $value instanceof Variable => is_string($value->name),
            $value instanceof Int_,
            $value instanceof Float_,
            $value instanceof String_,
            $value instanceof MagicConst,
            $value instanceof ConstFetch,
            $value instanceof Closure,
            $value instanceof ArrowFunction => true,
            $value instanceof UnaryMinus => $this->isPlainValue($value->expr),
            $value instanceof ClassConstFetch => $value->class instanceof Name
                && $value->name instanceof Identifier,
            $value instanceof Array_ => array_all(
                $value->items,
                fn (ArrayItem $item): bool => !$item->unpack
                    && (
                        $item->key === null
                        || $this->isPlainValue($item->key)
                    )
                    && $this->isPlainValue($item->value),
            ),
            default => false,
        };
    }

    /**
     * Returns the positional prefix that every signature the call may reach agrees on, or nothing when two
     * of them would pass a value to a different parameter.
     *
     * @param array<Arg> $args
     * @param list<FunctionReflection|ExtendedMethodReflection> $reflections
     *
     * @return list<Arg>
     */
    private function agreedPositionalPrefix(
        array $args,
        array $reflections,
    ): array {
        $prefixes = [];

        foreach ($reflections as $reflection) {
            // Built-ins may be described with other names than PHP's own, which these variants carry.
            foreach ($reflection->getNamedArgumentsVariants() ?? $reflection->getVariants() as $variant) {
                $prefixes[] = $this->positionalPrefix($args, $variant->getParameters());
            }
        }

        $agreed = $prefixes[0] ?? [];

        return array_all($prefixes, fn (array $prefix): bool => $prefix === $agreed) ? $agreed : [];
    }

    /**
     * Keys every argument by the index of the parameter it fills. Returns nothing when an argument cannot be
     * matched to exactly one parameter.
     *
     * @param array<Arg> $args
     * @param array<string> $names
     *
     * @return array<int, Arg>
     */
    private function argumentsByParameter(
        array $args,
        array $names,
    ): array {
        $byParameter = [];

        foreach ($args as $position => $arg) {
            // A named argument never fills a variadic parameter, not even by its own name: PHP collects it
            // into the variadic under a string key.
            $index = $arg->name === null ? $position : array_search($arg->name->toString(), $names, true);

            if ($index === false) {
                return [];
            }

            $byParameter[$index] = $arg;
        }

        // A parameter filled twice is an error in the source, so leave it for PHP to report.
        return count($byParameter) === count($args) ? $byParameter : [];
    }

    /**
     * Returns the arguments that fill the parameters from the first one up to the first skipped one, in
     * parameter order. Returns nothing when an argument cannot be matched to exactly one parameter.
     *
     * @param array<Arg> $args
     * @param array<ParameterReflection> $parameters
     *
     * @return list<Arg>
     */
    private function positionalPrefix(
        array $args,
        array $parameters,
    ): array {
        $byParameter = $this->argumentsByParameter($args, $this->namableParameterNames($parameters));
        $positional = [];

        while (isset($byParameter[count($positional)])) {
            $positional[] = $byParameter[count($positional)];
        }

        return $positional;
    }

    /**
     * Returns every function or method the call may reach, or nothing when one of them cannot be resolved.
     *
     * @return list<FunctionReflection|ExtendedMethodReflection>
     */
    private function resolveReflections(
        New_|MethodCall|NullsafeMethodCall|StaticCall|FuncCall $call,
    ): array {
        $scope = $call->getAttribute(AttributeKey::SCOPE);

        if (!$scope instanceof Scope) {
            return [];
        }

        if ($call instanceof FuncCall) {
            // The scope gives PHP's own lookup: a function of the current namespace wins over a global one.
            return ($call->name instanceof Name && $this->reflectionProvider->hasFunction($call->name, $scope))
                ? [$this->reflectionProvider->getFunction($call->name, $scope)]
                : [];
        }

        $methodName = match (true) {
            $call instanceof New_ => MethodName::CONSTRUCT,
            $call->name instanceof Identifier => $call->name->toString(),
            default => null,
        };

        if ($methodName === null) {
            return [];
        }

        $classNames = $this->receiverClassNames($call);
        $methods = array_map(
            fn (string $className): ?ExtendedMethodReflection => $this->declaredMethod(
                $className,
                $methodName,
                $scope,
            ),
            $classNames,
        );

        return in_array(null, $methods, true) ? [] : $methods;
    }

    /**
     * @return list<string>
     */
    private function receiverClassNames(
        New_|MethodCall|NullsafeMethodCall|StaticCall $call,
    ): array {
        // The type of `parent` is every ancestor, while the call only reaches the direct one.
        if (
            $call instanceof StaticCall
            && $call->class instanceof Name
            && $call->class->toLowerString() === 'parent'
        ) {
            $parent = $call->getAttribute(AttributeKey::SCOPE)?->getClassReflection()?->getParentClass();

            return $parent === null ? [] : [$parent->getName()];
        }

        $type = ($call instanceof MethodCall || $call instanceof NullsafeMethodCall)
            ? TypeCombinator::removeNull($this->getType($call->var))
            : $this->getType($call->class);

        return ($type instanceof ShortenedObjectType || $type instanceof AliasedObjectType)
            ? [$type->getFullyQualifiedName()]
            : $type->getObjectClassNames();
    }

    /**
     * Returns the method only when the class really declares it and the caller can reach it. Anything else,
     * such as an `@method` or `@mixin` method, ends up in `__call()`, which receives the names as array keys.
     */
    private function declaredMethod(
        string $className,
        string $methodName,
        Scope $scope,
    ): ?ExtendedMethodReflection {
        if (!$this->reflectionProvider->hasClass($className)) {
            return null;
        }

        $class = $this->reflectionProvider->getClass($className);

        if (!$class->hasNativeMethod($methodName)) {
            return null;
        }

        $method = $class->getNativeMethod($methodName);

        return $scope->canCallMethod($method) ? $method : null;
    }
}
