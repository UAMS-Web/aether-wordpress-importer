<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities;

use Closure;
use DOMElement;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\Utilities\Alignment;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\Utilities\VideoSetType;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Tiptap\SetMarkupNonce;

/**
 * Turns a raw YouTube or Vimeo `<iframe>` in content into the video set an embed
 * block gives, and reports every other `<iframe>` (#1371).
 *
 * Bard has no `<iframe>` node, so one left in the content is dropped. The markup is
 * replaced in the text, not through a parsed document, so content around it keeps
 * every character for the steps that read shortcodes and block comments.
 */
final class VideoIframes
{
    /**
     * The warning that names an `<iframe>` left out of the content.
     */
    public const string WARNING_TYPE = 'iframes_not_imported';

    /**
     * The attributes of an opening tag, a quoted `>` included.
     */
    private const string ATTRIBUTES = '((?:[^>"\']|"[^"]*"|\'[^\']*\')*+)';

    /**
     * The titles the players give their own embed code, which say nothing about a video.
     */
    private const array PLAYER_TITLES = [
        'youtube video player',
        'vimeo video player',
        'vimeo-player',
    ];

    /**
     * Whether the field being written takes no video set.
     */
    // PCOV records no line for a property's default, so no test can reach a mutant of it
    // owner: @joshdaugherty, review: 2027-06-30
    // @pest-mutate-ignore: FalseToTrue
    private static bool $withoutSets = false;

    /**
     * Converts content for a field that takes no video set, so each `<iframe>` in it is reported.
     *
     * @template T
     *
     * @param  Closure(): T  $convert  Converts the content
     * @return T What the conversion gives
     */
    public static function withoutSets(
        Closure $convert
    ): mixed {
        $outer = self::$withoutSets;
        self::$withoutSets = true;

        try {
            return $convert();
        } finally {
            self::$withoutSets = $outer;
        }
    }

    /**
     * Replaces each YouTube and Vimeo `<iframe>` with the markup of its video set.
     *
     * @param  string  $html  The content
     * @return string The content, with any other `<iframe>` as it was
     */
    public static function convert(
        string $html
    ): string {
        if (self::$withoutSets) {
            return $html;
        }

        // Pass over comments, where a block's attributes can hold an `<iframe>`, and
        // read the classes of a `<div>` right around one, which align the video
        return \preg_replace_callback(
            '~<!--.*?-->(*SKIP)(*FAIL)|(<div\b'.self::ATTRIBUTES.'>\s*)?<iframe\b'.self::ATTRIBUTES.'>.*?</iframe\s*>~is',
            static function (array $match): string {
                $video = self::video(self::attribute($match[3], 'src'));

                return $video === null
                    ? $match[0]
                    : $match[1].self::setMarkup(
                        $video,
                        self::attribute($match[3], 'title'),
                        // The tag up to its attributes holds no name to read, so the whole tag reads the same
                        // owner: @joshdaugherty, review: 2027-06-30
                        // @pest-mutate-ignore: DecrementInteger
                        self::attribute($match[2], 'class')
                    );
            },
            $html
        ) ?? $html;
    }

    /**
     * Reports each `<iframe>` of the content that its Bard content does not hold.
     *
     * @param  string  $html  The content as it was before {@see self::convert()}
     * @param  array<int|string, mixed>  $bardContent  The Bard content it gave
     */
    public static function report(
        string $html,
        array $bardContent
    ): void {
        self::reportFiles($html, $bardContent);

        \preg_match_all(
            '~<!--.*?-->(*SKIP)(*FAIL)|<iframe\b'.self::ATTRIBUTES.'>~is',
            $html,
            $iframes
        );

        // The tags are as many as their attributes
        // owner: @joshdaugherty, review: 2027-06-30
        // @pest-mutate-ignore: DecrementInteger
        if ($iframes[1] === []) {
            return;
        }

        $videos = self::videoAddresses($bardContent);
        $output = \json_encode($bardContent, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        // The tag up to its attributes holds no name to read, so the whole tag reads the same
        // owner: @joshdaugherty, review: 2027-06-30
        // @pest-mutate-ignore: DecrementInteger
        foreach ($iframes[1] as $attributes) {
            $address = self::attribute($attributes, 'src');
            $video = self::video($address);

            // Two addresses are text that is no number, so a loose comparison gives the same
            // owner: @joshdaugherty, review: 2027-06-30
            // @pest-mutate-ignore: TrueToFalse
            $isSet = $video !== null && \in_array($video['url'], $videos, true);

            // Pass over a video that became a set, and an `<iframe>` a table cell keeps as HTML
            if (
                $isSet
                || ($address !== '' && \is_string($output) && \str_contains($output, '<iframe') && \str_contains($output, $address))
            ) {
                continue;
            }

            self::addWarning($address, match (true) {
                $video === null => 'Only a YouTube or Vimeo video is imported from an iframe.',
                self::$withoutSets => 'The field takes no video.',
                default => 'The video is in markup that takes no video.',
            });
        }
    }

    /**
     * Whether an element is a video set's markup.
     *
     * @param  DOMElement  $element  The element
     * @return bool True for the markup of a YouTube or Vimeo set
     */
    public static function isSet(
        DOMElement $element
    ): bool {
        // An attribute is always text, so a loose comparison gives the same
        // owner: @joshdaugherty, review: 2027-06-30
        // @pest-mutate-ignore: TrueToFalse
        return \in_array($element->getAttribute('data-set-type'), [VideoSetType::YOUTUBE, VideoSetType::VIMEO], true);
    }

    /**
     * Whether an element is a video set's markup or holds one at any depth.
     *
     * @param  DOMElement  $element  The element
     * @return bool True when it is or holds one
     */
    public static function holdsSet(
        DOMElement $element
    ): bool {
        if (self::isSet($element)) {
            return true;
        }

        foreach ($element->getElementsByTagName('div') as $div) {
            if (self::isSet($div)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Moves each video set nested in a node of Bard content to right after that node.
     *
     * A set is valid only at the top of the document. For content that is parsed in one
     * piece; {@see BardContentAccumulator::liftVideoSets()} does this for the rest.
     *
     * @param  array<int|string, mixed>  $content  The Bard content
     * @return list<mixed> The content, without a node that held nothing else
     */
    public static function liftFromBard(
        array $content
    ): array {
        $lifted = [];

        foreach ($content as $node) {
            $sets = [];
            $node = self::withoutNestedSets($node, $sets);

            if ($node !== null) {
                $lifted[] = $node;
            }

            $lifted = [...$lifted, ...$sets];
        }

        return $lifted;
    }

    /**
     * A Bard node without the video sets nested in it.
     *
     * @param  mixed  $node  The node
     * @param  list<array<array-key, mixed>>  $sets  Takes each set, in order
     * @return mixed The node, or null when it held only sets
     */
    private static function withoutNestedSets(
        mixed $node,
        array &$sets
    ): mixed {
        if (! \is_array($node) || ! \is_array($node['content'] ?? null)) {
            return $node;
        }

        $found = \count($sets);
        $kept = [];

        foreach ($node['content'] as $child) {
            if (\is_array($child) && \in_array(\data_get($child, 'attrs.values.type'), [VideoSetType::YOUTUBE, VideoSetType::VIMEO], true)) {
                // A set takes no marks
                unset($child['marks']);
                $sets[] = $child;

                continue;
            }

            $child = self::withoutNestedSets($child, $sets);

            if ($child !== null) {
                $kept[] = $child;
            }
        }

        if (\count($sets) === $found) {
            return $node;
        }

        return $kept === [] ? null : [...$node, 'content' => $kept];
    }

    /**
     * The video an `<iframe>` address plays.
     *
     * @param  string  $address  The address
     * @return ?array{type: string, url: string} The set and its address, or null for anything but one YouTube or Vimeo video
     */
    private static function video(
        string $address
    ): ?array {
        $video = VideoSetType::resolve($address);

        // `VideoSetType` reads the first word of any YouTube path as an id. An id has 11
        // characters, and so does the `videoseries` of a playlist
        return match ($video['type'] ?? null) {
            VideoSetType::VIMEO => $video,
            VideoSetType::YOUTUBE => \preg_match('~\?v=(?!videoseries$)[A-Za-z0-9_-]{11}$~D', $video['url']) === 1 ? $video : null,
            default => null,
        };
    }

    /**
     * The markup Bard reads a video set from, as an embed block's is.
     *
     * @param  array{type: string, url: string}  $video  The video
     * @param  string  $title  The `<iframe>`'s title
     * @param  string  $classes  The classes of the `<div>` around it
     * @return string The markup
     */
    private static function setMarkup(
        array $video,
        string $title,
        string $classes
    ): string {
        // The set has no title field, so the title is its caption
        $caption = \preg_replace('~^Video:\s+~', '', $title) ?? $title;

        $values = [
            'embed_mode' => VideoSetType::EMBED_MODE_SIMPLE,
            'url' => $video['url'],
            'aspect_ratio' => '16by9',
            'align' => Alignment::translate($classes, false),
        ];

        // Both are text that is no number, so a loose comparison gives the same
        // owner: @joshdaugherty, review: 2027-06-30
        // @pest-mutate-ignore: TrueToFalse
        $isPlayerTitle = \in_array(\strtolower($caption), self::PLAYER_TITLES, true);

        if ($caption !== '' && ! $isPlayerTitle) {
            $values['caption'] = $caption;
        }

        $markup = '<div data-set-type="'.$video['type'].'"'.SetMarkupNonce::attribute();

        foreach ($values as $handle => $value) {
            $markup .= " data-set-attr-{$handle}=\"".\htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8').'"';
        }

        return $markup.'></div>';
    }

    /**
     * The value of an attribute, decoded and trimmed.
     *
     * @param  string  $attributes  The attributes of an opening tag
     * @param  string  $name  The attribute's name
     * @return string The value, empty when the tag does not have it
     */
    private static function attribute(
        string $attributes,
        string $name
    ): string {
        \preg_match('~(?<![^\s"\'])'.$name.'\s*=\s*(?|"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))~i', $attributes, $match);

        return \trim(\html_entity_decode($match[1] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * The address of each video set in Bard content, at any depth.
     *
     * @param  array<array-key, mixed>  $content  The Bard content
     * @return list<string> The addresses
     */
    private static function videoAddresses(
        array $content
    ): array {
        $addresses = [];

        \array_walk_recursive($content, static function (mixed $value, int|string $key) use (&$addresses): void {
            if ($key === 'url' && \is_string($value)) {
                $addresses[] = $value;
            }
        });

        return $addresses;
    }

    /**
     * Reports each `<video>` file that the Bard content does not hold (#1405).
     *
     * @param  string  $html  The content
     * @param  array<int|string, mixed>  $bardContent  The Bard content it gave
     */
    private static function reportFiles(
        string $html,
        array $bardContent
    ): void {
        \preg_match_all('~<!--.*?-->(*SKIP)(*FAIL)|<video\b'.self::ATTRIBUTES.'>(.*?)(?:</video>|$)~is', $html, $videos, PREG_SET_ORDER);

        foreach ($videos as $video) {
            $address = self::attribute($video[1], 'src');

            // The file can be named by an element in the video
            if ($address === '' && \preg_match('~<source\b'.self::ATTRIBUTES.'>~is', $video[2], $source) === 1) {
                $address = self::attribute($source[1], 'src');
            }

            $output = \json_encode($bardContent, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            $warning = [
                'page_link' => ProcessingContext::getWordPressPageLink() ?? '',
                'video_address' => $address,
                'reason' => 'A video file is not imported.',
            ];

            if (
                ($address === '' || ! \str_contains((string) $output, $address))
                && ! \in_array($warning, ImportWarningManager::getWarnings('content', 'videos_not_imported'), true)
            ) {
                ImportWarningManager::addWarning('content', 'videos_not_imported', $warning);
            }
        }
    }

    /**
     * Names an `<iframe>` in the run's summary, once per page and address.
     *
     * Content in a group or an accordion is converted on its own and again as part of
     * the page, so the same `<iframe>` comes here twice.
     *
     * @param  string  $address  The address
     * @param  string  $reason  Why it was not imported
     */
    private static function addWarning(
        string $address,
        string $reason
    ): void {
        $form = ProcessingContext::getFormConfigContext();
        $warning = [
            'page_link' => $form === null
                ? ProcessingContext::getWordPressPageLink() ?? ''
                : "form {$form['form_id']}, {$form['source']} \"{$form['source_name']}\"",
            'iframe_address' => $address,
        ];

        foreach (ImportWarningManager::getWarnings('content', self::WARNING_TYPE) as $recorded) {
            if (\is_array($recorded) && \array_intersect_key($recorded, $warning) === $warning) {
                return;
            }
        }

        ImportWarningManager::addWarning('content', self::WARNING_TYPE, [...$warning, 'reason' => $reason]);
    }
}
