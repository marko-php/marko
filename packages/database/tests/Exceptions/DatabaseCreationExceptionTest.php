<?php

declare(strict_types=1);

use Marko\Core\Exceptions\DetailedExceptionInterface;
use Marko\Database\Exceptions\DatabaseCreationException;

class CreationDetailedException extends RuntimeException implements DetailedExceptionInterface
{
    public function getContext(): string
    {
        return 'SQLSTATE[08006] connection refused';
    }

    public function getSuggestion(): string
    {
        return 'Start the database server';
    }
}

it(
    'carries the context of a previous exception that implements DetailedExceptionInterface into a DatabaseCreationException',
    function (): void {
        $exception = DatabaseCreationException::failed(
            database: 'app_test',
            previous: new CreationDetailedException('Connection failed'),
        );

        expect($exception->getMessage())
            ->toBe("Could not create database 'app_test': Connection failed (SQLSTATE[08006] connection refused)");
    },
);
