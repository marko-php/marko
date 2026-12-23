<?php

declare(strict_types=1);

namespace Marko\Core\Discovery;

use Marko\Core\Exceptions\MarkoException;

/**
 * Tells whether a package name a module suggests is the package of a missing class.
 *
 * Names are compared without hyphens or case: Marko\Database\MySql is marko/database-mysql.
 * Outside Marko, the first two namespace segments are the vendor and the package, so
 * Acme\GiftWrap\... is acme/gift-wrap. A package that does not follow this is not matched.
 */
class SuggestedPackageMatcher
{
    /** The one driver package whose name does not follow from its namespace */
    private const array RENAMED_PACKAGES = [
        'Marko\\Cache\\Memory' => 'marko/cache-array',
    ];

    public function matches(
        string $package,
        string $missingClass,
    ): bool {
        $candidates = array_map(
            $this->comparable(?),
            array_filter([
                MarkoException::inferBasePackageName($missingClass),
                MarkoException::inferPackageName($missingClass),
                $this->renamedPackage($missingClass),
                $this->thirdPartyPackage($missingClass),
            ]),
        );

        return in_array($this->comparable($package), $candidates, true);
    }

    private function renamedPackage(
        string $missingClass,
    ): ?string {
        $namespace = implode('\\', array_slice(explode('\\', ltrim($missingClass, '\\')), 0, 3));

        return self::RENAMED_PACKAGES[$namespace] ?? null;
    }

    private function thirdPartyPackage(
        string $missingClass,
    ): ?string {
        $parts = explode('\\', ltrim($missingClass, '\\'));

        if (
            count($parts) < 3
            || $parts[0] === 'Marko'
        ) {
            return null;
        }

        return "$parts[0]/$parts[1]";
    }

    /**
     * A package name as it is compared: without hyphens, in lower case.
     */
    private function comparable(
        string $packageName,
    ): string {
        return strtolower(str_replace('-', '', $packageName));
    }
}
