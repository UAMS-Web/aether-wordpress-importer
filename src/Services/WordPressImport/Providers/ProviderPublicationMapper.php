<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers;

use Closure;
use Illuminate\Support\Str;

/**
 * Maps a Find-a-Doc provider's PubMed values onto the `person` blueprint
 * (wordpress-importer#8).
 *
 * - `physician_pubmed_author_id` becomes `pubmed_author_id`, lowercased as the field
 *   stores it, when it is the name the host's `pubmed_author_id` rule accepts. A PubMed
 *   search URL or a number is not, and is reported.
 * - `physician_author_number` becomes `research_publication_display_count` when it is
 *   one of the field's options.
 * - `physician_select_publications` rows become `research_publication_select` rows,
 *   each a PMID the host's `pmid` rule accepts. The PubMed information is computed by
 *   the host and not read.
 *
 * Every field after the author id is shown only when there is one, as it was in
 * WordPress, so without an author id the count and the selections are not imported;
 * the selections are reported.
 */
final class ProviderPublicationMapper
{
    /**
     * The host's `pubmed_author_id` rule: a name, optionally inverted with a comma.
     */
    public const string AUTHOR_PATTERN = "/^[-A-Za-z']+( [-A-Za-z']+)*,? [-A-Za-z']+( [-A-Za-z']+)*$/D";

    /**
     * The host's `pmid` rule.
     */
    public const string PMID_PATTERN = '/^[1-9]\d{0,7}$/D';

    /**
     * The `research_publication_display_count` options.
     *
     * @var list<int>
     */
    public const array DISPLAY_COUNTS = [1, 3, 5, 9];

    /**
     * Makes each row's id.
     *
     * @var Closure(): string
     */
    private readonly Closure $rowId;

    /**
     * Create the mapper.
     *
     * @param  (Closure(): string)|null  $rowId  Makes each row's id; a random 8-character id when null
     */
    public function __construct(?Closure $rowId = null)
    {
        $this->rowId = $rowId ?? static fn (): string => Str::random(8);
    }

    /**
     * Map a provider's PubMed values.
     *
     * @param  array<string, string>  $meta  The provider's postmeta, one value per key
     * @return array{data: array<string, mixed>, unreadable: list<string>} The fields, and each value left out
     */
    public function map(array $meta): array
    {
        $data = [];
        $unreadable = [];
        $author = trim(html_entity_decode($meta['physician_pubmed_author_id'] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $indexes = ProviderRepeaterRows::indexes($meta, 'physician_select_publications', $unreadable);
        $rows = \count($indexes);

        // The author id, which every other PubMed field depends on
        if ($author !== '' && preg_match(self::AUTHOR_PATTERN, $author) !== 1) {
            $unreadable[] = "physician_pubmed_author_id: '{$author}' is not a PubMed author name";
            $author = '';
        }

        if ($author === '') {
            if ($rows > 0) {
                $unreadable[] = "physician_select_publications: {$rows} selected ".($rows === 1 ? 'publication' : 'publications').', shown only with a PubMed author name';
            }

            return ['data' => $data, 'unreadable' => $unreadable];
        }

        $data['pubmed_author_id'] = mb_strtolower($author);

        // The number of latest articles to show
        $display = trim($meta['physician_author_number'] ?? '');

        // Both sides are integers, so a loose comparison finds the same counts
        // @pest-mutate-ignore: TrueToFalse
        $listed = \in_array((int) $display, self::DISPLAY_COUNTS, true);

        if (ctype_digit($display) && $listed) {
            $data['research_publication_display_count'] = (int) $display;
        } elseif ($display !== '') {
            $unreadable[] = "physician_author_number: '{$display}' is not 1, 3, 5 or 9";
        }

        // The selected publications
        $selected = [];

        foreach ($indexes as $index) {
            $pmid = trim($meta["physician_select_publications_{$index}_pubmed_id_pmid"] ?? '');

            if (preg_match(self::PMID_PATTERN, $pmid) === 1) {
                $selected[] = ['id' => ($this->rowId)(), 'type' => 'new_set', 'enabled' => true, 'pmid' => $pmid];
            } elseif ($pmid !== '') {
                $unreadable[] = "physician_select_publications: row {$index} has '{$pmid}', which is not a PMID";
            }
        }

        if ($selected !== []) {
            $data['research_publication_select'] = $selected;
        }

        return ['data' => $data, 'unreadable' => $unreadable];
    }
}
