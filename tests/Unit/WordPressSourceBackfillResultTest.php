<?php

declare(strict_types=1);

/**
 * What each kind of `wordpress_source` backfill result holds (#930).
 *
 * @command  php vendor/bin/pest tests/Unit/WordPressSourceBackfillResultTest.php
 */

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Backfill\WordPressSourceBackfillResult;

it('holds what was done, what was found and whether a write failed', function (WordPressSourceBackfillResult $result, array $expected): void {
    expect(get_object_vars($result))->toBe($expected);
})->with([
    'stamped' => [
        fn (): WordPressSourceBackfillResult => WordPressSourceBackfillResult::done(true, false),
        ['stamped' => true, 'dropped' => false, 'problem' => null, 'failed' => false],
    ],
    'dropped' => [
        fn (): WordPressSourceBackfillResult => WordPressSourceBackfillResult::done(false, true),
        ['stamped' => false, 'dropped' => true, 'problem' => null, 'failed' => false],
    ],
    'reported' => [
        fn (): WordPressSourceBackfillResult => WordPressSourceBackfillResult::reported('no id'),
        ['stamped' => false, 'dropped' => false, 'problem' => 'no id', 'failed' => false],
    ],
    'failed after the key was written' => [
        fn (): WordPressSourceBackfillResult => WordPressSourceBackfillResult::failed(true, 'disk full'),
        ['stamped' => true, 'dropped' => false, 'problem' => 'disk full', 'failed' => true],
    ],
]);
