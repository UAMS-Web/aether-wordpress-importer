<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Clinical;

use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Fields\Blueprint;
use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\Blocks\CtaParser;

/**
 * Imports the fields behind the sections a Find-a-Doc condition or treatment page prints
 * beside its text (#1427).
 *
 * Both post types hold the same values under their own prefix, `condition_` or
 * `treatment_procedure_`:
 *
 * - `{prefix}_youtube_link` becomes `video_url`.
 * - `{prefix}_podcast_name` becomes `podcast_topic_name_uams_health_talk`.
 * - `{prefix}_clinical_trials` switched on becomes `clinical_trials`.
 * - `medline_code_type` and `medline_code_id`, which carry no prefix, keep their names.
 *   WordPress prints the MedlinePlus text only for both together, so neither is written
 *   without the other, and the type `none` writes neither.
 * - Each `{prefix}_cta` row becomes a bar of `cta`.
 *
 * The fields come from `aether-clinical`. One the site's blueprint does not have yet is
 * not written, and a value for it is reported.
 */
final readonly class PageSectionImporter
{
    /**
     * The most CTA bars the `cta` field holds.
     */
    public const int CTA_LIMIT = 2;

    /**
     * The MedlinePlus code types WordPress offers; it spells LOINC this way.
     *
     * @var list<string>
     */
    public const array MEDLINE_TYPES = ['icd', 'ndc', 'lonic'];

    /**
     * Every entry field the import can write.
     *
     * @var list<string>
     */
    public const array FIELDS = [
        'video_url',
        'podcast_topic_name_uams_health_talk',
        'clinical_trials',
        'medline_code_type',
        'medline_code_id',
        'cta',
    ];

    /**
     * Create the importer.
     *
     * @param  CtaParser  $ctaParser  Builds each CTA bar
     */
    public function __construct(
        private CtaParser $ctaParser = new CtaParser
    ) {}

    /**
     * Import the fields of one post.
     *
     * Call it once the entry's text is converted: the conversion sets the entry a bar's
     * link resolves against.
     *
     * @param  array<string, string>  $meta  The post's postmeta, one value per key
     * @param  string  $prefix  The prefix of its keys, without the underscore
     * @param  string  $collectionHandle  The collection handle
     * @param  string  $blueprintHandle  The entry blueprint's handle
     * @param  string  $site  The Statamic site handle
     * @param  AssetImporter  $assetImporter  Imports a bar's files
     * @param  OutputInterface  $output  Console output
     * @return array{data: array<string, mixed>, unreadable: list<string>, notes: list<string>} Each field the blueprint has, null without a value; a description of each value left out, and of each value to check
     */
    public function import(
        array $meta,
        string $prefix,
        string $collectionHandle,
        string $blueprintHandle,
        string $site,
        AssetImporter $assetImporter,
        OutputInterface $output
    ): array {
        $mapped = $this->map($meta, $prefix);
        $values = $mapped['values'];
        $unreadable = $mapped['unreadable'];
        $notes = [];

        // Build each bar the way the CTA block does, as a row of the `cta` replicator
        $bars = CtaBarRows::read($meta, "{$prefix}_cta");
        $unreadable = [...$unreadable, ...$bars['unreadable']];

        if ($bars['rows'] !== []) {
            $values['cta'] = array_map(
                fn (array $row): array => [...($this->ctaParser->parseModule($row, $site, $assetImporter, $output) ?? []), 'type' => 'new_set'],
                $bars['rows']
            );

            if (\count($bars['rows']) > self::CTA_LIMIT) {
                $notes[] = 'cta: '.\count($bars['rows']).' CTA bars, more than the field allows ('.self::CTA_LIMIT.')';
            }
        }

        // Write each field the site has, null without a value, so an overwrite clears one
        // WordPress emptied
        $blueprint = CollectionFacade::find($collectionHandle)?->entryBlueprint($blueprintHandle);
        $data = [];

        foreach (self::FIELDS as $field) {
            if ($blueprint instanceof Blueprint && $blueprint->hasField($field) === true) {
                $data[$field] = $values[$field] ?? null;
            } elseif (isset($values[$field])) {
                $unreadable[] = "{$field}: the {$blueprintHandle} blueprint has no such field";
            }
        }

        return ['data' => $data, 'unreadable' => $unreadable, 'notes' => $notes];
    }

    /**
     * Map the plain values.
     *
     * @param  array<string, string>  $meta  The post's postmeta, one value per key
     * @param  string  $prefix  The prefix of its keys, without the underscore
     * @return array{values: array<string, mixed>, unreadable: list<string>} Each field with a value, and a description of each value left out
     */
    private function map(
        array $meta,
        string $prefix
    ): array {
        $value = static fn (string $key): string => trim($meta[$key] ?? '');
        $values = [];
        $unreadable = [];

        // The video's address
        $video = $value("{$prefix}_youtube_link");

        if (filter_var($video, FILTER_VALIDATE_URL) !== false) {
            $values['video_url'] = $video;
        } elseif ($video !== '') {
            $unreadable[] = "{$prefix}_youtube_link: '{$video}' is not a URL";
        }

        // The podcast topic, as written
        $podcast = $value("{$prefix}_podcast_name");

        if ($podcast !== '') {
            $values['podcast_topic_name_uams_health_talk'] = $podcast;
        }

        // The clinical trials switch, written only where it is on
        $trials = $value("{$prefix}_clinical_trials");

        if ($trials === '1') {
            $values['clinical_trials'] = true;
        } elseif ($trials !== '' && $trials !== '0') {
            $unreadable[] = "{$prefix}_clinical_trials: '{$trials}' is not 0 or 1";
        }

        // The MedlinePlus code, with its type
        $type = $value('medline_code_type');
        $code = $value('medline_code_id');

        if (array_intersect([$type], self::MEDLINE_TYPES) !== []) {
            if ($code !== '') {
                $values['medline_code_type'] = $type;
                $values['medline_code_id'] = $code;
            }
        } elseif ($type !== '' && $type !== 'none') {
            $unreadable[] = "medline_code_type: '{$type}' is not one of ".implode(', ', self::MEDLINE_TYPES);
        }

        return ['values' => $values, 'unreadable' => $unreadable];
    }
}
