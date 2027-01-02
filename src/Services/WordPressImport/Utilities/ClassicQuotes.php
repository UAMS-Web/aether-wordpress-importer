<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities;

use Closure;
use DOMComment;
use DOMElement;
use DOMNode;

/**
 * Marks each `<blockquote>` typed outside a Quote block as that block.
 *
 * The Classic editor writes a quote as a bare `<blockquote>`. With a Quote
 * block's comments around it, `QuoteProcessor` makes the same `pull_quote` set
 * of it (#1410). One that holds what the set cannot is left as it is, and a Quote
 * block that does becomes one, so that none of its content is lost.
 */
class ClassicQuotes
{
    /**
     * The elements a `<blockquote>` can hold and still become a set.
     *
     * @var list<string>
     */
    private const array CONTENT = [
        'p', 'br', 'cite', 'a', 'strong', 'b', 'em', 'i', 'u', 's', 'del', 'sub', 'sup', 'small', 'span',
    ];

    /**
     * The elements whose content a quote set leaves out.
     *
     * @var list<string>
     */
    private const array LOST = [
        'ul', 'ol', 'dl', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'img', 'table', 'pre',
    ];

    /**
     * Whether the field being written takes no quote set.
     */
    // PCOV records no line for a property's default, so no test can reach a mutant of it
    // owner: @joshdaugherty, review: 2027-06-30
    // @pest-mutate-ignore: FalseToTrue
    private static bool $withoutSets = false;

    /**
     * Converts content for a field that takes no quote set, so each quote in it stays text.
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
     * Puts a Quote block's comments around each bare `<blockquote>` an element holds.
     *
     * @param  DOMElement  $parent  The element whose children are read
     */
    public static function mark(
        DOMElement $parent
    ): void {
        self::release($parent);

        // Leave the text as it is where the field takes no set
        if (self::$withoutSets || VideoIframes::isWithoutSets()) {
            return;
        }

        foreach (\iterator_to_array($parent->getElementsByTagName('blockquote')) as $quote) {
            // A block reads its own content, and a quote deeper down is read with its own parent
            if ($quote->parentNode === $parent && ! self::isInBlock($quote) && self::fitsSet($quote)) {
                self::markQuote($quote, $parent);
            }
        }
    }

    /**
     * Takes the comments off each Quote block whose set would leave out some of its content.
     *
     * @param  DOMElement  $parent  The element whose quotes are read, at any depth
     */
    private static function release(
        DOMElement $parent
    ): void {
        foreach ($parent->getElementsByTagName('blockquote') as $quote) {
            $opening = self::commentBeside($quote, 'previousSibling', '~^\s*wp:quote(?![\w/-])~');

            if ($opening instanceof DOMComment && \array_intersect(self::tagsIn($quote), self::LOST) !== []) {
                $opening->remove();
                self::commentBeside($quote, 'nextSibling', '~^\s*/wp:quote\s*$~')?->remove();
            }
        }
    }

    /**
     * The comment beside a node, past any whitespace, where its text matches.
     *
     * @param  DOMNode  $node  The node
     * @param  'previousSibling'|'nextSibling'  $direction  Which way to look
     * @param  non-empty-string  $pattern  The pattern its text has to match
     */
    private static function commentBeside(
        DOMNode $node,
        string $direction,
        string $pattern
    ): ?DOMComment {
        do {
            $node = $direction === 'nextSibling' ? $node->nextSibling : $node->previousSibling;
        } while ($node instanceof DOMNode && \trim($node->textContent) === '');

        return $node instanceof DOMComment && \preg_match($pattern, $node->data) === 1 ? $node : null;
    }

    /**
     * Whether a block that began ahead of a node is still open there. An HTML block does
     * not count, since it reads nothing itself.
     *
     * @param  DOMNode  $node  The node
     */
    private static function isInBlock(
        DOMNode $node
    ): bool {
        $ended = 0;

        // Going back, each block that ended hides the one that began it
        for ($before = $node->previousSibling; $before instanceof DOMNode; $before = $before->previousSibling) {
            if (
                ! $before instanceof DOMComment
                || \preg_match('~^\s*(/?)wp:(?!html(?![\w/-]))[a-z0-9/_-]+(?!.*/\s*$)~s', $before->data, $block) !== 1
            ) {
                continue;
            }

            $ended += $block[1] === '/' ? 1 : -1;

            if ($ended < 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * The names of the elements inside another, at any depth.
     *
     * @param  DOMElement  $element  The element
     * @return list<string> Their names
     */
    private static function tagsIn(
        DOMElement $element
    ): array {
        $tags = [];

        foreach ($element->getElementsByTagName('*') as $inside) {
            $tags[] = $inside->nodeName;
        }

        return $tags;
    }

    /**
     * Whether a quote set can hold all of a `<blockquote>`, which has to be more than an author.
     *
     * @param  DOMElement  $quote  The `<blockquote>`
     */
    private static function fitsSet(
        DOMElement $quote
    ): bool {
        $cites = $quote->getElementsByTagName('cite');

        // The set names one author
        return \array_diff(self::tagsIn($quote), self::CONTENT) === []
            && $cites->length < 2
            && self::letters($quote->textContent) !== self::letters($cites->item(0)->textContent ?? '');
    }

    /**
     * Writes a `<blockquote>` as the Quote block holds it.
     *
     * @param  DOMElement  $quote  The `<blockquote>`
     * @param  DOMElement  $parent  The element that holds it
     */
    private static function markQuote(
        DOMElement $quote,
        DOMElement $parent
    ): void {
        self::moveAuthor($quote);
        self::wrapText($quote);

        $quote->setAttribute('class', \trim($quote->getAttribute('class').' wp-block-quote'));
        $parent->insertBefore(new DOMComment(' wp:quote '), $quote);
        $parent->insertBefore(new DOMComment(' /wp:quote '), $quote->nextSibling);
    }

    /**
     * Takes a `<cite>` at the end of the quote out of its text, and keeps any other as text.
     *
     * @param  DOMElement  $quote  The `<blockquote>`
     */
    private static function moveAuthor(
        DOMElement $quote
    ): void {
        $cite = $quote->getElementsByTagName('cite')->item(0);

        if ($cite === null) {
            return;
        }

        // A `<cite>` with text after it names a work inside the sentence
        if (self::hasTextAfter($cite, $quote)) {
            $cite->replaceWith(...$cite->childNodes);

            return;
        }

        $line = $cite->parentNode ?? $quote;

        $before = $cite->previousSibling;

        // Drop the line breaks that set the author apart from the text
        while ($before !== null && self::letters($before->textContent) === '') {
            $blank = $before;
            $before = $before->previousSibling;
            $line->removeChild($blank);
        }

        $quote->appendChild($cite);
    }

    /**
     * Puts each run of loose text in a `<blockquote>` into a paragraph.
     *
     * @param  DOMElement  $quote  The `<blockquote>`
     */
    private static function wrapText(
        DOMElement $quote
    ): void {
        $paragraph = null;

        foreach (\iterator_to_array($quote->childNodes) as $node) {
            if ($node->nodeName === 'p' || $node->nodeName === 'cite') {
                $paragraph = null;
            } elseif ($paragraph instanceof DOMElement) {
                $paragraph->appendChild($node);
            } elseif (self::letters($node->textContent) !== '') {
                // Start a paragraph at the first text, not at the space around one
                $paragraph = new DOMElement('p');
                $quote->insertBefore($paragraph, $node);
                $paragraph->appendChild($node);
            }
        }
    }

    /**
     * Whether any text follows a node inside the quote.
     *
     * @param  DOMNode  $node  The node
     * @param  DOMElement  $quote  The `<blockquote>`
     */
    private static function hasTextAfter(
        DOMNode $node,
        DOMElement $quote
    ): bool {
        for ($holder = $node; $holder !== $quote; $holder = $holder->parentNode ?? $quote) {
            for ($next = $holder->nextSibling; $next instanceof DOMNode; $next = $next->nextSibling) {
                if (self::letters($next->textContent) !== '') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * A text without any space, a non-breaking one included.
     *
     * @param  string  $text  The text
     */
    private static function letters(
        string $text
    ): string {
        return \preg_replace('/[\s\x{00A0}]+/u', '', $text) ?? $text;
    }
}
