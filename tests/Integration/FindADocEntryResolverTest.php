<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\RevisionParents;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\DefaultSiteCollections;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\FindADocEntryResolver;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

/**
 * Tests that `FindADocEntryResolver` finds the entry a Find-a-Doc post became by its
 * `wordpress_post_id`, on the site that collection lives on, and reports a post no entry
 * carries (#914).
 *
 * @command  php vendor/bin/pest tests/Integration/FindADocEntryResolverTest.php
 */
uses(StatamicTestCase::class);

beforeEach(function (): void {
    ImportWarningManager::clearWarnings();
    ProcessingContext::clearWordPressPageLink();
});

afterEach(function (): void {
    ImportWarningManager::clearWarnings();
    ProcessingContext::clearWordPressPageLink();
    ProcessingContext::clearSourceSite();
    RevisionParents::clear();
});

/**
 * Point the revision lookup at canned `/ids/<id>` answers, recording each id asked.
 *
 * @param  array<int, array<string, mixed>>  $answers  The response, by id; an id not listed is `missing`
 * @param  list<int>  $asked  Each id asked, appended to
 */
function revisionAnswers(array $answers, array &$asked = []): void
{
    RevisionParents::set(function (int $id) use ($answers, &$asked): array {
        $asked[] = $id;

        return $answers[$id] ?? ['id' => $id, 'kind' => 'missing', 'post' => null];
    });
}

/**
 * A resolver whose lookups are recorded.
 *
 * @param  array<string, list<string>>  $entries  The entry ids, by `collection:site:post id`
 * @param  list<array{string, string, string}>  $lookups  Each lookup made, appended to
 */
function resolverOver(array $entries, array &$lookups = []): FindADocEntryResolver
{
    return new FindADocEntryResolver(function (string $collection, string $site, string $postId) use ($entries, &$lookups): array {
        $lookups[] = [$collection, $site, $postId];

        return $entries["{$collection}:{$site}:{$postId}"] ?? [];
    });
}

it('finds the entry each Find-a-Doc post type became', function (string $postType, string $collection): void {
    $site = DefaultSiteCollections::for($collection, 'default');

    expect(resolverOver(["{$collection}:{$site}:42" => ['slug-42-abcd']])->entryIdFor($postType, '42', 'default'))
        ->toBe('slug-42-abcd');
})->with([
    'a provider' => ['provider', 'people'],
    'a location' => ['location', 'clinical_locations'],
    'expertise' => ['expertise', 'clinical_expertise'],
]);

it('looks a provider up on the default site and a clinical post on the page site', function (): void {
    $lookups = [];
    $resolver = resolverOver([], $lookups);

    $resolver->entryIdFor('provider', '1', 'student_information_system');
    $resolver->entryIdFor('location', '2', 'student_information_system');
    $resolver->entryIdFor('expertise', '3', 'student_information_system');

    expect($lookups)->toBe([
        ['people', DefaultSiteCollections::defaultHandle(), '1'],
        ['clinical_locations', 'student_information_system', '2'],
        ['clinical_expertise', 'student_information_system', '3'],
    ]);
});

it('names no entry for a type no collection holds, or a value that is not a post id, without looking', function (string $postType, string $postId): void {
    $lookups = [];

    expect(resolverOver(['people:default:42' => ['x-42-y']], $lookups)->entryIdFor($postType, $postId, 'default'))->toBeNull()
        ->and($lookups)->toBe([]);
})->with([
    'an unread type' => ['region', '42'],
    'an empty id' => ['provider', ''],
    'a padded id' => ['provider', ' 42 '],
    'a word' => ['provider', 'abc'],
    'zero' => ['provider', '0'],
    'a decimal' => ['provider', '4.2'],
]);

it('remembers a hit, and asks again after a miss', function (): void {
    $lookups = [];
    $resolver = resolverOver(['clinical_locations:default:7' => ['loc-7-x']], $lookups);

    expect($resolver->entryIdFor('location', '7', 'default'))->toBe('loc-7-x')
        ->and($resolver->entryIdFor('location', '7', 'default'))->toBe('loc-7-x')
        ->and($lookups)->toHaveCount(1);

    $resolver->entryIdFor('location', '8', 'default');
    $resolver->entryIdFor('location', '8', 'default');

    expect($lookups)->toHaveCount(3);
});

it('keeps a hit for one site apart from the same post on another', function (): void {
    $resolver = resolverOver([
        'clinical_locations:one:7' => ['loc-7-one'],
        'clinical_locations:two:7' => ['loc-7-two'],
    ]);

    expect($resolver->entryIdFor('location', '7', 'one'))->toBe('loc-7-one')
        ->and($resolver->entryIdFor('location', '7', 'two'))->toBe('loc-7-two');
});

it('uses the lowest entry id when more than one carries a post, and reports it once', function (): void {
    ProcessingContext::setWordPressPageLink('https://example.org/clinics/');
    $resolver = resolverOver(['clinical_locations:default:7' => ['loc-7-b', 'loc-7-a']]);

    expect($resolver->entryIdFor('location', '7', 'default'))->toBe('loc-7-a')
        ->and($resolver->entryIdFor('location', '7', 'default'))->toBe('loc-7-a');

    $warnings = ImportWarningManager::getWarnings('content', 'ambiguous_wordpress_post_id');

    expect($warnings)->toHaveCount(1)
        ->and($warnings[0] ?? null)->toMatchArray([
            'site' => 'default',
            'wordpress_post_id' => '7',
            'entry_ids' => ['loc-7-a', 'loc-7-b'],
            'page_url' => 'https://example.org/clinics/',
        ]);
});

it('reports a post no entry carries, once per page', function (): void {
    ProcessingContext::setWordPressPageLink('https://example.org/clinics/');

    FindADocEntryResolver::reportUnresolved('expertise', '9', 'default', 'clinics');
    FindADocEntryResolver::reportUnresolved('expertise', '9', 'default', 'clinics');
    FindADocEntryResolver::reportUnresolved('expertise', '10', 'default', 'clinics');
    FindADocEntryResolver::reportUnresolved('location', '9', 'default', 'clinics');
    FindADocEntryResolver::reportUnresolved('expertise', '9', 'other', 'clinics');
    ProcessingContext::setWordPressPageLink('https://example.org/other/');
    FindADocEntryResolver::reportUnresolved('expertise', '9', 'default', 'other');

    $warnings = array_values(array_filter(
        ImportWarningManager::getWarnings('content', 'find_a_doc_unresolved_post'),
        is_array(...)
    ));
    $keys = [];
    foreach ($warnings as $warning) {
        $keys[] = implode('|', array_map(
            static fn (mixed $part): string => \is_scalar($part) ? (string) $part : '',
            [$warning['site'] ?? '', $warning['page_url'] ?? '', $warning['post_type'] ?? '', $warning['post_id'] ?? '']
        ));
    }

    expect($keys)->toBe([
        'default|https://example.org/clinics/|expertise|9',
        'default|https://example.org/clinics/|expertise|10',
        'default|https://example.org/clinics/|location|9',
        'other|https://example.org/clinics/|expertise|9',
        'default|https://example.org/other/|expertise|9',
    ])->and($warnings[0]['reason'] ?? null)->toContain('No `clinical_expertise` entry carries WordPress post id 9');
});

it('reports one post a field at a time when another field is absent from both warnings', function (string $absent): void {
    $data = ['site' => 'default', 'page_url' => 'https://example.org/a/', 'post_type' => 'location', 'post_id' => '9'];
    unset($data[$absent]);

    ImportWarningManager::addWarning('content', 'find_a_doc_unresolved_post', $data);
    ImportWarningManager::addWarning('content', 'find_a_doc_unresolved_post', $data);

    expect(ImportWarningManager::getWarnings('content', 'find_a_doc_unresolved_post'))->toHaveCount(1);
})->with(['post_type', 'post_id', 'site']);

it('adds no ambiguity warning for a post one entry carries', function (): void {
    expect(resolverOver(['clinical_locations:default:7' => ['loc-7-a']])->entryIdFor('location', '7', 'default'))->toBe('loc-7-a')
        ->and(ImportWarningManager::getWarnings('content', 'ambiguous_wordpress_post_id'))->toBe([]);
});

it('words the ambiguity warning with the collection and the remedy', function (): void {
    resolverOver(['people:default:7' => ['p-b', 'p-a']])->entryIdFor('provider', '7', 'default');

    $warnings = ImportWarningManager::getWarnings('content', 'ambiguous_wordpress_post_id');

    $first = $warnings[0] ?? null;

    expect(\is_array($first) ? ($first['reason'] ?? null) : null)->toBe(
        'More than one `people` entry carries this WordPress post id, so a Find-a-Doc block that names it is ambiguous. '
        .'The lowest entry id was used. Remove whichever entry is the stale one.'
    );
});

it('reads the types a relationship field can name beside the three a block names (#955)', function (string $postType, string $collection): void {
    $lookups = [];

    expect(resolverOver(["{$collection}:default:42" => ['found']], $lookups)->entryIdFor($postType, '42', 'default'))->toBe('found');
})->with([
    ['condition', 'clinical_conditions'],
    ['treatment', 'clinical_services'],
    ['clinical-resource', 'clinical_resources'],
]);

it('resolves a revision id to the entry its parent post became, and reports it on its own line (#1068)', function (): void {
    ProcessingContext::setWordPressPageLink('https://example.org/conditions/asthma/');
    revisionAnswers([9876 => ['id' => 9876, 'kind' => 'revision', 'post' => ['id' => 1234, 'type' => 'provider']]]);
    $lookups = [];
    $site = DefaultSiteCollections::for('people', 'default');

    expect(resolverOver(["people:{$site}:1234" => ['dr-1234-x']], $lookups)->entryIdFor('provider', '9876', 'default'))->toBe('dr-1234-x')
        ->and($lookups)->toBe([['people', $site, '9876'], ['people', $site, '1234']])
        ->and(ImportWarningManager::getWarnings('content', 'find_a_doc_revision_resolved'))->toBe([[
            'site' => 'default',
            'page_url' => 'https://example.org/conditions/asthma/',
            'post_type' => 'provider',
            'revision_id' => '9876',
            'parent_post_id' => '1234',
            'parent_post_type' => 'provider',
            'entry_id' => 'dr-1234-x',
            'reason' => 'WordPress post id 9876 is a revision of provider 1234, so the reference was resolved to the entry that post became.',
        ]])
        ->and(ImportWarningManager::getWarnings('content', 'find_a_doc_unresolved_post'))->toBe([]);
});

it('looks a revision\'s parent up in the collection of the parent\'s own type', function (): void {
    revisionAnswers([77 => ['id' => 77, 'kind' => 'revision', 'post' => ['id' => 70, 'type' => 'location']]]);

    expect(resolverOver(['clinical_locations:default:70' => ['loc-70']])->entryIdFor('expertise', '77', 'default'))->toBe('loc-70');
});

it('reports a revision resolved on two pages once per page', function (): void {
    $asked = [];
    revisionAnswers([9876 => ['id' => 9876, 'kind' => 'revision', 'post' => ['id' => 1234, 'type' => 'location']]], $asked);
    $resolver = resolverOver(['clinical_locations:default:1234' => ['loc-1234']]);

    ProcessingContext::setWordPressPageLink('https://example.org/a/');
    $resolver->entryIdFor('location', '9876', 'default');
    $resolver->entryIdFor('location', '9876', 'default');
    ProcessingContext::setWordPressPageLink('https://example.org/b/');
    $resolver->entryIdFor('location', '9876', 'default');

    expect(ImportWarningManager::getWarnings('content', 'find_a_doc_revision_resolved'))->toHaveCount(2)
        ->and($asked)->toBe([9876]);
});

it('looks a revision\'s parent up once, and reports a tie between its entries once (#1243)', function (): void {
    revisionAnswers([9876 => ['id' => 9876, 'kind' => 'revision', 'post' => ['id' => 1234, 'type' => 'location']]]);
    $lookups = [];
    $resolver = resolverOver(['clinical_locations:default:1234' => ['loc-b', 'loc-a']], $lookups);

    foreach (['a', 'b'] as $page) {
        ProcessingContext::setWordPressPageLink("https://example.org/{$page}/");

        expect($resolver->entryIdFor('location', '9876', 'default'))->toBe('loc-a');
    }

    // A setting that names the parent itself gets the entry already found
    expect($resolver->entryIdFor('location', '1234', 'default'))->toBe('loc-a')
        ->and(array_count_values(array_column($lookups, 2)))->toBe([9876 => 2, 1234 => 1])
        ->and(ImportWarningManager::getWarnings('content', 'find_a_doc_revision_resolved'))->toHaveCount(2)
        ->and(ImportWarningManager::getWarnings('content', 'ambiguous_wordpress_post_id'))->toHaveCount(1);
});

it('drops an id with no row, a post id no entry carries, and a revision whose parent was not imported, as before', function (int $id): void {
    $asked = [];
    revisionAnswers([
        5 => ['id' => 5, 'kind' => 'post', 'post' => ['id' => 5, 'type' => 'location']],
        6 => ['id' => 6, 'kind' => 'revision', 'post' => ['id' => 60, 'type' => 'location']],
        7 => ['id' => 7, 'kind' => 'revision', 'post' => ['id' => 70, 'type' => 'page']],
        8 => ['id' => 8, 'kind' => 'revision', 'post' => null],
    ], $asked);

    expect(resolverOver([])->entryIdFor('location', (string) $id, 'default'))->toBeNull()
        ->and($asked)->toBe([$id])
        ->and(ImportWarningManager::getWarnings('content', 'find_a_doc_revision_resolved'))->toBe([]);
})->with([
    'no row' => [4],
    'a post' => [5],
    'a parent not imported' => [6],
    'a parent of a type no collection holds' => [7],
    'a revision with no parent' => [8],
]);

it('resolves a post id without asking what it is', function (): void {
    $asked = [];
    revisionAnswers([], $asked);

    expect(resolverOver(['clinical_locations:default:7' => ['loc-7']])->entryIdFor('location', '7', 'default'))->toBe('loc-7')
        ->and($asked)->toBe([]);
});

it('asks about a revision only for an id from the site the run reads', function (?string $runSite, ?string $sourceSite, bool $resolves): void {
    if ($runSite !== null) {
        ProcessingContext::setSourceSite("https://{$runSite}/");
    }

    revisionAnswers([9 => ['id' => 9, 'kind' => 'revision', 'post' => ['id' => 1, 'type' => 'location']]]);
    $resolver = new FindADocEntryResolver(static fn (string $collection, string $site, string $postId): array => $postId === '1' ? ['loc-1'] : [], $sourceSite);

    expect($resolver->entryIdFor('location', '9', 'default'))->toBe($resolves ? 'loc-1' : null);
})->with([
    'the page being imported' => ['uamshealth.com', null, true],
    'a carried reference from the run\'s site' => ['uamshealth.com', 'uamshealth.com', true],
    'a carried reference from another site' => ['uamshealth.com', 'other.example', false],
]);
