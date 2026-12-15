<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\Blocks;

use Statamic\Fieldtypes\RowId;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\EmbeddedFormOrigins;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;

/**
 * Parses the two `UAMS-Web/uamswp-embedded-forms` blocks into page builder sets.
 *
 * `uamswp/embedded-form` becomes a `uamsweb_block_embedded_form` set and
 * `uamswp/embedded-form-module` a `uamsweb_block_embedded_form_module` set. The
 * page builder offers both only as page builder blocks, so a block nested in a
 * section or content block is taken out of that block's body by
 * extractFromHtml() and placed after it. Every attribute the destination has no
 * field for, a description over the field's limit, a block without a form
 * address and a moved block are reported to the run's warning summary.
 */
class EmbeddedFormParser
{
    /**
     * The inline block's name, and the set it becomes.
     */
    public const string INLINE_BLOCK = 'uamswp/embedded-form';

    /**
     * The landing page module block's name, and the set it becomes.
     */
    public const string MODULE_BLOCK = 'uamswp/embedded-form-module';

    /**
     * The set each block becomes, keyed by block name.
     *
     * @var array<string, string>
     */
    public const array SET_TYPES = [
        self::INLINE_BLOCK => 'uamsweb_block_embedded_form',
        self::MODULE_BLOCK => 'uamsweb_block_embedded_form_module',
    ];

    /**
     * The `max` the destination's `block_description` field validates against.
     */
    public const int DESCRIPTION_LIMIT = 290;

    /**
     * The backgrounds the block and the destination's `background_color` share.
     *
     * @var list<string>
     */
    public const array BACKGROUNDS = ['bg-auto', 'bg-white', 'bg-gray'];

    /**
     * The block attributes the page builder has no field for, by block name: the
     * three the blocks declare, and the `className` and `style` (margin) that block
     * supports write.
     *
     * @var array<string, list<string>>
     */
    public const array UNMAPPED_ATTRIBUTES = [
        self::INLINE_BLOCK => ['startingHeight', 'align', 'anchor', 'className', 'style'],
        self::MODULE_BLOCK => ['startingHeight', 'align', 'anchor', 'className', 'style'],
    ];

    /**
     * Matches an opening comment of either block, with its attribute JSON.
     *
     * The name ends at whitespace, a slash or the comment's end, so the inline
     * block's name does not match the module's.
     */
    private const string OPENING_COMMENT = '/<!--\s*wp:(uamswp\/embedded-form(?:-module)?)(?=[\s\/]|-->)\s*({.*?})?\s*(\/)?-->/s';

    /**
     * Matches an opening comment of either block with whatever follows its name.
     *
     * Looser than OPENING_COMMENT, so a block whose attributes are not a JSON object
     * is still found and reported in Bard content.
     */
    private const string ANY_OPENING_COMMENT = '/<!--\s*wp:(uamswp\/embedded-form(?:-module)?)(?=[\s\/]|-->)(.*?)-->/s';

    /**
     * Returns the block name a comment opens, or null for any other comment.
     *
     * @param  string  $comment  The comment's text, without the `<!--` and `-->`
     * @return ?string `uamswp/embedded-form`, `uamswp/embedded-form-module` or null
     */
    public static function blockNameOf(
        string $comment
    ): ?string {
        // Match the block name at the start, ended by whitespace, a slash or the end
        if (\preg_match('/^wp:(uamswp\/embedded-form(?:-module)?)(?=[\s\/]|$)/', \trim($comment), $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }

    /**
     * Parses one block from the attribute JSON of its comment.
     *
     * JSON that does not decode to an object is reported, and the block is not
     * imported, rather than being read as a block with no attributes, which would
     * misreport a block that has a form address as one without.
     *
     * @param  string  $blockName  `uamswp/embedded-form` or `uamswp/embedded-form-module`
     * @param  ?string  $json  The attribute JSON, or null when the comment carries none
     * @param  ?string  $pageSlug  The page slug, for the warnings
     * @return ?array<string, mixed> The replicator set, or null when the block is not imported
     */
    public function parseComment(
        string $blockName,
        ?string $json,
        ?string $pageSlug = null
    ): ?array {
        // A comment with no JSON is a block with every attribute at its default
        if ($json === null || \trim($json) === '') {
            return $this->parse($blockName, [], $pageSlug);
        }

        $attributes = \json_decode($json, true);

        // Report JSON that is not an object, naming the input
        if (! \is_array($attributes) || ($attributes !== [] && \array_is_list($attributes))) {
            $this->warn('embedded_form_undecodable_attributes', $blockName, $pageSlug, null, [
                'attributes' => \mb_substr($json, 0, 200, 'UTF-8'),
                'reason' => "The block's attributes could not be decoded, so the block was not imported.",
            ]);

            return null;
        }

        return $this->parse($blockName, $attributes, $pageSlug);
    }

    /**
     * Reports a section that was dropped once its embedded form was taken out,
     * because nothing else was left in its body.
     *
     * @param  string  $container  The block that was dropped, such as acf/uams-section
     * @param  ?string  $pageSlug  The page slug
     */
    public function reportContainerDropped(
        string $container,
        ?string $pageSlug = null
    ): void {
        ImportWarningManager::addWarning('content', 'embedded_form_container_dropped', [
            'container' => $container,
            'page_slug' => $pageSlug,
            'page_url' => ProcessingContext::getWordPressPageLink(),
            'reason' => 'The block held only an embedded form, which was placed after it, so the block itself, with its heading, was not imported.',
        ]);
    }

    /**
     * Parses one block's attributes into its page builder set.
     *
     * Returns null, and reports the block, when it has no form address: the
     * destination's `form_url` field is required, so an empty set could not be
     * saved by an editor. Each attribute the destination has no field for is
     * reported, and so is a description longer than the field allows, which is
     * imported whole for an editor to shorten.
     *
     * @param  string  $blockName  `uamswp/embedded-form` or `uamswp/embedded-form-module`
     * @param  array<int|string, mixed>  $attributes  The block's decoded attribute JSON
     * @param  ?string  $pageSlug  The page slug, for the warnings
     * @return ?array<string, mixed> The replicator set, or null for a block with no form address
     */
    public function parse(
        string $blockName,
        array $attributes,
        ?string $pageSlug = null
    ): ?array {
        // Read the form address, which both sets require
        $url = $attributes['url'] ?? '';
        $url = \is_string($url) ? \trim($url) : '';

        // Report each attribute the page builder cannot hold that the block sets
        $this->reportUnmappedAttributes($blockName, $attributes, $pageSlug, $url);

        // Skip and report a block with no form address
        if ($url === '') {
            $this->warn('embedded_form_without_address', $blockName, $pageSlug, null, [
                'reason' => 'The block has no form address, and the page builder requires one, so the block was not imported.',
            ]);

            return null;
        }

        // Record the address's origin for the run's report of what the allowed list needs (#732)
        EmbeddedFormOrigins::record($url, $pageSlug, ProcessingContext::getWordPressPageLink());

        // Start with the fields both sets share
        $set = [
            'id' => (new RowId)->generate(),
            'type' => self::SET_TYPES[$blockName] ?? self::SET_TYPES[self::INLINE_BLOCK],
            'enabled' => true,
            'form_url' => $url,
            'show_fallback_link' => ($attributes['showFallbackLink'] ?? false) === true,
        ];

        // The inline block carries nothing more
        if ($blockName !== self::MODULE_BLOCK) {
            return $set;
        }

        // Map the module's heading and its hidden-heading flag
        $heading = $attributes['heading'] ?? '';
        $set['block_heading'] = \is_string($heading) ? \trim($heading) : '';
        $set['hide_block_heading'] = ($attributes['hideHeading'] ?? false) === true;

        // Map the description, reporting one longer than the field allows
        $description = $attributes['description'] ?? '';
        $description = \is_string($description) ? \trim($description) : '';

        if ($description !== '') {
            $set['block_description'] = $description;
            $length = \mb_strlen($description, 'UTF-8');

            if ($length > self::DESCRIPTION_LIMIT) {
                $this->warn('embedded_form_over_character_limit', $blockName, $pageSlug, $url, [
                    'handle' => 'block_description',
                    'limit' => self::DESCRIPTION_LIMIT,
                    'length' => $length,
                    'reason' => 'The description is longer than the field allows; it was imported whole for an editor to shorten before the entry can be saved.',
                ]);
            }
        }

        // Map the background, reporting a value the destination has no option for
        $background = $attributes['background'] ?? 'bg-auto';

        if (\in_array($background, self::BACKGROUNDS, true)) {
            $set['background_color'] = $background;
        } else {
            $set['background_color'] = 'bg-auto';
            $this->warn('embedded_form_unmapped_attributes', $blockName, $pageSlug, $url, [
                'attribute' => 'background',
                'value' => \is_scalar($background) ? (string) $background : \json_encode($background),
                'reason' => 'The page builder has no such background, so the block was imported with bg-auto.',
            ]);
        }

        return $set;
    }

    /**
     * Takes every embedded form block out of an HTML fragment, parsed into sets.
     *
     * Used for content the page builder holds as Bard, such as a section's body,
     * which cannot hold either set. The sets are returned in the order the blocks
     * appear, for the caller to place after the block that contained them, and
     * each moved block is reported. A paired block is taken through its closing
     * comment; a block with no form address is removed and reported by parse().
     *
     * @param  string  $html  The HTML fragment
     * @param  string  $container  The block the fragment belongs to, for the report
     * @param  ?string  $pageSlug  The page slug, for the warnings
     * @return array{sets: list<array<string, mixed>>, html: string} The parsed sets and the HTML without the blocks
     */
    public function extractFromHtml(
        string $html,
        string $container,
        ?string $pageSlug = null
    ): array {
        // Leave a fragment that names neither block untouched. The pattern below finds
        // nothing in it either, so this only saves the match.
        if (! \str_contains($html, 'wp:uamswp/embedded-form')) {
            // @pest-mutate-ignore: RemoveEarlyReturn
            return ['sets' => [], 'html' => $html];
        }

        \preg_match_all(self::OPENING_COMMENT, $html, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        $sets = [];
        $remaining = '';
        $lastPosition = 0;

        foreach ($matches as $match) {
            [$comment, $position] = $match[0];

            // Skip an opening comment inside a paired block already taken
            if ($position < $lastPosition) {
                continue;
            }

            $blockName = $match[1][0];
            $remaining .= \substr($html, $lastPosition, $position - $lastPosition);
            $end = $position + \strlen($comment);

            // Take a paired block through its closing comment, where it has one. The
            // self-closing slash is the last group, so PHP leaves it out when unmatched.
            if (
                ! isset($match[3])
                && \preg_match('/<!--\s*\/wp:'.\preg_quote($blockName, '/').'\s*-->/', $html, $closing, PREG_OFFSET_CAPTURE, $end) === 1
            ) {
                $end = $closing[0][1] + \strlen($closing[0][0]);
            }

            $lastPosition = $end;

            // Parse the block from its attribute JSON; an absent group reads as empty,
            // which parseComment() takes as a block with every attribute at its default
            $set = $this->parseComment($blockName, $match[2][0] ?? null, $pageSlug);

            if ($set === null) {
                continue;
            }

            $sets[] = $set;
            $this->warn('embedded_form_moved', $blockName, $pageSlug, \is_string($set['form_url'] ?? null) ? $set['form_url'] : null, [
                'container' => $container,
                'reason' => 'The page builder cannot hold an embedded form inside this block, so the form was placed directly after it.',
            ]);
        }

        return [
            'sets' => $sets,
            'html' => $remaining.\substr($html, $lastPosition),
        ];
    }

    /**
     * Reports each embedded form block in content that imports as Bard (#734).
     *
     * The embedded form sets exist only in the page builder, so a block of either
     * kind in Bard content is not imported. Each one is named in the run's warning
     * summary with its page and form address, so an editor can place the form by
     * hand.
     *
     * @param  string  $html  The content being imported as Bard
     * @param  ?string  $pageSlug  The page slug, for the warnings
     */
    public function reportInBard(
        string $html,
        ?string $pageSlug = null
    ): void {
        \preg_match_all(self::ANY_OPENING_COMMENT, $html, $matches, PREG_SET_ORDER);

        foreach ($matches as $match) {
            // Read the form address from the attribute JSON, without a self-closing slash
            $attributes = \json_decode(\rtrim(\trim($match[2]), '/'), true);
            $url = \is_array($attributes) ? ($attributes['url'] ?? null) : null;
            $url = \is_string($url) && \trim($url) !== '' ? \trim($url) : null;

            $this->warn('embedded_form_in_bard', $match[1], $pageSlug, $url, [
                'reason' => 'Bard content cannot hold an embedded form, so the form was not imported; place it by hand.',
            ]);
        }
    }

    /**
     * Reports each attribute set on the block that the page builder cannot hold.
     *
     * @param  string  $blockName  The block's name
     * @param  array<int|string, mixed>  $attributes  The block's decoded attribute JSON
     * @param  ?string  $pageSlug  The page slug, for the warnings
     * @param  string  $url  The block's form address, or an empty string
     */
    private function reportUnmappedAttributes(
        string $blockName,
        array $attributes,
        ?string $pageSlug,
        string $url
    ): void {
        foreach (self::UNMAPPED_ATTRIBUTES[$blockName] ?? [] as $attribute) {
            // An attribute the block did not set is not in its JSON
            if (! \array_key_exists($attribute, $attributes)) {
                continue;
            }

            $value = $attributes[$attribute];

            $this->warn('embedded_form_unmapped_attributes', $blockName, $pageSlug, $url === '' ? null : $url, [
                'attribute' => $attribute,
                'value' => \is_scalar($value) ? (string) $value : \json_encode($value),
                'reason' => 'The page builder has no field for this attribute, so the block was imported without it.',
            ]);
        }
    }

    /**
     * Adds a warning naming the page, the block and, where it has one, its form address.
     *
     * @param  string  $type  The warning type
     * @param  string  $blockName  The block's name
     * @param  ?string  $pageSlug  The page slug
     * @param  ?string  $formUrl  The block's form address, or null when it has none
     * @param  array<string, mixed>  $data  The warning's own detail
     */
    private function warn(
        string $type,
        string $blockName,
        ?string $pageSlug,
        ?string $formUrl,
        array $data
    ): void {
        ImportWarningManager::addWarning('content', $type, [
            'block' => $blockName,
            'page_slug' => $pageSlug,
            'page_url' => ProcessingContext::getWordPressPageLink(),
            'form_url' => $formUrl,
            ...$data,
        ]);
    }
}
