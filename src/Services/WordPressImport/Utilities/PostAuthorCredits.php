<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities;

use Illuminate\Support\Collection;
use SimpleXMLElement;
use Statamic\Entries\Entry;
use XMLReader;

/**
 * Credits a post's WordPress author by matching the author's email to a `people` entry (#1382).
 *
 * The export names a post's author by login, and lists each author with an email address.
 * The one `people` entry holding that address as its `uams_email` becomes the post's writer.
 * An author no entry matches, or more than one does, is credited nowhere and reported once,
 * with the number of posts. A post by a shared account, which the host lists in its
 * configuration, hides its creator information instead.
 *
 * No address is ever reported or stored: an author is named by display name, and by any
 * other name only when it does not look like an address.
 */
final class PostAuthorCredits
{
    /**
     * The summary's warning type for the authors no post could credit.
     */
    public const string WARNING_TYPE = 'post_authors_not_credited';

    /**
     * The configuration key holding the addresses of the shared accounts.
     */
    public const string SHARED_KEY = 'wordpress-import.shared_author_emails';

    /**
     * The authors with no match, by login, with the reason and the number of their posts.
     *
     * @var array<array-key, array{reason: string, posts: int}>
     */
    private array $unmatched = [];

    /**
     * Create the matcher.
     *
     * @param  array<array-key, array{id: string, name: string, email: string}>  $authors  The export's authors, by login
     * @param  array<string, list<string>>  $people  The ids of the `people` entries holding each address
     * @param  list<string>  $shared  The addresses of the shared accounts
     */
    private function __construct(
        private readonly array $authors,
        private readonly array $people,
        private readonly array $shared
    ) {}

    /**
     * Build the matcher for an export, from its authors, the site's people and the configuration.
     *
     * @param  list<string>  $exportParts  The export's part files
     * @param  string  $site  The site the run targets
     * @return self The matcher
     */
    public static function forExport(array $exportParts, string $site): self
    {
        $authors = [];

        // A split export repeats its authors in each part, so a later part only adds new ones
        foreach ($exportParts as $part) {
            $authors += self::authorsIn($part);
        }

        return new self(
            $authors,
            self::peopleByEmail(DefaultSiteCollections::for('people', $site)),
            self::sharedAddresses()
        );
    }

    /**
     * How many shared accounts the host's configuration names.
     *
     * @return int The number of different addresses
     */
    public function sharedAccountCount(): int
    {
        return \count($this->shared);
    }

    /**
     * Add the author's credit to a post's data.
     *
     * A creator the stored entry already holds is left alone, and so is its visibility: an
     * editor may have credited someone else, a post by a shared account included.
     *
     * @param  string  $login  The author's login, as the post names it
     * @param  array<int|string, mixed>  $data  The post's data
     * @param  ?Entry  $overwritten  The entry the import writes over, or null for a new one
     * @return array<int|string, mixed> The data, with the credit
     */
    public function credit(string $login, array $data, ?Entry $overwritten = null): array
    {
        $login = \trim($login);

        // A post whose WordPress author is gone names nobody
        if ($login === '' || ($overwritten instanceof Entry && self::hasCreator($overwritten))) {
            return $data;
        }

        $email = $this->authors[$login]['email'] ?? '';

        if (\in_array($email, $this->shared, true)) {
            $data['hide_creator_query'] = true;

            return $data;
        }

        $matches = $this->people[$email] ?? [];

        if (\count($matches) === 1) {
            $data['creator'] = ['writer' => $matches];

            return $data;
        }

        $this->unmatched[$login] ??= [
            'reason' => match (true) {
                $email === '' => 'The export has no email address for this author',
                $matches === [] => "No people entry has this author's email address",
                default => "More than one people entry has this author's email address",
            },
            'posts' => 0,
        ];
        $this->unmatched[$login]['posts']++;

        return $data;
    }

    /**
     * Name each author no post could credit in the run's summary, once, with the number of their posts.
     */
    public function report(): void
    {
        foreach ($this->unmatched as $login => $unmatched) {
            ImportWarningManager::addWarning('content', self::WARNING_TYPE, [
                'author' => $this->nameOf((string) $login),
                'wordpress_user_id' => $this->authors[$login]['id'] ?? '',
                ...$unmatched,
            ]);
        }

        $this->unmatched = [];
    }

    /**
     * The name to report an author by, which is never an email address.
     *
     * @param  string  $login  The author's login
     * @return string The display name, else the login, else a stand-in where both hold an address
     */
    private function nameOf(string $login): string
    {
        foreach ([$this->authors[$login]['name'] ?? '', $login] as $name) {
            if ($name !== '' && ! \str_contains($name, '@')) {
                return $name;
            }
        }

        return 'Name not shown, because it is an email address';
    }

    /**
     * Whether an entry credits anyone, in any role.
     *
     * @param  Entry  $entry  The stored entry
     * @return bool True when a role holds a person
     */
    private static function hasCreator(Entry $entry): bool
    {
        $creator = $entry->get('creator');

        return \is_array($creator) && \array_filter($creator, static fn (mixed $people): bool => ! \in_array($people, [null, [], ''], true)) !== [];
    }

    /**
     * The authors one export part lists ahead of its items.
     *
     * @param  string  $part  The part file
     * @return array<array-key, array{id: string, name: string, email: string}> The authors, by login
     */
    private static function authorsIn(string $part): array
    {
        $reader = XMLReader::open(
            WxrSanitizedStream::wrap($part),
            null,
            XpathHelper::WHOLE_PART_FLAGS
        );

        // A part that cannot be opened is reported by the stream that reads its posts
        if ($reader === false) {
            return [];
        }

        $authors = [];

        // The authors come before the first item, so a large part is not read whole
        while ($reader->read() && $reader->name !== 'item') {
            if ($reader->nodeType !== XMLReader::ELEMENT || $reader->name !== 'wp:author') {
                continue;
            }

            $author = \simplexml_load_string($reader->readOuterXml(), SimpleXMLElement::class, LIBXML_NOCDATA);

            if ($author === false) {
                continue;
            }

            $fields = $author->children('wp', true);

            $authors[\trim((string) $fields->author_login)] = [
                'id' => \trim((string) $fields->author_id),
                'name' => \trim((string) $fields->author_display_name),
                'email' => self::normalize((string) $fields->author_email),
            ];
        }

        return $authors;
    }

    /**
     * The `people` entries holding each address as their UAMS email.
     *
     * @param  string  $site  The site the people belong to
     * @return array<string, list<string>> The entry ids, by address
     */
    private static function peopleByEmail(string $site): array
    {
        $query = EntryQueryHelper::query();
        $query->where('collection', 'people');
        $query->where('locale', $site);
        $found = $query->get();
        $people = [];

        // An entry query answers with a collection of entries; the checks only narrow the types
        // owner: @joshdaugherty, review: 2027-06-30
        // @pest-mutate-ignore: InstanceOfToTrue
        $entries = $found instanceof Collection ? $found->all() : [];

        foreach ($entries as $entry) {
            // Every result of an entry query is an entry; the check only narrows the type
            // owner: @joshdaugherty, review: 2027-06-30
            // @pest-mutate-ignore: InstanceOfToTrue
            if (! $entry instanceof Entry) {
                continue;
            }

            $id = $entry->id();
            $email = $entry->get('uams_email');

            if (\is_string($id) && \is_string($email) && \trim($email) !== '') {
                $people[self::normalize($email)][] = $id;
            }
        }

        return $people;
    }

    /**
     * The shared accounts' addresses from the host's configuration.
     *
     * @return list<string> The addresses, from a list or a comma-separated string
     */
    private static function sharedAddresses(): array
    {
        $configured = config(self::SHARED_KEY);
        $addresses = \is_string($configured) ? \explode(',', $configured) : $configured;

        if (! \is_array($addresses)) {
            return [];
        }

        $normalized = \array_map(self::normalize(...), \array_filter($addresses, \is_string(...)));

        // A blank would match every author the export has no address for
        return \array_values(\array_unique(\array_filter($normalized, static fn (string $address): bool => $address !== '')));
    }

    /**
     * An address as it is compared: without surrounding spaces, in lower case.
     *
     * @param  string  $email  The address
     * @return string The normalized address
     */
    private static function normalize(string $email): string
    {
        return \mb_strtolower(\trim($email));
    }
}
