<?php

declare(strict_types=1);

/**
 * Tests that an embedded form block in content that imports as Bard is left out
 * and named in the run's warning summary with its page, block and form address
 * (#734), and that content without one reports nothing.
 *
 * The page builder sets the blocks map to exist only in `pages` and
 * `reusable_content`, so a post carrying either block cannot keep the form.
 *
 * @command  php vendor/bin/pest tests/Integration/EmbeddedFormInBardTest.php
 */

use App\Services\BardContentSanitizer;
use Symfony\Component\Console\Output\BufferedOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\Blocks\EmbeddedFormParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ContentProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\TextProcessor;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class);

// The constructor makes the host app's sanitizer; outside the host app, load the
// pass-through stand-in the package keeps for analysis
if (! class_exists(BardContentSanitizer::class)) {
    require_once __DIR__.'/../Support/IdeStubs/App/Services/BardContentSanitizer.php';
}

/**
 * Import the content as a post, through the real processor, and return its Bard content.
 */
function embeddedFormInBardProcess(string $content): mixed
{
    $parser = new XmlParser;
    (new ReflectionProperty(XmlParser::class, 'filePaths'))->setValue($parser, ['/exports/site.xml']);

    return (new ContentProcessor)->process($content, 'default', app(AssetImporter::class), new BufferedOutput, $parser, 'A post', '42', 'https://example.test/a-post/', [], [], [], [], 'posts', 'a-post', 'entry-1')['content'];
}

beforeEach(function (): void {
    config()->set('statamic.bard_texstyle.attributes', ['paragraph' => ['id' => []]]);
    ImportWarningManager::clearWarnings();
});

afterEach(function (): void {
    (new ReflectionProperty(TextProcessor::class, 'cachedProcessors'))->setValue(null, []);
    ImportWarningManager::clearWarnings();
    ProcessingContext::clearXmlPath();
    ProcessingContext::clearWordPressPageLink();
    ProcessingContext::clearEntryData();
    ProcessingContext::clearCollectionHandle();
    ProcessingContext::clearStatamicEntryId();
    ProcessingContext::clearWordPressPostId();
});

it('leaves an embedded form block out of a post and names it with its page and form address', function (string $block): void {
    $content = '<!-- wp:paragraph --><p>Before</p><!-- /wp:paragraph -->'
        .'<!-- wp:'.$block.' {"url":" https://forms.example.test/apply "} /-->'
        .'<!-- wp:paragraph --><p>After</p><!-- /wp:paragraph -->';

    $bard = embeddedFormInBardProcess($content);

    expect(ImportWarningManager::getWarnings('content', 'embedded_form_in_bard'))->toBe([[
        'block' => $block,
        'page_slug' => 'a-post',
        'page_url' => 'https://example.test/a-post/',
        'form_url' => 'https://forms.example.test/apply',
        'reason' => 'Bard content cannot hold an embedded form, so the form was not imported; place it by hand.',
    ]])
        ->and(json_encode($bard))->toContain('Before')->toContain('After')
        ->not->toContain('forms.example.test');
})->with([
    'inline form' => [EmbeddedFormParser::INLINE_BLOCK],
    'form module' => [EmbeddedFormParser::MODULE_BLOCK],
]);

it('names each embedded form block in a post, without a form address where it has none', function (string $attributes): void {
    embeddedFormInBardProcess('<!-- wp:uamswp/embedded-form '.$attributes.' /--><!-- wp:uamswp/embedded-form-module {"url":"https://forms.example.test/b"} /-->');

    $warnings = ImportWarningManager::getWarnings('content', 'embedded_form_in_bard');

    expect(array_column($warnings, 'block'))->toBe([EmbeddedFormParser::INLINE_BLOCK, EmbeddedFormParser::MODULE_BLOCK])
        ->and(array_column($warnings, 'form_url'))->toBe([null, 'https://forms.example.test/b']);
})->with([
    'no address' => ['{"title":"Apply"}'],
    'blank address' => ['{"url":"  "}'],
    'address not a string' => ['{"url":7}'],
    'attributes not an object' => ['"apply"'],
]);

it('reads the form address however the self-closing slash is spaced', function (string $closing): void {
    embeddedFormInBardProcess('<!-- wp:uamswp/embedded-form {"url":"https://forms.example.test/a"}'.$closing);

    expect(array_column(ImportWarningManager::getWarnings('content', 'embedded_form_in_bard'), 'form_url'))
        ->toBe(['https://forms.example.test/a']);
})->with([
    'slash against the brace' => ['/-->'],
    'space after the slash' => [' / -->'],
    'no slash' => [' -->'],
]);

it('reports nothing for a post without an embedded form block, or with a block whose name only starts the same', function (): void {
    embeddedFormInBardProcess('<!-- wp:paragraph --><p>Only text about wp:uamswp/embedded-form</p><!-- /wp:paragraph -->'
        .'<!-- wp:uamswp/embedded-forms {"url":"https://forms.example.test/c"} /-->');

    expect(ImportWarningManager::getWarnings('content', 'embedded_form_in_bard'))->toBe([]);
});
