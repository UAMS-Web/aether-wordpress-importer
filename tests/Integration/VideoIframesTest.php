<?php

declare(strict_types=1);

use Symfony\Component\Console\Output\BufferedOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\PageContentImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ContentProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\Processors\PostAudioProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\TextProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\VideoIframes;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\MigrationApiFixtures;

uses(StatamicTestCase::class);

beforeEach(function (): void {
    ImportWarningManager::clearWarnings();
    ProcessingContext::clearWordPressPageLink();
    ProcessingContext::clearFormConfigContext();
    ProcessingContext::setWordPressPageLink('https://example.test/videos/');
});

afterEach(function (): void {
    ImportWarningManager::clearWarnings();
    ProcessingContext::clearWordPressPageLink();
    ProcessingContext::clearFormConfigContext();
});

/**
 * The Bard content of some HTML, as page text is converted.
 *
 * @param  string  $html  The HTML
 * @return array<int|string, mixed> The Bard content
 */
function videoIframesContent(string $html): array
{
    return TextProcessor::processForBard($html, 'default', new AssetImporter, new BufferedOutput, true);
}

/**
 * One line per node of Bard content: a video set's type and address, or the node's type and text.
 *
 * @param  array<int|string, mixed>  $content  The Bard content
 * @return list<string> The lines
 */
function videoIframesOutline(array $content): array
{
    $lines = [];

    foreach ($content as $node) {
        $type = data_get($node, 'type');
        $text = '';
        $nodes = [$node];
        array_walk_recursive($nodes, function (mixed $value, int|string $key) use (&$text): void {
            $text .= $key === 'text' && is_string($value) ? $value : '';
        });
        $url = data_get($node, 'attrs.values.url');
        $set = data_get($node, 'attrs.values.type');

        $lines[] = $type === 'set' && is_string($set)
            ? $set.' '.(is_string($url) ? $url : '')
            : (is_string($type) ? $type : '').': '.trim($text);
    }

    return $lines;
}

/**
 * The iframes the run's summary names.
 *
 * @return list<mixed> The warnings
 */
function videoIframesWarnings(): array
{
    return array_values(ImportWarningManager::getWarnings('content', VideoIframes::WARNING_TYPE));
}

it('imports an iframe of a video site as the set its embed block gives', function (string $address, string $type, string $url): void {
    $content = videoIframesContent('<p>Before.</p><iframe width="560" src="'.$address.'" allowfullscreen></iframe><p>After.</p>');

    expect(videoIframesOutline($content))->toBe(['paragraph: Before.', "{$type} {$url}", 'paragraph: After.'])
        ->and(data_get($content, '1.attrs.values'))->toBe([
            'type' => $type,
            'embed_mode' => 'simple',
            'url' => $url,
            'aspect_ratio' => '16by9',
            'align' => 'aligncenter',
        ])
        ->and(videoIframesWarnings())->toBe([]);
})->with([
    'YouTube' => ['https://www.youtube.com/embed/dQw4w9WgXcQ?rel=0&amp;hd=1', 'youtube', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ'],
    'YouTube over http' => ['http://www.youtube.com/embed/dQw4w9WgXcQ', 'youtube', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ'],
    'YouTube without a scheme' => ['//www.youtube.com/embed/dQw4w9WgXcQ', 'youtube', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ'],
    'YouTube without cookies' => ['https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ', 'youtube', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ'],
    'Vimeo' => ['https://player.vimeo.com/video/123456789?title=0&amp;byline=0', 'vimeo', 'https://vimeo.com/123456789'],
    'Vimeo over http' => ['http://player.vimeo.com/video/123456789', 'vimeo', 'https://vimeo.com/123456789'],
    'Vimeo without a scheme' => ['//player.vimeo.com/video/123456789', 'vimeo', 'https://vimeo.com/123456789'],
    'mobile YouTube' => ['http://m.youtube.com/embed/a_B-1234567', 'youtube', 'https://www.youtube.com/watch?v=a_B-1234567'],
    'a YouTube watch address' => ['https://youtube.com/watch?v=dQw4w9WgXcQ', 'youtube', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ'],
    'a Vimeo page address' => ['https://www.vimeo.com/123456789', 'vimeo', 'https://vimeo.com/123456789'],
    'a private Vimeo video' => ['https://player.vimeo.com/video/123456789?title=0&amp;h=ab12cd34ef', 'vimeo', 'https://vimeo.com/123456789/ab12cd34ef'],
]);

it('keeps the text before, between and after the videos of a Custom HTML block in its order', function (string $break): void {
    $html = implode($break, [
        'First video',
        '<iframe src="https://player.vimeo.com/video/111111111"></iframe>',
        'Second video',
        '<iframe src="https://player.vimeo.com/video/222222222"></iframe>',
        'The end',
    ]);

    expect(videoIframesOutline(videoIframesContent("<!-- wp:paragraph --><p>Intro.</p><!-- /wp:paragraph -->\n<!-- wp:html -->\n{$html}\n<!-- /wp:html -->\n<!-- wp:paragraph --><p>Outro.</p><!-- /wp:paragraph -->")))->toBe([
        'paragraph: Intro.',
        'paragraph: First video',
        'vimeo https://vimeo.com/111111111',
        'paragraph: Second video',
        'vimeo https://vimeo.com/222222222',
        'paragraph: The end',
        'paragraph: Outro.',
    ]);
})->with(['line breaks' => ["\n"], 'br tags' => ['<br>'], 'nothing' => ['']]);

it('puts a video beside, or right after, the markup it sits in', function (string $html, array $outline): void {
    $video = '<iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ"></iframe>';
    $set = 'youtube https://www.youtube.com/watch?v=dQw4w9WgXcQ';

    expect(videoIframesOutline(videoIframesContent(str_replace('VIDEO', $video, $html))))
        ->toBe(array_map(static fn (mixed $line): mixed => $line === 'VIDEO' ? $set : $line, $outline))
        ->and(videoIframesWarnings())->toBe([]);
})->with([
    'a paragraph' => ['<p>A VIDEO B</p>', ['paragraph: A', 'VIDEO', 'paragraph: B']],
    'bold text' => ['<p><strong>A VIDEO B</strong></p><p>C</p>', ['paragraph: A', 'VIDEO', 'paragraph: B', 'paragraph: C']],
    'classic text' => ["A\n\nVIDEO\n\nB", ['paragraph: A', 'VIDEO', 'paragraph: B']],
    'a heading' => ['<h2>A VIDEO</h2><p>B</p>', ['heading: A', 'VIDEO', 'paragraph: B']],
    'a list block' => ['<!-- wp:list --><ul><li>A VIDEO</li><li>B</li></ul><!-- /wp:list --><p>C</p>', ['bulletList: AB', 'VIDEO', 'paragraph: C']],
    'a quote block' => ['<!-- wp:quote --><blockquote class="wp-block-quote"><p>A</p>VIDEO</blockquote><!-- /wp:quote --><p>B</p>', ['pull_quote ', 'VIDEO', 'paragraph: B']],
    'a quote' => ['<blockquote><p>A</p>VIDEO</blockquote><p>B</p>', ['paragraph: A', 'VIDEO', 'paragraph: B']],
    'a figure' => ['<figure>VIDEO<figcaption>A</figcaption></figure>', ['VIDEO', 'paragraph: A']],
    'a table' => ['<table><tr><th>A</th><th>B</th></tr><tr><td>C VIDEO</td><td>D</td></tr></table><p>E</p>', ['paragraph: A', 'paragraph: B', 'paragraph: C', 'VIDEO', 'paragraph: D', 'paragraph: E']],
    'a table block' => ['<!-- wp:table --><figure class="wp-block-table"><table><tbody><tr><td>A VIDEO</td><td>B</td></tr></tbody></table></figure><!-- /wp:table --><p>C</p>', ['table ', 'VIDEO', 'paragraph: C']],
    'a group' => ['<!-- wp:group --><div class="wp-block-group"><!-- wp:html -->VIDEO<!-- /wp:html --><!-- wp:paragraph --><p>A</p><!-- /wp:paragraph --></div><!-- /wp:group -->', ['VIDEO', 'paragraph: A']],
]);

it('keeps two videos of one list in their order', function (): void {
    expect(videoIframesOutline(videoIframesContent('<ul><li>A <iframe src="https://player.vimeo.com/video/111111111"></iframe></li><li>B <iframe src="https://player.vimeo.com/video/222222222"></iframe></li></ul>')))
        ->toBe(['bulletList: AB', 'vimeo https://vimeo.com/111111111', 'vimeo https://vimeo.com/222222222']);
});

it('keeps the title as the caption, unless it only names the player', function (string $title, ?string $caption): void {
    $content = videoIframesContent('<iframe title="'.$title.'" src="https://www.youtube.com/embed/dQw4w9WgXcQ"></iframe>');

    expect(data_get($content, '0.attrs.values.caption'))->toBe($caption);
})->with([
    'a title' => ['Simulation: &quot;Mask &amp; Mold&quot; &gt; Plan', 'Simulation: "Mask & Mold" > Plan'],
    'a title with a prefix' => [' Video: Match Day ', 'Match Day'],
    'the prefix later in the title' => ['A Video: Match Day', 'A Video: Match Day'],
    'a prefix without its space' => ['Video:Match Day', 'Video:Match Day'],
    'a prefix with more space' => ['Video:  Match Day', 'Match Day'],
    'the YouTube player' => ['YouTube video player', null],
    'the Vimeo player' => ['Vimeo Video Player', null],
    'the older Vimeo player' => ['vimeo-player', null],
    'an empty title' => ['', null],
]);

it('takes the width of the wrapper around the video', function (string $wrapper, string $align): void {
    $content = videoIframesContent('<'.$wrapper.'>'."\n".'<iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ"></iframe></div>');

    expect(data_get($content, '0.attrs.values.align'))->toBe($align);
})->with([
    'wide' => ['div class="embed-responsive alignwide"', 'alignwide'],
    'full' => ["div class='alignfull'", 'alignwide'],
    'left' => ['div class="alignleft"', 'aligncenter'],
    'an attribute whose name only ends in class' => ['div data-class="alignwide"', 'aligncenter'],
]);

it('keeps a video inside a link a video (#1406)', function (): void {
    $html = '<p><a href="https://pods.example/">Before <iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ"></iframe> after</a></p>';

    expect(videoIframesOutline(videoIframesContent($html)))->toBe([
        'paragraph: Before',
        'youtube https://www.youtube.com/watch?v=dQw4w9WgXcQ',
        'paragraph: after',
    ]);
});

it('imports both videos of one wrapper', function (): void {
    expect(videoIframesOutline(videoIframesContent('<div class="embed-responsive"><iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ"></iframe><iframe src="https://vimeo.com/7"></iframe></div>')))
        ->toBe(['youtube https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'vimeo https://vimeo.com/7']);
});

it('names an iframe it does not import, once', function (string $address): void {
    $group = '<!-- wp:group --><div class="wp-block-group"><p>A</p><iframe src="'.$address.'"></iframe></div><!-- /wp:group -->';

    expect(videoIframesOutline(videoIframesContent($group)))->toBe(['paragraph: A'])
        ->and(videoIframesWarnings())->toBe([[
            'page_link' => 'https://example.test/videos/',
            'iframe_address' => $address,
            'reason' => 'Only a YouTube or Vimeo video is imported from an iframe.',
        ]]);
})->with([
    'another site' => ['https://maps.example.test/embed?id=1'],
    'a playlist' => ['https://www.youtube.com/embed/videoseries?list=PL123'],
    'an address that only mentions YouTube' => ['https://example.test/?ref=youtube.com/watch?v=dQw4w9WgXcQ'],
    'a Vimeo address without a number' => ['https://vimeo.com/video/abc'],
    'a YouTube channel' => ['https://www.youtube.com/user/abc'],
    'no address' => [''],
]);

it('names a video that a field without sets leaves out', function (): void {
    $content = VideoIframes::withoutSets(static fn (): array => videoIframesContent('<p>A</p><iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ"></iframe>'));

    expect(videoIframesOutline($content))->toBe(['paragraph: A'])
        ->and(videoIframesWarnings())->toBe([[
            'page_link' => 'https://example.test/videos/',
            'iframe_address' => 'https://www.youtube.com/embed/dQw4w9WgXcQ',
            'reason' => 'The field takes no video.',
        ]])
        // The next field takes sets again
        ->and(videoIframesOutline(videoIframesContent('<iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ"></iframe>')))
        ->toBe(['youtube https://www.youtube.com/watch?v=dQw4w9WgXcQ']);
});

it('names a video in an audio post, whose intro and transcript take none', function (string $content): void {
    $result = (new PostAudioProcessor)->processAudioFormatContent(str_replace('VIDEO', '<iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ"></iframe>', $content), 'default', new AssetImporter, new BufferedOutput, 'episode', 'Episode');

    expect(json_encode($result))->not->toContain('youtube')
        ->and(array_column(videoIframesWarnings(), 'reason'))->toBe(['The field takes no video.']);
})->with([
    'the intro' => ['<p>A</p>VIDEO'],
    'the intro of a segment' => ['<h3>One</h3><a href="#">Download this episode</a> A VIDEO [accordion][section title="Transcript"]B[/section][/accordion]'],
    'the transcript' => ['<h3>One</h3><a href="#">Download this episode</a> A [accordion][section title="Transcript"]B VIDEO[/section][/accordion]'],
]);

it('names the form whose message holds the iframe', function (): void {
    ProcessingContext::setFormConfigContext(['form_id' => 7, 'source' => 'confirmation', 'source_name' => 'Thanks']);

    videoIframesContent('<p>A</p><iframe src="https://maps.example.test/"></iframe>');

    expect(data_get(videoIframesWarnings(), '0.page_link'))->toBe('form 7, confirmation "Thanks"');
});

it('passes over an iframe in a comment', function (): void {
    expect(videoIframesOutline(videoIframesContent('<!-- <iframe src="https://maps.example.test/"></iframe><iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ"></iframe> --><p>A</p>')))
        ->toBe(['paragraph: A'])
        ->and(videoIframesWarnings())->toBe([]);
});

it('leaves the content around a video as written', function (): void {
    $around = '[show-people ids="1&2" label=\'a > b\'] <a href="/x?a=1&b=2">x</a> <!-- wp:acf/x {"a":"<iframe>"} /--> ';
    $converted = VideoIframes::convert($around.'<iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ"></iframe>'.$around);

    expect($converted)->toStartWith($around.'<div data-set-type="youtube"')
        ->toEndWith('></div>'.$around);
});

/**
 * The page builder rows of a page's content.
 *
 * @param  string  $html  The content
 * @return list<array<array-key, mixed>> The rows
 */
function videoIframesRows(string $html): array
{
    $parser = new XmlParser;
    $parser->parse(MigrationApiFixtures::wxr(['expertise' => [], 'attachment' => []], []));

    return array_values(array_filter((new PageContentImporter)->import($html, new ContentProcessor, 'default', new AssetImporter, new BufferedOutput, $parser, 'Title', '5', 'https://example.test/videos/', [], 'clinical_conditions', 'title', 'id')['data']['page_builder'] ?? [], is_array(...)));
}

/**
 * A call to action block.
 *
 * @param  string  $body  The text in it
 * @return string The block
 */
function videoIframesCta(string $body): string
{
    return '<!-- wp:acf/cta '.json_encode(['name' => 'acf/cta', 'data' => ['cta_bar_heading' => 'H', 'cta_bar_body' => $body, 'cta_bar_action_type' => 'url', 'cta_bar_button_text' => 'T', 'cta_bar_button_url' => ['title' => '', 'url' => 'https://example.test/form', 'target' => '']]], JSON_HEX_TAG | JSON_HEX_QUOT).' /-->';
}

it('imports the videos in the text beside a page builder block', function (string $html, array $outline): void {
    $rows = videoIframesRows(preg_replace('~VIDEO(\d)~', '<iframe src="https://player.vimeo.com/video/$1"></iframe>', $html).videoIframesCta('B'));
    $body = $rows[0]['body'] ?? [];

    $body = is_array($body) ? $body : [];

    // A set carries no marks of the text it was in
    expect(videoIframesOutline($body))->toBe($outline)
        ->and(array_column(array_filter($body, static fn (mixed $node): bool => data_get($node, 'type') === 'set'), 'marks'))->toBe([])
        ->and(videoIframesWarnings())->toBe([]);
})->with([
    'a Custom HTML block' => ["<!-- wp:html -->One\nVIDEO1\nTwo\nVIDEO2\nEnd<!-- /wp:html -->", ['paragraph: One', 'vimeo https://vimeo.com/1', 'paragraph: Two', 'vimeo https://vimeo.com/2', 'paragraph: End']],
    'a paragraph' => ['<p>A VIDEO1 B</p>', ['paragraph: A', 'vimeo https://vimeo.com/1', 'paragraph: B']],
    'bold text' => ['<p><strong>A VIDEO1</strong></p><p>C</p>', ['paragraph: A', 'vimeo https://vimeo.com/1', 'paragraph: C']],
    'a list' => ['<ul><li>A VIDEO1</li><li>B VIDEO2</li></ul><p>C</p>', ['bulletList: AB', 'vimeo https://vimeo.com/1', 'vimeo https://vimeo.com/2', 'paragraph: C']],
    'a list of videos' => ['<ul><li>VIDEO1</li><li>VIDEO2</li></ul><p>C</p>', ['vimeo https://vimeo.com/1', 'vimeo https://vimeo.com/2', 'paragraph: C']],
    'a heading' => ['<h2>A VIDEO1</h2><p>C</p>', ['heading: A', 'vimeo https://vimeo.com/1', 'paragraph: C']],
]);

it('names an iframe beside a page builder block, or in the text of one that takes no video', function (string $html, string $address, string $reason): void {
    videoIframesRows($html);

    expect(videoIframesWarnings())->toBe([['page_link' => 'https://example.test/videos/', 'iframe_address' => $address, 'reason' => $reason]]);
})->with([
    'another site beside a block' => ['<p>A</p><iframe src="https://maps.example.test/"></iframe>'.videoIframesCta('B'), 'https://maps.example.test/', 'Only a YouTube or Vimeo video is imported from an iframe.'],
    'a video in a call to action' => [videoIframesCta('B <iframe src="https://vimeo.com/7"></iframe>'), 'https://vimeo.com/7', 'The field takes no video.'],
    'a video in a gallery' => ['<!-- wp:acf/uams-gallery '.json_encode(['name' => 'acf/uams-gallery', 'data' => ['gallery_heading' => 'H', 'gallery_description' => 'B <iframe src="https://vimeo.com/7"></iframe>']], JSON_HEX_TAG | JSON_HEX_QUOT).' /-->', 'https://vimeo.com/7', 'The field takes no video.'],
]);

it('keeps the wrapper of a video, and the quotes of its title', function (): void {
    $converted = VideoIframes::convert('<div class="embed"><iframe title="A &quot;B&quot; &apos;C&apos;" src="https://vimeo.com/7"></iframe></div>');

    expect($converted)->toStartWith('<div class="embed"><div data-set-type="vimeo"')
        ->toContain(' data-set-attr-caption="A &quot;B&quot; &apos;C&apos;"')
        ->toEndWith('></div></div>');
});

it('names an iframe only when the content it gave does not hold it', function (string $html, array $content, array $addresses): void {
    VideoIframes::report($html, $content);

    expect(array_column(videoIframesWarnings(), 'iframe_address'))->toBe($addresses);
})->with([
    'kept as HTML, beside text that is no valid UTF-8' => [
        '<iframe src="https://maps.example.test/é"></iframe>',
        [['html' => '<iframe src="https://maps.example.test/é"></iframe>', 'text' => "\xB1"]],
        [],
    ],
    'its address is only a link' => [
        '<iframe src="https://maps.example.test/"></iframe>',
        [['href' => 'https://maps.example.test/']],
        ['https://maps.example.test/'],
    ],
    'no address, beside one kept as HTML' => ['<iframe></iframe>', [['html' => '<iframe src="https://maps.example.test/"></iframe>']], ['']],
    'a video whose address is only text' => [
        '<iframe src="https://vimeo.com/7"></iframe>',
        [['text' => 'https://vimeo.com/7']],
        ['https://vimeo.com/7'],
    ],
    'two of them, after a video that became a set' => [
        '<iframe src="https://vimeo.com/7"></iframe><iframe src="https://a.example.test/"></iframe><iframe src="https://b.example.test/"></iframe>',
        [['attrs' => ['values' => ['type' => 'vimeo', 'url' => 'https://vimeo.com/7']]]],
        ['https://a.example.test/', 'https://b.example.test/'],
    ],
]);

it('names an iframe with no page when the page is not known', function (): void {
    ProcessingContext::clearWordPressPageLink();

    VideoIframes::report('<iframe src="https://maps.example.test/"></iframe>', []);

    expect(data_get(videoIframesWarnings(), '0.page_link'))->toBe('');
});

it('tells markup that is or holds a video set', function (string $html, bool $holds): void {
    assert($html !== '');
    $document = new DOMDocument;
    $document->loadHTML($html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    $element = $document->documentElement;
    assert($element instanceof DOMElement);

    expect(VideoIframes::holdsSet($element))->toBe($holds);
})->with([
    'a set' => ['<div data-set-type="youtube"></div>', true],
    'a set at some depth' => ['<section><div><p>A</p><div data-set-type="vimeo"></div></div></section>', true],
    'a set of another type' => ['<section><div data-set-type="table"></div></section>', false],
    'no set' => ['<section><div>A</div></section>', false],
]);

it('moves the sets nested in a node to right after it, and changes no other node', function (): void {
    $set = static fn (string|bool $type): array => ['type' => 'set', 'attrs' => ['values' => ['type' => $type]]];
    $text = static fn (string $text): array => ['type' => 'text', 'text' => $text];
    $empty = ['type' => 'paragraph', 'content' => []];
    $other = ['type' => 'paragraph', 'content' => [$set(true)]];

    expect(VideoIframes::liftFromBard([
        $empty,
        $other,
        ['type' => 'paragraph', 'content' => [$text('A'), [...$set('youtube'), 'marks' => [['type' => 'bold']]], $text('B'), $set('vimeo'), $text('C')]],
        ['type' => 'paragraph', 'content' => [$set('youtube')]],
    ]))->toBe([
        $empty,
        $other,
        ['type' => 'paragraph', 'content' => [$text('A'), $text('B'), $text('C')]],
        $set('youtube'),
        $set('vimeo'),
        $set('youtube'),
    ]);
});
