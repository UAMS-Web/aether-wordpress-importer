<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities;

use Closure;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Times the stages of importing one item, so a slow item names the stage that took the time (#907).
 *
 * Each mark gives the time since the one before it to a stage. The line is printed for every item in a verbose run,
 * and otherwise only for an item that took at least {@see self::SLOW_SECONDS}.
 */
final class StageTimer
{
    /**
     * How long an item takes, in seconds, before its stages are printed in a run that is not verbose.
     */
    public const float SLOW_SECONDS = 10.0;

    /**
     * Reads the current time in seconds.
     *
     * @var Closure(): float
     */
    private readonly Closure $clock;

    /**
     * When the stage being timed began.
     */
    private float $since;

    /**
     * The seconds each finished stage took, in the order the stages ran.
     *
     * @var array<string, float>
     */
    private array $stages = [];

    /**
     * Start timing the first stage.
     *
     * @param  (Closure(): float)|null  $clock  Reads the current time in seconds; a monotonic clock by default
     */
    public function __construct(?Closure $clock = null)
    {
        // Nanoseconds to seconds; one more or less in a billion changes no reading a test could tell apart
        // @pest-mutate-ignore: IncrementFloat, DecrementFloat
        $this->clock = $clock ?? static fn (): float => hrtime(true) / 1e9;
        $this->since = ($this->clock)();
    }

    /**
     * Finish a stage, and start timing the next.
     *
     * @param  string  $stage  What the time since the last mark was spent on
     */
    public function mark(string $stage): void
    {
        $now = ($this->clock)();
        $this->stages[$stage] = ($this->stages[$stage] ?? 0.0) + $now - $this->since;
        $this->since = $now;
    }

    /**
     * Print the time each stage took, when the run is verbose or the item was slow.
     *
     * @param  OutputInterface  $output  Console output
     * @param  string  $item  What was timed, which opens the line
     */
    public function report(OutputInterface $output, string $item): void
    {
        // A stage an exception cut short has no mark, so its time is the remainder
        $this->mark('the rest');
        $total = array_sum($this->stages);

        if ($total < self::SLOW_SECONDS && ! $output->isVerbose()) {
            return;
        }

        $times = [];

        foreach ($this->stages as $stage => $seconds) {
            $times[] = \sprintf('%s %.1f s', $stage, $seconds);
        }

        $output->writeln(\sprintf('%s took %.1f s: %s', $item, $total, implode(', ', $times)));
    }
}
