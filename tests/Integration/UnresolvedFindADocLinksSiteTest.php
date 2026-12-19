<?php

declare(strict_types=1);

use Statamic\Facades\Site;
use Symfony\Component\Console\Output\BufferedOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\DeferredProcessing\UnresolvedFindADocLinks;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class);

/**
 * Tests which site a linked post is looked up on when the links of a run are reported (#986).
 *
 * A provider is read on the default site whatever site the run targets, and a clinical post on
 * the run's site. The default site is named `main` here, so an answer that only happened to spell
 * the usual handle would fail.
 *
 * @command  php vendor/bin/pest tests/Integration/UnresolvedFindADocLinksSiteTest.php
 */
beforeEach(function (): void {
    Site::setSites([
        'main' => ['name' => 'Main', 'locale' => 'en_US', 'url' => '/'],
        'health' => ['name' => 'Health', 'locale' => 'en_US', 'url' => '/health/'],
    ]);
    UnresolvedFindADocLinks::clear();
    ImportWarningManager::clearWarnings();
});

afterEach(function (): void {
    UnresolvedFindADocLinks::clear();
    ImportWarningManager::clearWarnings();
});

/**
 * Report one condition's link to post 301 in a run targeting `health`.
 *
 * @param  string  $key  The meta key
 * @param  string  $collection  The collection the link points into
 * @param  string  $readOn  The site post 301 was read on
 * @return array{warnings: array<mixed>, output: string} The warnings and the console output
 */
function reportHealthLink(string $key, string $collection, string $readOn): array
{
    UnresolvedFindADocLinks::recordPost($collection, $readOn, '301');
    UnresolvedFindADocLinks::add('condition_values_not_imported', 'clinical_conditions', 'Condition', 'health', '1', 'Asthma', [
        ['key' => $key, 'collection' => $collection, 'posts' => ['301']],
    ]);
    $output = new BufferedOutput;
    UnresolvedFindADocLinks::resolve('health', $output);

    return ['warnings' => ImportWarningManager::getWarnings('content', 'condition_values_not_imported'), 'output' => $output->fetch()];
}

it('reports a link to a post the run read but did not import against its item', function (string $key, string $collection, string $readOn): void {
    ['warnings' => $warnings, 'output' => $output] = reportHealthLink($key, $collection, $readOn);

    expect($warnings)->toBe([[
        'site' => 'health',
        'post_id' => '1',
        'title' => 'Asthma',
        'detail' => "{$key}: post 301 has no {$collection} entry",
    ]])
        ->and($output)->toContain("Condition 1 'Asthma': {$key}: post 301 has no {$collection} entry; not imported.");
})->with([
    'a provider, read on the default site' => ['condition_physicians', 'people', 'main'],
    'a location, read on the run site' => ['condition_locations', 'clinical_locations', 'health'],
]);

it('counts a clinical post read on the default site as one the run did not read', function (): void {
    ['warnings' => $warnings] = reportHealthLink('condition_locations', 'clinical_locations', 'main');

    expect(array_column($warnings, 'detail'))->toBe(['condition_locations: 1 link to posts that are not clinical_locations posts in this run']);
});
