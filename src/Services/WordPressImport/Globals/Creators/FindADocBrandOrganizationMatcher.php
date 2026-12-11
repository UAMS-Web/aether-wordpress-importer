<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals\Creators;

use Closure;
use Illuminate\Support\Collection;
use Statamic\Entries\Entry;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\EntryQueryHelper;

/**
 * Matches a Find-a-Doc default brand organization to an `organizations` entry (#692).
 *
 * The Find-a-Doc settings page stores each default brand organization as the slug of a
 * `brand_organization_uams` term. The host field offers `organizations` entries with
 * `first_party` provenance and the `brand` role, so an entry is matched among those by the
 * term's slug, then by the term's name against the entry's title. The two keys differ in
 * practice: `uams` is titled "University of Arkansas for Medical Sciences" on both sides, while
 * the host entry's slug is the long form. No entry is created. A slug no entry carries and no
 * entry is titled with, a title two entries share, and a slug the taxonomy has no term for are
 * all left unmatched, so the caller reports them.
 */
final class FindADocBrandOrganizationMatcher
{
    /**
     * The WordPress taxonomy the slugs belong to.
     */
    public const string TAXONOMY = 'brand_organization_uams';

    /**
     * The provenance a UAMS brand organization carries.
     */
    public const string PROVENANCE = 'first_party';

    /**
     * The organization role a brand carries.
     */
    public const string ROLE = 'brand';

    /**
     * The reason given for a slug no entry matches.
     */
    public const string NO_MATCH = 'no_match';

    /**
     * The reason given for a name two entries share.
     */
    public const string AMBIGUOUS = 'ambiguous';

    /**
     * Lists the UAMS brand organizations as id, slug and title.
     */
    private readonly Closure $organizations;

    /**
     * The organizations, once read: the ids by slug, and the ids by normalized title.
     *
     * @var ?array{slugs: array<string, string>, titles: array<string, list<string>>}
     */
    private ?array $index = null;

    /**
     * Create the matcher.
     *
     * @param  ?Closure  $organizations  Lists the UAMS brand organizations; reads `organizations` when null
     */
    public function __construct(
        ?Closure $organizations = null
    ) {
        $this->organizations = $organizations ?? static function (): array {
            $query = EntryQueryHelper::query();
            $query->where('collection', 'organizations');

            $found = $query->get();
            $organizations = [];

            // An entry query answers with a collection of entries; the checks only narrow the types
            // @pest-mutate-ignore: InstanceOfToTrue
            $entries = $found instanceof Collection ? $found->all() : [];

            // A localized copy shares its origin's slug and title, so only origins are read
            foreach ($entries as $entry) {
                // @pest-mutate-ignore: InstanceOfToTrue
                if (! $entry instanceof Entry || $entry->hasOrigin() === true) {
                    continue;
                }

                if ($entry->get('provenance') !== self::PROVENANCE || $entry->get('organization_role') !== self::ROLE) {
                    continue;
                }

                $id = $entry->id();
                $slug = $entry->slug();
                $title = $entry->get('title');

                // A saved entry always has a string id and slug; the check only narrows the types
                // @pest-mutate-ignore: BooleanAndToBooleanOr
                if (\is_string($id) && \is_string($slug)) {
                    // An untitled entry is left out of the title index, so its blank title matches no name
                    // @pest-mutate-ignore: EmptyStringToNotEmpty
                    $organizations[] = ['id' => $id, 'slug' => $slug, 'title' => \is_string($title) ? $title : ''];
                }
            }

            return $organizations;
        };
    }

    /**
     * The term names a `/terms/brand_organization_uams` read holds, keyed by slug.
     *
     * @param  array<int|string, mixed>  $records  The decoded term records
     * @return array<string, string> The term names, keyed by slug
     */
    public static function termsFromRecords(
        array $records
    ): array {
        $terms = [];

        foreach ($records as $record) {
            $slug = \is_array($record) ? ($record['slug'] ?? null) : null;
            $name = \is_array($record) ? ($record['name'] ?? null) : null;

            if (\is_string($slug) && $slug !== '' && \is_string($name)) {
                // WordPress stores a term name HTML-escaped, so "&" arrives as "&amp;"
                $terms[$slug] = \html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }

        return $terms;
    }

    /**
     * Match one term slug to an organization.
     *
     * @param  string  $slug  The `brand_organization_uams` term slug WordPress stored
     * @param  array<string, string>  $terms  The taxonomy's term names, keyed by slug
     * @return array{id: string|null, name: string|null, reason: string|null} The entry id, or null with the reason it was not matched
     */
    public function match(
        string $slug,
        array $terms
    ): array {
        $index = $this->index();
        $name = $terms[$slug] ?? null;

        // A slug the host entry also carries is the closest match
        if (isset($index['slugs'][$slug])) {
            return ['id' => $index['slugs'][$slug], 'name' => $name, 'reason' => null];
        }

        $candidates = $name === null ? [] : ($index['titles'][self::normalize($name)] ?? []);

        // Exactly one entry titled with the term's name is a match; none, or two, is reported
        if (\count($candidates) !== 1) {
            return ['id' => null, 'name' => $name, 'reason' => $candidates === [] ? self::NO_MATCH : self::AMBIGUOUS];
        }

        return ['id' => $candidates[0], 'name' => $name, 'reason' => null];
    }

    /**
     * The organizations, indexed by slug and by normalized title.
     *
     * @return array{slugs: array<string, string>, titles: array<string, list<string>>}
     */
    private function index(): array
    {
        // The organizations are read once per run, however many slugs are matched
        if ($this->index !== null) {
            return $this->index;
        }

        $index = [];
        $index['slugs'] = [];
        $index['titles'] = [];

        /** @var list<array{id: string, slug: string, title: string}> $organizations */
        $organizations = ($this->organizations)();

        foreach ($organizations as $organization) {
            $index['slugs'][$organization['slug']] = $organization['id'];

            // An untitled entry has nothing for a name to match
            if (\trim($organization['title']) !== '') {
                $index['titles'][self::normalize($organization['title'])][] = $organization['id'];
            }
        }

        return $this->index = $index;
    }

    /**
     * A title as it is compared: lowercased, with each run of whitespace one space.
     *
     * A host title can carry a non-breaking space where WordPress has an ordinary one, so the
     * Unicode whitespace class is folded too.
     *
     * @param  string  $title  The title or term name
     */
    private static function normalize(
        string $title
    ): string {
        // The pattern is a valid literal, so the replacement never fails and returns null
        // @pest-mutate-ignore: RemoveStringCast
        return \mb_strtolower(\trim((string) \preg_replace('/[\s\x{00A0}]+/u', ' ', $title)));
    }
}
