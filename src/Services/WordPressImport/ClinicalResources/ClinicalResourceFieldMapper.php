<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\ClinicalResources;

/**
 * Maps a WordPress Find-a-Doc clinical resource's values onto the `clinical_resources` blueprints (wordpress-importer#5).
 *
 * The field map is the one recorded on #5 from the blueprint normalization
 * (`UAMS-Web/uams-statamic-archive#799`). The collection has one blueprint per resource
 * type and no stored type field, so `clinical_resource_type` chooses the blueprint:
 * `text` is `article`, `doc` is `document`, and `infographic` and `video` keep their
 * names. A resource of any other type, `provider_spotlight` included, has no field map
 * and is not imported.
 *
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
 *
 * Not written yet, and reported when present so nothing goes missing unnoticed: the
 * video URL and transcript (the `segments` replicator), the infographic image and the
 * document files. The featured images, the six relationships and the digital source
 * type are later slices of #5. A value the field does not accept is left out and
 * reported; a value imported as written but worth an editor's check is noted. An empty
 * value is not written.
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
    ];

    /**
     * The longest excerpt the `excerpt` field accepts.
     */
    public const int EXCERPT_LIMIT = 160;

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
     * Each value not written yet, by blueprint: the WordPress key and what it holds.
     *
     * @var array<string, array<string, string>>
     */
    private const array NOT_YET = [
        'infographic' => ['clinical_resource_infographic' => 'the infographic image'],
        'video' => [
            'clinical_resource_video' => 'the video URL',
            'clinical_resource_video_transcript' => 'the video transcript',
        ],
        'document' => ['clinical_resource_document' => 'the document files'],
    ];

    /**
     * Map a clinical resource's values.
     *
     * @param  array<string, string>  $meta  The resource's postmeta, one value per key
     * @param  string  $excerpt  The post excerpt
     * @return array{blueprint: ?string, data: array<string, mixed>, bodies: array<string, string>, unreadable: list<string>, notes: list<string>} The blueprint (null when the resource is not imported), the entry data, the HTML for each rich-text field, a description of each value left out, and of each value to check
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

            return ['blueprint' => null, 'data' => [], 'bodies' => [], 'unreadable' => [$reason], 'notes' => []];
        }

        $data = [];
        $unreadable = [];
        $notes = [];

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

        // The values this version does not write yet
        foreach (self::NOT_YET[$blueprint] ?? [] as $key => $holds) {
            $value = trim($meta[$key] ?? '');

            if ($value !== '' && $value !== '0') {
                $unreadable[] = "{$key}: no importer for {$holds} yet";
            }
        }

        return ['blueprint' => $blueprint, 'data' => $data, 'bodies' => $bodies, 'unreadable' => $unreadable, 'notes' => $notes];
    }
}
