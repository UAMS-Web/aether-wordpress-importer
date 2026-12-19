<?php

declare(strict_types=1);

use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\StageTimer;

/**
 * Tests that a slow item names the stage that took its time (#907).
 *
 * @command  php vendor/bin/pest tests/Unit/StageTimerTest.php
 */

/**
 * A timer whose clock answers the given readings in turn.
 *
 * @param  list<float>  $readings  The time in seconds at the start, at each mark and at the report
 */
function stageTimer(array $readings): StageTimer
{
    return new StageTimer(static function () use (&$readings): float {
        return array_shift($readings) ?? throw new RuntimeException('The clock was read more often than expected.');
    });
}

it('prints each stage of a slow item in the order the stages ran', function (): void {
    $timer = stageTimer([100.0, 100.5, 108.0, 109.5, 110.0]);
    $timer->mark('images');
    $timer->mark('links');
    $timer->mark('save');

    $output = new BufferedOutput;
    $timer->report($output, "Location 'main-clinic'");

    expect($output->fetch())->toBe("Location 'main-clinic' took 10.0 s: images 0.5 s, links 7.5 s, save 1.5 s, the rest 0.5 s".PHP_EOL);
});

it('prints a quick item only when the run is verbose', function (int $verbosity, string $printed): void {
    $timer = stageTimer([0.0, 1.0, 9.9]);
    $timer->mark('images');

    $output = new BufferedOutput($verbosity);
    $timer->report($output, 'Item');

    expect($output->fetch())->toBe($printed);
})->with([
    'normal' => [OutputInterface::VERBOSITY_NORMAL, ''],
    'verbose' => [OutputInterface::VERBOSITY_VERBOSE, 'Item took 9.9 s: images 1.0 s, the rest 8.9 s'.PHP_EOL],
]);

it('adds up the time of a stage marked more than once', function (): void {
    $timer = stageTimer([0.0, 4.0, 5.0, 12.0, 12.0]);
    $timer->mark('links');
    $timer->mark('images');
    $timer->mark('links');

    $output = new BufferedOutput;
    $timer->report($output, 'Item');

    expect($output->fetch())->toBe('Item took 12.0 s: links 11.0 s, images 1.0 s, the rest 0.0 s'.PHP_EOL);
});

it('times with a clock that moves when none is given', function (): void {
    $timer = new StageTimer;
    usleep(150_000);

    $output = new BufferedOutput(OutputInterface::VERBOSITY_VERBOSE);
    $timer->report($output, 'Item');

    expect(preg_match('/^Item took ([0-9.]+) s: the rest /', $output->fetch(), $match))->toBe(1)
        ->and((float) ($match[1] ?? 0))->toBeGreaterThanOrEqual(0.1)->toBeLessThan(10.0);
});
