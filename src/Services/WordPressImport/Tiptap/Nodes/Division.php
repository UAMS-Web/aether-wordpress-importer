<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Tiptap\Nodes;

use DOMNode;
use Tiptap\Core\Node;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Tiptap\Editor;

/**
 * A `<div>`, kept only while HTML is parsed.
 *
 * Tiptap reads through an element no extension knows, which joins the text of two
 * neighboring `<div>`s. This node keeps their edges until `Editor` has put line
 * breaks there; Bard has no such node, so `Editor` then removes it (#1393).
 *
 * @see  Editor
 */
class Division extends Node
{
    /**
     * The name of the node type for Tiptap.
     *
     * @var mixed
     */
    public static $name = 'division';

    /**
     * Defines the HTML this node is read from.
     *
     * The priority is below the default, so a set's own `<div data-set-type>` is
     * still read as a set. A `<div>` in a code block is read through, because code
     * holds its own line breaks.
     *
     * @return array<int, array<string, mixed>> The parsing rules
     */
    public function parseHTML(): array
    {
        return [
            [
                'tag' => 'div',
                'priority' => 10,
                'getAttrs' => static fn (DOMNode $node): ?bool => self::isInCode($node) ? false : null,
            ],
        ];
    }

    /**
     * Report whether a node sits in a `<pre>`.
     *
     * @param  DOMNode  $node  The node to look above
     * @return bool True when one of its ancestors is a `<pre>`
     */
    private static function isInCode(
        DOMNode $node
    ): bool {
        for ($parent = $node->parentNode; $parent instanceof DOMNode; $parent = $parent->parentNode) {
            if ($parent->nodeName === 'pre') {
                return true;
            }
        }

        return false;
    }
}
