<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Tests\PackageApps\PackageCase;
use Marko\Validation\Contracts\ValidatorInterface;
use Marko\Validation\Rules\RecordRules;
use PackageApps\ValidationDatabase\Entity\Account;
use PackageApps\ValidationDatabase\Repository\AccountRepository;

return new PackageCase(
    with: ['database-sqlite'],
    files: [
        'config/database.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            return [
                'driver' => 'sqlite',
                'database' => 'storage/database.sqlite',
            ];
            PHP,
        ...packageAppModule('PackageApps\\ValidationDatabase\\'),
        'app/package-app/src/Entity/Account.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\ValidationDatabase\Entity;

            use Marko\Database\Attributes\Column;
            use Marko\Database\Attributes\Table;
            use Marko\Database\Entity\Entity;

            #[Table('accounts')]
            class Account extends Entity
            {
                #[Column(primaryKey: true, autoIncrement: true)]
                public ?int $id = null;

                #[Column(length: 255, unique: true)]
                public string $email = '';
            }
            PHP,
        'app/package-app/src/Repository/AccountRepository.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\ValidationDatabase\Repository;

            use Marko\Database\Repository\Repository;
            use PackageApps\ValidationDatabase\Entity\Account;

            /**
             * @extends Repository<Account>
             */
            class AccountRepository extends Repository
            {
                protected const string ENTITY_CLASS = Account::class;
            }
            PHP,
    ],
    use: function (Application $app): void {
        migratePackageApp($app);

        $account = new Account();
        $account->email = 'ada@example.com';
        $app->container->get(AccountRepository::class)->save($account);

        $validator = $app->container->get(ValidatorInterface::class);
        $recordRules = $app->container->get(RecordRules::class);
        $rules = fn (): array => [
            'email' => ['required', 'email', $recordRules->unique(Account::class, 'email')],
            'account_id' => [$recordRules->exists(Account::class)],
        ];

        $taken = $validator->validate(['email' => 'ada@example.com', 'account_id' => 9999], $rules());
        $free = $validator->validate(['email' => 'grace@example.com', 'account_id' => $account->id], $rules());

        // On update the record itself is left out.
        $own = $validator->validate(
            ['email' => 'ada@example.com'],
            ['email' => [$recordRules->unique(Account::class, 'email')->ignore($account->id)]],
        );

        expect($taken->keys())->toBe(['email', 'account_id'])
            ->and($taken->first('email'))->toContain('email')
            ->and($free->isEmpty())->toBeTrue()
            ->and($own->isEmpty())->toBeTrue();
    },
);
