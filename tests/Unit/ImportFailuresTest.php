<?php

declare(strict_types=1);

use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportFailures;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\LfBufferedOutput;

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

    $output = new LfBufferedOutput;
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

    $output = new LfBufferedOutput;
    ImportFailures::display($output);

    expect($output->fetch())->toBe("\n1 of 3 location items attempted could not be written:\n  - pharmacy (post 202): Could not save.\n");
});

it('styles the whole count line as an error, and the item lines plainly', function (): void {
    ImportFailures::attempt('location');
    ImportFailures::record('location', 'pharmacy', '202', 'Could not save.');

    // A decorated output keeps the style, so the tag has to wrap the line from its first character
    $output = new LfBufferedOutput(OutputInterface::VERBOSITY_NORMAL, true);
    ImportFailures::display($output);

    expect($output->fetch())->toBe("\n\e[37;41m1 of 1 location items attempted could not be written:\e[39;49m\n  - pharmacy (post 202): Could not save.\n");
});

it('names an item that has no slug or post id', function (): void {
    ImportFailures::attempt('location');
    ImportFailures::record('location', '', '', 'Could not save.');

    $output = new LfBufferedOutput;
    ImportFailures::display($output);

    expect($output->fetch())->toBe("\n1 of 1 location items attempted could not be written:\n  - no slug (no post id): Could not save.\n");
});

it('starts each run empty', function (): void {
    ImportFailures::attempt('location');
    ImportFailures::record('location', 'pharmacy', '202', 'Could not save.');

    ImportFailures::clear();

    $output = new LfBufferedOutput;
    ImportFailures::display($output);

    expect(ImportFailures::hasFailures())->toBeFalse()
        ->and($output->fetch())->toBe('');
});

it('counts an item recorded as failed without an attempt as none attempted', function (): void {
    ImportFailures::record('location', 'pharmacy', '202', 'Could not save.');

    $output = new LfBufferedOutput;
    ImportFailures::display($output);

    expect($output->fetch())->toBe("\n1 of 0 location items attempted could not be written:\n  - pharmacy (post 202): Could not save.\n");
});
