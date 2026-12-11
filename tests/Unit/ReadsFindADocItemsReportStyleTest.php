<?php

declare(strict_types=1);

/**
 * Tests that each value a Find-a-Doc mapper left out reaches a decorated console as
 * one comment-styled line (#707).
 *
 * @command  php vendor/bin/pest tests/Unit/ReadsFindADocItemsReportStyleTest.php
 */

use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Concerns\ReadsFindADocItems;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;

/**
 * A creator using the trait, with its report made public.
 */
final class ReadsFindADocItemsReportStyleHost
{
    use ReadsFindADocItems;

    /**
     * What the items are called.
     */
    public const string ITEM_LABEL = 'Provider';

    /**
     * Report values left out of a fixed item.
     *
     * @param  list<string>  $details  A description of each value
     * @param  OutputInterface  $output  Console output
     */
    public function reportValues(array $details, OutputInterface $output): void
    {
        $this->report('provider_value', ', left out', $details, 'default', '7', 'Jane Doe', $output);
    }

    /**
     * Whether converted content is empty.
     *
     * @param  array<array-key, mixed>  $content  The content
     */
    protected function isEmptyContent(array $content): bool
    {
        return $content === [];
    }
}

beforeEach(function (): void {
    ImportWarningManager::clearWarnings();
});

afterEach(function (): void {
    ImportWarningManager::clearWarnings();
});

it('styles the whole line as a comment', function (): void {
    $output = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, true);

    new ReadsFindADocItemsReportStyleHost()->reportValues(['first'], $output);

    expect($output->fetch())->toBe("\e[33mProvider 7 'Jane Doe': first, left out.\e[39m".PHP_EOL);
});
