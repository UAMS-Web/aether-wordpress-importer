<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations;

use Closure;
use Statamic\Support\Str;

/**
 * Splits a WordPress location's description into the lead and the description sections
 * the `clinical_locations` blueprint holds (wordpress-importer#7, decision 13 of its
 * field mapping).
 *
 * The lead description allows no headings, so `location_about` is cut at its headings:
 * the text before the first heading is the lead, and each heading at the shallowest level
 * the description uses starts a `section` set, its text the set's heading and what
 * follows it the set's body. A deeper heading stays in the body of the section above it,
 * rewritten as the `h4` that body allows; a deeper heading that comes before any
 * section starts one of its own, since the lead cannot hold it. `location_affiliation`
 * becomes one `affiliation` set after them.
 *
 * Measured on uamshealth.com (2026-12-10): 89 of 155 published descriptions carry a
 * heading, at `h2`, `h3` or `h4`, five of them before any text and five with a heading
 * that has nothing under it; 10 locations carry an affiliation.
 *
 * Bodies are returned as HTML, keyed by set index, for the creator to convert to Bard.
 */
final class LocationDescriptionMapper
{
    /**
     * Matches one heading, capturing its level and its inner HTML.
     */
    private const string HEADING = '~<h([1-6])\b[^>]*>(.*?)</h\1\s*>~is';

    /**
     * Makes each set's id.
     */
    private readonly Closure $rowId;

    /**
     * Create the mapper.
     *
     * @param  ?Closure  $rowId  Makes each set's id; a random 8-character id when null
     */
    public function __construct(?Closure $rowId = null)
    {
        $this->rowId = $rowId ?? static fn (): string => Str::random(8);
    }

    /**
     * Split a location's description into the lead and the description sections.
     *
     * @param  array<string, string>  $meta  The location's postmeta, one value per key
     * @return array{lead: string, sets: list<array<string, mixed>>, bodies: list<string>, unreadable: list<string>} The lead's HTML, each set without its body, each set's body HTML by set index, and a description of each value left out
     */
    public function map(
        array $meta
    ): array {
        $sets = [];
        $bodies = [];
        $unreadable = [];
        $about = trim($meta['location_about'] ?? '');

        // Find each heading and the level a section starts at
        preg_match_all(self::HEADING, $about, $headings, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $levels = array_map(static fn (array $heading): int => (int) $heading[1][0], $headings);
        $top = $levels === [] ? null : min($levels);

        // The text before the first heading is the lead
        $lead = $headings === [] ? $about : trim(substr($about, 0, $headings[0][0][1]));

        // Each heading at the top level, or before any section, starts one: its text, where
        // its tag starts and where its body starts
        $starts = [];

        foreach ($headings as $heading) {
            if ((int) $heading[1][0] === $top || $starts === []) {
                $starts[] = [$this->text($heading[2][0]), $heading[0][1], $heading[0][1] + \strlen($heading[0][0])];
            }
        }

        foreach ($starts as $index => [$text, , $start]) {
            // A section runs to the tag of the next one, or to the end
            $end = isset($starts[$index + 1]) ? $starts[$index + 1][1] : \strlen($about);
            $body = $this->demote(trim(substr($about, $start, $end - $start)));

            // A heading with nothing under it cannot be a set, whose body is required
            if ($this->text($body) === '') {
                $unreadable[] = "location_about: the heading '{$text}' has no text under it";

                continue;
            }

            // A body is added with its set, so the two lists keep the same index
            $bodies[] = $body;
            $sets[] = ['id' => ($this->rowId)(), 'type' => 'section', 'enabled' => true, 'heading' => $text];
        }

        // The affiliation follows the sections, under its fixed subheading
        $affiliation = trim($meta['location_affiliation'] ?? '');

        if ($affiliation !== '') {
            $bodies[] = $affiliation;
            $sets[] = ['id' => ($this->rowId)(), 'type' => 'affiliation', 'enabled' => true];
        }

        return ['lead' => $lead, 'sets' => $sets, 'bodies' => $bodies, 'unreadable' => $unreadable];
    }

    /**
     * Read the visible text of a fragment, as one line.
     *
     * @param  string  $html  The fragment
     * @return string The text, with entities decoded and whitespace collapsed
     */
    private function text(string $html): string
    {
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // Under the u modifier \s matches a no-break space as well; `preg_replace()` returns
        // null only for a malformed pattern, and this one is fixed
        // @pest-mutate-ignore: RemoveStringCast
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * Rewrite every heading in a section body as the `h4` the body allows.
     *
     * @param  string  $html  The body
     * @return string The body with each heading an `h4`
     */
    private function demote(string $html): string
    {
        // `preg_replace()` returns null only for a malformed pattern, and this one is fixed
        // @pest-mutate-ignore: RemoveStringCast
        return (string) preg_replace('~<(/?)h[1-6]\b~i', '<$1h4', $html);
    }
}
