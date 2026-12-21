<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers;

use Closure;
use Illuminate\Support\Str;

/**
 * Maps a Find-a-Doc provider's repeaters and Google Business Profile values onto the
 * `person` blueprint (wordpress-importer#8).
 *
 * ACF stores a repeater as a row count under its own key and each value under
 * `<repeater>_<row>_<field>`. The schema repeaters are clones with `prefix_name` off, so
 * they are stored under the schema group's keys rather than the `physician_*` names:
 *
 * - `physician_awards` rows become `award` sets in `awards`: the title, the year as a
 *   partial date (`YYYY`, or `YYYY-MM` for a month and year), and the information as notes.
 *   A year range takes its last year; a year that is blank or not a date leaves the award
 *   undated. Either is noted for an editor's check, because the date is required.
 * - An endowed or named chair `ProviderTitleMapper` found in an academic admin title becomes
 *   an undated `award` set too, noted the same way, unless an award already carries that
 *   title (#1088).
 * - `schema_alternatename` rows become `free_text` sets in `alternate_name`.
 * - `schema_sameas` rows become `same_as` rows, with HTML entities decoded.
 * - `physician_schema_gmb_query` and `physician_gmb_exclude` become
 *   `google_business_profile_clinical_query` and `..._exclude_query`, and
 *   `schema_google_cid_multiple` rows become `google_business_profile_clinical_cid` rows
 *   when they are 14 to 20 digits, as the field validates.
 *
 * A value a field would refuse is reported, and an empty row is not written.
 */
final class ProviderRepeaterMapper
{
    /**
     * The month names an award year may open with, by month number.
     *
     * @var array<int, string>
     */
    private const array MONTHS = [1 => 'january', 'february', 'march', 'april', 'may', 'june', 'july', 'august', 'september', 'october', 'november', 'december'];

    /**
     * Makes each row's id.
     */
    private readonly Closure $rowId;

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
     * Map a provider's repeaters and Google Business Profile values.
     *
     * @param  array<string, string>  $meta  The provider's postmeta, one value per key
     * @param  list<string>  $chairs  The endowed or named chair titles in the academic admin titles
     * @return array{data: array<string, mixed>, unreadable: list<string>, notes: list<string>} The entry data, each value left out, and each value to check
     */
    public function map(array $meta, array $chairs = []): array
    {
        $data = [];
        $unreadable = [];
        $notes = [];

        // Awards, each dated by its year where the year reads as one
        $awards = [];

        foreach (ProviderRepeaterRows::indexes($meta, 'physician_awards', $unreadable) as $index) {
            $title = trim($meta["physician_awards_{$index}_title"] ?? '');
            $year = trim($meta["physician_awards_{$index}_year"] ?? '');
            $information = trim($meta["physician_awards_{$index}_information"] ?? '');

            if ($title === '') {
                if ($year !== '' || $information !== '') {
                    $unreadable[] = "physician_awards: row {$index} has no title";
                }

                continue;
            }

            $award = ['id' => ($this->rowId)(), 'type' => 'award', 'enabled' => true, 'title' => $title];
            $date = $this->awardDate($year);

            if ($date !== null) {
                $award['award_date'] = $date;
            }

            if ($date === null) {
                $notes[] = $year === ''
                    ? "physician_awards: '{$title}' has no year, and is imported undated"
                    : "physician_awards: '{$title}' has the year '{$year}', which is not a date, and is imported undated";
            } elseif (preg_match('/^\d{4}\s*-\s*\d{4}$/', $year) === 1) {
                $notes[] = "physician_awards: '{$title}' has the years '{$year}', imported as {$date}";
            }

            if ($information !== '') {
                $award['notes'] = $information;
            }

            $awards[] = $award;
        }

        // Each chair held as a recognition, once, and undated (#1088)
        $held = array_flip(array_map(static fn (array $award): string => mb_strtolower($award['title']), $awards));

        foreach ($chairs as $chair) {
            if (isset($held[mb_strtolower($chair)])) {
                continue;
            }

            $held[mb_strtolower($chair)] = $chair;
            $awards[] = ['id' => ($this->rowId)(), 'type' => 'award', 'enabled' => true, 'title' => $chair];
            $notes[] = "physician_academic_admin_title: '{$chair}' is an endowed or named chair, and is imported as an undated award";
        }

        if ($awards !== []) {
            $data['awards'] = $awards;
        }

        // Alternate names and reference pages, one row per value
        $names = $this->texts($meta, 'schema_alternatename', 'schema_alternatename_text', $unreadable);

        if ($names !== []) {
            $data['alternate_name'] = array_map(fn (string $name): array => ['id' => ($this->rowId)(), 'type' => 'free_text', 'enabled' => true, 'text' => $name], $names);
        }

        $urls = $this->texts($meta, 'schema_sameas', 'schema_sameas_url', $unreadable);

        if ($urls !== []) {
            $data['same_as'] = array_map(fn (string $url): array => ['id' => ($this->rowId)(), 'type' => 'new_set', 'enabled' => true, 'url' => html_entity_decode($url, ENT_QUOTES | ENT_HTML5)], $urls);
        }

        // The Google Business Profile switches
        foreach (['physician_schema_gmb_query' => 'google_business_profile_clinical_query', 'physician_gmb_exclude' => 'google_business_profile_clinical_exclude_query'] as $key => $handle) {
            $value = trim($meta[$key] ?? '');

            if ($value === '0' || $value === '1') {
                $data[$handle] = $value === '1';
            } elseif ($value !== '') {
                $unreadable[] = "{$key}: '{$value}' is not 0 or 1";
            }
        }

        // The CIDs, each a 14- to 20-digit number
        $cids = [];

        foreach ($this->texts($meta, 'schema_google_cid_multiple', 'schema_google_cid_text', $unreadable) as $cid) {
            if (preg_match('/^\d{14,20}$/D', $cid) === 1) {
                $cids[] = ['id' => ($this->rowId)(), 'type' => 'new_set', 'enabled' => true, 'text' => $cid];
            } else {
                $unreadable[] = "schema_google_cid_multiple: '{$cid}' is not 14 to 20 digits";
            }
        }

        if ($cids !== []) {
            $data['google_business_profile_clinical_cid'] = $cids;
        }

        return ['data' => $data, 'unreadable' => $unreadable, 'notes' => $notes];
    }

    /**
     * Read an award year as a partial date.
     *
     * @param  string  $year  The stored year
     * @return ?string `YYYY` or `YYYY-MM`, or null when the year is not a date
     */
    private function awardDate(string $year): ?string
    {
        // A year, or a range of years, which is dated by its last
        if (preg_match('/^(?:\d{4}\s*-\s*)?(\d{4})$/D', $year, $match) === 1) {
            return $match[1];
        }

        // A month name and a year
        if (preg_match('/^([a-z]+)\s+(\d{4})$/iD', $year, $match) === 1) {
            $month = array_search(strtolower($match[1]), self::MONTHS, true);

            return $month === false ? null : \sprintf('%s-%02d', $match[2], $month);
        }

        return null;
    }

    /**
     * The non-empty values of a one-field repeater, in order.
     *
     * @param  array<string, string>  $meta  The provider's postmeta
     * @param  string  $repeater  The repeater's meta key
     * @param  string  $field  The row field's name
     * @param  list<string>  $unreadable  Each value left out, to add to
     * @return list<string> The values
     */
    private function texts(array $meta, string $repeater, string $field, array &$unreadable): array
    {
        $values = [];

        foreach (ProviderRepeaterRows::indexes($meta, $repeater, $unreadable) as $index) {
            $value = trim($meta["{$repeater}_{$index}_{$field}"] ?? '');

            if ($value !== '') {
                $values[] = $value;
            }
        }

        return $values;
    }
}
