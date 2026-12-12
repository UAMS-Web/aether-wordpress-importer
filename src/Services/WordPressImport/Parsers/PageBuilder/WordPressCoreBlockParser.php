<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\PageBuilder;

use DOMNode;
use DOMNodeList;
use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\Blocks\EmbeddedFormParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\Blocks\RssBlockParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\TextProcessor;

/**
 * Parses WordPress core blocks into Statamic page_builder replicator sets.
 *
 * Handles WordPress core blocks (wp:rss, etc.), and the native blocks of plugins
 * that map to a page builder set (the two uamswp-embedded-forms blocks), in mixed
 * content scenarios. Delegates parsing to specialized
 * block parsers and supports single-line and multi-line JSON attributes in XML
 * comments. Returns parsed sets for PageBuilderParser to order.
 */
class WordPressCoreBlockParser
{
    /**
     * Instance of RssBlockParser for parsing wp:rss blocks.
     */
    private RssBlockParser $rssBlockParser;

    /**
     * Instance of EmbeddedFormParser for parsing the uamswp-embedded-forms blocks.
     */
    private EmbeddedFormParser $embeddedFormParser;

    /**
     * Constructs a new WordPressCoreBlockParser instance with its dependencies.
     *
     * Initializes parsers for each supported WordPress core block type. Optionally
     * accepts custom instances for dependency injection, defaulting to new instances.
     *
     * @param  ?RssBlockParser  $rssBlockParser  Optional parser for wp:rss blocks
     */
    public function __construct(?RssBlockParser $rssBlockParser = null)
    {
        // Initialize rssBlockParser with provided instance or create new one
        $this->rssBlockParser = $rssBlockParser ?? new RssBlockParser;

        // Initialize the parser for the uamswp-embedded-forms blocks
        $this->embeddedFormParser = new EmbeddedFormParser;
    }

    /**
     * Parses a DOM node into page_builder-compatible WordPress core block content.
     *
     * Processes XML comment nodes containing WordPress core block definitions
     * (e.g., wp:rss), delegating to the appropriate block parser based on the block
     * type. Returns a result array indicating whether the node was processed, how
     * many nodes to skip, and the parsed replicator set (if any). Supports both
     * self-closing and paired WordPress core blocks with JSON attributes.
     *
     * @param  DOMNode  $node  The current DOM node to parse (typically an XML comment)
     * @param  int  $index  The index of the current node in the node list
     * @param  DOMNodeList<DOMNode>  $nodes  The full list of nodes for context
     * @param  string  $site  The Statamic site handle for asset paths (e.g., 'student_information_system')
     * @param  AssetImporter  $assetImporter  Instance for importing images or linked files
     * @param  OutputInterface  $output  Console output for logging
     * @param  array<int|string, mixed>  $attachments  Array of SimpleXMLElement attachment objects from the WordPress XML
     * @param  array<int|string, mixed>  $terms  Array of SimpleXMLElement term objects from the WordPress XML
     * @param  ?string  $pageSlug  The page slug (optional)
     * @return array{processed: bool, skipCount: int, set: ?array<int|string, mixed>} Result with processed status, skip count, and replicator set
     */
    public function parseNode(
        DOMNode $node,
        int $index,
        DOMNodeList $nodes,
        string $site,
        AssetImporter $assetImporter,
        OutputInterface $output,
        array $attachments = [],
        array $terms = [],
        ?string $pageSlug = null
    ): array {
        // Initialize processed flag to false
        $processed = false;

        // Initialize skip count to zero
        $skipCount = 0;

        // Initialize set to null
        $set = null;

        // Check if node is an XML comment node
        if ($node->nodeType === XML_COMMENT_NODE) {
            // Trim whitespace from comment value
            $nodeValue = $node->nodeValue;
            // Empty text and the mutation sentinel contain neither JSON braces nor
            // the supported block prefix, so both leave a nullable comment unprocessed.
            // @pest-mutate-ignore: EmptyStringToNotEmpty
            $comment = is_string($nodeValue) ? \trim($nodeValue) : '';

            // Initialize attributes array
            $attributes = [];

            // Initialize the attribute JSON, which a comment may not carry
            $completeJson = null;

            // ---
            // Check if comment contains JSON attributes
            // ---

            // Find the first opening brace after the block type
            $bracePos = \strpos(
                $comment,
                '{'
            );

            // Check if opening brace was found
            if ($bracePos !== false) {
                // Extract everything from the first brace to the end
                $jsonString = \substr(
                    $comment,
                    $bracePos
                );

                // ---
                // Use TextProcessor's extractCompleteJson to properly handle nested JSON objects
                // and string literals
                // ---
                $completeJson = TextProcessor::extractCompleteJson(
                    $jsonString,
                    $site,
                    'core/rss',
                    $pageSlug
                );

                // Decode JSON attributes from comment; the extracted JSON is never
                // empty, since it starts at the brace found above
                $decodedAttributes = \json_decode(
                    $completeJson,
                    true
                );
                $attributes = is_array($decodedAttributes)
                    ? $decodedAttributes
                    : [];
            }

            // Check if comment is a wp:rss block
            if (
                \preg_match(
                    '/^wp:rss/',
                    $comment
                ) === 1
            ) {
                // Parse wp:rss block
                $set = $this->rssBlockParser->parse(
                    $attributes,
                    $site,
                    $assetImporter,
                    $output,
                    $attachments
                );

                // Mark block as processed
                $processed = true;

                // Set skip count to 1 for self-closing block
                $skipCount = 1;
            }

            // ---
            // Parse either uamswp-embedded-forms block into its page builder set. A block
            // with no form address, or attributes that do not decode, is processed
            // without a set, and reported.
            // ---
            $embeddedFormBlock = EmbeddedFormParser::blockNameOf($comment);

            if ($embeddedFormBlock !== null) {
                $set = $this->embeddedFormParser->parseComment(
                    $embeddedFormBlock,
                    $completeJson,
                    $pageSlug
                );

                $processed = true;

                // A self-closing block spans its comment; a paired one runs through its closing comment
                $skipCount = \str_ends_with($comment, '/')
                    ? 1
                    : $this->countThroughClosingComment($nodes, $index, $embeddedFormBlock);
            }
        }

        // Return result array with processed status, skip count, and set
        return [
            'processed' => $processed,
            'skipCount' => $skipCount,
            'set' => $set,
        ];
    }

    /**
     * Counts the nodes from a paired block's opening comment through its closing one.
     *
     * A block whose closing comment is missing spans its opening comment alone, so
     * the content after it is still parsed.
     *
     * @param  DOMNodeList<DOMNode>  $nodes  The full list of nodes
     * @param  int  $index  The index of the opening comment
     * @param  string  $blockName  The block's name, such as uamswp/embedded-form
     * @return int The number of nodes the block spans
     */
    private function countThroughClosingComment(
        DOMNodeList $nodes,
        int $index,
        string $blockName
    ): int {
        // Start after the opening comment. Starting at the opening comment itself
        // finds nothing more, since it is never a closing comment.
        // @pest-mutate-ignore: DecrementInteger
        $i = $index + 1;

        // Reading one index past the last node finds nothing more either, since
        // item() gives null past the end.
        // @pest-mutate-ignore: SmallerToSmallerOrEqual
        while ($i < $nodes->length) {
            $node = $nodes->item($i);

            // Stop at the comment that closes exactly this block. Inside the loop's
            // bound item() never gives null and a comment's value is never null, so
            // the type check and the cast only narrow the types for PHPStan.
            // @pest-mutate-ignore: InstanceOfToTrue, RemoveStringCast
            if (
                $node instanceof DOMNode
                && $node->nodeType === XML_COMMENT_NODE
                && \trim((string) $node->nodeValue) === '/wp:'.$blockName
            ) {
                return $i - $index + 1;
            }

            // Counting down instead never reaches the loop's bound, so the run can only
            // hang rather than give a wrong count, which a test cannot assert.
            // @pest-mutate-ignore: PostIncrementToPostDecrement
            $i++;
        }

        return 1;
    }
}
