<?php

declare(strict_types=1);

/**
 * Tests that `EmbeddedFormOrigins` counts the origins a run's Embedded Form blocks use, reads
 * the source and destination allowed lists, and reports which origins the destination lacks,
 * that an address which is not a valid https address is reported with its page rather than
 * counted, and that a run whose source cannot say reports the list as unavailable (#732).
 *
 * @command  php vendor/bin/pest tests/Unit/EmbeddedFormOriginsTest.php
 */

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\Blocks\EmbeddedFormParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\EmbeddedFormOrigins;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;

/**
 * Stands in for the page builder's `AllowedList` in the destination read.
 */
final class EmbeddedFormOriginsTestAllowedList
{
    /**
     * The saved setting, as the page builder would read it.
     *
     * @return list<mixed> The entries
     */
    public static function origins(): array
    {
        return ['https://forms.example.org', 'FORMS.example.org', 'http://insecure.example.org', 42];
    }
}

beforeEach(function (): void {
    ImportWarningManager::clearWarnings();
    EmbeddedFormOrigins::clear();
});

afterEach(function (): void {
    ImportWarningManager::clearWarnings();
    EmbeddedFormOrigins::clear();
    ProcessingContext::clearWordPressPageLink();
});

/**
 * The content warnings of one type.
 *
 * @param  string  $type  The warning type
 * @return list<array<mixed>> The warnings
 */
function embeddedFormOriginWarnings(string $type): array
{
    return array_values(array_filter(ImportWarningManager::getWarnings('content', $type), is_array(...)));
}

/**
 * Import an inline Embedded Form block on a page, as the page pass does.
 *
 * @param  string  $url  The form address
 * @param  string  $page  The page slug
 * @return ?array<string, mixed> The set the block became
 */
function importEmbeddedFormOn(string $url, string $page): ?array
{
    ProcessingContext::setWordPressPageLink("https://example.test/{$page}/");

    return new EmbeddedFormParser()->parse('uamswp/embedded-form', ['url' => $url], $page);
}

it('names both origins with their page counts and flags the one the destination lacks', function (): void {
    // Two pages use one origin, one page the other, and the first page is read twice
    importEmbeddedFormOn('https://forms.example.org/refer', 'about');
    importEmbeddedFormOn('https://forms.example.org/refer?x=1', 'about');
    importEmbeddedFormOn('https://forms.example.org/apply', 'careers');
    importEmbeddedFormOn('https://Other.example.net:8443/survey', 'contact');

    EmbeddedFormOrigins::report(
        ['https://forms.example.org', 'https://other.example.net:8443'],
        'unused',
        ['https://forms.example.org']
    );

    expect(embeddedFormOriginWarnings('embedded_form_source_origins'))->toBe([
        ['available' => true, 'origins' => ['https://forms.example.org', 'https://other.example.net:8443']],
    ])
        ->and(embeddedFormOriginWarnings('embedded_form_origins'))->toBe([
            ['origin' => 'https://forms.example.org', 'pages' => 2, 'on_source_list' => true, 'on_destination_list' => true],
            ['origin' => 'https://other.example.net:8443', 'pages' => 1, 'on_source_list' => true, 'on_destination_list' => false],
        ])
        ->and(embeddedFormOriginWarnings('embedded_form_origins_missing_from_destination'))->toBe([
            [
                'origin' => 'https://other.example.net:8443',
                'pages' => 1,
                'reason' => "The page builder's allowed_origins setting does not hold this origin, so its forms will not render until a site owner adds it.",
            ],
        ])
        ->and(embeddedFormOriginWarnings('embedded_form_destination_origins'))->toBe([])
        ->and(embeddedFormOriginWarnings('embedded_form_invalid_address'))->toBe([]);
});

it('reports an origin missing from the source list as off it', function (): void {
    importEmbeddedFormOn('https://forms.example.org/refer', 'about');

    EmbeddedFormOrigins::report([], 'unused', ['https://forms.example.org']);

    expect(embeddedFormOriginWarnings('embedded_form_origins'))->toBe([
        ['origin' => 'https://forms.example.org', 'pages' => 1, 'on_source_list' => false, 'on_destination_list' => true],
    ])
        ->and(embeddedFormOriginWarnings('embedded_form_origins_missing_from_destination'))->toBe([]);
});

it('reports both lists as unavailable and imports every page', function (): void {
    $first = importEmbeddedFormOn('https://forms.example.org/refer', 'about');
    $second = importEmbeddedFormOn('https://other.example.net/survey', 'contact');

    EmbeddedFormOrigins::report(null, 'The source cannot say.', null);

    expect($first['form_url'] ?? null)->toBe('https://forms.example.org/refer')
        ->and($second['form_url'] ?? null)->toBe('https://other.example.net/survey')
        ->and(embeddedFormOriginWarnings('embedded_form_source_origins'))->toBe([
            ['available' => false, 'reason' => 'The source cannot say.'],
        ])
        ->and(embeddedFormOriginWarnings('embedded_form_destination_origins'))->toBe([
            ['available' => false, 'reason' => 'The page builder is not installed in this app, so its allowed_origins setting could not be read.'],
        ])
        ->and(embeddedFormOriginWarnings('embedded_form_origins'))->toBe([
            ['origin' => 'https://forms.example.org', 'pages' => 1, 'on_source_list' => null, 'on_destination_list' => null],
            ['origin' => 'https://other.example.net', 'pages' => 1, 'on_source_list' => null, 'on_destination_list' => null],
        ])
        ->and(embeddedFormOriginWarnings('embedded_form_origins_missing_from_destination'))->toBe([]);
});

it('reports an address that is not a valid https address with its page and does not count it', function (string $url): void {
    $set = importEmbeddedFormOn($url, 'about');

    // The block is still imported; only the origin is not counted
    expect($set['form_url'] ?? null)->toBe($url)
        ->and(EmbeddedFormOrigins::hasOrigins())->toBeFalse()
        ->and(embeddedFormOriginWarnings('embedded_form_invalid_address'))->toBe([
            [
                'page_slug' => 'about',
                'page_url' => 'https://example.test/about/',
                'form_url' => $url,
                'reason' => 'The form address is not a valid https address, so the page builder will not render the form, and it is not counted as an origin.',
            ],
        ]);

    // With no origin counted, the report says nothing
    EmbeddedFormOrigins::report([], 'unused', []);

    expect(embeddedFormOriginWarnings('embedded_form_source_origins'))->toBe([])
        ->and(embeddedFormOriginWarnings('embedded_form_origins'))->toBe([]);
})->with([
    'http' => 'http://forms.example.org/refer',
    'bare host' => 'forms.example.org/refer',
    'relative' => '/forms/refer',
    'credentials' => 'https://user:pass@forms.example.org/refer',
    'user only' => 'https://user@forms.example.org/refer',
    'host with an underscore' => 'https://forms_example.org/refer',
    'no host' => 'https:///refer',
]);

it('does not record a block with no form address', function (): void {
    importEmbeddedFormOn('  ', 'about');

    expect(EmbeddedFormOrigins::hasOrigins())->toBeFalse()
        ->and(embeddedFormOriginWarnings('embedded_form_invalid_address'))->toBe([]);
});

it('counts a page by its address when it has no slug', function (): void {
    ProcessingContext::setWordPressPageLink('https://example.test/a/');
    new EmbeddedFormParser()->parse('uamswp/embedded-form', ['url' => 'https://forms.example.org/x']);
    ProcessingContext::setWordPressPageLink('https://example.test/b/');
    new EmbeddedFormParser()->parse('uamswp/embedded-form-module', ['url' => 'https://forms.example.org/y']);

    expect(EmbeddedFormOrigins::pageCounts())->toBe(['https://forms.example.org' => 2]);
});

it('counts two pages that share a slug under different parents as two', function (): void {
    EmbeddedFormOrigins::record('https://forms.example.org/x', 'contact', 'https://example.test/a/contact/');
    EmbeddedFormOrigins::record('https://forms.example.org/x', 'contact', 'https://example.test/b/contact/');

    expect(EmbeddedFormOrigins::pageCounts())->toBe(['https://forms.example.org' => 2]);
});

it('counts a page by its slug when it has no address', function (?string $address): void {
    EmbeddedFormOrigins::record('https://forms.example.org/x', 'about', $address);
    EmbeddedFormOrigins::record('https://forms.example.org/y', 'about', $address);
    EmbeddedFormOrigins::record('https://forms.example.org/x', 'careers', $address);

    expect(EmbeddedFormOrigins::pageCounts())->toBe(['https://forms.example.org' => 2]);
})->with([
    'none' => [null],
    'an empty one' => [''],
]);

it('reports the origins in order, whichever page came first', function (): void {
    importEmbeddedFormOn('https://b.example.org/x', 'first');
    importEmbeddedFormOn('https://a.example.org/x', 'second');

    EmbeddedFormOrigins::report([], 'unused', []);

    expect(array_column(embeddedFormOriginWarnings('embedded_form_origins'), 'origin'))
        ->toBe(['https://a.example.org', 'https://b.example.org']);
});

it('forgets the origins on clear', function (): void {
    importEmbeddedFormOn('https://forms.example.org/refer', 'about');
    EmbeddedFormOrigins::clear();

    expect(EmbeddedFormOrigins::hasOrigins())->toBeFalse()
        ->and(EmbeddedFormOrigins::pageCounts())->toBe([]);
});

it('reads an origin the way the page builder does', function (string $entry, ?string $origin): void {
    expect(EmbeddedFormOrigins::originOf($entry))->toBe($origin);
})->with([
    'bare host' => [' forms.example.org ', 'https://forms.example.org'],
    'path dropped' => ['https://forms.example.org/a/b?c#d', 'https://forms.example.org'],
    'lowercased' => ['HTTPS://Forms.Example.ORG', 'https://forms.example.org'],
    'default port dropped' => ['https://forms.example.org:443/x', 'https://forms.example.org'],
    'other port kept' => ['https://forms.example.org:8443', 'https://forms.example.org:8443'],
    'http refused' => ['http://forms.example.org', null],
    'credentials refused' => ['https://a:b@forms.example.org', null],
    'password only refused' => ['https://:b@forms.example.org', null],
    'unicode host refused' => ['https://formś.example.org', null],
    'unparsable' => ['https://', null],
    'no host before the path' => ['https:forms://x', null],
]);

it('requires a form address to name its scheme', function (): void {
    expect(EmbeddedFormOrigins::formOrigin('https://forms.example.org/x'))->toBe('https://forms.example.org')
        ->and(EmbeddedFormOrigins::formOrigin('forms.example.org/x'))->toBeNull();
});

it('parses an allowed list, dropping duplicates and entries that are not https origins', function (mixed $entries, ?array $origins): void {
    expect(EmbeddedFormOrigins::parseList($entries))->toBe($origins);
})->with([
    'list' => [['https://a.example.org', 'a.example.org/x', 'http://b.example.org', 7, 'C.example.org'], ['https://a.example.org', 'https://c.example.org']],
    'lines' => ["a.example.org\r\nb.example.org\n\nhttps://a.example.org", ['https://a.example.org', 'https://b.example.org']],
    'empty list' => [[], []],
    'not a list' => [42, null],
    'null' => [null, null],
]);

it('reads the source list from a network, a single site, a network with no list and an older API', function (array $payload, ?array $origins): void {
    expect(EmbeddedFormOrigins::sourceOriginsFromPayload($payload))->toBe($origins);
})->with([
    'network' => [
        ['options' => ['uamswp_embedded_forms_allowed_origins' => ['https://site.example.org']], 'network_options' => ['uamswp_embedded_forms_allowed_origins' => ['https://forms.example.org', 'https://forms.example.org']]],
        ['https://forms.example.org'],
    ],
    'single site' => [
        ['options' => ['uamswp_embedded_forms_allowed_origins' => ['https://forms.example.org']], 'network_options' => []],
        ['https://forms.example.org'],
    ],
    'network with no list' => [['options' => [], 'network_options' => []], []],
    'older API' => [['options' => ['blogname' => 'A site']], null],
    'older API on a single site with the row' => [['options' => ['uamswp_embedded_forms_allowed_origins' => "forms.example.org\n"]], ['https://forms.example.org']],
    'stored value not a list' => [['network_options' => ['uamswp_embedded_forms_allowed_origins' => 5]], null],
    'empty payload' => [[], null],
]);

it('names the network option the migration API serves', function (): void {
    expect(EmbeddedFormOrigins::SOURCE_OPTION)->toBe('uamswp_embedded_forms_allowed_origins');
});

it('reads the destination list through the page builder when it is installed', function (): void {
    expect(EmbeddedFormOrigins::destinationOrigins(EmbeddedFormOriginsTestAllowedList::class))->toBe(['https://forms.example.org'])
        ->and(EmbeddedFormOrigins::destinationOrigins('Missing\\AllowedList'))->toBeNull()
        ->and(EmbeddedFormOrigins::destinationOrigins(ProcessingContext::class))->toBeNull()
        ->and(EmbeddedFormOrigins::DESTINATION_READER)->toBe('UAMSWeb\\Aether\\PageBuilder\\EmbeddedForms\\AllowedList');
});
