<?php

declare(strict_types=1);

namespace Marko\Search\Value;

use SortDirection;

/**
 * @phpstan-consistent-constructor
 */
readonly class SearchCriteria
{
    /**
     * @param array<SearchFilter> $filters
     */
    public function __construct(
        public string $query = '',
        public array $filters = [],
        public string $sortBy = '',
        public SortDirection $sortDirection = SortDirection::Ascending,
        public int $page = 1,
        public int $perPage = 15,
    ) {}

    public static function create(
        string $query = '',
    ): static {
        return new static($query);
    }

    public function withFilter(
        SearchFilter $filter,
    ): static {
        $filters = $this->filters;
        $filters[] = $filter;

        return new static(
            $this->query,
            $filters,
            $this->sortBy,
            $this->sortDirection,
            $this->page,
            $this->perPage,
        );
    }

    public function withSort(
        string $field,
        SortDirection $direction = SortDirection::Ascending,
    ): static {
        return new static(
            $this->query,
            $this->filters,
            $field,
            $direction,
            $this->page,
            $this->perPage,
        );
    }

    public function withPage(
        int $page,
    ): static {
        return new static(
            $this->query,
            $this->filters,
            $this->sortBy,
            $this->sortDirection,
            $page,
            $this->perPage,
        );
    }

    public function withPerPage(
        int $perPage,
    ): static {
        return new static(
            $this->query,
            $this->filters,
            $this->sortBy,
            $this->sortDirection,
            $this->page,
            $perPage,
        );
    }
}
