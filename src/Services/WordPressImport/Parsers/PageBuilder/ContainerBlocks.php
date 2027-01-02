<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\PageBuilder;

use DOMComment;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\Processors\WpDetailsBlockProcessor;

/**
 * Takes the blocks of a page out of the WordPress blocks that only hold other blocks (#1405).
 *
 * The page builder converts the blocks at the top of a page. A picture, table, video or
 * quote inside a Group block is not at the top, so it was read as plain HTML and lost.
 * Moving each held block up to where its container was gives it the same conversion as a
 * block outside one.
 */
final class ContainerBlocks
{
    /**
     * The opening or closing comment of a block that holds other blocks.
     */
    private const string COMMENT = '~^/?wp:(?:group|columns|column|details|media-text|cover)(?:\s|$)~';

    /**
     * The classes WordPress gives the elements of those blocks.
     */
    private const array CLASSES = [
        'wp-block-group',
        'wp-block-group__inner-container',
        'wp-block-columns',
        'wp-block-column',
        'wp-block-details',
        'wp-block-media-text',
        'wp-block-media-text__content',
        'wp-block-cover',
        'wp-block-cover__inner-container',
    ];

    /**
     * The classes of the picture a Media & Text or Cover block has of its own.
     */
    private const array PICTURE_CLASSES = [
        'wp-block-media-text__media',
        'wp-block-cover__image-background',
    ];

    /**
     * Replaces each container of a page with the blocks it holds, in order.
     *
     * @param  DOMElement  $body  The element with the page's blocks, changed in place
     */
    public static function unwrap(
        DOMElement $body
    ): void {
        // Collect before moving anything, since a Details block reads what precedes it
        $blocks = self::blocks($body);

        $body->replaceChildren(...$blocks);
    }

    /**
     * The nodes of an element, with those of a container in the container's place.
     *
     * @param  DOMElement  $parent  The element
     * @return list<DOMNode> The nodes
     */
    private static function blocks(
        DOMElement $parent
    ): array {
        $blocks = [];
        $section = null;

        foreach ([...$parent->childNodes] as $node) {
            // Leave all of an ACF block as it is, since its own parser reads its blocks
            if ($section instanceof DOMComment) {
                $blocks[] = $node;
                $section = $node === $section ? null : $section;

                continue;
            }

            // Drop the line breaks WordPress writes between a block's comment and its element.
            // The walk reads none of them, but a parser that skips "the comment and the
            // element" would stop one node short and the block would print twice
            if ($node instanceof DOMText && \trim($node->data) === '') {
                continue;
            }

            if ($node instanceof DOMComment) {
                // The comments of a container go with it
                if (\preg_match(self::COMMENT, \trim($node->data)) !== 1) {
                    $blocks[] = $node;
                    $section = self::closingComment($node);
                }

                continue;
            }

            if ($node instanceof DOMElement && self::hasClass($node, self::PICTURE_CLASSES)) {
                \array_push($blocks, ...self::picture($node));

                continue;
            }

            if ($node instanceof DOMElement && self::hasClass($node, self::CLASSES)) {
                self::convertSummary($node);
                \array_push($blocks, ...self::background($node), ...self::blocks($node));

                continue;
            }

            $blocks[] = $node;
        }

        return $blocks;
    }

    /**
     * The comment that closes an ACF block.
     *
     * @param  DOMComment  $comment  A block's opening comment
     * @return ?DOMComment The closing comment, or null when the block is another kind or has none
     */
    private static function closingComment(
        DOMComment $comment
    ): ?DOMComment {
        if (\preg_match('~^wp:(acf/\S+)(?:\s.*)?(?<!/)$~s', \trim($comment->data), $block) !== 1) {
            return null;
        }

        for ($node = $comment->nextSibling; $node instanceof DOMNode; $node = $node->nextSibling) {
            if ($node instanceof DOMComment && \trim($node->data) === '/wp:'.$block[1]) {
                return $node;
            }
        }

        return null;
    }

    /**
     * A container's own picture as an Image block.
     *
     * @param  DOMElement  $picture  The `<figure>` or `<img>`
     * @return list<DOMNode> The block's nodes, or the element itself when it holds no picture
     */
    private static function picture(
        DOMElement $picture
    ): array {
        // A Cover block can show its picture as a background, and a Media & Text block can
        // hold a video file in place of a picture
        if ($picture->nodeName !== 'img' && $picture->getElementsByTagName('img')->length === 0) {
            $background = self::background($picture);

            return $background === [] ? [$picture] : $background;
        }

        $document = self::documentOf($picture);
        $figure = $picture;

        if ($picture->nodeName === 'img') {
            $figure = $document->createElement('figure');
            $figure->appendChild($picture->cloneNode());
        }

        return [$document->createComment(' wp:image {} '), $figure, $document->createComment(' /wp:image ')];
    }

    /**
     * The picture an element has as its background, as an Image block.
     *
     * @param  DOMElement  $element  The element
     * @return list<DOMNode> The block's nodes, or none when it has no such picture
     */
    private static function background(
        DOMElement $element
    ): array {
        if (\preg_match('~background-image:\s*url\(([^)]+)\)~', $element->getAttribute('style'), $address) !== 1) {
            return [];
        }

        $image = self::documentOf($element)->createElement('img');
        $image->setAttribute('src', $address[1]);
        $image->setAttribute('alt', $element->getAttribute('aria-label'));

        // The attachment's id, which finds the file whatever its address
        if (\preg_match('~\bwp-image-\d+\b~', $element->getAttribute('class'), $id) === 1) {
            $image->setAttribute('class', $id[0]);
        }

        return self::picture($image);
    }

    /**
     * Turns the summary of a Details block into a heading.
     *
     * @param  DOMElement  $container  The container's element
     */
    private static function convertSummary(
        DOMElement $container
    ): void {
        foreach ([...$container->childNodes] as $summary) {
            if ($summary->nodeName !== 'summary') {
                continue;
            }

            $heading = self::documentOf($container)->createElement('h'.(new WpDetailsBlockProcessor)->summaryHeadingLevel($container));
            $heading->append(...$summary->childNodes);
            $container->replaceChild($heading, $summary);
        }
    }

    /**
     * The document an element is in.
     *
     * @param  DOMElement  $element  The element
     */
    private static function documentOf(
        DOMElement $element
    ): DOMDocument {
        /** @var DOMDocument $document Only an element made on its own has none, and these are read from a page */
        $document = $element->ownerDocument;

        return $document;
    }

    /**
     * Whether an element has one of the classes.
     *
     * @param  DOMElement  $element  The element
     * @param  list<string>  $classes  The classes
     * @return bool True when it has one
     */
    private static function hasClass(
        DOMElement $element,
        array $classes
    ): bool {
        return \array_intersect(\explode(' ', $element->getAttribute('class')), $classes) !== [];
    }
}
