<?php

declare(strict_types=1);

use AutoloadFixture\Catalog\CatalogItem;
use AutoloadFixture\Shop\ShopItem;

$fileLevelName = ShopItem::NAME;

it('loads an app class in file-level code', function () use ($fileLevelName): void {
    expect($fileLevelName)->toBe('shop item');
});

it('loads a modules class in a dataset', function (string $name): void {
    expect($name)->toBe('catalog item');
})->with([CatalogItem::NAME]);
