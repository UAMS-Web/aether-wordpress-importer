<?php

declare(strict_types=1);

use Symfony\Component\Console\Output\BufferedOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\DeferredProcessing\UnresolvedFindADocLinks;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;

/**
 * Tests that a Find-a-Doc link to a post the run never read is reported once per field
 * per source collection, and one to a post the run read but did not import is reported
 * against its item (#816).
 *
 * @command  php vendor/bin/pest tests/Unit/UnresolvedFindADocLinksTest.php
 */
beforeEach(function (): void {
    UnresolvedFindADocLinks::clear();
    ImportWarningManager::clearWarnings();
});

afterEach(function (): void {
    UnresolvedFindADocLinks::clear();
    ImportWarningManager::clearWarnings();
});

/**
 * Hold one condition's links to locations no entry carries.
 *
 * @param  string  $postId  The condition's post id
 * @param  non-empty-list<string>  $locations  The location post ids
 * @param  string  $site  The site handle
 */
function unresolvedConditionLinks(string $postId, array $locations, string $site = 'default'): void
{
    UnresolvedFindADocLinks::add('condition_values_not_imported', 'clinical_conditions', 'Condition', $site, $postId, "Condition {$postId}", [
        ['key' => 'condition_locations', 'collection' => 'clinical_locations', 'posts' => $locations],
    ]);
}

/**
 * The console lines a pass printed.
 *
 * @param  BufferedOutput  $output  The output
 * @return list<string> The lines
 */
function unresolvedLines(BufferedOutput $output): array
{
    return array_values(array_filter(explode(PHP_EOL, $output->fetch()), static fn (string $line): bool => $line !== ''));
}

it('reports links from three items to a post the run never read as one warning for the field, with the ids in its detail', function (): void {
    unresolvedConditionLinks('1', ['900']);
    unresolvedConditionLinks('2', ['900', '901']);
    unresolvedConditionLinks('3', ['900']);
    $output = new BufferedOutput;

    UnresolvedFindADocLinks::resolve('default', $output);

    expect(ImportWarningManager::getWarnings('content', 'condition_values_not_imported'))->toBe([[
        'site' => 'default',
        'collection' => 'clinical_conditions',
        'field' => 'condition_locations',
        'target_collection' => 'clinical_locations',
        'links' => 4,
        'detail' => 'condition_locations: 4 links to posts that are not clinical_locations posts in this run',
        'post_ids' => ['900', '901'],
    ]])
        ->and(unresolvedLines($output))->toBe(['clinical_conditions condition_locations: 4 links to posts that are not clinical_locations posts in this run; not imported.'])
        ->and(UnresolvedFindADocLinks::all())->toBe([]);
});

it('reports a link to a post the run read but did not import against its item', function (): void {
    UnresolvedFindADocLinks::recordPost('clinical_locations', 'default', '700');
    UnresolvedFindADocLinks::recordPost('clinical_locations', 'default', '701');
    unresolvedConditionLinks('1', ['700', '701']);
    $output = new BufferedOutput;

    UnresolvedFindADocLinks::resolve('default', $output);

    expect(ImportWarningManager::getWarnings('content', 'condition_values_not_imported'))->toBe([[
        'site' => 'default',
        'post_id' => '1',
        'title' => 'Condition 1',
        'detail' => 'condition_locations: posts 700, 701 have no clinical_locations entry',
    ]])
        ->and(unresolvedLines($output))->toBe(["Condition 1 'Condition 1': condition_locations: posts 700, 701 have no clinical_locations entry; not imported."]);
});

it('splits a field carrying both kinds of link, and groups only the posts the run never read', function (): void {
    UnresolvedFindADocLinks::recordPost('clinical_locations', 'default', '700');
    unresolvedConditionLinks('1', ['900', '700']);
    unresolvedConditionLinks('2', ['900']);

    UnresolvedFindADocLinks::resolve('default', new BufferedOutput);

    expect(array_column(ImportWarningManager::getWarnings('content', 'condition_values_not_imported'), 'detail'))->toBe([
        'condition_locations: post 700 has no clinical_locations entry',
        'condition_locations: 2 links to posts that are not clinical_locations posts in this run',
    ]);
});

it('groups by field, target collection, source collection and warning type, and says one link in the singular', function (): void {
    unresolvedConditionLinks('1', ['900']);
    UnresolvedFindADocLinks::add('condition_values_not_imported', 'clinical_conditions', 'Condition', 'default', '1', 'Condition 1', [
        ['key' => 'condition_treatments', 'collection' => 'clinical_services', 'posts' => ['900']],
    ]);
    UnresolvedFindADocLinks::add('treatment_values_not_imported', 'clinical_services', 'Treatment', 'default', '5', 'Treatment 5', [
        ['key' => 'condition_locations', 'collection' => 'clinical_locations', 'posts' => ['900']],
    ]);

    UnresolvedFindADocLinks::resolve('default', new BufferedOutput);

    expect(array_column(ImportWarningManager::getWarnings('content', 'condition_values_not_imported'), 'detail'))->toBe([
        'condition_locations: 1 link to posts that are not clinical_locations posts in this run',
        'condition_treatments: 1 link to posts that are not clinical_services posts in this run',
    ])
        ->and(array_column(ImportWarningManager::getWarnings('content', 'treatment_values_not_imported'), 'collection'))->toBe(['clinical_services']);
});

it('reads a post as carried only on its own site and in its own collection', function (): void {
    UnresolvedFindADocLinks::recordPost('clinical_locations', 'other', '700');
    UnresolvedFindADocLinks::recordPost('people', 'default', '700');
    unresolvedConditionLinks('1', ['700']);

    UnresolvedFindADocLinks::resolve('default', new BufferedOutput);

    expect(array_column(ImportWarningManager::getWarnings('content', 'condition_values_not_imported'), 'post_ids'))->toBe([['700']]);
});

it('keeps another site\'s links for its own pass, and reports each link once', function (): void {
    unresolvedConditionLinks('1', ['900']);
    unresolvedConditionLinks('2', ['901'], 'other');

    UnresolvedFindADocLinks::resolve('default', new BufferedOutput);
    UnresolvedFindADocLinks::resolve('default', new BufferedOutput);

    expect(ImportWarningManager::getWarnings('content', 'condition_values_not_imported'))->toHaveCount(1)
        ->and(array_column(UnresolvedFindADocLinks::all(), 'site'))->toBe(['other']);

    UnresolvedFindADocLinks::resolve('other', new BufferedOutput);

    expect(array_column(ImportWarningManager::getWarnings('content', 'condition_values_not_imported'), 'post_ids'))->toBe([['900'], ['901']]);
});

it('reports this site\'s links held after another site\'s', function (): void {
    unresolvedConditionLinks('2', ['901'], 'other');
    unresolvedConditionLinks('1', ['900']);

    UnresolvedFindADocLinks::resolve('default', new BufferedOutput);

    expect(array_column(ImportWarningManager::getWarnings('content', 'condition_values_not_imported'), 'post_ids'))->toBe([['900']])
        ->and(array_column(UnresolvedFindADocLinks::all(), 'site'))->toBe(['other']);
});

it('lists the ids in numeric order', function (): void {
    unresolvedConditionLinks('1', ['1000', '99', '200']);

    UnresolvedFindADocLinks::resolve('default', new BufferedOutput);

    expect(array_column(ImportWarningManager::getWarnings('content', 'condition_values_not_imported'), 'post_ids'))->toBe([['99', '200', '1000']]);
});

it('forgets the posts read when cleared', function (): void {
    UnresolvedFindADocLinks::recordPost('clinical_locations', 'default', '700');
    UnresolvedFindADocLinks::clear();
    unresolvedConditionLinks('1', ['700']);

    UnresolvedFindADocLinks::resolve('default', new BufferedOutput);

    expect(array_column(ImportWarningManager::getWarnings('content', 'condition_values_not_imported'), 'post_ids'))->toBe([['700']]);
});

/**
 * Hold one item's link to some locations, with the entry field that names them.
 *
 * @param  string  $source  The collection the item is imported into
 * @param  string  $site  The site handle
 * @param  string  $postId  The item's WordPress post id
 * @param  ?string  $field  The entry field, or null for a link that names none
 * @param  non-empty-list<string>  $posts  The posts no entry carries
 */
function heldFieldLink(string $source, string $site, string $postId, ?string $field, array $posts): void
{
    $link = ['key' => 'physician_locations', 'collection' => 'clinical_locations', 'posts' => $posts];

    UnresolvedFindADocLinks::add('provider_values_not_imported', $source, 'Provider', $site, $postId, "Provider {$postId}", [
        $field === null ? $link : [...$link, 'field' => $field],
    ]);
}

it('drops only the posts that were linked after all, from the field, item and site that name them (#1247)', function (): void {
    heldFieldLink('people', 'default', '1', 'clinical_locations', ['20', '5', '21']);
    heldFieldLink('people', 'default', '1', 'other_field', ['20']);
    heldFieldLink('people', 'default', '1', null, ['20']);
    heldFieldLink('people', 'default', '2', 'clinical_locations', ['20']);
    heldFieldLink('people', 'other', '1', 'clinical_locations', ['20']);
    heldFieldLink('clinical_resources', 'default', '1', 'clinical_locations', ['20']);
    heldFieldLink('people', 'default', '3', 'clinical_locations', ['20']);

    UnresolvedFindADocLinks::settle([
        ['source' => 'people', 'post_id' => '1', 'field' => 'clinical_locations', 'posts' => ['20', '21']],
        ['source' => 'people', 'post_id' => '3', 'field' => 'clinical_locations', 'posts' => ['20']],
    ], 'default');

    expect(array_map(
        static fn (array $link): array => [$link['source'], $link['site'], $link['post_id'], $link['field'] ?? null, $link['posts']],
        UnresolvedFindADocLinks::all()
    ))->toBe([
        ['people', 'default', '1', 'clinical_locations', ['5']],
        ['people', 'default', '1', 'other_field', ['20']],
        ['people', 'default', '1', null, ['20']],
        ['people', 'default', '2', 'clinical_locations', ['20']],
        ['people', 'other', '1', 'clinical_locations', ['20']],
        ['clinical_resources', 'default', '1', 'clinical_locations', ['20']],
    ]);
});
