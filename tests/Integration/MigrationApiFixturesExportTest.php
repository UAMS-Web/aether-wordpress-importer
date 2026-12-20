<?php

declare(strict_types=1);

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\MigrationApiFixtures;

uses(StatamicTestCase::class);

/**
 * The WXR an export of one post with the given slug writes.
 *
 * @param  string  $slug  The post's slug
 */
function fixtureExportOf(string $slug): string
{
    $contents = file_get_contents(MigrationApiFixtures::wxr(['post' => [MigrationApiFixtures::post('post', ['slug' => $slug])]]));

    if ($contents === false) {
        throw new RuntimeException('The export could not be read.');
    }

    return $contents;
}

it('gives each export a test builds its own posts (#1026)', function (): void {
    $first = fixtureExportOf('first-export-post');
    $second = fixtureExportOf('second-export-post');

    expect($first)->toContain('first-export-post')
        ->and($first)->not->toContain('second-export-post')
        ->and($second)->toContain('second-export-post')
        ->and($second)->not->toContain('first-export-post');
});

it('keeps answering a response a test faked for another address before an export', function (): void {
    Http::fake(['https://other.test/*' => Http::response(['kept' => true], 200)]);

    fixtureExportOf('first-export-post');
    fixtureExportOf('second-export-post');

    $response = Http::get('https://other.test/check');

    expect($response)->toBeInstanceOf(Response::class)
        ->and($response instanceof Response ? $response->json('kept') : null)->toBeTrue();
});
