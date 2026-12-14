<?php

declare(strict_types=1);

use Statamic\Facades\Blueprint as BlueprintFacade;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Site;
use Statamic\Fields\Blueprint;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\FeaturedImageCreditResolver;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

/**
 * Tests for FeaturedImageCreditResolver::blueprintCarriesToggle(), which decides
 * whether an entry blueprint can take the featured image credit toggle (#789).
 *
 * @command  php vendor/bin/pest tests/Integration/FeaturedImageCreditToggleTest.php
 */
uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

/**
 * The test collection's blueprints, by whether each carries the toggle.
 *
 * @var array<string, bool>
 */
const CREDIT_TOGGLE_BLUEPRINTS = ['bare' => false, 'credited' => true];

beforeEach(function (): void {
    Site::setSites([
        'default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/'],
    ]);

    $collection = CollectionFacade::make('credit_toggle');
    $collection->sites(['default']);
    $collection->save();

    foreach (CREDIT_TOGGLE_BLUEPRINTS as $handle => $carries) {
        $fields = [['handle' => 'title', 'field' => ['type' => 'text']]];

        if ($carries) {
            $fields[] = ['handle' => 'featured_image_credit_query', 'field' => ['type' => 'toggle']];
        }

        $blueprint = BlueprintFacade::make($handle);
        $blueprint->setNamespace('collections.credit_toggle');
        $blueprint->setContents(['fields' => $fields]);
        $blueprint->save();
    }
});

afterEach(function (): void {
    // Blueprints are not Stache items, so they are removed by hand
    foreach (array_keys(CREDIT_TOGGLE_BLUEPRINTS) as $handle) {
        $blueprint = BlueprintFacade::find('collections.credit_toggle.'.$handle);

        if ($blueprint instanceof Blueprint) {
            $blueprint->delete();
        }
    }
});

it('answers whether a blueprint carries the credit toggle', function (string $collection, string $blueprint, bool $expected): void {
    expect(FeaturedImageCreditResolver::blueprintCarriesToggle($collection, $blueprint))->toBe($expected);
})->with([
    'a blueprint with the field' => ['credit_toggle', 'credited', true],
    'a blueprint without the field' => ['credit_toggle', 'bare', false],
    'a blueprint the collection does not have' => ['credit_toggle', 'missing', false],
    'a collection that does not exist' => ['no_such_collection', 'credited', false],
]);
