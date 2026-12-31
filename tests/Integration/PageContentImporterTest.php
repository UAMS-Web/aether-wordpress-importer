<?php

declare(strict_types=1);

use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\PageContentImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ContentProcessor;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class);

/**
 * A content processor that returns scripted page builder rows, so a test decides which
 * rows and placed blocks the importer is given.
 */
class PageContentFakeProcessor extends ContentProcessor
{
    /**
     * Create the processor.
     *
     * @param  array<int|string, mixed>  $rows  The rows to return
     * @param  list<string>  $placed  The names of the blocks that gave a row
     */
    public function __construct(private readonly array $rows, private readonly array $placed)
    {
        parent::__construct();
    }

    /**
     * Return the scripted rows.
     *
     * @param  array<string, mixed>  $data  The entry's values so far
     * @return array{page_builder: array<int|string, mixed>, placed: list<string>} The scripted rows and names
     */
    public function processPageBuilder(
        string $content,
        string $site,
        AssetImporter $assetImporter,
        OutputInterface $output,
        XmlParser $xmlParser,
        string $pageTitle,
        string $pageId,
        string $pageLink,
        array $data,
        string $collectionHandle,
        string $pageSlug,
        string $statamicEntryId
    ): array {
        return ['page_builder' => $this->rows, 'placed' => $this->placed];
    }
}

/**
 * Import a body whose blocks convert to the given rows.
 *
 * @param  array<int|string, mixed>  $rows  The rows the body converts to
 * @param  list<string>  $placed  The names of the blocks that gave a row
 * @param  string  $content  The post body
 * @return array{data: array{page_builder?: list<array<int|string, mixed>>}, unreadable: list<string>} The import's result
 */
function pageContentImport(array $rows, array $placed = ['acf/cta'], string $content = '<!-- wp:acf/cta {} /-->'): array
{
    return (new PageContentImporter)->import($content, new PageContentFakeProcessor($rows, $placed), 'default', app(AssetImporter::class), new BufferedOutput, new XmlParser, 'Title', '42', '', [], 'clinical_expertise', 'title', 'entry-id');
}

it('drops a row of blank text, and a value that is no row, renumbering the rest (#1332)', function (array $body): void {
    $block = ['type' => 'uamsweb_block_cta'];

    expect(pageContentImport([['type' => 'uamsweb_block_content', 'hide_block_heading' => true, 'body' => $body], 'not a row', $block]))
        ->toBe(['data' => ['page_builder' => [$block]], 'unreadable' => []]);
})->with([
    'no nodes' => [[]],
    'empty paragraphs' => [[['type' => 'paragraph'], ['type' => 'paragraph', 'content' => []]]],
]);

it('keeps a row that shows something (#1332)', function (array $row): void {
    expect(pageContentImport([$row])['data'])->toBe(['page_builder' => [$row]]);
})->with([
    'a blank block of another type' => [['type' => 'uamsweb_block_cta', 'hide_block_heading' => true, 'body' => [['type' => 'paragraph']]]],
    'blank text under a visible heading' => [['type' => 'uamsweb_block_content', 'hide_block_heading' => false, 'body' => [['type' => 'paragraph']]]],
    'no list of nodes' => [['type' => 'uamsweb_block_content', 'hide_block_heading' => true, 'body' => null]],
    'a node with no text, such as a rule' => [['type' => 'uamsweb_block_content', 'hide_block_heading' => true, 'body' => [['type' => 'horizontalRule']]]],
    'text beside a blank paragraph' => [['type' => 'uamsweb_block_content', 'hide_block_heading' => true, 'body' => [['type' => 'paragraph'], ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'A']]]]]],
]);

it('names once each block with fewer rows than places in the body (#1332)', function (array $placed, array $unreadable): void {
    /** @var list<string> $placed */
    $content = '<!-- wp:acf/cta {} /--><!-- wp:acf/hero {} /--><!-- wp:acf/cta {} /-->';

    expect(pageContentImport([['type' => 'uamsweb_block_cta']], $placed, $content)['unreadable'])->toBe($unreadable);
})->with([
    'every block placed' => [['acf/cta', 'acf/hero', 'acf/cta'], []],
    'one of two placed' => [['acf/cta', 'acf/hero'], ['content: ACF blocks not imported (acf/cta)']],
    'none placed' => [[], ['content: ACF blocks not imported (acf/cta, acf/hero)']],
]);
