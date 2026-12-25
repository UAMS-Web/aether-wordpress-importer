<?php

declare(strict_types=1);

/**
 * Tests that a Find-a-Doc reference to a post the source site no longer has is skipped without a
 * report and counted in one summary line, while a post not yet imported, a revision id and an id
 * the API cannot answer for are reported as before (#1091).
 *
 * @command  php vendor/bin/pest tests/Integration/FindADocDeletedPostTest.php
 */

use Mockery\MockInterface;
use Symfony\Component\Console\Output\NullOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\MigrationApiException;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\RevisionParents;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\Blocks\FindADocLocationsParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\Blocks\FindADocProvidersParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\FindADocEntryResolver;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class);

beforeEach(function (): void {
    ProcessingContext::setWordPressPageLink('https://uamshealth.com/one/');
    FindADocProvidersParser::resetTermsUsed();
    ImportWarningManager::clearWarnings();

    // 404 has no row, 9876 is a revision of a provider never imported, 1234 is a post not imported, and 77 cannot be read
    RevisionParents::set(static fn (int $id): array => match ($id) {
        404 => ['id' => 404, 'kind' => 'missing', 'post' => null],
        9876 => ['id' => 9876, 'kind' => 'revision', 'post' => ['id' => 5555, 'type' => 'provider']],
        77 => throw MigrationApiException::fromErrorResponse('The ids endpoint answered 503.', 'http_503'),
        default => ['id' => $id, 'kind' => 'post', 'post' => ['id' => $id, 'type' => 'provider']],
    });
});

afterEach(function (): void {
    ProcessingContext::clearSourceSite();
    ProcessingContext::clearWordPressPageLink();
    FindADocProvidersParser::resetTermsUsed();
    ImportWarningManager::clearWarnings();
    RevisionParents::clear();
});

/**
 * Parse a Providers block naming provider ids, over a resolver that finds only provider 7.
 *
 * @param  list<string>  $ids  The provider ids the block names
 * @return array<int|string, mixed> The replicator set
 */
function deletedPostProviders(array $ids): array
{
    /** @var AssetImporter&MockInterface $assets */
    $assets = Mockery::mock(AssetImporter::class)->shouldIgnoreMissing();
    $resolver = new FindADocEntryResolver(static fn (string $collection, string $site, string $postId): array => $collection === 'people' && $postId === '7' ? ['dr-smith-7-aaaa'] : []);

    return new FindADocProvidersParser($resolver)->parse(
        ['data' => [
            'block_fad_providers_heading' => 'Heading',
            'block_fad_providers_description' => 'Description',
            'block_fad_providers_filter_ids' => $ids,
        ]],
        'default',
        $assets,
        new NullOutput,
        [],
        [],
        'page'
    );
}

/**
 * The post ids reported as unresolved.
 *
 * @return list<mixed> The ids, in report order
 */
function deletedPostReported(): array
{
    return array_column(ImportWarningManager::getWarnings('content', 'find_a_doc_unresolved_post'), 'post_id');
}

/**
 * The summary line counting the skipped references.
 *
 * @return array<int|string, mixed> The warnings of that type
 */
function deletedPostSummary(): array
{
    return ImportWarningManager::getWarnings('content', FindADocEntryResolver::DELETED_POST_SKIPPED);
}

/**
 * The summary line's data, or an empty array when there is none.
 *
 * @return array<int|string, mixed> The first warning of that type
 */
function deletedPostLine(): array
{
    $line = deletedPostSummary()[0] ?? [];

    return \is_array($line) ? $line : [];
}

it('skips a provider the API says has no row, without a report, and keeps the rest', function (): void {
    $set = deletedPostProviders(['404', '7']);

    expect($set['providers'] ?? null)->toBe(['dr-smith-7-aaaa'])
        ->and(deletedPostReported())->toBe([])
        ->and(deletedPostSummary())->toHaveCount(1)
        ->and(deletedPostLine()['references'] ?? null)->toBe(1);
});

it('reports a post not imported, a revision whose parent was not imported, and an id the API cannot answer for', function (): void {
    deletedPostProviders(['1234', '9876', '77', '404']);

    expect(deletedPostReported())->toBe(['1234', '9876', '77'])
        ->and(deletedPostLine()['references'] ?? null)->toBe(1);
});

it('counts a deleted post once per page in one summary line', function (): void {
    deletedPostProviders(['404', '404']);
    deletedPostProviders(['404']);
    ProcessingContext::setWordPressPageLink('https://uamshealth.com/two/');
    deletedPostProviders(['404']);

    expect(deletedPostSummary())->toHaveCount(1)
        ->and(deletedPostLine()['references'] ?? null)->toBe(2)
        ->and(deletedPostLine()['reason'] ?? null)->toStartWith('2 Find-a-Doc references name WordPress post ids')
        ->and(deletedPostReported())->toBe([]);
});

it('starts the count again when the run clears its warnings', function (): void {
    deletedPostProviders(['404']);
    ImportWarningManager::clearWarnings();
    ProcessingContext::setWordPressPageLink('https://uamshealth.com/two/');
    deletedPostProviders(['404']);

    expect(deletedPostLine()['references'] ?? null)->toBe(1)
        ->and(deletedPostLine()['reason'] ?? null)->toStartWith('1 Find-a-Doc reference names a WordPress post id');
});

it('skips a deleted location in a Locations block the same way', function (): void {
    /** @var AssetImporter&MockInterface $assets */
    $assets = Mockery::mock(AssetImporter::class)->shouldIgnoreMissing();
    $resolver = new FindADocEntryResolver(static fn (): array => []);

    new FindADocLocationsParser($resolver)->parse(
        ['data' => [
            'block_fad_locations_heading' => 'Heading',
            'block_fad_locations_description' => 'Description',
            'block_fad_locations_filter_ids' => ['404', '1234'],
        ]],
        'default',
        $assets,
        new NullOutput,
        [],
        [],
        'page'
    );

    expect(deletedPostReported())->toBe(['1234'])
        ->and(deletedPostLine()['references'] ?? null)->toBe(1);
});

it('takes an id for deleted only on the site the run reads, and only once the API was asked', function (): void {
    ProcessingContext::setSourceSite('https://uamshealth.com/');
    $runSite = ProcessingContext::getSourceSite();
    RevisionParents::parentOf('404');

    expect($runSite)->toBeString()
        ->and(FindADocEntryResolver::noPostOn('404', null))->toBeTrue()
        ->and(FindADocEntryResolver::noPostOn('404', $runSite))->toBeTrue()
        ->and(FindADocEntryResolver::noPostOn('404', 'https://other.uams.edu/'))->toBeFalse()
        ->and(FindADocEntryResolver::noPostOn('1234', null))->toBeFalse()
        ->and(new FindADocEntryResolver(static fn (): array => [], 'https://other.uams.edu/')->hasNoPost('404'))->toBeFalse();
});

it('knows no id is deleted on a run that does not read the API', function (): void {
    RevisionParents::clear();

    deletedPostProviders(['404']);

    expect(deletedPostReported())->toBe(['404'])
        ->and(deletedPostSummary())->toBe([]);
});

it('counts references apart by post type, id, site, page and address, and states the count in full', function (): void {
    ProcessingContext::setWordPressPageLink('https://uamshealth.com/one/');
    $skip = static fn (string $type, string $id, string $site, ?string $slug) => FindADocEntryResolver::skipDeleted($type, $id, $site, $slug);

    $skip('provider', '404', 'default', 'page');
    $skip('provider', '404', 'default', 'page');

    expect(deletedPostLine())->toBe([
        'references' => 1,
        'reason' => '1 Find-a-Doc reference names a WordPress post id the source site has no row for, so the post was deleted. '
            .'They were skipped and not reported one by one; remove them in WordPress.',
    ]);

    $skip('location', '404', 'default', 'page');
    $skip('provider', '405', 'default', 'page');
    $skip('provider', '404', 'health', 'page');
    $skip('provider', '404', 'default', 'other');
    $skip('provider', '404', 'default', null);
    $skip('provider', '404', 'default', '');
    ProcessingContext::setWordPressPageLink('https://uamshealth.com/two/');
    $skip('provider', '404', 'default', 'page');
    ProcessingContext::clearWordPressPageLink();
    $skip('provider', '404', 'default', 'page');
    ProcessingContext::setWordPressPageLink('');
    $skip('provider', '404', 'default', 'page');

    expect(deletedPostLine())->toBe([
        'references' => 10,
        'reason' => '10 Find-a-Doc references name WordPress post ids the source site has no row for, so the post was deleted. '
            .'They were skipped and not reported one by one; remove them in WordPress.',
    ]);
});
