<?php

declare(strict_types=1);

/**
 * Tests how a WordPress Find-a-Doc clinical resource's values map onto the `clinical_resources` blueprints (wordpress-importer#5).
 *
 * @command  php vendor/bin/pest tests/Unit/ClinicalResources/ClinicalResourceFieldMapperTest.php
 */

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\ClinicalResources\ClinicalResourceFieldMapper;

/**
 * Map a resource's values.
 *
 * @param  array<string, string>  $meta  The postmeta
 * @param  string  $excerpt  The post excerpt
 * @return array{blueprint: ?string, data: array<string, mixed>, bodies: array<string, string>, unreadable: list<string>, notes: list<string>} The result
 */
function resourceMap(array $meta, string $excerpt = ''): array
{
    $row = 0;

    return new ClinicalResourceFieldMapper(static function () use (&$row): string {
        $row++;

        return "row-{$row}";
    })->map($meta, $excerpt);
}

it('chooses the blueprint from the resource type', function (string $type, string $blueprint): void {
    expect(resourceMap(['clinical_resource_type' => $type]))->toBe([
        'blueprint' => $blueprint,
        'data' => [],
        'bodies' => [],
        'unreadable' => [],
        'notes' => [],
    ]);
})->with([
    'text' => ['text', 'article'],
    'infographic' => ['infographic', 'infographic'],
    'video' => [' video ', 'video'],
    'doc' => ['doc', 'document'],
]);

it('leaves out a resource whose type has no blueprint, and says why', function (string $type, string $reason): void {
    $meta = $type === 'absent' ? [] : ['clinical_resource_type' => $type];

    expect(resourceMap([...$meta, 'clinical_resource_excerpt' => 'Kept out.']))->toBe([
        'blueprint' => null,
        'data' => [],
        'bodies' => [],
        'unreadable' => [$reason],
        'notes' => [],
    ]);
})->with([
    'provider spotlight' => ['provider_spotlight', "clinical_resource_type: 'provider_spotlight' has no field map, so no blueprint applies"],
    'blank' => [' ', 'clinical_resource_type is empty, so no blueprint applies'],
    'absent' => ['absent', 'clinical_resource_type is empty, so no blueprint applies'],
]);

it('takes the excerpt, falling back to the post excerpt stripped of markup', function (): void {
    expect(resourceMap(['clinical_resource_type' => 'text', 'clinical_resource_excerpt' => ' Short. '], '<p>Post.</p>')['data'])->toBe(['excerpt' => 'Short.'])
        ->and(resourceMap(['clinical_resource_type' => 'video', 'clinical_resource_excerpt' => ''], '<p>Post.</p>')['data'])->toBe(['excerpt' => 'Post.']);
});

it('notes an excerpt longer than the field accepts and keeps it', function (): void {
    $long = str_repeat('a', 161);
    $result = resourceMap(['clinical_resource_type' => 'infographic', 'clinical_resource_excerpt' => $long]);

    expect($result['data'])->toBe(['excerpt' => $long])
        ->and($result['notes'])->toBe(['excerpt: longer than 160 characters (161)'])
        ->and(resourceMap(['clinical_resource_type' => 'infographic', 'clinical_resource_excerpt' => str_repeat('a', 160)])['notes'])->toBe([]);
});

it('reports an excerpt on a document, whose blueprint has no excerpt field', function (): void {
    $result = resourceMap(['clinical_resource_type' => 'doc', 'clinical_resource_excerpt' => 'A summary.']);

    expect($result['data'])->toBe([])
        ->and($result['unreadable'])->toBe(['excerpt: the document blueprint has no excerpt field']);
});

it('maps the syndication switch and URL on every blueprint, and reports a switch that is not 0 or 1', function (string $type): void {
    expect(resourceMap(['clinical_resource_type' => $type, 'clinical_resource_syndicated' => '0', 'clinical_resource_syndication_url' => ' https://example.org/a '])['data'])
        ->toMatchArray(['syndication_query' => false, 'syndication_url' => 'https://example.org/a'])
        ->and(resourceMap(['clinical_resource_type' => $type, 'clinical_resource_syndicated' => 'yes'])['unreadable'])
        ->toBe(["clinical_resource_syndicated: 'yes' is not 0 or 1"]);
})->with(['text', 'infographic', 'video', 'doc']);

it('sets an article syndication source from the NCI switch, and keeps the embed verbatim', function (): void {
    $embed = "  <div class=\"nci\">\n<script src=\"https://www.cancer.gov/x.js\"></script></div>";

    expect(resourceMap(['clinical_resource_type' => 'text', 'clinical_resource_syndicated' => '1', 'clinical_resource_text_nci_query' => '1', 'clinical_resource_nci_embed' => $embed])['data'])
        ->toBe(['syndication_query' => true, 'syndication_source' => 'nci', 'nci_embed' => $embed])
        ->and(resourceMap(['clinical_resource_type' => 'text', 'clinical_resource_syndicated' => '1', 'clinical_resource_text_nci_query' => '0'])['data'])
        ->toBe(['syndication_query' => true, 'syndication_source' => 'other'])
        ->and(resourceMap(['clinical_resource_type' => 'text', 'clinical_resource_syndicated' => '0', 'clinical_resource_text_nci_query' => '1'])['data'])
        ->toBe(['syndication_query' => false]);
});

it('writes no syndication source or embed on a blueprint other than article', function (): void {
    expect(resourceMap(['clinical_resource_type' => 'video', 'clinical_resource_syndicated' => '1', 'clinical_resource_text_nci_query' => '1', 'clinical_resource_nci_embed' => '<div></div>'])['data'])
        ->toBe(['syndication_query' => true]);
});

it('returns each rich-text value for its blueprint, skipping blank ones and those of other blueprints', function (string $type, array $bodies): void {
    $meta = [
        'clinical_resource_type' => $type,
        'clinical_resource_text' => '<p>Article.</p>',
        'clinical_resource_infographic_descr' => '<p>Describes.</p>',
        'clinical_resource_infographic_transcript' => ' ',
        'clinical_resource_video_descr' => '<p>Intro.</p>',
        'clinical_resource_document_descr' => '<p>Documents.</p>',
    ];

    expect(resourceMap($meta)['bodies'])->toBe($bodies);
})->with([
    'article' => ['text', ['article' => '<p>Article.</p>']],
    'infographic' => ['infographic', ['infographic_description' => '<p>Describes.</p>']],
    'video' => ['video', ['intro' => '<p>Intro.</p>']],
    'document' => ['doc', ['documents_description' => '<p>Documents.</p>']],
]);

it('reports the values this version does not write yet, for their blueprint only', function (): void {
    expect(resourceMap(['clinical_resource_type' => 'video', 'clinical_resource_infographic' => '12', 'clinical_resource_document' => '2'])['unreadable'])
        ->toBe([])
        ->and(resourceMap(['clinical_resource_type' => 'infographic', 'clinical_resource_infographic' => '12'])['unreadable'])
        ->toBe(['clinical_resource_infographic: no importer for the infographic image yet'])
        ->and(resourceMap(['clinical_resource_type' => 'doc', 'clinical_resource_document' => '2'])['unreadable'])
        ->toBe(['clinical_resource_document: no importer for the document files yet'])
        ->and(resourceMap(['clinical_resource_type' => 'doc', 'clinical_resource_document' => '0'])['unreadable'])
        ->toBe([])
        ->and(resourceMap(['clinical_resource_type' => 'text', 'clinical_resource_video' => 'https://youtu.be/x'])['unreadable'])
        ->toBe([]);
});

it('trims the switches, the post excerpt and the values it checks for blankness', function (): void {
    expect(resourceMap(['clinical_resource_type' => 'text', 'clinical_resource_syndicated' => ' 1 ', 'clinical_resource_text_nci_query' => ' 1 ', 'clinical_resource_nci_embed' => " \n "], ' <p>Summary</p> '))
        ->toBe(['blueprint' => 'article', 'data' => ['excerpt' => 'Summary', 'syndication_query' => true, 'syndication_source' => 'nci'], 'bodies' => [], 'unreadable' => [], 'notes' => []])
        ->and(resourceMap(['clinical_resource_type' => 'video', 'clinical_resource_video' => '  ', 'clinical_resource_video_transcript' => " \n "])['unreadable'])
        ->toBe([])
        ->and(resourceMap(['clinical_resource_type' => 'infographic', 'clinical_resource_infographic' => " \n "])['unreadable'])
        ->toBe([]);
});

it('takes no post excerpt when none is given', function (): void {
    expect(new ClinicalResourceFieldMapper()->map(['clinical_resource_type' => 'text'])['data'])->toBe([]);
});

it('writes a video URL as the one segment on the set it routes to, with its transcript for the creator and a note of what WordPress cannot supply', function (string $url, string $type, string $canonical): void {
    $mapped = resourceMap([
        'clinical_resource_type' => 'video',
        'clinical_resource_video' => $url,
        'clinical_resource_video_transcript' => '<p>Words.</p>',
    ]);

    expect($mapped['data'])->toBe(['segments' => [['id' => 'row-1', 'type' => $type, 'enabled' => true, 'url' => $canonical, 'aspect_ratio' => '16by9']]])
        ->and($mapped['bodies'])->toBe(['segments.0.transcript' => '<p>Words.</p>'])
        ->and($mapped['unreadable'])->toBe([])
        ->and($mapped['notes'])->toBe(['segments: the video segment is imported without title, about, language, geographic_location, geographic_location_content, which the set requires']);
})->with([
    'YouTube, canonicalized' => ['https://youtu.be/dQw4w9WgXcQ?si=abc', 'youtube', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ'],
    'Vimeo, trimmed' => [' https://vimeo.com/76979871 ', 'vimeo', 'https://vimeo.com/76979871'],
    'Box' => ['https://app.box.com/shared/static/abc123.mp4', 'box', 'https://app.box.com/shared/static/abc123.mp4'],
]);

it('notes a missing transcript among the values a video segment requires, and returns no transcript to convert', function (?string $transcript): void {
    $meta = ['clinical_resource_type' => 'video', 'clinical_resource_video' => 'https://vimeo.com/76979871'];

    if ($transcript !== null) {
        $meta['clinical_resource_video_transcript'] = $transcript;
    }

    $mapped = resourceMap($meta);

    expect($mapped['bodies'])->toBe([])
        ->and($mapped['notes'])->toBe(['segments: the video segment is imported without title, about, language, geographic_location, geographic_location_content, transcript, which the set requires']);
})->with([
    'blank' => [' '],
    'absent' => [null],
]);

it('gives the video segment a random 8-character id by default', function (): void {
    $segments = new ClinicalResourceFieldMapper()->map(['clinical_resource_type' => 'video', 'clinical_resource_video' => 'https://vimeo.com/76979871'])['data']['segments'] ?? null;
    $id = is_array($segments) && is_array($segments[0] ?? null) ? ($segments[0]['id'] ?? null) : null;

    expect($id)->toBeString()->toMatch('/^[A-Za-z0-9]{8}$/');
});

it('leaves out and reports a video URL no set accepts, and the transcript it would have held', function (): void {
    $mapped = resourceMap([
        'clinical_resource_type' => 'video',
        'clinical_resource_video' => 'https://vimeo.com/event/123',
        'clinical_resource_video_transcript' => '<p>Words.</p>',
    ]);

    expect($mapped['data'])->toBe([])
        ->and($mapped['bodies'])->toBe([])
        ->and($mapped['notes'])->toBe([])
        ->and($mapped['unreadable'])->toBe([
            "clinical_resource_video: 'https://vimeo.com/event/123' is not a YouTube, Vimeo or Box video URL a segment accepts",
            'clinical_resource_video_transcript: no video segment holds it, as the video URL is missing or no set accepts it',
        ]);
});

it('reports a video transcript with no URL, and writes no segment', function (): void {
    $mapped = resourceMap(['clinical_resource_type' => 'video', 'clinical_resource_video_transcript' => '<p>Words.</p>']);

    expect($mapped['data'])->toBe([])
        ->and($mapped['bodies'])->toBe([])
        ->and($mapped['unreadable'])->toBe(['clinical_resource_video_transcript: no video segment holds it, as the video URL is missing or no set accepts it']);
});

it('reads no video values on a blueprint other than video', function (): void {
    $mapped = resourceMap(['clinical_resource_type' => 'text', 'clinical_resource_video' => 'https://vimeo.com/76979871', 'clinical_resource_video_transcript' => '<p>Words.</p>']);

    expect($mapped['data'])->toBe([])
        ->and($mapped['bodies'])->toBe([])
        ->and($mapped['unreadable'])->toBe([])
        ->and($mapped['notes'])->toBe([]);
});
