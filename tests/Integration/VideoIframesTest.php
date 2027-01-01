<?php

declare(strict_types=1);

use Symfony\Component\Console\Output\BufferedOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\TextProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\VideoIframes;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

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
    'the player' => ['YouTube video player', null],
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
