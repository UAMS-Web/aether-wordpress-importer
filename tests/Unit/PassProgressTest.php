<?php

declare(strict_types=1);

/**
 * Tests the progress lines of a long deferred pass (#906): one at each interval and one at the last entry.
 */

use Symfony\Component\Console\Output\BufferedOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\DeferredProcessing\PassProgress;

it('prints a line at each interval and at the last entry', function (): void {
    $output = new BufferedOutput;
    $progress = new PassProgress($output, 'Deferred links', 250);

    for ($i = 0; $i < 250; $i++) {
        $progress->advance();
    }

    expect(preg_split('/\R/', trim($output->fetch())))->toBe([
        '- Deferred links: 100 of 250 entries done.',
        '  - Deferred links: 200 of 250 entries done.',
        '  - Deferred links: 250 of 250 entries done.',
    ]);
});
