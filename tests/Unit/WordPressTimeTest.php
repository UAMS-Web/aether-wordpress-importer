<?php

declare(strict_types=1);

/**
 * Tests `WordPressTime`: a WordPress local time is read as Central time and returned in
 * UTC, across summer and standard time (#1177).
 *
 * @command  php vendor/bin/pest tests/Unit/WordPressTimeTest.php
 */

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\WordPressTime;

it('reads a local time as Central time and returns it in UTC', function (string $local, string $utc): void {
    $date = WordPressTime::fromLocal($local);

    expect($date->format('Y-m-d H:i:s'))->toBe($utc)
        ->and($date->getTimezone()->getName())->toBe('UTC');
})->with([
    // The corpus example: post_date 10:16:29, post_date_gmt 15:16:29
    'summer time, 5 hours' => ['2012-07-25 10:16:29', '2012-07-25 15:16:29'],
    // post_date 08:53:52, post_date_gmt 14:53:52
    'standard time, 6 hours' => ['2012-11-12 08:53:52', '2012-11-12 14:53:52'],
    'early morning stays on its own day in Central time' => ['2025-01-15 02:30:00', '2025-01-15 08:30:00'],
    // 02:30 does not exist on the spring change; PHP moves it forward an hour, to 03:30 CDT
    'a time skipped by the spring change' => ['2025-03-09 02:30:00', '2025-03-09 08:30:00'],
    // 01:30 occurs twice on the autumn change; PHP takes the first, in summer time
    'a time repeated by the autumn change' => ['2025-11-02 01:30:00', '2025-11-02 06:30:00'],
    'a time with its own offset keeps it' => ['2025-01-15T02:30:00+00:00', '2025-01-15 02:30:00'],
]);

it('throws on a string it cannot read', function (): void {
    WordPressTime::fromLocal('not a date');
})->throws(Exception::class);
