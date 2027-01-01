<?php

declare(strict_types=1);

/**
 * The link to an imported file, from what is saved to what the page prints (#1356).
 *
 * @command  php vendor/bin/pest tests/Integration/FileReferenceTest.php
 */

use Illuminate\Support\Facades\Storage;
use Statamic\Assets\AssetContainer as ConcreteAssetContainer;
use Statamic\Facades\AssetContainer;
use Statamic\Fields\Field;
use Statamic\Fieldtypes\Bard;
use Statamic\Fieldtypes\Link;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals\Creators\RedirectRuleGlobalCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\BardParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\EntryReference;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\FileReference;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\LinkProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\Processors\TableProcessor;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\FakeAssetImporter;

uses(StatamicTestCase::class);

/**
 * The WordPress address the links were converted from.
 */
const FILE_REFERENCE_WORDPRESS = 'https://example.org/wp-content/uploads/report.pdf';

beforeEach(function (): void {
    config(['app.url' => 'https://importing-computer.test']);
    ImportWarningManager::clearWarnings();

    Storage::fake('files', ['url' => '/assets/files'])->put('site_a/annual report.pdf', 'x');
    $container = AssetContainer::make('files');
    \assert($container instanceof ConcreteAssetContainer);
    $container->disk('files');
    $container->save();
});

afterEach(function (): void {
    AssetContainer::find('files')?->delete();
    ImportWarningManager::clearWarnings();
});

/**
 * The address Bard prints for a link in text.
 *
 * @param  string  $href  The saved address
 * @return string The `href` of the printed link
 */
function fileReferenceInText(string $href): string
{
    $bard = new Bard;
    $bard->setField(new Field('content', ['type' => 'bard']));
    $html = $bard->augment([
        ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'r', 'marks' => [['type' => 'link', 'attrs' => ['href' => $href]]]]]],
    ]);

    return \is_string($html) && \preg_match('/href="([^"]*)"/', $html, $found) === 1 ? $found[1] : '';
}

it('prints a link in text at the address the site serves the file at', function (string $ending): void {
    expect(fileReferenceInText('statamic://asset::files::site_a/annual report.pdf'.$ending))->toBe('/assets/files/site_a/annual%20report.pdf'.$ending);
})->with(['', '#page=3', '?v=1#page=3']);

it('prints a button at the address the site serves the file at', function (string $ending, string $saved): void {
    $value = EntryReference::forLinkField('statamic://asset::files::site_a/annual report.pdf'.$ending, FILE_REFERENCE_WORDPRESS.$ending);
    $field = new Link;
    $field->setField(new Field('button_url', ['type' => 'link', 'container' => 'files']));
    $link = $field->augment($value);

    expect($value)->toBe($saved)
        ->and($link instanceof Stringable ? (string) $link : $link)->toBe('/assets/files/site_a/annual%20report.pdf'.$ending)
        ->and(ImportWarningManager::getAllWarnings())->toBe([]);
})->with([
    'the file' => ['', 'asset::files::site_a/annual report.pdf'],
    'a page of it' => ['#page=3', '/assets/files/site_a/annual%20report.pdf#page=3'],
    'a version of it' => ['?v=1#page=3', '/assets/files/site_a/annual%20report.pdf?v=1#page=3'],
]);

it('finds a file whose name holds a space, an accent or an escape, however the link was written', function (string $stored, string $written): void {
    Storage::disk('files')->put('site_a/'.$stored, 'x');
    $html = (new LinkProcessor)->process('<p><a href="https://example.org/wp-content/uploads/a.pdf#page=3">r</a></p>', 'site_a', new FakeAssetImporter(importedFile: 'site_a/'.$stored, baseBlogUrl: 'https://example.org'), new BufferedOutput);

    $href = data_get((new BardParser)->parse($html), '0.content.0.marks.0.attrs.href');
    \assert(\is_string($href));

    expect($html)->toContain($written)
        ->and($href)->toBe('statamic://asset::files::site_a/'.$stored.'#page=3')
        ->and(EntryReference::forLinkField('statamic://asset::files::site_a/'.$written, FILE_REFERENCE_WORDPRESS))->toBe('asset::files::site_a/'.$stored)
        ->and(FileReference::address('statamic://asset::files::site_a/'.$written))->toBe('/assets/files/site_a/'.\rawurlencode($stored));
})->with([
    'a space and an accent' => ['é b.pdf', '%C3%A9%20b.pdf'],
    'an escape' => ['a%2cb.pdf', 'a%2cb.pdf'],
]);

it('decodes the links of nested text and leaves every other address', function (): void {
    $link = static fn (string $href): array => ['type' => 'bulletList', 'content' => [['type' => 'text', 'marks' => [['type' => 'bold'], ['type' => 'link', 'attrs' => ['href' => $href]]]]]];

    $other = ['type' => 'set', 'attrs' => ['href' => 'statamic://asset::files::a%20b.pdf']];

    expect(FileReference::decodeLinks(['x', $other, $link('statamic://asset::files::a%20b.pdf?q=%20'), $link('https://example.org/a%20b.pdf')]))
        ->toBe(['x', $other, $link('statamic://asset::files::a b.pdf?q=%20'), $link('https://example.org/a%20b.pdf')]);
});

it('points a link in a table cell at the address the site serves the file at', function (bool $served, string $start): void {
    if (! $served) {
        AssetContainer::find('files')?->delete();
    }

    $html = static fn (string $start): string => '<a href="'.$start.'a%20b.pdf?v=1&amp;w=2">r</a> <a href=\''.$start."c.pdf'>r</a> statamic://asset::files::d.pdf";

    expect(FileReference::inMarkup($html('statamic://asset::files::')))->toBe($html($start))
        ->and(FileReference::inMarkup('<a href="statamic://entry::1">r</a>'))->toBe('<a href="statamic://entry::1">r</a>');
})->with([
    'served' => [true, '/assets/files/'],
    'no container' => [false, 'statamic://asset::files::'],
]);

it('writes one slash between the address of a container and the path', function (): void {
    Storage::fake('files', ['url' => '/']);

    expect(AssetContainer::find('files')?->url())->toBe('/')
        ->and(FileReference::address('statamic://asset::files::a.pdf'))->toBe('/a.pdf');
});

it('writes the served address in the cells of an imported table and of a deferred link', function (): void {
    $doc = new DOMDocument;
    $doc->loadHTML('<table><tr><td><a href="statamic://asset::files::a.pdf">r</a></td><td>x</td></tr><tr><td>y</td><td>z</td></tr></table>');
    $table = $doc->getElementsByTagName('table')->item(0);
    \assert($table instanceof DOMElement);

    $cell = '<a href="https://example.org/brochure/">r</a>';
    $deferred = LinkProcessor::replaceUrlInReplicatorContent(['table_data' => [['cells' => [$cell]]]], 'https://example.org/brochure/', 'statamic://asset::files::a.pdf');

    expect(\stripslashes((string) (new TableProcessor)->renderSet($table)))->toContain('/assets/files/a.pdf')->not->toContain('statamic:')
        ->and($deferred)->toBe(['table_data' => [['cells' => ['<a href="/assets/files/a.pdf">r</a>']]]]);
});

it('keeps the WordPress address, with a warning, when the container has no address', function (): void {
    AssetContainer::find('files')?->delete();

    expect(FileReference::address('statamic://asset::files::a.pdf'))->toBeNull()
        ->and(EntryReference::forLinkField('statamic://asset::files::a.pdf#page=3', FILE_REFERENCE_WORDPRESS))->toBe(FILE_REFERENCE_WORDPRESS)
        ->and(ImportWarningManager::getWarnings('content', 'link_field_address_kept'))->toHaveCount(1);
});

it('sends a redirect to the address the site serves the file at', function (bool $served, string $target): void {
    if (! $served) {
        AssetContainer::find('files')?->delete();
    }

    $creator = new class extends RedirectRuleGlobalCreator
    {
        #[Override]
        protected function processTargetUrl(string $rawTarget, string $site, AssetImporter $assetImporter, OutputInterface $output): string
        {
            return 'statamic://asset::files::site_a/annual report.pdf#page=3';
        }
    };

    $resolved = (new ReflectionMethod(RedirectRuleGlobalCreator::class, 'resolveTarget'))
        ->invoke($creator, FILE_REFERENCE_WORDPRESS, false, 'site_a', new AssetImporter('https://example.org'), new BufferedOutput);

    expect($resolved)->toBe(['target_type' => 'url', 'target_url' => $target]);
})->with([
    'served' => [true, '/assets/files/site_a/annual%20report.pdf#page=3'],
    'no container' => [false, FILE_REFERENCE_WORDPRESS],
]);
