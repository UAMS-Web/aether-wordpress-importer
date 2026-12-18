<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities;

use Symfony\Component\Console\Output\OutputInterface;

/**
 * Collects the items an import run could not write, so the run can carry on and still
 * fail.
 *
 * A warning is something the run continued past and the result is still complete. A
 * failure is an item that is missing from the result, so the run reports it by name and
 * the command exits non-zero. The command clears the collection when a run starts.
 */
final class ImportFailures
{
    /**
     * @var array<string, int> The number of items each content type attempted
     */
    private static array $attempted = [];

    /**
     * @var array<string, list<array{slug: string, post_id: string, message: string}>> The failed items of each content type
     */
    private static array $failed = [];

    /**
     * Count one item the run is about to write.
     *
     * @param  string  $contentType  The content type being imported (e.g., `location`)
     */
    public static function attempt(string $contentType): void
    {
        self::$attempted[$contentType] = (self::$attempted[$contentType] ?? 0) + 1;
    }

    /**
     * Record an item that could not be written.
     *
     * @param  string  $contentType  The content type being imported
     * @param  string  $slug  The item's slug in the export
     * @param  string  $postId  The item's WordPress post id
     * @param  string  $message  Why it failed
     */
    public static function record(
        string $contentType,
        string $slug,
        string $postId,
        string $message
    ): void {
        self::$failed[$contentType][] = [
            'slug' => $slug,
            'post_id' => $postId,
            'message' => $message,
        ];
    }

    /**
     * Whether any item of the run failed.
     */
    public static function hasFailures(): bool
    {
        return self::$failed !== [];
    }

    /**
     * The failed items of a content type, in the order they failed.
     *
     * @param  string  $contentType  The content type
     * @return list<array{slug: string, post_id: string, message: string}>
     */
    public static function failures(string $contentType): array
    {
        return self::$failed[$contentType] ?? [];
    }

    /**
     * Forget every attempt and failure, at the start of a run.
     */
    public static function clear(): void
    {
        self::$attempted = [];
        self::$failed = [];
    }

    /**
     * Name each failed item and how many items each content type attempted.
     *
     * @param  OutputInterface  $output  The console output
     */
    public static function display(OutputInterface $output): void
    {
        foreach (self::$failed as $contentType => $items) {
            $attempted = self::$attempted[$contentType] ?? 0;

            $output->writeln('');
            $output->writeln('<error>'.\count($items)." of {$attempted} {$contentType} items attempted could not be written:</error>");

            foreach ($items as $item) {
                $postId = $item['post_id'] === '' ? 'no post id' : "post {$item['post_id']}";
                $slug = $item['slug'] === '' ? 'no slug' : $item['slug'];
                $output->writeln("  - {$slug} ({$postId}): {$item['message']}");
            }
        }
    }
}
