<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\Processors;

use DOMElement;
use Statamic\Facades\Fieldset;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;

/**
 * Finds out whether WordPress centers the text of a table's cells (#1426).
 *
 * The `table` set has one switch for all of its cells, so it can hold a table that is
 * centered throughout, and not one that centers only some of its cells.
 */
class TableCentering
{
    /**
     * The handle of the switch.
     */
    public const string FIELD = 'center_cells';

    /**
     * The fieldset of the site's table set.
     */
    private const string TABLE_SET = 'aether-tables::uamsweb_set_table';

    /**
     * Whether to switch the centering on for a table.
     *
     * A table that centers only some of its text is reported, as the set cannot hold it.
     *
     * @param  DOMElement  $table  The table element
     */
    public static function applies(
        DOMElement $table
    ): bool {
        $cells = self::cells($table);

        // The header does not decide: the set styles it, and the switch centers it too
        if ($cells['body'] !== [] && \array_filter($cells['body']) === $cells['body']) {
            // Looking for a fieldset of an add-on the site lacks throws, so ask first whether it is there
            return Fieldset::exists(self::TABLE_SET)
                && Fieldset::findOrFail(self::TABLE_SET)->hasField(self::FIELD) === true;
        }

        if (\array_filter([...$cells['head'], ...$cells['body']]) !== []) {
            self::report();
        }

        return false;
    }

    /**
     * Reads which of the table's own cells with text are centered.
     *
     * @param  DOMElement  $table  The table element
     * @return array{head: list<bool>, body: list<bool>} For each cell with text, whether it is centered
     */
    private static function cells(
        DOMElement $table
    ): array {
        $cells = ['head' => [], 'body' => []];
        $isFirst = true;

        foreach (TableProcessor::childElements($table, ['tr', 'thead', 'tbody', 'tfoot']) as $section) {
            // A row can stand in the table without a section around it
            $rows = $section->tagName === 'tr' ? [$section] : TableProcessor::childElements($section, ['tr']);

            foreach ($rows as $row) {
                // A first row of nothing but header cells is a header row without a thead
                $isHead = $section->tagName === 'thead' || ($isFirst && TableProcessor::childElements($row, ['td']) === []);
                $isFirst = false;

                foreach (TableProcessor::childElements($row, ['td', 'th']) as $cell) {
                    // A cell without text shows no alignment; a non-breaking space is no text
                    if (\preg_match('/[^\s\x{A0}]/u', $cell->textContent) === 1) {
                        // The nearest element that states an alignment decides
                        $alignment = self::alignmentOf($cell)
                            ?? self::alignmentOf($row)
                            ?? self::alignmentOf($section)
                            ?? self::alignmentOf($table);

                        $cells[$isHead ? 'head' : 'body'][] = $alignment === 'center';
                    }
                }
            }
        }

        return $cells;
    }

    /**
     * Reads the text alignment an element states, as a browser would: a style outranks a
     * class, and a class outranks the attribute.
     *
     * @param  DOMElement  $element  The element
     * @return ?string The alignment, in lower case, or null without one
     */
    private static function alignmentOf(
        DOMElement $element
    ): ?string {
        if (\preg_match('/^(?:.*;)?\s*text-align\s*:\s*([a-z-]+)/is', $element->getAttribute('style'), $match) === 1) {
            return \strtolower($match[1]);
        }

        if (\preg_match('/(?<![\w-])(?:has-text-align|text)-(left|center|right)(?![\w-])/', $element->getAttribute('class'), $match) === 1) {
            return $match[1];
        }

        // On a table, the attribute places the table itself and not its text
        if ($element->nodeName === 'table') {
            return null;
        }

        $attribute = \strtolower(\trim($element->getAttribute('align')));

        return $attribute === '' ? null : $attribute;
    }

    /**
     * Reports a table that centers only some of its text, once for each page.
     */
    private static function report(): void
    {
        $warning = [
            'page_link' => ProcessingContext::getWordPressPageLink() ?? '',
            'reason' => 'WordPress centers some cells of a table and not others. The table set '
                .'can only center all of them, so none of its cells is centered.',
        ];

        // More than one pass can read the same table
        $same = \array_filter(
            ImportWarningManager::getWarnings('content', 'table_partly_centered'),
            static fn (mixed $existing): bool => $existing === $warning
        );

        if ($same === []) {
            ImportWarningManager::addWarning('content', 'table_partly_centered', $warning);
        }
    }
}
