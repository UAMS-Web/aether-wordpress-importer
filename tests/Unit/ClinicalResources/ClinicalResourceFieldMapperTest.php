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
 * @return array{blueprint: ?string, data: array<string, mixed>, bodies: array<string, string>, images: array<string, string>, documents: list<array{key: string, attachment: string, row: array<string, mixed>}>, unreadable: list<string>, notes: list<string>} The result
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
        'images' => [],
        'documents' => [],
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
        'images' => [],
        'documents' => [],
        'unreadable' => [$reason],
        'notes' => [],
    ]);
})->with([
    'audio' => ['audio', "clinical_resource_type: 'audio' has no field map, so no blueprint applies"],
    'blank' => [' ', 'clinical_resource_type is empty, so no blueprint applies'],
    'absent' => ['absent', 'clinical_resource_type is empty, so no blueprint applies'],
]);

it('writes the short title as written on every blueprint, trimmed', function (string $type): void {
    expect(resourceMap(['clinical_resource_type' => $type, 'clinical_resource_title_short' => ' Sleep apnea basics '])['data'])->toBe(['title_short' => 'Sleep apnea basics']);
})->with(['article' => ['text'], 'infographic' => ['infographic'], 'video' => ['video'], 'document' => ['doc']]);

it('writes no short title when it is blank', function (): void {
    expect(resourceMap(['clinical_resource_type' => 'text', 'clinical_resource_title_short' => " \n "])['data'])->toBe([]);
});

it('notes a short title longer than the field accepts and keeps it', function (): void {
    $long = str_repeat('a', 44);
    $result = resourceMap(['clinical_resource_type' => 'text', 'clinical_resource_title_short' => $long]);

    expect($result['data'])->toBe(['title_short' => $long])
        ->and($result['notes'])->toBe(['title_short: longer than 43 characters (44)'])
        ->and(resourceMap(['clinical_resource_type' => 'text', 'clinical_resource_title_short' => str_repeat('é', 43)])['notes'])->toBe([]);
});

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

it('returns the featured images on every blueprint, and the infographic image on an infographic only', function (string $type, array $images): void {
    expect(resourceMap([
        'clinical_resource_type' => $type,
        '_thumbnail_id' => ' 11 ',
        'clinical_resource_image_square' => '12',
        'clinical_resource_infographic' => '13',
    ])['images'])->toBe($images);
})->with([
    'article' => ['text', ['featured_image_16_9' => '11', 'featured_image_1_1' => '12']],
    'infographic' => ['infographic', ['featured_image_16_9' => '11', 'featured_image_1_1' => '12', 'infographic' => '13']],
    'video' => ['video', ['featured_image_16_9' => '11', 'featured_image_1_1' => '12']],
    'document' => ['doc', ['featured_image_16_9' => '11', 'featured_image_1_1' => '12']],
]);

it('skips an image stored as empty or 0, and reports one that is not an attachment id', function (): void {
    $result = resourceMap(['clinical_resource_type' => 'infographic', '_thumbnail_id' => '0', 'clinical_resource_image_square' => ' ', 'clinical_resource_infographic' => 'picture.jpg']);

    expect($result['images'])->toBe([])
        ->and($result['unreadable'])->toBe(["clinical_resource_infographic: 'picture.jpg' is not an attachment id"]);
});

it('builds a pdf row for each document, with its file for the creator, and skips an empty row', function (): void {
    $result = resourceMap([
        'clinical_resource_type' => 'doc',
        'clinical_resource_document' => ' 3 ',
        'clinical_resource_document_0_document_title' => ' Patient guide ',
        'clinical_resource_document_0_document_file' => ' 21 ',
        'clinical_resource_document_1_document_file' => '0',
        'clinical_resource_document_2_document_title' => 'Second guide',
        'clinical_resource_document_2_document_file' => '22',
    ]);

    expect($result['documents'])->toBe([
        ['key' => 'clinical_resource_document_0', 'attachment' => '21', 'row' => ['id' => 'row-1', 'type' => 'pdf', 'enabled' => true, 'title' => 'Patient guide']],
        ['key' => 'clinical_resource_document_2', 'attachment' => '22', 'row' => ['id' => 'row-2', 'type' => 'pdf', 'enabled' => true, 'title' => 'Second guide']],
    ])->and($result['unreadable'])->toBe([])
        ->and($result['notes'])->toBe([]);
});

it('keeps a document row without a title and notes it, and leaves out one without a readable file', function (): void {
    $result = resourceMap([
        'clinical_resource_type' => 'doc',
        'clinical_resource_document' => '4',
        'clinical_resource_document_0_document_file' => '21',
        'clinical_resource_document_1_document_title' => 'No file',
        'clinical_resource_document_2_document_title' => 'Bad file',
        'clinical_resource_document_2_document_file' => 'guide.pdf',
        'clinical_resource_document_3_document_title' => 'Zero file',
        'clinical_resource_document_3_document_file' => '0',
    ]);

    expect($result['documents'])->toBe([
        ['key' => 'clinical_resource_document_0', 'attachment' => '21', 'row' => ['id' => 'row-1', 'type' => 'pdf', 'enabled' => true]],
    ])->and($result['unreadable'])->toBe([
        'clinical_resource_document_1: no document_file, which the set requires, so the row is not imported',
        "clinical_resource_document_2_document_file: 'guide.pdf' is not an attachment id, so the row is not imported",
        'clinical_resource_document_3: no document_file, which the set requires, so the row is not imported',
    ])->and($result['notes'])->toBe(['clinical_resource_document_0: imported without document_title, which the set requires']);
});

it('skips a document row with neither title nor file, saying nothing', function (): void {
    $result = resourceMap([
        'clinical_resource_type' => 'doc',
        'clinical_resource_document' => '3',
        'clinical_resource_document_0_document_title' => 'First',
        'clinical_resource_document_0_document_file' => '21',
        'clinical_resource_document_2_document_title' => 'Third',
        'clinical_resource_document_2_document_file' => '23',
    ]);

    expect(array_column($result['documents'], 'key'))->toBe(['clinical_resource_document_0', 'clinical_resource_document_2'])
        ->and($result['unreadable'])->toBe([])
        ->and($result['notes'])->toBe([]);
});

it('reads no document rows under a count that is not digits, and reports the count', function (): void {
    $result = resourceMap([
        'clinical_resource_type' => 'doc',
        'clinical_resource_document' => '2x',
        'clinical_resource_document_0_document_title' => 'First',
        'clinical_resource_document_0_document_file' => '21',
        'clinical_resource_document_1_document_title' => 'Second',
        'clinical_resource_document_1_document_file' => '22',
    ]);

    expect($result['documents'])->toBe([])
        ->and($result['unreadable'])->toBe(["clinical_resource_document: row count '2x' is not digits"]);
});

it('reads document rows from 0 up to the count only', function (string $count, array $titles): void {
    $meta = ['clinical_resource_type' => 'doc', 'clinical_resource_document' => $count];

    foreach (['-1' => 'Before', '0' => 'First', '1' => 'Second', '2' => 'Past'] as $row => $title) {
        $meta["clinical_resource_document_{$row}_document_title"] = $title;
        $meta["clinical_resource_document_{$row}_document_file"] = '30';
    }

    expect(array_map(static fn (array $document): mixed => $document['row']['title'] ?? null, resourceMap($meta)['documents']))->toBe($titles);
})->with([
    'two rows' => ['2', ['First', 'Second']],
    'one row' => ['1', ['First']],
    'none' => ['0', []],
    'blank' => ['', []],
]);

it('reports a document row count that is not digits, and reads no rows from it', function (): void {
    $result = resourceMap([
        'clinical_resource_type' => 'doc',
        'clinical_resource_document' => 'two',
        'clinical_resource_document_0_document_title' => 'Unread',
        'clinical_resource_document_0_document_file' => '21',
    ]);

    expect($result['documents'])->toBe([])
        ->and($result['unreadable'])->toBe(["clinical_resource_document: row count 'two' is not digits"]);
});

it('reads document rows on a document only', function (): void {
    expect(resourceMap([
        'clinical_resource_type' => 'video',
        'clinical_resource_document' => '1',
        'clinical_resource_document_0_document_title' => 'Unread',
        'clinical_resource_document_0_document_file' => '21',
    ]))->toMatchArray(['documents' => [], 'unreadable' => []]);
});

it('trims the switches, the post excerpt and the values it checks for blankness', function (): void {
    expect(resourceMap(['clinical_resource_type' => 'text', 'clinical_resource_syndicated' => ' 1 ', 'clinical_resource_text_nci_query' => ' 1 ', 'clinical_resource_nci_embed' => " \n "], ' <p>Summary</p> '))
        ->toBe(['blueprint' => 'article', 'data' => ['excerpt' => 'Summary', 'syndication_query' => true, 'syndication_source' => 'nci'], 'bodies' => [], 'images' => [], 'documents' => [], 'unreadable' => [], 'notes' => []])
        ->and(resourceMap(['clinical_resource_type' => 'video', 'clinical_resource_video' => '  ', 'clinical_resource_video_transcript' => " \n "])['unreadable'])
        ->toBe([])
        ->and(resourceMap(['clinical_resource_type' => 'infographic', 'clinical_resource_infographic' => " \n "]))
        ->toMatchArray(['images' => [], 'unreadable' => []]);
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

/**
 * A Provider Spotlight's meta, with a featured provider and the given values.
 *
 * @param  array<string, string>  $meta  The values to add
 * @return array<string, string> The meta
 */
function spotlightMeta(array $meta = []): array
{
    return ['clinical_resource_type' => 'provider_spotlight', 'clinical_resource_spotlight_provider' => '4101', ...$meta];
}

it('maps a Provider Spotlight onto its own blueprint, each question in order with its answer for the creator (#58)', function (): void {
    expect(resourceMap(spotlightMeta([
        'clinical_resource_spotlight_qa' => '3',
        'clinical_resource_spotlight_qa_0_spotlight_qa_question' => ' Why medicine? ',
        'clinical_resource_spotlight_qa_0_spotlight_qa_answer' => '<p>Family.</p>',
        'clinical_resource_spotlight_qa_1_spotlight_qa_question' => '',
        'clinical_resource_spotlight_qa_1_spotlight_qa_answer' => '',
        'clinical_resource_spotlight_qa_2_spotlight_qa_question' => 'What do you enjoy?',
        'clinical_resource_spotlight_qa_2_spotlight_qa_answer' => '<p>Hiking.</p>',
        'clinical_resource_spotlight_phone' => ' 501-686-8000 ',
        'clinical_resource_spotlight_image_wide' => '9201',
    ])))->toBe([
        'blueprint' => 'provider_spotlight',
        'data' => [
            'spotlight_qa' => [
                ['id' => 'row-1', 'type' => 'qa', 'enabled' => true, 'spotlight_qa_question' => 'Why medicine?'],
                ['id' => 'row-2', 'type' => 'qa', 'enabled' => true, 'spotlight_qa_question' => 'What do you enjoy?'],
            ],
            'spotlight_phone' => '501-686-8000',
        ],
        'bodies' => [
            'spotlight_qa.0.spotlight_qa_answer' => '<p>Family.</p>',
            'spotlight_qa.1.spotlight_qa_answer' => '<p>Hiking.</p>',
        ],
        'images' => ['spotlight_image_wide' => '9201'],
        'documents' => [],
        'unreadable' => [],
        'notes' => [],
    ]);
});

it("maps none of the values the site derives from a spotlight's featured provider (#58)", function (): void {
    $result = resourceMap(spotlightMeta([
        'clinical_resource_title_short' => 'Dr. Smith',
        'clinical_resource_excerpt' => 'Meet Dr. Smith.',
        'clinical_resource_syndicated' => '0',
        'clinical_resource_spotlight_qa' => '1',
        'clinical_resource_spotlight_qa_0_spotlight_qa_question' => 'Why?',
        'clinical_resource_spotlight_qa_0_spotlight_qa_answer' => '<p>Because.</p>',
    ]), 'The post excerpt.');

    expect(array_keys($result['data']))->toBe(['spotlight_qa'])
        ->and($result['unreadable'])->toBe([])
        ->and($result['notes'])->toBe([]);
});

it('reports a spotlight question row with an answer and no question, and notes one with a question and no answer (#58)', function (): void {
    $result = resourceMap(spotlightMeta([
        'clinical_resource_spotlight_qa' => '2',
        'clinical_resource_spotlight_qa_0_spotlight_qa_question' => ' ',
        'clinical_resource_spotlight_qa_0_spotlight_qa_answer' => '<p>Orphaned.</p>',
        'clinical_resource_spotlight_qa_1_spotlight_qa_question' => 'Unanswered?',
        'clinical_resource_spotlight_qa_1_spotlight_qa_answer' => ' ',
    ]));

    expect($result['data'])->toBe(['spotlight_qa' => [['id' => 'row-1', 'type' => 'qa', 'enabled' => true, 'spotlight_qa_question' => 'Unanswered?']]])
        ->and($result['bodies'])->toBe([])
        ->and($result['unreadable'])->toBe(['clinical_resource_spotlight_qa_0: no spotlight_qa_question, so the row and its answer are not imported'])
        ->and($result['notes'])->toBe(['clinical_resource_spotlight_qa_1: imported without spotlight_qa_answer, which the set requires']);
});

it('notes a spotlight with no question or no featured provider, which the blueprint requires (#58)', function (array $meta, array $notes): void {
    /** @var array<string, string> $meta */
    $result = resourceMap([...$meta, 'clinical_resource_type' => 'provider_spotlight']);

    expect($result['data'])->toBe([])
        ->and($result['notes'])->toBe($notes);
})->with([
    'neither' => [[], ['featured_provider: no featured provider, which the blueprint requires', 'spotlight_qa: no question, and the blueprint requires at least one']],
    'a blank provider and a count of none' => [['clinical_resource_spotlight_provider' => ' ', 'clinical_resource_spotlight_qa' => '0'], ['featured_provider: no featured provider, which the blueprint requires', 'spotlight_qa: no question, and the blueprint requires at least one']],
    'a provider and no rows' => [['clinical_resource_spotlight_provider' => '4101'], ['spotlight_qa: no question, and the blueprint requires at least one']],
]);

it('reports a spotlight question count that is not digits, reading no rows (#58)', function (): void {
    // A count that casts to a number, so reading on would find the row
    $result = resourceMap(spotlightMeta([
        'clinical_resource_spotlight_qa' => '1 row',
        'clinical_resource_spotlight_qa_0_spotlight_qa_question' => 'Unread?',
    ]));

    expect($result['data'])->toBe([])
        ->and($result['unreadable'])->toBe(["clinical_resource_spotlight_qa: row count '1 row' is not digits"]);
});

it('reads exactly the spotlight question rows the count names, from a padded count (#58)', function (string $count, array $questions): void {
    $result = resourceMap(spotlightMeta([
        'clinical_resource_spotlight_qa' => $count,
        'clinical_resource_spotlight_qa_-1_spotlight_qa_question' => 'Before the first?',
        'clinical_resource_spotlight_qa_0_spotlight_qa_question' => 'First?',
        'clinical_resource_spotlight_qa_0_spotlight_qa_answer' => '<p>One.</p>',
        'clinical_resource_spotlight_qa_1_spotlight_qa_question' => 'Second?',
        'clinical_resource_spotlight_qa_1_spotlight_qa_answer' => '<p>Two.</p>',
        'clinical_resource_spotlight_qa_2_spotlight_qa_question' => 'Past the count?',
        'clinical_resource_spotlight_qa_2_spotlight_qa_answer' => '<p>Three.</p>',
    ]));
    $rows = $result['data']['spotlight_qa'] ?? [];

    expect(\is_array($rows) ? array_column($rows, 'spotlight_qa_question') : $rows)->toBe($questions);
})->with([
    'none' => ['0', []],
    'one' => ['1', ['First?']],
    'two, padded' => [' 2 ', ['First?', 'Second?']],
]);

it('reports a spotlight row with an answer and no question key, and notes one with a question and no answer key (#58)', function (): void {
    $result = resourceMap(spotlightMeta([
        'clinical_resource_spotlight_qa' => '2',
        'clinical_resource_spotlight_qa_0_spotlight_qa_answer' => '<p>Orphaned.</p>',
        'clinical_resource_spotlight_qa_1_spotlight_qa_question' => 'Unanswered?',
    ]));

    expect($result['data'])->toBe(['spotlight_qa' => [['id' => 'row-1', 'type' => 'qa', 'enabled' => true, 'spotlight_qa_question' => 'Unanswered?']]])
        ->and($result['bodies'])->toBe([])
        ->and($result['unreadable'])->toBe(['clinical_resource_spotlight_qa_0: no spotlight_qa_question, so the row and its answer are not imported'])
        ->and($result['notes'])->toBe(['clinical_resource_spotlight_qa_1: imported without spotlight_qa_answer, which the set requires']);
});

it('reports the featured images, the syndication and an unreadable image on a spotlight, which has no field for them (#58)', function (): void {
    $result = resourceMap(spotlightMeta([
        '_thumbnail_id' => '9101',
        'clinical_resource_image_square' => '9102',
        'clinical_resource_syndicated' => ' 1 ',
        'clinical_resource_spotlight_image_wide' => 'wide.jpg',
    ]));

    expect($result['images'])->toBe([])
        ->and($result['unreadable'])->toBe([
            "clinical_resource_spotlight_image_wide: 'wide.jpg' is not an attachment id",
            '_thumbnail_id: the provider_spotlight blueprint has no featured_image_16_9 field',
            'clinical_resource_image_square: the provider_spotlight blueprint has no featured_image_1_1 field',
            'clinical_resource_syndicated: the provider_spotlight blueprint has no syndication fields',
        ]);
});

it('reports nothing for a spotlight whose featured images are stored as none (#58)', function (string $none): void {
    expect(resourceMap(spotlightMeta(['_thumbnail_id' => $none, 'clinical_resource_image_square' => $none, 'clinical_resource_spotlight_image_wide' => $none]))['unreadable'])->toBe([]);
})->with(['empty' => [' '], 'zero' => ['0']]);

it('records the publish-dependency tether as the one Statamic-native field, with no WordPress source (#65)', function (): void {
    expect(ClinicalResourceFieldMapper::STATAMIC_NATIVE)->toBe(['publish_depends_on'])
        ->and(array_keys(resourceMap(spotlightMeta())['data']))->not->toContain('publish_depends_on')
        ->and(array_keys(resourceMap(['clinical_resource_type' => 'text', 'clinical_resource_title_short' => 'Short'])['data']))->not->toContain('publish_depends_on');
});

it('seeds the tether from the featured provider, beside the links it was given (#65)', function (): void {
    expect(ClinicalResourceFieldMapper::withPublishDependency([
        'featured_provider' => ['dr-smith'],
        'clinical_resources' => ['a-guide'],
    ]))->toBe([
        'featured_provider' => ['dr-smith'],
        'clinical_resources' => ['a-guide'],
        'publish_depends_on' => ['dr-smith'],
    ]);
});

it('leaves links without a featured provider unchanged, so the tether stays empty (#65)', function (array $links): void {
    /** @var array<string, list<string>> $links */
    expect(ClinicalResourceFieldMapper::withPublishDependency($links))->toBe($links);
})->with([
    'no links' => [[]],
    "an article's providers" => [['clinical_providers' => ['dr-smith'], 'clinical_locations' => ['a-clinic']]],
]);

it('names every field it can write for each blueprint, so the creator can write the empty ones (#1185)', function (string $blueprint, array $fields): void {
    expect(ClinicalResourceFieldMapper::ownedFields($blueprint))->toBe($fields);
})->with([
    'article' => ['article', ['title_short', 'syndication_query', 'syndication_url', 'excerpt', 'syndication_source', 'nci_embed', 'article', 'featured_image_16_9', 'featured_image_1_1']],
    'infographic' => ['infographic', ['title_short', 'syndication_query', 'syndication_url', 'excerpt', 'infographic_description', 'infographic_transcript', 'featured_image_16_9', 'featured_image_1_1', 'infographic']],
    'video' => ['video', ['title_short', 'syndication_query', 'syndication_url', 'excerpt', 'segments', 'intro', 'featured_image_16_9', 'featured_image_1_1']],
    'document' => ['document', ['title_short', 'syndication_query', 'syndication_url', 'documents', 'documents_description', 'featured_image_16_9', 'featured_image_1_1']],
    'provider spotlight' => ['provider_spotlight', ['spotlight_qa', 'spotlight_phone', 'spotlight_image_wide', 'publish_depends_on']],
]);

it('owns every field map() writes for a resource that fills them all (#1185)', function (string $type): void {
    $meta = [
        'clinical_resource_type' => $type,
        'clinical_resource_title_short' => 'Short',
        'clinical_resource_excerpt' => 'Excerpt',
        'clinical_resource_syndicated' => '1',
        'clinical_resource_syndication_url' => 'https://example.test/',
        'clinical_resource_nci_embed' => '<div></div>',
        'clinical_resource_video' => 'https://www.youtube.com/watch?v=abcdefghijk',
        'clinical_resource_document' => '1',
        'clinical_resource_document_0_document_title' => 'Guide',
        'clinical_resource_document_0_document_file' => '9001',
        'clinical_resource_spotlight_qa' => '1',
        'clinical_resource_spotlight_qa_0_spotlight_qa_question' => 'Why?',
        'clinical_resource_spotlight_phone' => '501-555-0100',
    ];
    $mapped = (new ClinicalResourceFieldMapper)->map($meta);
    $blueprint = $mapped['blueprint'];

    expect($blueprint)->toBeString();

    $owned = \is_string($blueprint) ? ClinicalResourceFieldMapper::ownedFields($blueprint) : [];

    // Every data key, and every body's top-level field, is one the creator writes empty when absent
    $written = [...\array_keys($mapped['data']), ...\array_map(static fn (string $field): string => \explode('.', $field)[0], \array_keys($mapped['bodies']))];

    expect(\array_values(\array_diff($written, $owned)))->toBe([])
        ->and($written)->not->toBe([]);
})->with(['text', 'infographic', 'video', 'doc', 'provider_spotlight']);
