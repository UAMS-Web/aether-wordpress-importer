<?php

declare(strict_types=1);

use Illuminate\Support\Collection;
use Illuminate\Testing\PendingCommand;
use Statamic\Entries\Entry;
use Statamic\Facades\Entry as EntryFacade;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\WpBlockRegistry;
use UAMSWeb\Aether\WordPressImporter\Tests\Feature\WordPressImportTestCase;

uses(WordPressImportTestCase::class);

/**
 * Proves a second import over a page's own entry fills in its internal links, tables and
 * reusable blocks, through the real command (#1275, #1276).
 *
 * All three are held back while the page is read and filled in once the rest is imported,
 * by which time the page is saved under the ID its first import gave it. Only the command
 * runs that whole chain; `SaveHeldBackUpdatesTest` pins the save's part of it.
 *
 * @command  php artisan test vendor/uams-web/aether-wordpress-importer/tests/Feature/SecondImportTest.php
 */

/**
 * One item of a WordPress export.
 *
 * @param  string  $postType  The post type
 * @param  int  $postId  The post ID
 * @param  string  $slug  The slug
 * @param  string  $content  The content
 * @param  string  $meta  The item's post meta XML
 * @return string The item XML
 */
function secondImportItem(string $postType, int $postId, string $slug, string $content, string $meta = ''): string
{
    return '<item>
        <title><![CDATA['.$slug.']]></title>
        <link>https://supplychain.example.test/'.$slug.'/</link>
        <dc:creator><![CDATA[uamsonline]]></dc:creator>
        <guid isPermaLink="false">https://supplychain.example.test/?p='.$postId.'</guid>
        <content:encoded><![CDATA['.$content.']]></content:encoded>
        <excerpt:encoded><![CDATA[]]></excerpt:encoded>
        <wp:post_id>'.$postId.'</wp:post_id>
        <wp:post_date><![CDATA[2025-01-01 10:00:00]]></wp:post_date>
        <wp:post_date_gmt><![CDATA[2025-01-01 10:00:00]]></wp:post_date_gmt>
        <wp:post_modified><![CDATA[2025-01-01 10:00:00]]></wp:post_modified>
        <wp:post_modified_gmt><![CDATA[2025-01-01 10:00:00]]></wp:post_modified_gmt>
        <wp:post_name><![CDATA['.$slug.']]></wp:post_name>
        <wp:status><![CDATA[publish]]></wp:status>
        <wp:post_parent>0</wp:post_parent>
        <wp:menu_order>0</wp:menu_order>
        <wp:post_type><![CDATA['.$postType.']]></wp:post_type>'.$meta.'
    </item>';
}

/**
 * Run the import command over an export.
 *
 * @param  WordPressImportTestCase  $test  The test
 * @param  string  $file  The export path
 * @param  int  $pages  How many pages the export holds
 * @param  string  $behavior  The answer to the entry overwrite question
 */
function secondImportRun(WordPressImportTestCase $test, string $file, int $pages, string $behavior): void
{
    // A new run starts with an empty registry, and these share the process
    WpBlockRegistry::clear();
    $command = $test->artisan('statamic:import:wordpress', ['file' => $file]);

    if (! $command instanceof PendingCommand) {
        throw new RuntimeException('Expected a PendingCommand instance.');
    }

    $command
        ->expectsQuestion('Which site would you like to import the content into?', 'default')
        ->expectsQuestion('Which content type would you like to import?', "page ({$pages})")
        ->expectsQuestion('How should existing entries in the \'pages\' collection with matching IDs be handled?', $behavior)
        ->expectsQuestion('How should existing assets in the relevant container be handled?', 'Overwrite matching files');

    // Asked only of an export whose pages show a table, in other words where Laravel Prompts runs
    if ($pages > 1) {
        $command->expectsQuestion(
            PHP_OS_FAMILY === 'Windows'
                ? 'How should existing entries in the \'tables\' collection with matching IDs be handled?'
                : 'How should existing table entries with matching IDs be handled?',
            'Overwrite matching files'
        );
    }

    $command
        ->expectsQuestion('Would you like to import more content?', false)
        ->assertExitCode(0);
    $command->run();
}

/**
 * The entry with a slug in a collection.
 *
 * @param  string  $collection  The collection handle
 * @param  string  $slug  The slug
 * @return ?Entry The entry, if it exists
 */
function secondImportEntry(string $collection, string $slug): ?Entry
{
    foreach (EntryFacade::whereCollection($collection) as $entry) {
        if ($entry instanceof Entry && $entry->locale() === 'default' && $entry->slug() === $slug) {
            return $entry;
        }
    }

    return null;
}

/**
 * What the page's content refers to: each link, table and reusable block, in order.
 *
 * @return list<mixed> The link addresses and entry IDs
 */
function secondImportReferences(?Entry $page): array
{
    $references = [];
    $content = $page?->get('content');
    $content = is_array($content) ? $content : [];

    array_walk_recursive($content, static function (mixed $value, int|string $key) use (&$references): void {
        if (in_array($key, ['href', 'table_entry', 'content'], true)) {
            $references[] = $value;
        }
    });

    return $references;
}

/**
 * An entry's data.
 *
 * @return array<array-key, mixed> Its values
 */
function secondImportData(?Entry $entry): array
{
    $data = $entry?->data();

    return $data instanceof Collection ? $data->all() : [];
}

it('fills in the links, tables and reusable blocks of a page an earlier import made', function (): void {
    $supporting = [
        secondImportItem('wp_block', 94711, 'zz-second-block', '<!-- wp:paragraph --><p>Reused.</p><!-- /wp:paragraph -->'),
        secondImportItem('tablepress_table', 94712, 'zz-second-table', '[["Head"],["Cell"]]', '<wp:postmeta>
            <wp:meta_key><![CDATA[_tablepress_export_table_id]]></wp:meta_key>
            <wp:meta_value><![CDATA[94712]]></wp:meta_value>
        </wp:postmeta>'),
    ];
    $content = '<!-- wp:paragraph --><p><a href="https://supplychain.example.test/zz-second-target/#part">Target</a></p><!-- /wp:paragraph -->'
        .'<!-- wp:shortcode -->[table id=94712 /]<!-- /wp:shortcode -->'
        .'<!-- wp:block {"ref":94711} /-->';
    $page = secondImportItem('page', 94713, 'zz-second-page', $content);

    // The first import holds the page alone, so the second meets a link to a page it has yet to make
    $first = $this->createTemporaryXmlFile($this->buildXmlContent([secondImportItem('page', 94713, 'zz-second-page', '<!-- wp:paragraph --><p>Page.</p><!-- /wp:paragraph -->')]));
    $second = $this->createTemporaryXmlFile($this->buildXmlContent([...$supporting, $page, secondImportItem('page', 94714, 'zz-second-target', '<!-- wp:paragraph --><p>Target.</p><!-- /wp:paragraph -->')]));

    try {
        secondImportRun($this, $first, 1, 'Overwrite matching files');
        $id = secondImportEntry('pages', 'zz-second-page')?->id();

        // The second fills in what was held back, and the third finds the same things again
        foreach (['second', 'third'] as $import) {
            secondImportRun($this, $second, 2, 'Overwrite matching files');
            $saved = secondImportEntry('pages', 'zz-second-page');
            $target = secondImportEntry('pages', 'zz-second-target')?->id();
            $table = secondImportEntry('tables', 'default_tablepress-94712')?->id();
            $block = secondImportEntry('reusable_content', 'zz-second-block')?->id();

            expect($id)->toBeString()
                ->and($saved?->id())->toBe($id)
                ->and($target)->toBeString()
                ->and($table)->toBeString()
                ->and($block)->toBeString()
                ->and(secondImportReferences($saved))->toBe([is_string($target) ? "statamic://entry::{$target}#part" : null, $table, $block], "The {$import} import");
        }

        // A run that skips the page leaves it as it was
        $before = secondImportData(secondImportEntry('pages', 'zz-second-page'));
        secondImportRun($this, $second, 2, 'Skip matching files');

        expect(secondImportData(secondImportEntry('pages', 'zz-second-page')))->toBe($before);
    } finally {
        secondImportEntry('pages', 'zz-second-page')?->delete();
        secondImportEntry('pages', 'zz-second-target')?->delete();
        secondImportEntry('tables', 'default_tablepress-94712')?->delete();
        secondImportEntry('reusable_content', 'zz-second-block')?->delete();
    }
});
