<?php

declare(strict_types=1);

use Marko\CodeIndexer\ValueObject\TemplateEntry;

it('resolves a template by short module name, full module name and templates_for target', function (): void {
    $own = new TemplateEntry(
        moduleName: 'app/web',
        templateName: 'page',
        absolutePath: '/project/app/web/resources/views/page.latte',
        extension: 'latte',
    );
    $supplied = new TemplateEntry(
        moduleName: 'acme/panel-latte',
        templateName: 'layout/base',
        absolutePath: '/project/vendor/acme/panel-latte/resources/views/layout/base.latte',
        extension: 'latte',
        templatesFor: 'marko/admin-panel',
    );

    expect($own->matches('web::page'))->toBeTrue()
        ->and($own->matches('app/web::page'))->toBeTrue()
        ->and($supplied->matches('admin-panel::layout/base'))->toBeTrue()
        ->and($supplied->matches('marko/admin-panel::layout/base'))->toBeTrue();
});

it('does not match another module, another path or an empty module name', function (): void {
    $entry = new TemplateEntry(
        moduleName: 'app/web',
        templateName: 'page',
        absolutePath: '/project/app/web/resources/views/page.latte',
        extension: 'latte',
        templatesFor: 'marko/admin-panel',
    );

    expect($entry->matches('blog::page'))->toBeFalse()
        ->and($entry->matches('acme/web::page'))->toBeFalse()
        ->and($entry->matches('web::other'))->toBeFalse()
        ->and($entry->matches('web::page/extra'))->toBeFalse()
        ->and($entry->matches('::page'))->toBeFalse();
});

it('matches a plain template name without a module', function (): void {
    $entry = new TemplateEntry(
        moduleName: 'app/web',
        templateName: 'layout/base',
        absolutePath: '/project/app/web/resources/views/layout/base.latte',
        extension: 'latte',
    );

    expect($entry->matches('layout/base'))->toBeTrue()
        ->and($entry->matches('page'))->toBeFalse();
});

it('returns the short name people write, using the templates_for target when there is one', function (): void {
    $own = new TemplateEntry(
        moduleName: 'app/web',
        templateName: 'page',
        absolutePath: '/project/app/web/resources/views/page.latte',
        extension: 'latte',
    );
    $supplied = new TemplateEntry(
        moduleName: 'acme/panel-latte',
        templateName: 'layout/base',
        absolutePath: '/project/vendor/acme/panel-latte/resources/views/layout/base.latte',
        extension: 'latte',
        templatesFor: 'marko/admin-panel',
    );
    $unscoped = new TemplateEntry(
        moduleName: 'Catalog',
        templateName: 'list',
        absolutePath: '/project/app/catalog/resources/views/list.latte',
        extension: 'latte',
    );

    expect($own->qualifiedName())->toBe('web::page')
        ->and($supplied->qualifiedName())->toBe('admin-panel::layout/base')
        ->and($unscoped->qualifiedName())->toBe('Catalog::list');
});
