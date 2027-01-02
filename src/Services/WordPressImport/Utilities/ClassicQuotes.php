<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities;

use Closure;
use DOMComment;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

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

        $open = [];

        foreach (\iterator_to_array($parent->childNodes) as $node) {
            // Follow which blocks are open, since a block reads its own content
            if ($node instanceof DOMComment) {
                $open = self::openBlocks($open, \trim($node->data));
            }

            if (
                $node instanceof DOMElement
                && $node->nodeName === 'blockquote'
                && $open === []
                && self::fitsSet($node)
            ) {
                self::markQuote($node, $parent);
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
            $opening = self::blockComment($quote->previousSibling, 'previousSibling');

            if (! $opening instanceof DOMComment || \preg_match('~^\s*wp:quote(?![\w/-])~', $opening->data) !== 1) {
                continue;
            }

            foreach ($quote->getElementsByTagName('*') as $element) {
                if (\in_array($element->nodeName, self::LOST, true)) {
                    $closing = self::blockComment($quote->nextSibling, 'nextSibling');
                    $opening->remove();

                    if ($closing instanceof DOMComment && \trim($closing->data) === '/wp:quote') {
                        $closing->remove();
                    }

                    break;
                }
            }
        }
    }

    /**
     * The comment beside a node, past any whitespace.
     *
     * @param  ?DOMNode  $node  The node to start at
     * @param  'previousSibling'|'nextSibling'  $direction  Which way to go on
     */
    private static function blockComment(
        ?DOMNode $node,
        string $direction
    ): ?DOMComment {
        while ($node instanceof DOMText && \trim($node->data) === '') {
            $node = $direction === 'nextSibling' ? $node->nextSibling : $node->previousSibling;
        }

        return $node instanceof DOMComment ? $node : null;
    }

    /**
     * The blocks open after a comment, without the HTML block, which reads nothing itself.
     *
     * @param  list<string>  $open  The blocks open before it
     * @param  string  $comment  The comment's text
     * @return list<string> The blocks open after it
     */
    private static function openBlocks(
        array $open,
        string $comment
    ): array {
        if (\preg_match('~^(/?)wp:([a-z0-9/_-]+)~', $comment, $block) !== 1 || $block[2] === 'html') {
            return $open;
        }

        if ($block[1] === '/') {
            return \array_slice($open, 0, -1);
        }

        return \str_ends_with($comment, '/') ? $open : [...$open, $block[2]];
    }

    /**
     * Whether a quote set can hold all of a `<blockquote>`.
     *
     * @param  DOMElement  $quote  The `<blockquote>`
     */
    private static function fitsSet(
        DOMElement $quote
    ): bool {
        foreach ($quote->getElementsByTagName('*') as $element) {
            if (! \in_array($element->nodeName, self::CONTENT, true)) {
                return false;
            }
        }

        // The set names one author
        $cites = $quote->getElementsByTagName('cite');
        $author = $cites->item(0);

        return $cites->length < 2
            && self::hasText($quote->textContent)
            && \trim($quote->textContent) !== \trim($author->textContent ?? '');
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
        $document = $quote->ownerDocument;

        if (! $document instanceof DOMDocument) {
            return;
        }

        self::moveAuthor($quote);
        self::wrapText($quote, $document);

        $quote->setAttribute('class', \trim($quote->getAttribute('class').' wp-block-quote'));
        $parent->insertBefore($document->createComment(' wp:quote '), $quote);
        $parent->insertBefore($document->createComment(' /wp:quote '), $quote->nextSibling);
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

        if (! $cite instanceof DOMElement) {
            return;
        }

        // A `<cite>` with text after it names a work inside the sentence
        if (! \str_ends_with(\rtrim($quote->textContent), \trim($cite->textContent)) || self::hasTextAfter($cite, $quote)) {
            while ($cite->firstChild instanceof DOMNode) {
                $cite->parentNode?->insertBefore($cite->firstChild, $cite);
            }

            $cite->parentNode?->removeChild($cite);

            return;
        }

        // Drop the line breaks that set the author apart from the text
        while (
            ($before = $cite->previousSibling) instanceof DOMNode
            && ($before->nodeName === 'br' || ($before instanceof DOMText && ! self::hasText($before->data)))
        ) {
            $before->parentNode?->removeChild($before);
        }

        $quote->appendChild($cite);
    }

    /**
     * Puts each run of loose text in a `<blockquote>` into a paragraph.
     *
     * @param  DOMElement  $quote  The `<blockquote>`
     * @param  DOMDocument  $document  Its document
     */
    private static function wrapText(
        DOMElement $quote,
        DOMDocument $document
    ): void {
        $paragraph = null;

        foreach (\iterator_to_array($quote->childNodes) as $node) {
            if (\in_array($node->nodeName, ['p', 'cite'], true)) {
                $paragraph = null;

                continue;
            }

            // Start a paragraph at the first text, not at the space around one
            if ($paragraph === null) {
                if (! self::hasText($node->textContent)) {
                    continue;
                }

                $paragraph = $document->createElement('p');
                $quote->insertBefore($paragraph, $node);
            }

            $paragraph->appendChild($node);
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
        while ($node instanceof DOMNode && ! $node->isSameNode($quote)) {
            for ($next = $node->nextSibling; $next instanceof DOMNode; $next = $next->nextSibling) {
                if (self::hasText($next->textContent)) {
                    return true;
                }
            }

            $node = $node->parentNode;
        }

        return false;
    }

    /**
     * Whether a text holds more than space.
     *
     * @param  ?string  $text  The text
     */
    private static function hasText(
        ?string $text
    ): bool {
        return \preg_match('/[^\s\x{00A0}]/u', $text ?? '') === 1;
    }
}
