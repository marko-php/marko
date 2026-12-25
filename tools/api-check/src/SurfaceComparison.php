<?php

declare(strict_types=1);

namespace Marko\Tools\ApiCheck;

/**
 * Finds the breaking changes between the API surface before a change and after it.
 *
 * A symbol that was `@internal` before the change is not checked.
 */
readonly class SurfaceComparison
{
    /**
     * The one interface the compatibility guide (packages/docs-markdown/docs/guides/compatibility.md)
     * says can gain methods.
     */
    private const string INTERFACE_THAT_MAY_GROW = 'Marko\\Database\\Query\\QueryBuilderInterface';

    /** Said of a class-like and of a property. */
    private const string BECAME_READONLY = 'became readonly';

    private const string NO_LONGER_READONLY = 'is no longer readonly';

    /**
     * @param list<ClassSurface> $old
     * @param list<ClassSurface> $new
     * @return list<BreakingChange> ordered by symbol
     */
    public function compare(
        array $old,
        array $new,
    ): array {
        $before = new SurfaceIndex($old);
        $after = new SurfaceIndex($new);
        $changes = [];

        foreach ($old as $class) {
            if (!$class->internal) {
                array_push($changes, ...$this->classChanges($class, $before, $after));
            }
        }

        usort(
            $changes,
            fn (BreakingChange $a, BreakingChange $b): int => [$a->symbol, $a->message] <=> [$b->symbol, $b->message],
        );

        return $changes;
    }

    /**
     * Of one class-like and its members.
     *
     * @return list<BreakingChange>
     */
    private function classChanges(
        ClassSurface $old,
        SurfaceIndex $before,
        SurfaceIndex $after,
    ): array {
        $new = $after->get($old->name);

        if ($new === null) {
            return [new BreakingChange($old->name, 'was removed')];
        }

        if ($new->internal) {
            return [new BreakingChange($old->name, 'is now @internal')];
        }

        if ($this->kind($old) !== $this->kind($new)) {
            return [new BreakingChange($old->name, "changed from {$this->kind($old)} to {$this->kind($new)}")];
        }

        $oldAncestors = $before->ancestors($old->name);
        // An @internal ancestor is not checked itself, so what it has is reported on the class-likes below it.
        $internal = array_values(array_filter(
            $oldAncestors,
            fn (string $name): bool => $before->get($name)?->internal
                || $after->get($name)?->internal,
        ));
        $gained = $this->gainedAncestors($old->name, array_diff($oldAncestors, $internal), $after);

        return [
            ...array_map(
                fn (string $message): BreakingChange => new BreakingChange($old->name, $message),
                [
                    ...$this->modifierChanges($old, $new),
                    ...$this->supertypeChanges($old, $new, $internal, $gained, $before, $after),
                ],
            ),
            ...$this->addedMembers($new, $gained, $before, $after),
            ...$this->addedConstructorChanges($new, $gained, $before, $after),
            ...$this->changedMembers($old, $internal, $before, $after),
        ];
    }

    /**
     * A class with no constructor behaves as if it had a public one with no parameters,
     * so one added to it is compared with that.
     *
     * @param list<string> $gained
     * @return list<BreakingChange>
     */
    private function addedConstructorChanges(
        ClassSurface $new,
        array $gained,
        SurfaceIndex $before,
        SurfaceIndex $after,
    ): array {
        $member = $after->members($new->name)['__construct()'] ?? null;

        // An interface or trait that gains one, and an abstract one, are reported as added members.
        if (
            $new->kind !== Kind::RegularClass
            || $member === null
            || isset($before->members($new->name)['__construct()'])
            || $member->surface->abstract
            || $member->surface->internal
            || !in_array($member->declaredBy, [$new->name, ...$gained], true)
        ) {
            return [];
        }

        $implicit = new MethodSurface('__construct', Visibility::Public, false, false, false, null, [], false);

        return array_map(
            fn (string $message): BreakingChange => new BreakingChange("$new->name::__construct()", $message),
            $this->memberChanges($implicit, $member->surface),
        );
    }

    /**
     * The members it did not have before that others now have to declare.
     *
     * @param list<string> $gained
     * @return list<BreakingChange>
     */
    private function addedMembers(
        ClassSurface $new,
        array $gained,
        SurfaceIndex $before,
        SurfaceIndex $after,
    ): array {
        if (!$this->canRequireMembers($new)) {
            return [];
        }

        $message = $new->kind === Kind::Interface
            ? 'was added to the interface'
            : 'was added as abstract';
        $changes = [];

        foreach (array_diff_key($after->members($new->name), $before->members($new->name)) as $name => $member) {
            if (
                $this->mustBeImplemented($member->surface)
                && in_array($member->declaredBy, [$new->name, ...$gained], true)
            ) {
                $changes[] = new BreakingChange("$new->name::$name", $message);
            }
        }

        return $changes;
    }

    /**
     * The members it had before, its own and inherited.
     *
     * @param list<string> $internal the `@internal` ancestors it had
     * @return list<BreakingChange>
     */
    private function changedMembers(
        ClassSurface $old,
        array $internal,
        SurfaceIndex $before,
        SurfaceIndex $after,
    ): array {
        $ancestors = $after->ancestors($old->name);
        $newMembers = $after->members($old->name);
        // A class that gained or lost readonly is reported itself, which covers each of its properties.
        $covered = $after->get($old->name)?->readonly === $old->readonly
            ? []
            : [self::BECAME_READONLY, self::NO_LONGER_READONLY];
        $changes = [];

        foreach ($before->members($old->name) as $name => $member) {
            $replacement = $newMembers[$name] ?? null;

            // A change to an inherited member is reported on the class-like that declares it,
            // unless this one declares the member itself now.
            $reportedThere = $member->declaredBy !== $old->name
                && $replacement?->declaredBy !== $old->name
                && in_array($member->declaredBy, $ancestors, true)
                && !in_array($member->declaredBy, $internal, true);

            // A private constructor is not part of the promise, so nothing done to it breaks anything.
            if (
                $reportedThere
                || $member->surface->internal
                || $member->surface->visibility === Visibility::Private
            ) {
                continue;
            }

            $messages = match (true) {
                $replacement === null => ['was removed'],
                $replacement->surface->internal => ['is now @internal'],
                default => $this->memberChanges($member->surface, $replacement->surface),
            };

            foreach (array_diff($messages, $covered) as $message) {
                $changes[] = new BreakingChange("$old->name::$name", $message);
            }
        }

        return $changes;
    }

    /**
     * An enum's backing type is part of its kind.
     */
    private function kind(
        ClassSurface $class,
    ): string {
        return $class->backingType === null
            ? $class->kind->value
            : "{$class->kind->value}: $class->backingType";
    }

    /**
     * A Preference has to be readonly exactly when the class it replaces is, so both directions count.
     *
     * @return list<string>
     */
    private function modifierChanges(
        ClassSurface $old,
        ClassSurface $new,
    ): array {
        return array_keys(array_filter([
            'became final' => !$old->final
                && $new->final,
            'became abstract' => !$old->abstract
                && $new->abstract,
            self::BECAME_READONLY => !$old->readonly
                && $new->readonly,
            self::NO_LONGER_READONLY => $old->readonly
                && !$new->readonly,
        ]));
    }

    /**
     * A parent or interface it lost, and for an interface, a parent from outside the surface that it
     * gained: its members are unknown.
     *
     * @param list<string> $internal the `@internal` ancestors it had
     * @param list<string> $gained
     * @return list<string>
     */
    private function supertypeChanges(
        ClassSurface $old,
        ClassSurface $new,
        array $internal,
        array $gained,
        SurfaceIndex $before,
        SurfaceIndex $after,
    ): array {
        $lost = $this->lostSupertypes($old, $internal, $before, $after);
        $unreadable = $new->kind === Kind::Interface
            ? array_filter($gained, fn (string $name): bool => $after->get($name) === null)
            : [];

        return [
            ...array_values(array_map(fn (string $name): string => "is no longer a subtype of $name", $lost)),
            ...array_values(array_map(
                fn (string $name): string => "now extends $name, whose members cannot be checked",
                $unreadable,
            )),
        ];
    }

    /**
     * The parents and interfaces it declared and no longer has, and the ones it had only through an
     * `@internal` ancestor, which is not checked itself. What it had through any other ancestor is
     * reported there. A trait is not a type.
     *
     * @param list<string> $internal the `@internal` ancestors it had
     * @return list<string>
     */
    private function lostSupertypes(
        ClassSurface $old,
        array $internal,
        SurfaceIndex $before,
        SurfaceIndex $after,
    ): array {
        $ancestors = $before->ancestors($old->name);
        $reported = array_values(array_diff($ancestors, $internal));
        $reportedThere = array_merge([], ...array_map($before->ancestors(?), $reported));
        $traits = array_merge(
            $old->traits,
            ...array_map(fn (string $name): array => $before->get($name)->traits ?? [], $ancestors),
        );
        $inherited = array_diff($ancestors, $reportedThere, $internal, $traits);

        return array_values(array_diff(
            array_unique([...array_filter([$old->parent, ...$old->interfaces]), ...$inherited]),
            $after->ancestors($old->name),
        ));
    }

    /**
     * The new ancestors, without what arrives through one it already had: that is reported there.
     *
     * @param array<string> $reported the ancestors it had that report their own changes
     * @return list<string>
     */
    private function gainedAncestors(
        string $name,
        array $reported,
        SurfaceIndex $after,
    ): array {
        return array_values(array_diff(
            $after->ancestors($name),
            $reported,
            ...array_values(array_map($after->ancestors(?), $reported)),
        ));
    }

    /**
     * Widening counts too: a Preference that overrides the member as protected would be a fatal error.
     *
     * @return list<string>
     */
    private function memberChanges(
        MethodSurface|PropertySurface|ConstantSurface $old,
        MethodSurface|PropertySurface|ConstantSurface $new,
    ): array {
        $visibility = $old->visibility === $new->visibility
            ? []
            : ["visibility changed from {$old->visibility->value} to {$new->visibility->value}"];

        // Only a constructor is read when private. Nobody outside can call it, so its signature no longer matters.
        if ($new->visibility === Visibility::Private) {
            return $visibility;
        }

        return [
            ...$visibility,
            ...array_keys(array_filter([
                'became static' => !$this->isStatic($old)
                    && $this->isStatic($new),
                'is no longer static' => $this->isStatic($old)
                    && !$this->isStatic($new),
                'became final' => !$old->final
                    && $new->final,
                'became abstract' => !$this->mustBeImplemented($old)
                    && $this->mustBeImplemented($new),
            ])),
            ...$this->declarationChanges($old, $new),
        ];
    }

    /**
     * Of what the member declares: a method's signature, or the type of a property or constant.
     *
     * @return list<string>
     */
    private function declarationChanges(
        MethodSurface|PropertySurface|ConstantSurface $old,
        MethodSurface|PropertySurface|ConstantSurface $new,
    ): array {
        if (
            $old instanceof MethodSurface
            && $new instanceof MethodSurface
        ) {
            return new SignatureComparison()->compare($old, $new);
        }

        // A case has no type of its own, so a type added or dropped with the change says nothing more.
        if (
            $old instanceof ConstantSurface
            && $new instanceof ConstantSurface
            && $old->enumCase !== $new->enumCase
        ) {
            return [$new->enumCase ? 'is now an enum case' : 'is no longer an enum case'];
        }

        $type = $old->type === $new->type
            ? []
            : ['type changed ' . TypeName::fromTo($old->type, $new->type)];

        return [
            ...$type,
            ...(($old instanceof PropertySurface && $new instanceof PropertySurface)
                ? $this->writeChanges($old, $new)
                : []),
        ];
    }

    /**
     * Of who can write the property. Becoming readonly also narrows the set visibility, and so can a change of
     * the visibility itself, so neither is reported a second time as that.
     *
     * @return list<string>
     */
    private function writeChanges(
        PropertySurface $old,
        PropertySurface $new,
    ): array {
        $becameReadonly = !$old->readonly
            && $new->readonly;
        $followsVisibility = $old->visibility !== $new->visibility
            && $new->setVisibility === $new->visibility;
        $narrowed = !$becameReadonly
            && !$followsVisibility
            && $this->narrowness($new->setVisibility) > $this->narrowness($old->setVisibility);

        return array_keys(array_filter([
            self::BECAME_READONLY => $becameReadonly,
            self::NO_LONGER_READONLY => $old->readonly
                && !$new->readonly,
            "set visibility narrowed from {$old->setVisibility->value} to {$new->setVisibility->value}" => $narrowed,
        ]));
    }

    private function narrowness(
        Visibility $visibility,
    ): int {
        return match ($visibility) {
            Visibility::Public => 0,
            Visibility::Protected => 1,
            Visibility::Private => 2,
        };
    }

    /**
     * Whether a member added to it, or brought in by a new ancestor, is one that others now have to declare.
     * A normal class implements all of its own.
     */
    private function canRequireMembers(
        ClassSurface $class,
    ): bool {
        return $class->name !== self::INTERFACE_THAT_MAY_GROW
            && (
                $class->kind !== Kind::RegularClass
                || $class->abstract
            );
    }

    /**
     * An abstract method or property, which every member of an interface is. Constants never are.
     */
    private function mustBeImplemented(
        MethodSurface|PropertySurface|ConstantSurface $member,
    ): bool {
        return !$member instanceof ConstantSurface
            && $member->abstract;
    }

    private function isStatic(
        MethodSurface|PropertySurface|ConstantSurface $member,
    ): bool {
        return !$member instanceof ConstantSurface
            && $member->static;
    }
}
