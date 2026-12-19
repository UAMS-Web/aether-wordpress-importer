<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\DeferredProcessing;

use Symfony\Component\Console\Output\OutputInterface;

/**
 * Prints how far a long deferred pass has got, so it can be told apart from a hang (#906).
 */
final class PassProgress
{
    /**
     * The number of entries between two progress lines.
     */
    public const int INTERVAL = 100;

    /**
     * The number of entries the pass has finished.
     */
    private int $done = 0;

    /**
     * @param  OutputInterface  $output  Console output interface
     * @param  string  $label  What the pass is doing, which opens each line
     * @param  int  $total  The number of entries the pass works through
     */
    public function __construct(
        private readonly OutputInterface $output,
        private readonly string $label,
        private readonly int $total
    ) {}

    /**
     * Count one more entry as finished, printing a line at each interval and at the last entry.
     */
    public function advance(): void
    {
        $this->done++;

        if ($this->done % self::INTERVAL === 0 || $this->done === $this->total) {
            $this->output->writeln("  - {$this->label}: {$this->done} of {$this->total} entries done.");
        }
    }
}
