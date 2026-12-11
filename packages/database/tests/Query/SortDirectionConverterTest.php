<?php

declare(strict_types=1);

use Marko\Database\Query\SortDirectionConverter;

describe('SortDirectionConverter', function (): void {
    it('maps each SortDirection case to its SQL keyword', function (): void {
        expect(SortDirectionConverter::toSql(SortDirection::Ascending))->toBe('ASC')
            ->and(SortDirectionConverter::toSql(SortDirection::Descending))->toBe('DESC');
    });
});
