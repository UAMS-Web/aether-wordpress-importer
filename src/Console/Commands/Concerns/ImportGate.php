<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Console\Commands\Concerns;

/**
 * What a gate in the import loop decides about the content type it examined.
 */
enum ImportGate
{
    /** The type passed the gate, so the pass goes on. */
    case Proceed;

    /** The type is left out of this run, and the loop moves to the next one. */
    case Skip;

    /** The run ends with a failure status. */
    case Abort;
}
