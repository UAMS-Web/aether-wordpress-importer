<?php

declare(strict_types=1);

/**
 * Data provider for Formidable Forms block import tests.
 *
 * @return array<string, array<string, string>> Test cases with formId, blockAttributes, and expectedFormId
 */
function formidableFormsBlockImportProvider(): array
{
    return [
        'simple form block' => [
            'formId' => '1',
            'blockAttributes' => '{"formId":"1","title":false,"description":false}',
            'expectedFormId' => '1',
        ],
        'form block with styling' => [
            'formId' => '2',
            'blockAttributes' => '{"formId":"2","title":true,"description":true}',
            'expectedFormId' => '2',
        ],
        'form block with advanced options' => [
            'formId' => '3',
            'blockAttributes' => '{"formId":"3","title":false,"description":false,"ajax":true,"tabindex":"99"}',
            'expectedFormId' => '3',
        ],
    ];
}

/**
 * Data provider for Formidable Forms shortcode import tests.
 *
 * @return array<string, array<string, string>> Test cases with shortcode and expectedFormId
 */
function formidableFormsShortcodeImportProvider(): array
{
    return [
        'simple shortcode' => [
            'shortcode' => '[formidable id="1"]',
            'expectedFormId' => '1',
        ],
        'shortcode with multiple attributes' => [
            'shortcode' => '[formidable id="2" title="true" description="false" ajax="true"]',
            'expectedFormId' => '2',
        ],
        'shortcode wrapped in paragraph' => [
            'shortcode' => '<p>[formidable id="3"]</p>',
            'expectedFormId' => '3',
        ],
    ];
}

/**
 * Data provider for landing page form variant tests.
 *
 * @return array<string, array{variant: string, formId: string, blockAttributes: ?string, expectedSlug: string}>
 */
function formidableLandingPageFormVariantsProvider(): array
{
    // Set the data provider for landing page form variants
    return [
        'form block direct' => [
            'variant' => 'block_direct',
            'formId' => '1',
            'blockAttributes' => '{"formId":"1","title":false,"description":false}',
            'expectedSlug' => 'form-block-direct-page',
        ],
        'form shortcode block direct' => [
            'variant' => 'shortcode_block_direct',
            'formId' => '1',
            'blockAttributes' => null,
            'expectedSlug' => 'form-shortcode-block-direct-page',
        ],
        'form shortcode text direct' => [
            'variant' => 'shortcode_text_direct',
            'formId' => '1',
            'blockAttributes' => null,
            'expectedSlug' => 'form-shortcode-text-direct-page',
        ],
        'form block in section block' => [
            'variant' => 'block_section',
            'formId' => '1',
            'blockAttributes' => '{"formId":"1","title":false,"description":false}',
            'expectedSlug' => 'form-block-section-page',
        ],
        'form shortcode block in section block' => [
            'variant' => 'shortcode_block_section',
            'formId' => '1',
            'blockAttributes' => null,
            'expectedSlug' => 'form-shortcode-block-section-page',
        ],
        'form shortcode text in content block' => [
            'variant' => 'shortcode_text_content',
            'formId' => '1',
            'blockAttributes' => null,
            'expectedSlug' => 'form-shortcode-text-content-page',
        ],
    ];
}

/**
 * Data provider for basic page form variants.
 *
 * @return array<string, array{variant: string, formId: string, blockAttributes: ?string, expectedSlug: string}>
 */
function formidableBasicPageFormVariantsProvider(): array
{
    // Set the data provider for basic page form variants
    return [
        'form block direct' => [
            'variant' => 'block_direct',
            'formId' => '1',
            'blockAttributes' => '{"formId":"1","title":false,"description":false}',
            'expectedSlug' => 'form-block-direct-page',
        ],
        'form shortcode block direct' => [
            'variant' => 'shortcode_block_direct',
            'formId' => '1',
            'blockAttributes' => null,
            'expectedSlug' => 'form-shortcode-block-direct-page',
        ],
        'form shortcode text direct' => [
            'variant' => 'shortcode_text_direct',
            'formId' => '1',
            'blockAttributes' => null,
            'expectedSlug' => 'form-shortcode-text-direct-page',
        ],
    ];
}
