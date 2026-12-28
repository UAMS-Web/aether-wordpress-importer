<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\ClinicalResources;

use Closure;
use Illuminate\Support\Str;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\Utilities\VideoSetType;

/**
 * Maps a WordPress Find-a-Doc clinical resource's values onto the `clinical_resources` blueprints (wordpress-importer#5).
 *
 * The field map is the one recorded on #5 from the blueprint normalization
 * (`UAMS-Web/uams-statamic-archive#799`). The collection has one blueprint per resource
 * type and no stored type field, so `clinical_resource_type` chooses the blueprint:
 * `text` is `article`, `doc` is `document`, and `infographic`, `video` and
 * `provider_spotlight` keep their names. A resource of any other type has no field map
 * and is not imported.
 *
 * On every blueprint but `provider_spotlight`, which the second list below covers:
 *
 * - `clinical_resource_title_short` becomes `title_short` on every blueprint, as written;
 *   one longer than the field's 43 characters is noted.
 * - `clinical_resource_excerpt` becomes `excerpt`, or the post excerpt when it is blank,
 *   on every blueprint but `document`, which has no excerpt field.
 * - `clinical_resource_syndicated` `0` or `1` becomes `syndication_query`, and
 *   `clinical_resource_syndication_url` becomes `syndication_url`, on every blueprint.
 * - On `article`, a syndicated resource's `syndication_source` is `nci` when
 *   `clinical_resource_text_nci_query` is `1` and `other` otherwise, and
 *   `clinical_resource_nci_embed` is kept verbatim in `nci_embed`.
 * - Each rich-text value is returned as HTML for the creator to convert to Bard:
 *   `clinical_resource_text` to `article`, the infographic description and transcript
 *   to `infographic_description` and `infographic_transcript`, the video description to
 *   `intro`, and the document description to `documents_description`.
 * - A video's `clinical_resource_video` becomes the one row the `segments` replicator
 *   holds, on the `youtube`, `vimeo` or `box` set `VideoSetType` routes the URL to,
 *   with the URL in the form that set accepts and the field's default `16by9` aspect
 *   ratio. Its `clinical_resource_video_transcript` is returned for the creator to
 *   convert as `segments.0.transcript`. A URL no set accepts is left out and reported,
 *   with the transcript it would have held; the segment's required values WordPress
 *   has no source for are noted.
 *
 * - `_thumbnail_id` and `clinical_resource_image_square` are returned as attachment ids
 *   for the creator to import into `featured_image_16_9` and `featured_image_1_1`, on
 *   every blueprint, and an infographic's `clinical_resource_infographic` into
 *   `infographic`. An id that is not digits is left out and reported.
 * - Each `clinical_resource_document` row on a document becomes a `pdf` row of the
 *   `documents` replicator, with `document_title` as its title, and its
 *   `document_file` attachment id returned for the creator to import into `file`. A
 *   row without a file is left out and reported, as the set requires one; a row without
 *   a title is kept and noted.
 *
 * A Provider Spotlight (#58) maps only the values an editor enters on its own blueprint,
 * as the site derives the rest from the featured provider:
 *
 * - `clinical_resource_spotlight_qa` becomes the `spotlight_qa` replicator, a `qa` row
 *   for each row with a question, in order: the question as `spotlight_qa_question` and
 *   the answer returned as HTML for the creator to convert as
 *   `spotlight_qa.<n>.spotlight_qa_answer`. A row with an answer and no question is left
 *   out and reported; a row with neither is skipped.
 * - `clinical_resource_spotlight_phone` becomes `spotlight_phone`, as written.
 * - `clinical_resource_spotlight_image_wide` is returned as an attachment id for the
 *   creator to import into `spotlight_image_wide`.
 * - The short title, the excerpt and the providers and ontology links are not mapped:
 *   the blueprint hides those fields and the site derives them from the featured
 *   provider. The featured provider itself is a link the creator resolves.
 * - The featured images and the syndication fields have no field on the blueprint, so
 *   a stored value is reported rather than written.
 *
 * The digital source type is not imported: WordPress never released its field (#775).
 *
 * `publish_depends_on`, the publish-dependency tether every blueprint carries
 * (`UAMS-Web/uams-statamic-archive#1593`), is Statamic-native: WordPress has no source
 * for it, so no WordPress value maps to it (#65). A Provider Spotlight is the one
 * exception, and only through `withPublishDependency()`: the tether is seeded with
 * the spotlight's featured provider, the provider the spotlight exists for.
 * A value the field does not accept is left out and reported; a value imported as
 * written but worth an editor's check is noted. An empty value is not written.
 */
final class ClinicalResourceFieldMapper
{
    /**
     * Each WordPress resource type, by the blueprint it becomes.
     *
     * @var array<string, string>
     */
    public const array BLUEPRINTS = [
        'text' => 'article',
        'infographic' => 'infographic',
        'video' => 'video',
        'doc' => 'document',
        'provider_spotlight' => self::SPOTLIGHT,
    ];

    /**
     * The Provider Spotlight blueprint (#58).
     */
    public const string SPOTLIGHT = 'provider_spotlight';

    /**
     * The WordPress key of a Provider Spotlight's question-and-answer repeater.
     */
    private const string SPOTLIGHT_QA = 'clinical_resource_spotlight_qa';

    /**
     * The WordPress key of a Provider Spotlight's featured provider.
     */
    public const string SPOTLIGHT_PROVIDER = 'clinical_resource_spotlight_provider';

    /**
     * The field a Provider Spotlight's featured provider is written to.
     */
    public const string FEATURED_PROVIDER = 'featured_provider';

    /**
     * The publish-dependency tether every blueprint carries (`UAMS-Web/uams-statamic-archive#1593`):
     * the `people` entries whose unpublishing suppresses the resource on the site.
     */
    public const string PUBLISH_DEPENDENCY = 'publish_depends_on';

    /**
     * The fields every blueprint carries that WordPress has no source for, left unmapped
     * on purpose rather than missed (#65). A Provider Spotlight's tether is seeded from
     * its featured provider by `withPublishDependency()`, not from a WordPress value.
     *
     * @var list<string>
     */
    public const array STATAMIC_NATIVE = [self::PUBLISH_DEPENDENCY];

    /**
     * The longest excerpt the `excerpt` field accepts.
     */
    public const int EXCERPT_LIMIT = 160;

    /**
     * The longest short title the `title_short` field accepts.
     */
    public const int TITLE_SHORT_LIMIT = 43;

    /**
     * The aspect ratio a video segment is written with: the field's default, which
     * WordPress has no value for.
     */
    public const string VIDEO_ASPECT_RATIO = '16by9';

    /**
     * The values a video segment requires that WordPress has no source for.
     *
     * @var list<string>
     */
    public const array VIDEO_SEGMENT_UNSOURCED = ['title', 'about', 'language', 'geographic_location', 'geographic_location_content'];

    /**
     * Each rich-text value, by blueprint: the WordPress key and the Statamic field.
     *
     * @var array<string, array<string, string>>
     */
    private const array BODIES = [
        'article' => ['clinical_resource_text' => 'article'],
        'infographic' => [
            'clinical_resource_infographic_descr' => 'infographic_description',
            'clinical_resource_infographic_transcript' => 'infographic_transcript',
        ],
        'video' => ['clinical_resource_video_descr' => 'intro'],
        'document' => ['clinical_resource_document_descr' => 'documents_description'],
    ];

    /**
     * Each image field every blueprint carries: the WordPress key and the Statamic field.
     *
     * @var array<string, string>
     */
    public const array IMAGES = [
        '_thumbnail_id' => 'featured_image_16_9',
        'clinical_resource_image_square' => 'featured_image_1_1',
    ];

    /**
     * Each image field only one blueprint carries, by blueprint.
     *
     * @var array<string, array<string, string>>
     */
    public const array BLUEPRINT_IMAGES = [
        'infographic' => ['clinical_resource_infographic' => 'infographic'],
    ];

    /**
     * Makes each row's id.
     *
     * @var Closure(): string
     */
    private readonly Closure $rowId;

    /**
     * Seed a Provider Spotlight's publish-dependency tether from its featured provider (#65).
     *
     * A spotlight exists for its featured provider, so the tether names the same `people`
     * entries and the site suppresses the spotlight when that provider goes dark. Links
     * without a featured provider are returned unchanged, so a spotlight whose provider
     * did not resolve keeps an empty tether, and every other resource type is untouched.
     *
     * @param  array<string, list<string>>  $links  The resolved links, by entry field
     * @return array<string, list<string>> The links, with the tether beside a featured provider
     */
    public static function withPublishDependency(array $links): array
    {
        if (! isset($links[self::FEATURED_PROVIDER])) {
            return $links;
        }

        return [...$links, self::PUBLISH_DEPENDENCY => $links[self::FEATURED_PROVIDER]];
    }

    /**
     * The entry fields this mapper can write for a blueprint (#1185).
     *
     * An overwriting import keeps every stored field it does not write (#1176), so the
     * creator writes each of these on every import, `null` where `map()` produced no
     * value, and a field WordPress emptied is cleared rather than kept. A rich-text value
     * inside a replicator row counts as its row's field. The links the creator resolves
     * are not listed here; the creator names those itself.
     *
     * @param  string  $blueprint  A blueprint from `BLUEPRINTS`
     * @return list<string> The top-level entry fields, in a fixed order
     */
    public static function ownedFields(
        string $blueprint
    ): array {
        // A Provider Spotlight carries its own fields, and the tether seeded from its provider
        if ($blueprint === self::SPOTLIGHT) {
            return ['spotlight_qa', 'spotlight_phone', 'spotlight_image_wide', self::PUBLISH_DEPENDENCY];
        }

        // The values every other blueprint reads, the excerpt apart from a document's
        $fields = ['title_short', 'syndication_query', 'syndication_url'];

        if ($blueprint !== 'document') {
            $fields[] = 'excerpt';
        }

        // The values only one blueprint carries
        $fields = [...$fields, ...match ($blueprint) {
            'article' => ['syndication_source', 'nci_embed'],
            'video' => ['segments'],
            'document' => ['documents'],
            default => [],
        }];

        // The rich-text fields, a dotted path counting as its row's field
        foreach (self::BODIES[$blueprint] ?? [] as $field) {
            $fields[] = explode('.', $field)[0];
        }

        // The image fields, appended one at a time so their WordPress keys are dropped
        foreach ([...self::IMAGES, ...self::BLUEPRINT_IMAGES[$blueprint] ?? []] as $field) {
            $fields[] = $field;
        }

        return $fields;
    }

    /**
     * Create the mapper.
     *
     * @param  ?Closure  $rowId  Makes each row's id; a random 8-character id when null
     */
    public function __construct(
        ?Closure $rowId = null
    ) {
        $this->rowId = $rowId ?? static fn (): string => Str::random(8);
    }

    /**
     * Map a clinical resource's values.
     *
     * @param  array<string, string>  $meta  The resource's postmeta, one value per key
     * @param  string  $excerpt  The post excerpt
     * @return array{blueprint: ?string, data: array<string, mixed>, bodies: array<string, string>, images: array<string, string>, documents: list<array{key: string, attachment: string, row: array<string, mixed>}>, unreadable: list<string>, notes: list<string>} The blueprint (null when the resource is not imported), the entry data, the HTML for each rich-text field (by its handle, or its dotted path inside a replicator row), each image field's attachment id, each document row with its file's attachment id, a description of each value left out, and of each value to check
     */
    public function map(
        array $meta,
        string $excerpt = ''
    ): array {
        // Choose the blueprint from the resource type
        $type = trim($meta['clinical_resource_type'] ?? '');
        $blueprint = self::BLUEPRINTS[$type] ?? null;

        if ($blueprint === null) {
            $reason = $type === ''
                ? 'clinical_resource_type is empty, so no blueprint applies'
                : "clinical_resource_type: '{$type}' has no field map, so no blueprint applies";

            return ['blueprint' => null, 'data' => [], 'bodies' => [], 'images' => [], 'documents' => [], 'unreadable' => [$reason], 'notes' => []];
        }

        // A Provider Spotlight carries its own fields
        if ($blueprint === self::SPOTLIGHT) {
            return $this->spotlight($meta);
        }

        $data = [];
        $unreadable = [];
        $notes = [];

        // The short title, as written
        $titleShort = trim($meta['clinical_resource_title_short'] ?? '');

        if ($titleShort !== '') {
            $data['title_short'] = $titleShort;

            if (mb_strlen($titleShort) > self::TITLE_SHORT_LIMIT) {
                $notes[] = 'title_short: longer than '.self::TITLE_SHORT_LIMIT.' characters ('.mb_strlen($titleShort).')';
            }
        }

        // The excerpt, or the post excerpt when it is blank
        $description = trim($meta['clinical_resource_excerpt'] ?? '');
        $description = $description !== '' ? $description : trim(strip_tags($excerpt));

        if ($description !== '' && $blueprint === 'document') {
            $unreadable[] = 'excerpt: the document blueprint has no excerpt field';
        } elseif ($description !== '') {
            $data['excerpt'] = $description;

            if (mb_strlen($description) > self::EXCERPT_LIMIT) {
                $notes[] = 'excerpt: longer than '.self::EXCERPT_LIMIT.' characters ('.mb_strlen($description).')';
            }
        }

        // The syndication switch: WordPress keeps 0 for no and 1 for yes
        $syndicated = trim($meta['clinical_resource_syndicated'] ?? '');

        if ($syndicated === '0' || $syndicated === '1') {
            $data['syndication_query'] = $syndicated === '1';
        } elseif ($syndicated !== '') {
            $unreadable[] = "clinical_resource_syndicated: '{$syndicated}' is not 0 or 1";
        }

        // The syndication URL, as written
        $url = trim($meta['clinical_resource_syndication_url'] ?? '');

        if ($url !== '') {
            $data['syndication_url'] = $url;
        }

        // An article's syndication source and NCI embed
        if ($blueprint === 'article') {
            if ($syndicated === '1') {
                // An absent switch reads as blank, and any default other than '1' gives
                // 'other' alike
                // @pest-mutate-ignore: EmptyStringToNotEmpty
                $data['syndication_source'] = trim($meta['clinical_resource_text_nci_query'] ?? '') === '1' ? 'nci' : 'other';
            }

            // The embed is HTML from cancer.gov, kept byte for byte for the code field
            $embed = $meta['clinical_resource_nci_embed'] ?? '';

            if (trim($embed) !== '') {
                $data['nci_embed'] = $embed;
            }
        }

        // The rich-text values, for the creator to convert
        $bodies = [];

        foreach (self::BODIES[$blueprint] as $key => $field) {
            $html = $meta[$key] ?? '';

            if (trim($html) !== '') {
                $bodies[$field] = $html;
            }
        }

        // A video's one segment, and the transcript it holds
        if ($blueprint === 'video') {
            $segment = $this->videoSegment($meta, $unreadable, $notes);
            $transcript = $meta['clinical_resource_video_transcript'] ?? '';

            if ($segment !== null) {
                $data['segments'] = [$segment];
            }

            if ($segment !== null && trim($transcript) !== '') {
                $bodies['segments.0.transcript'] = $transcript;
            } elseif (trim($transcript) !== '') {
                $unreadable[] = 'clinical_resource_video_transcript: no video segment holds it, as the video URL is missing or no set accepts it';
            }
        }

        // The images, for the creator to import
        $images = [];

        foreach ([...self::IMAGES, ...(self::BLUEPRINT_IMAGES[$blueprint] ?? [])] as $key => $field) {
            $id = self::attachmentId($meta, $key, $unreadable);

            if ($id !== null) {
                $images[$field] = $id;
            }
        }

        // A document's rows, each file for the creator to import
        $documents = $blueprint === 'document' ? $this->documents($meta, $unreadable, $notes) : [];

        return ['blueprint' => $blueprint, 'data' => $data, 'bodies' => $bodies, 'images' => $images, 'documents' => $documents, 'unreadable' => $unreadable, 'notes' => $notes];
    }

    /**
     * Map a Provider Spotlight's values (#58).
     *
     * @param  array<string, string>  $meta  The resource's postmeta, one value per key
     * @return array{blueprint: string, data: array<string, mixed>, bodies: array<string, string>, images: array<string, string>, documents: list<array{key: string, attachment: string, row: array<string, mixed>}>, unreadable: list<string>, notes: list<string>} The same shape `map()` returns
     */
    private function spotlight(
        array $meta
    ): array {
        $data = [];
        $bodies = [];
        $unreadable = [];
        $notes = [];

        // The featured provider is resolved by the creator, and the blueprint requires one
        if (trim($meta[self::SPOTLIGHT_PROVIDER] ?? '') === '') {
            $notes[] = 'featured_provider: no featured provider, which the blueprint requires';
        }

        // The question-and-answer rows, each answer for the creator to convert
        foreach ($this->spotlightRows($meta, $unreadable, $notes) as $index => ['row' => $row, 'answer' => $answer]) {
            $data['spotlight_qa'][] = $row;

            if ($answer !== '') {
                $bodies["spotlight_qa.{$index}.spotlight_qa_answer"] = $answer;
            }
        }

        if (! isset($data['spotlight_qa'])) {
            $notes[] = 'spotlight_qa: no question, and the blueprint requires at least one';
        }

        // The appointment phone, as written
        $phone = trim($meta['clinical_resource_spotlight_phone'] ?? '');

        if ($phone !== '') {
            $data['spotlight_phone'] = $phone;
        }

        // The wide image override, for the creator to import
        $images = [];
        $image = self::attachmentId($meta, 'clinical_resource_spotlight_image_wide', $unreadable);

        if ($image !== null) {
            $images['spotlight_image_wide'] = $image;
        }

        // The images and the syndication the blueprint has no field for
        foreach (self::IMAGES as $key => $field) {
            $id = trim($meta[$key] ?? '');

            if ($id !== '' && $id !== '0') {
                $unreadable[] = "{$key}: the provider_spotlight blueprint has no {$field} field";
            }
        }

        if (isset($meta['clinical_resource_syndicated']) && trim($meta['clinical_resource_syndicated']) === '1') {
            $unreadable[] = 'clinical_resource_syndicated: the provider_spotlight blueprint has no syndication fields';
        }

        return ['blueprint' => self::SPOTLIGHT, 'data' => $data, 'bodies' => $bodies, 'images' => $images, 'documents' => [], 'unreadable' => $unreadable, 'notes' => $notes];
    }

    /**
     * Build a Provider Spotlight's `spotlight_qa` rows from its repeater.
     *
     * @param  array<string, string>  $meta  The resource's postmeta, one value per key
     * @param  list<string>  $unreadable  Each value left out, appended to
     * @param  list<string>  $notes  Each value to check, appended to
     * @return list<array{row: array<string, mixed>, answer: string}> Each row, with its answer's HTML
     */
    private function spotlightRows(
        array $meta,
        array &$unreadable,
        array &$notes
    ): array {
        $count = trim($meta[self::SPOTLIGHT_QA] ?? '');

        // A blank count reads no rows; any other count that is not digits is reported, as its rows go unread
        if (! ctype_digit($count)) {
            if ($count !== '') {
                $unreadable[] = self::SPOTLIGHT_QA.": row count '{$count}' is not digits";
            }

            return [];
        }

        $rows = [];

        // A string of digits compares as the number it holds
        // @pest-mutate-ignore: RemoveIntegerCast
        $total = (int) $count;

        // A hand-written loop bound could only be mutated into an endless loop
        foreach ($total > 0 ? range(0, $total - 1) : [] as $index) {
            $key = self::SPOTLIGHT_QA."_{$index}";
            $question = trim($meta["{$key}_spotlight_qa_question"] ?? '');
            $answer = $meta["{$key}_spotlight_qa_answer"] ?? '';
            $hasAnswer = trim($answer) !== '';

            // A row with no question is skipped, and reported when it holds an answer
            if ($question === '') {
                if ($hasAnswer) {
                    $unreadable[] = "{$key}: no spotlight_qa_question, so the row and its answer are not imported";
                }

                continue;
            }

            if (! $hasAnswer) {
                $notes[] = "{$key}: imported without spotlight_qa_answer, which the set requires";
            }

            $rows[] = [
                'row' => [
                    'id' => ($this->rowId)(),
                    'type' => 'qa',
                    'enabled' => true,
                    'spotlight_qa_question' => $question,
                ],
                'answer' => $hasAnswer ? $answer : '',
            ];
        }

        return $rows;
    }

    /**
     * Build a document's `documents` rows from its `clinical_resource_document` repeater.
     *
     * @param  array<string, string>  $meta  The resource's postmeta, one value per key
     * @param  list<string>  $unreadable  Each value left out, appended to
     * @param  list<string>  $notes  Each value to check, appended to
     * @return list<array{key: string, attachment: string, row: array<string, mixed>}> Each row, with its file's attachment id and the meta key it came from
     */
    private function documents(
        array $meta,
        array &$unreadable,
        array &$notes
    ): array {
        $count = trim($meta['clinical_resource_document'] ?? '');

        // A blank count reads no rows; any other count that is not digits is reported, as its rows go unread
        if (! ctype_digit($count)) {
            if ($count !== '') {
                $unreadable[] = "clinical_resource_document: row count '{$count}' is not digits";
            }

            return [];
        }

        $documents = [];

        // A string of digits compares as the number it holds
        // @pest-mutate-ignore: RemoveIntegerCast
        $total = (int) $count;

        // A hand-written loop bound could only be mutated into an endless loop
        foreach ($total > 0 ? range(0, $total - 1) : [] as $index) {
            $key = "clinical_resource_document_{$index}";
            $title = trim($meta["{$key}_document_title"] ?? '');
            $file = trim($meta["{$key}_document_file"] ?? '');

            // A row with no value adds nothing
            if ($title === '' && ($file === '' || $file === '0')) {
                continue;
            }

            // The set requires a file, so a row without a readable one is left out
            if ($file === '' || $file === '0') {
                $unreadable[] = "{$key}: no document_file, which the set requires, so the row is not imported";

                continue;
            }

            if (! ctype_digit($file)) {
                $unreadable[] = "{$key}_document_file: '{$file}' is not an attachment id, so the row is not imported";

                continue;
            }

            if ($title === '') {
                $notes[] = "{$key}: imported without document_title, which the set requires";
            }

            $documents[] = [
                'key' => $key,
                'attachment' => $file,
                'row' => [
                    'id' => ($this->rowId)(),
                    'type' => 'pdf',
                    'enabled' => true,
                    ...($title !== '' ? ['title' => $title] : []),
                ],
            ];
        }

        return $documents;
    }

    /**
     * Read an attachment id, reporting one that is not digits.
     *
     * @param  array<string, string>  $meta  The resource's postmeta, one value per key
     * @param  string  $key  The WordPress key
     * @param  list<string>  $unreadable  Each value left out, appended to
     * @return ?string The id, or null when none is stored or it is not digits
     */
    private static function attachmentId(
        array $meta,
        string $key,
        array &$unreadable
    ): ?string {
        $id = trim($meta[$key] ?? '');

        // No attachment is stored as empty or 0
        if ($id === '' || $id === '0') {
            return null;
        }

        if (! ctype_digit($id)) {
            $unreadable[] = "{$key}: '{$id}' is not an attachment id";

            return null;
        }

        return $id;
    }

    /**
     * Build a video's segment row from its URL.
     *
     * @param  array<string, string>  $meta  The resource's postmeta, one value per key
     * @param  list<string>  $unreadable  Each value left out, appended to
     * @param  list<string>  $notes  Each value to check, appended to
     * @return array<string, mixed>|null The row, or null when there is no usable URL
     */
    private function videoSegment(
        array $meta,
        array &$unreadable,
        array &$notes
    ): ?array {
        $url = trim($meta['clinical_resource_video'] ?? '');

        // No URL, no segment
        if ($url === '') {
            return null;
        }

        // Route the URL to its set, in the form that set accepts
        $video = VideoSetType::resolve($url);

        if ($video === null) {
            $unreadable[] = "clinical_resource_video: '{$url}' is not a YouTube, Vimeo or Box video URL a segment accepts";

            return null;
        }

        // The required values WordPress has no source for, and the transcript when it is blank
        $missing = self::VIDEO_SEGMENT_UNSOURCED;

        if (trim($meta['clinical_resource_video_transcript'] ?? '') === '') {
            $missing[] = 'transcript';
        }

        $notes[] = 'segments: the video segment is imported without '.implode(', ', $missing).', which the set requires';

        return [
            'id' => ($this->rowId)(),
            'type' => $video['type'],
            'enabled' => true,
            'url' => $video['url'],
            'aspect_ratio' => self::VIDEO_ASPECT_RATIO,
        ];
    }
}
