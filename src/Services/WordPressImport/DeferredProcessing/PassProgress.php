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
     * The number of entries the pass has yet to finish.
     */
    private int $remaining;

    /**
     * @param  OutputInterface  $output  Console output interface
     * @param  string  $label  What the pass is doing, which opens each line
     * @param  int  $total  The number of entries the pass works through
     */
    public function __construct(
        private readonly OutputInterface $output,
        private readonly string $label,
        private readonly int $total
    ) {
        $this->remaining = $total;
    }

    /**
     * Count one more entry as finished, printing a line every 100 entries and at the last entry.
     */
    public function advance(): void
    {
        $this->remaining--;
        $done = $this->total - $this->remaining;

        if ($done % 100 === 0 || $this->remaining === 0) {
            $this->output->writeln("  - {$this->label}: {$done} of {$this->total} entries done.");
        }
    }
}
