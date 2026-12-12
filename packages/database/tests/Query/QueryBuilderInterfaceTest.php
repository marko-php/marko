<?php

declare(strict_types=1);

use Marko\Database\Query\QueryBuilderInterface;
use Marko\Database\Tests\Query\Helpers;

describe('QueryBuilderInterface', function (): void {
    it('defines table() method to set target table', function (): void {
        $reflection = new ReflectionClass(QueryBuilderInterface::class);

        expect($reflection->isInterface())->toBeTrue()
            ->and($reflection->hasMethod('table'))->toBeTrue();

        $method = $reflection->getMethod('table');
        $params = $method->getParameters();

        expect($params)->toHaveCount(2)
            ->and($params[0]->getName())->toBe('table')
            ->and($params[0]->getType()?->getName())->toBe('string')
            ->and($params[1]->getName())->toBe('alias')
            ->and($params[1]->getType()?->getName())->toBe('string')
            ->and($params[1]->allowsNull())->toBeTrue()
            ->and($params[1]->getDefaultValue())->toBeNull();

        // Returns self for fluent chaining
        $returnType = $method->getReturnType();
        expect($returnType?->getName())->toBe('static');
    });

    it('defines select() method for column selection', function (): void {
        $reflection = new ReflectionClass(QueryBuilderInterface::class);

        expect($reflection->hasMethod('select'))->toBeTrue();

        $method = $reflection->getMethod('select');
        $params = $method->getParameters();

        expect($params)->toHaveCount(1)
            ->and($params[0]->getName())->toBe('columns')
            ->and($params[0]->isVariadic())->toBeTrue()
            ->and($params[0]->getType()?->getName())->toBe('string');

        $returnType = $method->getReturnType();
        expect($returnType?->getName())->toBe('static');
    });

    it('defines where() method with column, operator, value', function (): void {
        $reflection = new ReflectionClass(QueryBuilderInterface::class);

        expect($reflection->hasMethod('where'))->toBeTrue();

        $method = $reflection->getMethod('where');
        Helpers::assertColumnOperatorValueParams($method->getParameters());

        $returnType = $method->getReturnType();
        expect($returnType?->getName())->toBe('static');
    });

    it('defines whereIn() method for IN clauses', function (): void {
        $reflection = new ReflectionClass(QueryBuilderInterface::class);

        expect($reflection->hasMethod('whereIn'))->toBeTrue();

        $method = $reflection->getMethod('whereIn');
        $params = $method->getParameters();

        expect($params)->toHaveCount(2)
            ->and($params[0]->getName())->toBe('column')
            ->and($params[0]->getType()?->getName())->toBe('string')
            ->and($params[1]->getName())->toBe('values')
            ->and($params[1]->getType()?->getName())->toBe('array');

        $returnType = $method->getReturnType();
        expect($returnType?->getName())->toBe('static');
    });

    it('defines whereNull() and whereNotNull() methods', function (): void {
        $reflection = new ReflectionClass(QueryBuilderInterface::class);

        expect($reflection->hasMethod('whereNull'))->toBeTrue()
            ->and($reflection->hasMethod('whereNotNull'))->toBeTrue();

        $whereNull = $reflection->getMethod('whereNull');
        $whereNullParams = $whereNull->getParameters();
        expect($whereNullParams)->toHaveCount(1)
            ->and($whereNullParams[0]->getName())->toBe('column')
            ->and($whereNullParams[0]->getType()?->getName())->toBe('string')
            ->and($whereNull->getReturnType()?->getName())->toBe('static');

        $whereNotNull = $reflection->getMethod('whereNotNull');
        $whereNotNullParams = $whereNotNull->getParameters();
        expect($whereNotNullParams)->toHaveCount(1)
            ->and($whereNotNullParams[0]->getName())->toBe('column')
            ->and($whereNotNullParams[0]->getType()?->getName())->toBe('string')
            ->and($whereNotNull->getReturnType()?->getName())->toBe('static');
    });

    it('defines orWhere() for OR conditions', function (): void {
        $reflection = new ReflectionClass(QueryBuilderInterface::class);

        expect($reflection->hasMethod('orWhere'))->toBeTrue();

        $method = $reflection->getMethod('orWhere');
        Helpers::assertColumnOperatorValueParams($method->getParameters());

        $returnType = $method->getReturnType();
        expect($returnType?->getName())->toBe('static');
    });

    it('defines join(), leftJoin(), rightJoin() methods', function (): void {
        $reflection = new ReflectionClass(QueryBuilderInterface::class);

        expect($reflection->hasMethod('join'))->toBeTrue()
            ->and($reflection->hasMethod('leftJoin'))->toBeTrue()
            ->and($reflection->hasMethod('rightJoin'))->toBeTrue();

        // Check join() method
        $join = $reflection->getMethod('join');
        $joinParams = $join->getParameters();
        expect($joinParams)->toHaveCount(4)
            ->and($joinParams[0]->getName())->toBe('table')
            ->and($joinParams[0]->getType()?->getName())->toBe('string')
            ->and($joinParams[1]->getName())->toBe('first')
            ->and($joinParams[1]->getType()?->getName())->toBe('string')
            ->and($joinParams[2]->getName())->toBe('operator')
            ->and($joinParams[2]->getType()?->getName())->toBe('string')
            ->and($joinParams[3]->getName())->toBe('second')
            ->and($joinParams[3]->getType()?->getName())->toBe('string')
            ->and($join->getReturnType()?->getName())->toBe('static');

        // Check leftJoin() method
        $leftJoin = $reflection->getMethod('leftJoin');
        Helpers::assertJoinParams($leftJoin->getParameters());
        expect($leftJoin->getReturnType()?->getName())->toBe('static');

        // Check rightJoin() method
        $rightJoin = $reflection->getMethod('rightJoin');
        Helpers::assertJoinParams($rightJoin->getParameters());
        expect($rightJoin->getReturnType()?->getName())->toBe('static');
    });

    it('defines orderBy() with a SortDirection direction that defaults to ascending', function (): void {
        $reflection = new ReflectionClass(QueryBuilderInterface::class);

        expect($reflection->hasMethod('orderBy'))->toBeTrue();

        $method = $reflection->getMethod('orderBy');
        $params = $method->getParameters();

        expect($params)->toHaveCount(2)
            ->and($params[0]->getName())->toBe('column')
            ->and($params[0]->getType()?->getName())->toBe('string')
            ->and($params[1]->getName())->toBe('direction')
            ->and($params[1]->getType()?->getName())->toBe('SortDirection')
            ->and($params[1]->isDefaultValueAvailable())->toBeTrue()
            ->and($params[1]->getDefaultValue())->toBe(SortDirection::Ascending);

        $returnType = $method->getReturnType();
        expect($returnType?->getName())->toBe('static');
    });

    it('defines limit() and offset() methods', function (): void {
        $reflection = new ReflectionClass(QueryBuilderInterface::class);

        expect($reflection->hasMethod('limit'))->toBeTrue()
            ->and($reflection->hasMethod('offset'))->toBeTrue();

        $limit = $reflection->getMethod('limit');
        $limitParams = $limit->getParameters();
        expect($limitParams)->toHaveCount(1)
            ->and($limitParams[0]->getName())->toBe('limit')
            ->and($limitParams[0]->getType()?->getName())->toBe('int')
            ->and($limit->getReturnType()?->getName())->toBe('static');

        $offset = $reflection->getMethod('offset');
        $offsetParams = $offset->getParameters();
        expect($offsetParams)->toHaveCount(1)
            ->and($offsetParams[0]->getName())->toBe('offset')
            ->and($offsetParams[0]->getType()?->getName())->toBe('int')
            ->and($offset->getReturnType()?->getName())->toBe('static');
    });

    it('defines get() method returning array of rows', function (): void {
        $reflection = new ReflectionClass(QueryBuilderInterface::class);

        expect($reflection->hasMethod('get'))->toBeTrue();

        $method = $reflection->getMethod('get');
        expect($method->getParameters())->toBeEmpty();

        $returnType = $method->getReturnType();
        expect($returnType?->getName())->toBe('array');
    });

    it('defines first() method returning single row or null', function (): void {
        $reflection = new ReflectionClass(QueryBuilderInterface::class);

        expect($reflection->hasMethod('first'))->toBeTrue();

        $method = $reflection->getMethod('first');
        expect($method->getParameters())->toBeEmpty();

        $returnType = $method->getReturnType();
        expect($returnType?->getName())->toBe('array')
            ->and($returnType?->allowsNull())->toBeTrue();
    });

    it('defines insert() method with data array', function (): void {
        $reflection = new ReflectionClass(QueryBuilderInterface::class);

        expect($reflection->hasMethod('insert'))->toBeTrue();

        $method = $reflection->getMethod('insert');
        $params = $method->getParameters();

        expect($params)->toHaveCount(2)
            ->and($params[0]->getName())->toBe('data')
            ->and($params[0]->getType()?->getName())->toBe('array')
            ->and($params[1]->getName())->toBe('primaryKey')
            ->and($params[1]->getType()?->getName())->toBe('string')
            ->and($params[1]->isOptional())->toBeTrue();

        $returnType = $method->getReturnType();
        expect($returnType?->getName())->toBe('int');
    });

    it('defines update() method with data array', function (): void {
        $reflection = new ReflectionClass(QueryBuilderInterface::class);

        expect($reflection->hasMethod('update'))->toBeTrue();

        $method = $reflection->getMethod('update');
        $params = $method->getParameters();

        expect($params)->toHaveCount(1)
            ->and($params[0]->getName())->toBe('data')
            ->and($params[0]->getType()?->getName())->toBe('array');

        $returnType = $method->getReturnType();
        expect($returnType?->getName())->toBe('int');
    });

    it('defines delete() method', function (): void {
        $reflection = new ReflectionClass(QueryBuilderInterface::class);

        expect($reflection->hasMethod('delete'))->toBeTrue();

        $method = $reflection->getMethod('delete');
        expect($method->getParameters())->toBeEmpty();

        $returnType = $method->getReturnType();
        expect($returnType?->getName())->toBe('int');
    });

    it('defines count() method returning integer', function (): void {
        $reflection = new ReflectionClass(QueryBuilderInterface::class);

        expect($reflection->hasMethod('count'))->toBeTrue();

        $method = $reflection->getMethod('count');
        $params = $method->getParameters();

        // count() takes an optional nullable column argument
        expect($params)->toHaveCount(1)
            ->and($params[0]->getName())->toBe('column')
            ->and($params[0]->isOptional())->toBeTrue()
            ->and($params[0]->allowsNull())->toBeTrue()
            ->and($params[0]->getDefaultValue())->toBeNull();

        $returnType = $method->getReturnType();
        expect($returnType?->getName())->toBe('int')
            ->and($returnType?->allowsNull())->toBeFalse();
    });

    it('defines raw() method for raw SQL with bindings', function (): void {
        $reflection = new ReflectionClass(QueryBuilderInterface::class);

        expect($reflection->hasMethod('raw'))->toBeTrue();

        $method = $reflection->getMethod('raw');
        Helpers::assertSqlBindingsParams($method->getParameters());

        $returnType = $method->getReturnType();
        expect($returnType?->getName())->toBe('array');
    });

    it('QueryBuilderInterface declares a selectRaw method', function (): void {
        $reflection = new ReflectionClass(QueryBuilderInterface::class);

        expect($reflection->hasMethod('selectRaw'))->toBeTrue();
    });

    it(
        'QueryBuilderInterface::selectRaw takes a string expression as the first parameter named "expression"',
        function (): void {
            $reflection = new ReflectionClass(QueryBuilderInterface::class);
            $method = $reflection->getMethod('selectRaw');
            $params = $method->getParameters();

            expect($params[0]->getName())->toBe('expression')
                ->and($params[0]->getType()?->getName())->toBe('string');
        },
    );

    it(
        'QueryBuilderInterface::selectRaw takes an array bindings as the second parameter named "bindings" with default []',
        function (): void {
            $reflection = new ReflectionClass(QueryBuilderInterface::class);
            $method = $reflection->getMethod('selectRaw');
            $params = $method->getParameters();

            expect($params[1]->getName())->toBe('bindings')
                ->and($params[1]->getType()?->getName())->toBe('array')
                ->and($params[1]->isDefaultValueAvailable())->toBeTrue()
                ->and($params[1]->getDefaultValue())->toBeEmpty();
        },
    );

    it('QueryBuilderInterface::selectRaw returns static', function (): void {
        $reflection = new ReflectionClass(QueryBuilderInterface::class);
        $method = $reflection->getMethod('selectRaw');
        $returnType = $method->getReturnType();

        expect($returnType?->getName())->toBe('static');
    });

    it('QueryBuilderInterface declares a whereRaw method', function (): void {
        $reflection = new ReflectionClass(QueryBuilderInterface::class);

        expect($reflection->hasMethod('whereRaw'))->toBeTrue();
    });

    it(
        'QueryBuilderInterface::whereRaw takes a string expression as the first parameter named "expression"',
        function (): void {
            $reflection = new ReflectionClass(QueryBuilderInterface::class);
            $method = $reflection->getMethod('whereRaw');
            $params = $method->getParameters();

            expect($params[0]->getName())->toBe('expression')
                ->and($params[0]->getType()?->getName())->toBe('string');
        },
    );

    it(
        'QueryBuilderInterface::whereRaw takes an array bindings as the second parameter named "bindings" with default []',
        function (): void {
            $reflection = new ReflectionClass(QueryBuilderInterface::class);
            $method = $reflection->getMethod('whereRaw');
            $params = $method->getParameters();

            expect($params[1]->getName())->toBe('bindings')
                ->and($params[1]->getType()?->getName())->toBe('array')
                ->and($params[1]->isDefaultValueAvailable())->toBeTrue()
                ->and($params[1]->getDefaultValue())->toBeEmpty();
        },
    );

    it('QueryBuilderInterface::whereRaw returns static', function (): void {
        $reflection = new ReflectionClass(QueryBuilderInterface::class);
        $method = $reflection->getMethod('whereRaw');
        $returnType = $method->getReturnType();

        expect($returnType?->getName())->toBe('static');
    });

    it('QueryBuilderInterface declares an orderByRaw method', function (): void {
        $reflection = new ReflectionClass(QueryBuilderInterface::class);

        expect($reflection->hasMethod('orderByRaw'))->toBeTrue();
    });

    it(
        'QueryBuilderInterface::orderByRaw takes a string expression as the first parameter named "expression"',
        function (): void {
            $reflection = new ReflectionClass(QueryBuilderInterface::class);
            $method = $reflection->getMethod('orderByRaw');
            $params = $method->getParameters();

            expect($params[0]->getName())->toBe('expression')
                ->and($params[0]->getType()?->getName())->toBe('string');
        },
    );

    it(
        'QueryBuilderInterface::orderByRaw takes a SortDirection as the second parameter named "direction" with default SortDirection::Ascending',
        function (): void {
            $reflection = new ReflectionClass(QueryBuilderInterface::class);
            $method = $reflection->getMethod('orderByRaw');
            $params = $method->getParameters();

            expect($params[1]->getName())->toBe('direction')
                ->and($params[1]->getType()?->getName())->toBe('SortDirection')
                ->and($params[1]->isDefaultValueAvailable())->toBeTrue()
                ->and($params[1]->getDefaultValue())->toBe(SortDirection::Ascending);
        },
    );

    it('QueryBuilderInterface::orderByRaw returns static', function (): void {
        $reflection = new ReflectionClass(QueryBuilderInterface::class);
        $method = $reflection->getMethod('orderByRaw');
        $returnType = $method->getReturnType();

        expect($returnType?->getName())->toBe('static');
    });

    it(
        'defines min() and max() returning int|float|string|null and sum() and avg() returning int|float|null',
        function (): void {
            $reflection = new ReflectionClass(QueryBuilderInterface::class);
            $expected = [
                'min' => ['float', 'int', 'null', 'string'],
                'max' => ['float', 'int', 'null', 'string'],
                'sum' => ['float', 'int', 'null'],
                'avg' => ['float', 'int', 'null'],
            ];

            foreach ($expected as $method => $expectedTypeNames) {
                expect($reflection->hasMethod($method))->toBeTrue();

                $m = $reflection->getMethod($method);
                $params = $m->getParameters();
                $returnType = $m->getReturnType();

                expect($params)->toHaveCount(1)
                    ->and($params[0]->getName())->toBe('column')
                    ->and($params[0]->getType()?->getName())->toBe('string')
                    ->and($returnType)->toBeInstanceOf(ReflectionUnionType::class);

                $typeNames = array_map(
                    fn (ReflectionNamedType $t) => $t->getName(),
                    $returnType->getTypes(),
                );
                sort($typeNames);

                expect($typeNames)->toBe($expectedTypeNames)
                    ->and($returnType->allowsNull())->toBeTrue();
            }
        },
    );

    it('declares lockForUpdate, sharedLock, skipLocked and noWait returning static', function (string $name): void {
        $method = new ReflectionMethod(QueryBuilderInterface::class, $name);

        expect($method->getParameters())->toBe([])
            ->and($method->getReturnType()?->getName())->toBe('static');
    })->with(['lockForUpdate', 'sharedLock', 'skipLocked', 'noWait']);

    it('declares upsert taking rows, uniqueBy and an optional update list', function (): void {
        $method = new ReflectionMethod(QueryBuilderInterface::class, 'upsert');
        $params = $method->getParameters();

        expect($method->getReturnType()?->getName())->toBe('int')
            ->and(array_map(fn (ReflectionParameter $param): string => $param->getName(), $params))
            ->toBe(['rows', 'uniqueBy', 'update'])
            ->and($params[2]->allowsNull())->toBeTrue()
            ->and($params[2]->getDefaultValue())->toBeNull();
    });
});
