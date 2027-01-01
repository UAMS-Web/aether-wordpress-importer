<?php

declare(strict_types=1);

/**
 * An entry link with a query or a fragment in a Link field (#1284, #1288).
 *
 * @command  php vendor/bin/pest tests/Integration/EntryReferenceEndingTest.php
 */

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\EntryReference;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\EndingLinkFieldtype;

uses(StatamicTestCase::class);

beforeEach(function (): void {
    ImportWarningManager::clearWarnings();
    ProcessingContext::setWordPressPageLink('https://example.com/page/');
});

afterEach(function (): void {
    ImportWarningManager::clearWarnings();
    ProcessingContext::clearWordPressPageLink();
});

it('keeps the address of a link whose query or fragment the field cannot hold, and says so', function (string $suffix): void {
    expect(EntryReference::forLinkField('statamic://entry::clinic'.$suffix, 'https://example.com/clinic/'.$suffix))->toBe('https://example.com/clinic/'.$suffix)
        ->and(ImportWarningManager::getWarnings('content', 'link_field_address_kept'))->toBe([[
            'page_url' => 'https://example.com/page/',
            'url' => 'https://example.com/clinic/'.$suffix,
            'consequence' => 'the page is imported, but a button cannot link to an entry or file with a query or fragment, so it keeps the WordPress address',
        ]]);
})->with(['#map', '?a=1', '?a=1#map']);

it('points a button at the entry with its query and fragment when the field can hold them', function (string $suffix): void {
    EndingLinkFieldtype::register();

    expect(EntryReference::forLinkField('statamic://entry::clinic'.$suffix, 'https://example.com/clinic/'.$suffix))->toBe('entry::clinic'.$suffix)
        ->and(ImportWarningManager::getAllWarnings())->toBe([]);
})->with(['#map', '?a=1', '?a=1#map']);

it('stores an ending the Link field accepts', function (string $ending, string $stored): void {
    EndingLinkFieldtype::register();
    $value = EntryReference::inLinkField('clinic', $ending);

    // `LinkEnding::PATTERN` of `uams-web/aether-fieldtypes` v0.10.2
    $part = '(?:[A-Za-z0-9\-._~!$&\'"()*+,;=:@\/?\[\]]|%[0-9A-Fa-f]{2}|[^\x00-\x7F\p{C}\p{Z}])';

    expect($value)->toBe('entry::clinic'.$stored)
        ->and($stored === '' || preg_match('/\A(?=[?#].)(?:\?'.$part.'*)?(?:#'.$part.'*)?\z/u', $stored) === 1)->toBeTrue();
})->with([
    'a space' => ['?q=a b#c d', '?q=a%20b#c%20d'],
    'brackets, braces, a pipe, a backslash, a caret and a backtick' => ['#<a>{b}|\\^`', '#%3Ca%3E%7Bb%7D%7C%5C%5E%60'],
    'a lone percent sign' => ['?a=5%&b=%2G&c=%2f', '?a=5%25&b=%252G&c=%2f'],
    'a second number sign' => ['#a#b', '#a%23b'],
    'a control and a no-break space' => ["?a=\t\u{A0}", '?a=%09%C2%A0'],
    'quotes, square brackets and an accent, which it accepts' => ['?a[]=\'b\'&c="d"#é?/', '?a[]=\'b\'&c="d"#é?/'],
    'a fragment after an empty query' => ['?#map', '#map'],
    'an empty fragment' => ['?a=1#', '?a=1'],
    'nothing after the sign' => ['#', ''],
]);

it('leaves an ending that is not UTF-8 as it is', function (): void {
    EndingLinkFieldtype::register();

    expect(EntryReference::inLinkField('clinic', "#a \xFF"))->toBe("entry::clinic#a \xFF");
});
