<?php

declare(strict_types=1);

use Symfony\Component\Console\Output\BufferedOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportFailures;

/**
 * Tests that `ImportFailures` counts the items a run attempted, keeps the ones
 * that failed by content type, names them in the summary, and starts each run empty.
 *
 * @command  php vendor/bin/pest tests/Unit/ImportFailuresTest.php
 */
beforeEach(function (): void {
    ImportFailures::clear();
});

afterEach(function (): void {
    ImportFailures::clear();
});

it('has no failures until one is recorded', function (): void {
    ImportFailures::attempt('location');

    expect(ImportFailures::hasFailures())->toBeFalse()
        ->and(ImportFailures::failures('location'))->toBe([]);

    $output = new BufferedOutput;
    ImportFailures::display($output);

    expect($output->fetch())->toBe('');
});

it('keeps each failure with its slug, post id and message, by content type', function (): void {
    ImportFailures::record('location', 'pharmacy', '202', 'Could not save.');
    ImportFailures::record('location', 'annex', '203', 'Could not move.');
    ImportFailures::record('page', 'about', '5', 'Other.');

    expect(ImportFailures::hasFailures())->toBeTrue()
        ->and(ImportFailures::failures('location'))->toBe([
            ['slug' => 'pharmacy', 'post_id' => '202', 'message' => 'Could not save.'],
            ['slug' => 'annex', 'post_id' => '203', 'message' => 'Could not move.'],
        ])
        ->and(ImportFailures::failures('page'))->toHaveCount(1)
        ->and(ImportFailures::failures('post'))->toBe([]);
});

it('names the failed items and how many were attempted', function (): void {
    ImportFailures::attempt('location');
    ImportFailures::attempt('location');
    ImportFailures::attempt('location');

    ImportFailures::record('location', 'pharmacy', '202', 'Could not save.');

    $output = new BufferedOutput;
    ImportFailures::display($output);

    expect($output->fetch())->toContain('1 of 3 location items attempted could not be written:')
        ->toContain('  - pharmacy (post 202): Could not save.');
});

it('names an item that has no slug or post id', function (): void {
    ImportFailures::attempt('location');
    ImportFailures::record('location', '', '', 'Could not save.');

    $output = new BufferedOutput;
    ImportFailures::display($output);

    expect($output->fetch())->toContain('  - no slug (no post id): Could not save.');
});

it('starts each run empty', function (): void {
    ImportFailures::attempt('location');
    ImportFailures::record('location', 'pharmacy', '202', 'Could not save.');

    ImportFailures::clear();

    $output = new BufferedOutput;
    ImportFailures::display($output);

    expect(ImportFailures::hasFailures())->toBeFalse()
        ->and($output->fetch())->toBe('');
});
