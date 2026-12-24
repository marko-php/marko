<?php

declare(strict_types=1);

use Marko\CodeIndexer\ValueObject\TemplateEntry;

it('resolves a template by short module name, full module name and templates_for target', function (): void {
    $own = new TemplateEntry(
        'app/web',
        'page',
        '/project/app/web/resources/views/page.latte',
        'latte',
    );
    $supplied = new TemplateEntry(
        'acme/panel-latte',
        'layout/base',
        '/project/vendor/acme/panel-latte/resources/views/layout/base.latte',
        'latte',
        'marko/admin-panel',
    );

    expect($own->matches('web::page'))->toBeTrue()
        ->and($own->matches('app/web::page'))->toBeTrue()
        ->and($supplied->matches('admin-panel::layout/base'))->toBeTrue()
        ->and($supplied->matches('marko/admin-panel::layout/base'))->toBeTrue();
});

it('does not match another module, another path or an empty module name', function (): void {
    $entry = new TemplateEntry(
        'app/web',
        'page',
        '/project/app/web/resources/views/page.latte',
        'latte',
        'marko/admin-panel',
    );

    expect($entry->matches('blog::page'))->toBeFalse()
        ->and($entry->matches('acme/web::page'))->toBeFalse()
        ->and($entry->matches('web::other'))->toBeFalse()
        ->and($entry->matches('web::page/extra'))->toBeFalse()
        ->and($entry->matches('::page'))->toBeFalse();
});

it('matches a plain template name without a module', function (): void {
    $entry = new TemplateEntry(
        'app/web',
        'layout/base',
        '/project/app/web/resources/views/layout/base.latte',
        'latte',
    );

    expect($entry->matches('layout/base'))->toBeTrue()
        ->and($entry->matches('page'))->toBeFalse();
});

it('returns the short name people write, using the templates_for target when there is one', function (): void {
    $own = new TemplateEntry(
        'app/web',
        'page',
        '/project/app/web/resources/views/page.latte',
        'latte',
    );
    $supplied = new TemplateEntry(
        'acme/panel-latte',
        'layout/base',
        '/project/vendor/acme/panel-latte/resources/views/layout/base.latte',
        'latte',
        'marko/admin-panel',
    );
    $unscoped = new TemplateEntry(
        'Catalog',
        'list',
        '/project/app/catalog/resources/views/list.latte',
        'latte',
    );

    expect($own->qualifiedName())->toBe('web::page')
        ->and($supplied->qualifiedName())->toBe('admin-panel::layout/base')
        ->and($unscoped->qualifiedName())->toBe('Catalog::list');
});
