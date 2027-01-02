<?php

declare(strict_types=1);

use Statamic\Entries\Entry;
use Statamic\Fields\Field;

/**
 * Deep-merge YAML validation case data while preserving the base array shape.
 *
 * @template T of array{base_test_name: string, xml_parameters: array{postType: string, entryVariantType: string, contentEncoded: ?string, postFormatNicename: ?string, postFormatValue: ?string, includeBoilerplate: ?string, newsReleasePdfUrl: ?string}, yaml_assertions: array<string, array{field: string, value: mixed, type: string}>}
 *
 * @param  T  $base
 * @param  array<string, mixed>  $overrides
 * @return T
 */
function postReplaceYamlCase(
    array $base,
    array $overrides
): array {
    /** @var T */
    return array_replace_recursive(
        $base,
        $overrides
    );
}

/**
 * Base YAML validation fixture shared by post import field tests.
 *
 * @return array{
 *     base_test_name: string,
 *     xml_parameters: array{
 *         postType: string,
 *         entryVariantType: string,
 *         contentEncoded: ?string,
 *         postFormatNicename: ?string,
 *         postFormatValue: ?string,
 *         includeBoilerplate: ?string,
 *         newsReleasePdfUrl: ?string,
 *     },
 *     yaml_assertions: array<string, array{field: string, value: mixed, type: string}>,
 * }
 */
function postYamlValidationBase(): array
{
    return [
        'base_test_name' => '',
        'xml_parameters' => [
            'postType' => 'post',
            'entryVariantType' => 'standard_v01',
            'contentEncoded' => null,
            'postFormatNicename' => null,
            'postFormatValue' => null,
            'includeBoilerplate' => null,
            'newsReleasePdfUrl' => null,
        ],
        'yaml_assertions' => [
            'blueprint' => [
                'field' => 'blueprint',
                'value' => 'post',
                'type' => 'string',
            ],
            'title' => [
                'field' => 'title',
                'value' => 'Sample Blog Post',
                'type' => 'string',
            ],
            'password protected' => [
                'field' => 'password_protected',
                'value' => false,
                'type' => 'boolean',
            ],
            'slug' => [
                'field' => 'slug',
                'value' => 'standard-post-entry-v01',
                'type' => 'string',
            ],
            'short title' => [
                'field' => 'title_short',
                'value' => 'SEO Title for Sample Blog Post',
                'type' => 'string',
            ],
            'excerpt' => [
                'field' => 'excerpt',
                'value' => 'This is a sample blog post excerpt',
                'type' => 'string',
            ],
            'featured image 16:9' => [
                'field' => 'featured_image_16_9',
                'value' => 'default/2020-05-fpo_200.jpg',
                'type' => 'string',
            ],
            // The variant XML credits the featured-image attachment, so the imported
            // entry must carry the toggle that surfaces that credit (wordpress-importer-archive#543).
            'featured image credit query' => [
                'field' => 'featured_image_credit_query',
                'value' => true,
                'type' => 'boolean',
            ],
            'stick this post to the front page' => [
                'field' => 'sticky_query',
                'value' => false,
                'type' => 'boolean',
            ],
            'hide author information' => [
                'field' => 'hide_creator_query',
                'value' => true,
                'type' => 'boolean',
            ],
            // ---
            // A `post_categories` COLLECTION-ENTRY id, generated per import, so
            // it is matched by shape rather than by value — a 36-character UUID.
            // The handle is plural and the value is an id, not a site-prefixed
            // slug: both changed when the destination became a collection (wordpress-importer-archive#422).
            // ---
            'post categories' => [
                'field' => 'post_categories',
                'value' => ['#rowId(36)'],
                'type' => 'array',
            ],
            // Tags import as `post_tags` COLLECTION entries too (wordpress-importer-archive#1220), so this
            // is an entry id matched by shape, like the categories above
            'post tags' => [
                'field' => 'post_tags',
                'value' => ['#rowId(36)'],
                'type' => 'array',
            ],
            'include boilerplate' => [
                'field' => 'boilerplate_query',
                'value' => false,
                'type' => 'boolean',
            ],
            'header scripts' => [
                'field' => 'scripts_head',
                'value' => [
                    'code' => '<script>console.log("Head script");</script>',
                    'mode' => 'htmlmixed',
                ],
                'type' => 'array',
            ],
            'body scripts' => [
                'field' => 'scripts_body',
                'value' => [
                    'code' => '<script>console.log("Body script");</script>',
                    'mode' => 'htmlmixed',
                ],
                'type' => 'array',
            ],
            'body scripts position' => [
                'field' => 'scripts_body_position',
                'value' => 'bottom',
                'type' => 'string',
            ],
            'noindex' => [
                'field' => 'robots_index_meta',
                'value' => true,
                'type' => 'boolean',
            ],
            'nofollow' => [
                'field' => 'robots_follow_meta',
                'value' => true,
                'type' => 'boolean',
            ],
            'noodp' => [
                'field' => 'robots_odp_meta',
                'value' => true,
                'type' => 'boolean',
            ],
            'noimageindex' => [
                'field' => 'robots_imageindex_meta',
                'value' => true,
                'type' => 'boolean',
            ],
            'noarchive' => [
                'field' => 'robots_archive_meta',
                'value' => true,
                'type' => 'boolean',
            ],
            'nosnippet' => [
                'field' => 'robots_snippet_meta',
                'value' => true,
                'type' => 'boolean',
            ],
            'canonical url' => [
                'field' => 'robots_canonical_meta',
                'value' => 'https://example.com/canonical-url',
                'type' => 'string',
            ],
        ],
    ];
}

/**
 * Data provider for individual YAML field validation tests.
 *
 * Each field is tested separately to make it easier to identify
 * which specific fields are failing during import validation.
 *
 * @return array<string, array<string, mixed>> Array of test cases with field name, expected value, and data type
 */
function postYamlFieldValidationProvider(): array
{
    $base = postYamlValidationBase();

    // wpautop content
    $standard_post_v01 = $base;
    $standard_post_v01['base_test_name'] = 'standard post v01';
    $standard_post_v01['yaml_assertions']['content'] = [
        'field' => 'content',
        'value' => [
            [
                'type' => 'paragraph',
                'content' => [
                    [
                        'type' => 'text',
                        'text' => 'Lorem ipsum dolor sit amet consectetuer.',
                    ],
                ],
            ],
            [
                'type' => 'paragraph',
                'content' => [
                    [
                        'type' => 'text',
                        'text' => 'Aenean commodo ligula eget dolor.',
                    ],
                ],
            ],
            [
                'type' => 'paragraph',
                'content' => [
                    [
                        'type' => 'text',
                        'text' => 'Aenean massa cum sociis natoque penatibus.',
                    ],
                ],
            ],
        ],
        'type' => 'array',
    ];

    // Gutenberg content
    $standard_post_v02 = $standard_post_v01;
    $standard_post_v02['base_test_name'] = 'standard post v02';
    $standard_post_v02['xml_parameters']['entryVariantType'] = 'standard_v02';
    $standard_post_v02['xml_parameters']['contentEncoded'] = '<!-- wp:paragraph -->
<p>Lorem ipsum dolor sit amet consectetuer.</p>
<!-- /wp:paragraph -->

<!-- wp:paragraph -->
<p>Aenean commodo ligula eget dolor.</p>
<!-- /wp:paragraph -->

<!-- wp:paragraph -->
<p>Aenean massa cum sociis natoque penatibus.</p>
<!-- /wp:paragraph -->';
    $standard_post_v02['yaml_assertions']['slug']['value'] = 'standard-post-entry-v02';

    // Vimeo embed block
    $standard_post_v03 = $standard_post_v01;
    $standard_post_v03['base_test_name'] = 'standard post v03 (vimeo embed)';
    $standard_post_v03['xml_parameters']['entryVariantType'] = 'standard_v03';
    $standard_post_v03['xml_parameters']['contentEncoded'] = '<!-- wp:paragraph -->
<p>Lorem ipsum dolor sit amet consectetuer.</p>
<!-- /wp:paragraph -->

<!-- wp:core-embed/vimeo {"url":"https://vimeo.com/336892869","type":"video","providerNameSlug":"vimeo","align":"wide","className":"wp-embed-aspect-16-9 wp-has-aspect-ratio"} -->
<figure class="wp-block-embed-vimeo alignwide wp-block-embed is-type-video is-provider-vimeo wp-embed-aspect-16-9 wp-has-aspect-ratio"><div class="wp-block-embed__wrapper">
https://vimeo.com/336892869
</div></figure>
<!-- /wp:core-embed/vimeo -->

<!-- wp:paragraph -->
<p>Aenean massa cum sociis natoque penatibus.</p>
<!-- /wp:paragraph -->';
    $standard_post_v03['yaml_assertions']['slug']['value'] = 'standard-post-entry-v03';
    $standard_post_v03['yaml_assertions']['content'] = [
        'field' => 'content',
        'value' => [
            [
                'type' => 'paragraph',
                'content' => [
                    [
                        'type' => 'text',
                        'text' => 'Lorem ipsum dolor sit amet consectetuer.',
                    ],
                ],
            ],
            [
                'type' => 'set',
                'attrs' => [
                    'id' => '#rowId(8)',
                    'values' => [
                        // `UAMS-Web/uams-statamic-archive#589` retired the `video` set for
                        // three platform-specific ones, with a `url` handle and an
                        // `embed_mode` toggle (wordpress-importer-archive#298)
                        'type' => 'vimeo',
                        'embed_mode' => 'simple',
                        'url' => 'https://vimeo.com/336892869',
                        'aspect_ratio' => '16by9',
                        'align' => 'alignwide',
                    ],
                ],
            ],
            [
                'type' => 'paragraph',
                'content' => [
                    [
                        'type' => 'text',
                        'text' => 'Aenean massa cum sociis natoque penatibus.',
                    ],
                ],
            ],
        ],
        'type' => 'array',
    ];

    // YouTube embed block
    $standard_post_v04 = $standard_post_v01;
    $standard_post_v04['base_test_name'] = 'standard post v04 (youtube embed)';
    $standard_post_v04['xml_parameters']['entryVariantType'] = 'standard_v04';
    $standard_post_v04['xml_parameters']['contentEncoded'] = '<!-- wp:paragraph -->
<p>Lorem ipsum dolor sit amet consectetuer.</p>
<!-- /wp:paragraph -->

<!-- wp:core-embed/youtube {"url":"https://www.youtube.com/watch?v=dQw4w9WgXcQ","type":"video","providerNameSlug":"youtube","align":"wide","className":""} -->
<figure class="wp-block-embed-youtube alignwide wp-block-embed is-type-video is-provider-youtube"><div class="wp-block-embed__wrapper">
https://www.youtube.com/watch?v=dQw4w9WgXcQ
</div></figure>
<!-- /wp:core-embed/youtube -->

<!-- wp:paragraph -->
<p>Aenean massa cum sociis natoque penatibus.</p>
<!-- /wp:paragraph -->';
    $standard_post_v04['yaml_assertions']['slug']['value'] = 'standard-post-entry-v04';
    $standard_post_v04['yaml_assertions']['content'] = [
        'field' => 'content',
        'value' => [
            [
                'type' => 'paragraph',
                'content' => [
                    [
                        'type' => 'text',
                        'text' => 'Lorem ipsum dolor sit amet consectetuer.',
                    ],
                ],
            ],
            [
                'type' => 'set',
                'attrs' => [
                    'id' => '#rowId(8)',
                    'values' => [
                        // `UAMS-Web/uams-statamic-archive#589` retired the `video` set for
                        // three platform-specific ones, with a `url` handle and an
                        // `embed_mode` toggle (wordpress-importer-archive#298)
                        'type' => 'youtube',
                        'embed_mode' => 'simple',
                        'url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
                        'aspect_ratio' => '16by9',
                        'align' => 'alignwide',
                    ],
                ],
            ],
            [
                'type' => 'paragraph',
                'content' => [
                    [
                        'type' => 'text',
                        'text' => 'Aenean massa cum sociis natoque penatibus.',
                    ],
                ],
            ],
        ],
        'type' => 'array',
    ];

    // Gallery block
    $standard_post_v05 = $standard_post_v01;
    $standard_post_v05['base_test_name'] = 'standard post v05 (gallery block)';
    $standard_post_v05['xml_parameters']['entryVariantType'] = 'standard_v05';
    $standard_post_v05['xml_parameters']['contentEncoded'] = '<!-- wp:paragraph -->
<p>Lorem ipsum dolor sit amet consectetuer.</p>
<!-- /wp:paragraph -->

<!-- wp:gallery {"ids":[456,457,458],"columns":3,"linkTo":"media"} -->
<figure class="wp-block-gallery columns-3 is-cropped"><ul class="blocks-gallery-grid"><li class="blocks-gallery-item"><figure><a href="https://communications.uams.edu/web/wp-content/uploads/sites/2/2020/05/fpo_200.jpg"><imgsrc="https://communications.uams.edu/web/wp-content/uploads/sites/2/2020/05/fpo_200.jpg"alt="Foo bar baz qux" data-id="456" class="wp-image-456" /></a></figure></li><li class="blocks-gallery-item"><figure><a href="https://communications.uams.edu/web/wp-content/uploads/sites/2/2020/05/fpo_100.jpg"><imgsrc="https://communications.uams.edu/web/wp-content/uploads/sites/2/2020/05/fpo_100.jpg"alt="Quux" data-id="457" class="wp-image-457" /></a></figure></li><li class="blocks-gallery-item"><figure><a href="https://communications.uams.edu/web/wp-content/uploads/sites/2/2020/05/fpo_400.jpg"><imgsrc="https://communications.uams.edu/web/wp-content/uploads/sites/2/2020/05/fpo_400.jpg"alt="Corge grault" data-id="458" class="wp-image-458" /></a></figure></li></ul></figure>
<!-- /wp:gallery -->

<!-- wp:paragraph -->
<p>Aenean massa cum sociis natoque penatibus.</p>
<!-- /wp:paragraph -->';
    $standard_post_v05['yaml_assertions']['slug']['value'] = 'standard-post-entry-v05';
    $standard_post_v05['yaml_assertions']['content'] = [
        'field' => 'content',
        'value' => [
            [
                'type' => 'paragraph',
                'content' => [
                    [
                        'type' => 'text',
                        'text' => 'Lorem ipsum dolor sit amet consectetuer.',
                    ],
                ],
            ],
            [
                'type' => 'set',
                'attrs' => [
                    'id' => '#rowId(8)',
                    'values' => [
                        'type' => 'gallery',
                        'heading' => 'Image Gallery',
                        'images' => [
                            'default/2020-05-fpo_200.jpg',
                            'default/2020-05-fpo_100.jpg',
                            'default/2020-05-fpo_400.jpg',
                        ],
                        'more_query' => false,
                    ],
                ],
            ],
            [
                'type' => 'paragraph',
                'content' => [
                    [
                        'type' => 'text',
                        'text' => 'Aenean massa cum sociis natoque penatibus.',
                    ],
                ],
            ],
        ],
        'type' => 'array',
    ];

    // Gallery shortcode block
    $standard_post_v06 = $standard_post_v01;
    $standard_post_v06['base_test_name'] = 'standard post v06 (gallery shortcode)';
    $standard_post_v06['xml_parameters']['entryVariantType'] = 'standard_v06';
    $standard_post_v06['xml_parameters']['contentEncoded'] = '<!-- wp:paragraph -->
<p>Lorem ipsum dolor sit amet consectetuer.</p>
<!-- /wp:paragraph -->

<!-- wp:shortcode -->
[gallery ids="456,457,458"]
<!-- /wp:shortcode -->

<!-- wp:paragraph -->
<p>Aenean massa cum sociis natoque penatibus.</p>
<!-- /wp:paragraph -->';
    $standard_post_v06['yaml_assertions']['slug']['value'] = 'standard-post-entry-v06';
    $standard_post_v06['yaml_assertions']['content'] = [
        'field' => 'content',
        'value' => [
            [
                'type' => 'paragraph',
                'content' => [
                    [
                        'type' => 'text',
                        'text' => 'Lorem ipsum dolor sit amet consectetuer.',
                    ],
                ],
            ],
            [
                'type' => 'set',
                'attrs' => [
                    'id' => '#rowId(8)',
                    'values' => [
                        'type' => 'gallery',
                        'heading' => 'Image Gallery',
                        'images' => [
                            'default/2020-05-fpo_200.jpg',
                            'default/2020-05-fpo_100.jpg',
                            'default/2020-05-fpo_400.jpg',
                        ],
                        'more_query' => false,
                    ],
                ],
            ],
            [
                'type' => 'paragraph',
                'content' => [
                    [
                        'type' => 'text',
                        'text' => 'Aenean massa cum sociis natoque penatibus.',
                    ],
                ],
            ],
        ],
        'type' => 'array',
    ];

    // UAMS Gallery ACF block
    $standard_post_v07 = $standard_post_v01;
    $standard_post_v07['base_test_name'] = 'standard post v07 (uams gallery acf block)';
    $standard_post_v07['xml_parameters']['entryVariantType'] = 'standard_v07';
    $standard_post_v07['xml_parameters']['contentEncoded'] = '<!-- wp:paragraph -->
<p>Lorem ipsum dolor sit amet consectetuer.</p>
<!-- /wp:paragraph -->

<!-- wp:acf/uams-gallery {"name":"acf/uams-gallery","data":{"gallery_heading":"Foo Bar Baz","_gallery_heading":"field_gallery_heading_b","gallery_hide_heading":"0","_gallery_hide_heading":"field_gallery_hide_heading_b","gallery_description":"Lorem ipsum dolor sit amet, consectetuer adipiscing elit. Aenean commodo ligula eget dolor.\r\n\r\nAenean massa. Cum sociis natoque penatibus et magnis dis parturient montes, nascetur ridiculus mus.","_gallery_description":"field_gallery_description_b","gallery_columns":"3","_gallery_columns":"field_gallery_columns_b","gallery_images":["456","457","458"],"_gallery_images":"field_gallery_images_b","gallery_crop":"1.3333","_gallery_crop":"field_gallery_crop_b","gallery_background_color":"bg-auto","_gallery_background_color":"field_gallery_background_color_b","gallery_modal":"1","_gallery_modal":"field_gallery_modal_b","gallery_more":"1","_gallery_more":"field_gallery_more_b","gallery_more_text":"Would you like to see more photos like this?","_gallery_more_text":"field_gallery_more_text_b","gallery_more_button_text":"View More Photos","_gallery_more_button_text":"field_gallery_more_button_text_b","gallery_more_button_url":{"title":"","url":"https://statamic.dev/","target":"_blank"},"_gallery_more_button_url":"field_gallery_more_button_url_b","gallery_more_button_description":"View More Photos Like This","_gallery_more_button_description":"field_gallery_more_button_description_b","geo_valid":"false","_geo_valid":"field_gallery_geo_valid_b"},"align":"full","mode":"auto"} /-->

<!-- wp:paragraph -->
<p>Aenean massa cum sociis natoque penatibus.</p>
<!-- /wp:paragraph -->';
    $standard_post_v07['yaml_assertions']['slug']['value'] = 'standard-post-entry-v07';
    $standard_post_v07['yaml_assertions']['content'] = [
        'field' => 'content',
        'value' => [
            [
                'type' => 'paragraph',
                'content' => [
                    [
                        'type' => 'text',
                        'text' => 'Lorem ipsum dolor sit amet consectetuer.',
                    ],
                ],
            ],
            [
                'type' => 'set',
                'attrs' => [
                    'id' => '#rowId(8)',
                    'values' => [
                        'type' => 'gallery',
                        'heading' => 'Foo Bar Baz',
                        'images' => [
                            'default/2020-05-fpo_200.jpg',
                            'default/2020-05-fpo_100.jpg',
                            'default/2020-05-fpo_400.jpg',
                        ],
                        'more_query' => true,
                        'description' => [
                            [
                                'type' => 'paragraph',
                                'content' => [
                                    [
                                        'type' => 'text',
                                        'text' => 'Lorem ipsum dolor sit amet, consectetuer adipiscing elit. Aenean commodo ligula eget dolor.',
                                    ],
                                ],
                            ],
                            [
                                'type' => 'paragraph',
                                'content' => [
                                    [
                                        'type' => 'text',
                                        'text' => 'Aenean massa. Cum sociis natoque penatibus et magnis dis parturient montes, nascetur ridiculus mus.',
                                    ],
                                ],
                            ],
                        ],
                        'more_heading' => 'Would you like to see more photos like this?',
                        'more_button_text' => 'View More Photos',
                        'more_button_url' => 'https://statamic.dev/',
                        'more_button_target' => true,
                        'more_button_link_description' => 'View More Photos Like This',
                    ],
                ],
            ],
            [
                'type' => 'paragraph',
                'content' => [
                    [
                        'type' => 'text',
                        'text' => 'Aenean massa cum sociis natoque penatibus.',
                    ],
                ],
            ],
        ],
        'type' => 'array',
    ];

    // Featured image block
    $standard_post_v08 = $standard_post_v01;
    $standard_post_v08['base_test_name'] = 'standard post v08 (featured image)';
    $standard_post_v08['xml_parameters']['entryVariantType'] = 'standard_v08';
    $standard_post_v08['xml_parameters']['contentEncoded'] = '<!-- wp:paragraph -->
<p>Lorem ipsum dolor sit amet consectetuer.</p>
<!-- /wp:paragraph -->

<!-- wp:post-featured-image /-->

<!-- wp:paragraph -->
<p>Aenean massa cum sociis natoque penatibus.</p>
<!-- /wp:paragraph -->';
    $standard_post_v08['yaml_assertions']['slug']['value'] = 'standard-post-entry-v08';
    $standard_post_v08['yaml_assertions']['content'] = [
        'field' => 'content',
        'value' => [
            [
                'type' => 'paragraph',
                'content' => [
                    [
                        'type' => 'text',
                        'text' => 'Lorem ipsum dolor sit amet consectetuer.',
                    ],
                ],
            ],
            [
                'type' => 'set',
                'attrs' => [
                    'id' => '#rowId(8)',
                    'values' => [
                        'type' => 'image',
                        'image' => 'default/2020-05-fpo_200.jpg',
                        'align' => 'aligncenter',
                        // Off, as on WordPress (#1428)
                        'display_media_credit' => false,
                    ],
                ],
            ],
            [
                'type' => 'paragraph',
                'content' => [
                    [
                        'type' => 'text',
                        'text' => 'Aenean massa cum sociis natoque penatibus.',
                    ],
                ],
            ],
        ],
        'type' => 'array',
    ];

    // Preformatted block
    $standard_post_v09 = $standard_post_v01;
    $standard_post_v09['base_test_name'] = 'standard post v09 (preformatted block)';
    $standard_post_v09['xml_parameters']['entryVariantType'] = 'standard_v09';
    $standard_post_v09['xml_parameters']['contentEncoded'] = '<!-- wp:paragraph -->
<p>Lorem ipsum dolor sit amet consectetuer.</p>
<!-- /wp:paragraph -->

<!-- wp:preformatted -->
<pre class="wp-block-preformatted">You came alive at dawn, craving speed,
          eager to clock time and distance.
                Arms and legs pumping faster, ever faster,
            pressing through boundaries real or imagined,
            you relished each strident strike
           against the concrete maze of city streets.
</pre>
<!-- /wp:preformatted -->

<!-- wp:paragraph -->
<p>Aenean massa cum sociis natoque penatibus.</p>
<!-- /wp:paragraph -->';
    $standard_post_v09['yaml_assertions']['slug']['value'] = 'standard-post-entry-v09';
    $standard_post_v09['yaml_assertions']['content'] = [
        'field' => 'content',
        'value' => [
            [
                'type' => 'paragraph',
                'content' => [
                    [
                        'type' => 'text',
                        'text' => 'Lorem ipsum dolor sit amet consectetuer.',
                    ],
                ],
            ],
            [
                'type' => 'codeBlock',
                'attrs' => [
                    'language' => 'null',
                ],
                'content' => [
                    [
                        'type' => 'text',
                        'text' => <<<'EOT'
                                You came alive at dawn, craving speed,
                                          eager to clock time and distance.
                                                Arms and legs pumping faster, ever faster,
                                            pressing through boundaries real or imagined,
                                            you relished each strident strike
                                           against the concrete maze of city streets.
                                EOT
                    ],
                ],
            ],
            [
                'type' => 'paragraph',
                'content' => [
                    [
                        'type' => 'text',
                        'text' => 'Aenean massa cum sociis natoque penatibus.',
                    ],
                ],
            ],
        ],
        'type' => 'array',
    ];

    // wpautop content
    $news_release_v01 = postReplaceYamlCase(
        $base,
        [
            'base_test_name' => 'news release post',
            'xml_parameters' => [
                'postType' => 'post',
                'entryVariantType' => 'news_release_v01',
                'includeBoilerplate' => null,
                'newsReleasePdfUrl' => null,
            ],
            'yaml_assertions' => [
                'blueprint' => [
                    'value' => 'news_release',
                ],
                'content' => [
                    'field' => 'content',
                    'value' => [
                        [
                            'type' => 'paragraph',
                            'content' => [
                                [
                                    'type' => 'text',
                                    'text' => 'LITTLE ROCK — Lorem ipsum dolor sit amet consectetuer.',
                                ],
                            ],
                        ],
                        [
                            'type' => 'paragraph',
                            'content' => [
                                [
                                    'type' => 'text',
                                    'text' => 'Aenean commodo ligula eget dolor.',
                                ],
                            ],
                        ],
                        [
                            'type' => 'paragraph',
                            'content' => [
                                [
                                    'type' => 'text',
                                    'text' => 'Aenean massa cum sociis natoque penatibus.',
                                ],
                            ],
                        ],
                    ],
                    'type' => 'array',
                ],
                'slug' => [
                    'value' => 'news-release-post-entry-v01',
                ],
                // ---
                // The host regenerates this PDF on save and overwrites the field, so the
                // expectation is the GENERATED artefact, not the imported one (wordpress-importer-archive#611).
                //
                // `NewsReleasePdfGenerator` writes `{Y-m-d}_{slug}.pdf` at the container
                // ROOT — no `default/` prefix — as a single-element list. The old
                // expectation was stale on all three counts: shape, prefix and filename.
                // The date is the publish date in the Statamic *display* timezone, which
                // is deliberately not `app.timezone`; see that class's docblock.
                // ---
                'news release pdf' => [
                    'field' => 'news_release_pdf',
                    'value' => ['2024-06-12_news-release-post-entry-v01.pdf'],
                    'type' => 'array',
                ],
            ],
        ]
    );

    // The news release fixtures set include_boilerplate=1, so the importer maps
    // boilerplate_query to true (the base default is false for standard posts).
    $news_release_v01['yaml_assertions']['include boilerplate']['value'] = true;

    // Gutenberg content
    $news_release_v02 = $news_release_v01;
    $news_release_v02['base_test_name'] = 'news release post v02';
    $news_release_v02['xml_parameters']['entryVariantType'] = 'news_release_v02';
    $news_release_v02['xml_parameters']['contentEncoded'] = '<!-- wp:paragraph -->
<p>LITTLE ROCK — Lorem ipsum dolor sit amet consectetuer.</p>
<!-- /wp:paragraph -->

<!-- wp:paragraph -->
<p>Aenean commodo ligula eget dolor.</p>
<!-- /wp:paragraph -->

<!-- wp:paragraph -->
<p>Aenean massa cum sociis natoque penatibus.</p>
<!-- /wp:paragraph -->';
    $news_release_v02['yaml_assertions']['content']['value'] = $news_release_v01['yaml_assertions']['content']['value'];
    $news_release_v02['yaml_assertions']['slug']['value'] = 'news-release-post-entry-v02';

    // The generated PDF name embeds the slug, so v02 cannot inherit v01's (wordpress-importer-archive#611)
    $news_release_v02['yaml_assertions']['news release pdf']['value'] = ['2024-06-12_news-release-post-entry-v02.pdf'];

    $audio_post_v01 = postReplaceYamlCase(
        $base,
        [
            'base_test_name' => 'audio post v01',
            'xml_parameters' => [
                'postType' => 'post',
                'entryVariantType' => 'audio_v01',
                'contentEncoded' => null,
                'postFormatNicename' => null,
                'postFormatValue' => null,
            ],
            'yaml_assertions' => [
                'blueprint' => [
                    'value' => 'audio',
                ],
                'intro' => [
                    'field' => 'intro',
                    'value' => [
                        [
                            'type' => 'paragraph',
                            'content' => [
                                [
                                    'type' => 'text',
                                    'text' => 'Lorem ipsum dolor sit amet, ',
                                ],
                                [
                                    'type' => 'text',
                                    'marks' => [
                                        [
                                            'type' => 'link',
                                            'attrs' => [
                                                'href' => 'https://statamic.dev/',
                                                'target' => '_blank',
                                            ],
                                        ],
                                    ],
                                    'text' => 'consectetuer adipiscing elit',
                                ],
                                [
                                    'type' => 'text',
                                    'text' => '. Aenean commodo ligula eget dolor. Aenean massa.',
                                ],
                            ],
                        ],
                        [
                            'type' => 'paragraph',
                            'content' => [
                                [
                                    'type' => 'text',
                                    'text' => 'Cum sociis natoque penatibus et magnis dis parturient montes, nascetur ridiculus mus.',
                                ],
                            ],
                        ],
                        [
                            'type' => 'paragraph',
                            'content' => [
                                [
                                    'type' => 'text',
                                    'text' => 'Donec quam felis, ultricies nec, pellentesque eu, pretium quis, sem. Nulla consequat massa quis enim.',
                                ],
                            ],
                        ],
                        [
                            'type' => 'paragraph',
                            'content' => [
                                [
                                    'type' => 'text',
                                    'text' => 'Aenean massa cum sociis natoque penatibus.',
                                ],
                            ],
                        ],
                    ],
                    'type' => 'array',
                ],
                'series' => [
                    'field' => 'series',
                    'value' => 'heres-to-your-health',
                    'type' => 'string',
                ],
                'audio segments' => [
                    'field' => 'segments',
                    'value' => [
                        [
                            'id' => '#rowId(8)',
                            'file' => 'heres-to-your-health/2024-06-12_sample-blog-post/heres-to-your-health_2024-06-12_sample-blog-post_foo-bar_123.mp3',
                            'preload' => 'metadata',
                            'loop' => false,
                            'type' => 'local_file',
                            'enabled' => true,
                        ],
                        [
                            'id' => '#rowId(8)',
                            'file' => 'heres-to-your-health/2024-06-12_sample-blog-post/heres-to-your-health_2024-06-12_sample-blog-post_baz-qux_123.mp3',
                            'preload' => 'metadata',
                            'loop' => false,
                            'type' => 'local_file',
                            'enabled' => true,
                        ],
                    ],
                    'type' => 'array',
                ],
                'slug' => [
                    'value' => 'audio-post-entry-v01',
                ],
            ],
        ]
    );
    unset($audio_post_v01['yaml_assertions']['post categories']);

    // Different spacing in the contentEncoded field, but same expected output
    $audio_post_v02 = postReplaceYamlCase(
        $audio_post_v01,
        [
            'base_test_name' => 'audio post v02',
            'xml_parameters' => [
                'entryVariantType' => 'audio_v02',
                'contentEncoded' => 'Lorem ipsum dolor sit amet, <a href="https://statamic.dev/" target="_blank">consectetuer adipiscing elit</a>. Aenean commodo ligula eget dolor. Aenean massa.

Cum sociis natoque penatibus et magnis dis parturient montes, nascetur ridiculus mus.

Donec quam felis, ultricies nec, pellentesque eu, pretium quis, sem. Nulla consequat massa quis enim.
<h3>Foo Bar</h3>
[audio mp3="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3"][/audio]
<a href="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3">Download this episode</a>

Donec pede justo, <a href="https://statamic.dev/" target="_blank">fringilla vel</a>, aliquet nec, vulputate eget, arcu. In enim justo, rhoncus ut, imperdiet a, venenatis vitae, justo.

Nullam dictum felis eu pede mollis pretium. Integer tincidunt. Cras dapibus. Vivamus elementum semper nisi.

Aenean vulputate eleifend tellus. Aenean leo ligula, porttitor eu, consequat vitae, eleifend ac, enim.

[accordion]
[section title="Transcript"]
Lorem ipsum dolor sit amet consectetuer.
[/section]
[/accordion]
<h3>Baz Qux</h3>
[audio mp3="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-09-25-Teen-Health-Vaccinations.mp3"][/audio]
<a href="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-09-25-Teen-Health-Vaccinations.mp3">Download this episode</a>
[accordion]
[section title="Transcript"]
Aenean commodo ligula eget dolor.
[/section]
[/accordion]
Aenean massa cum sociis natoque penatibus.',
            ],
            'yaml_assertions' => [
                'slug' => [
                    'value' => 'audio-post-entry-v02',
                ],
            ],
        ]
    );

    // Only one audio segment in the post
    $audio_post_v03 = $audio_post_v01;
    $audio_post_v03['base_test_name'] = 'audio post v03';
    $audio_post_v03['xml_parameters']['entryVariantType'] = 'audio_v03';
    $audio_post_v03['xml_parameters']['contentEncoded'] = '[audio mp3="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3"][/audio]
<a href="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3">Download this episode</a>

Donec pede justo, <a href="https://statamic.dev/" target="_blank">fringilla vel</a>, aliquet nec, vulputate eget, arcu. In enim justo, rhoncus ut, imperdiet a, venenatis vitae, justo.

Nullam dictum felis eu pede mollis pretium. Integer tincidunt. Cras dapibus. Vivamus elementum semper nisi.

Aenean vulputate eleifend tellus. Aenean leo ligula, porttitor eu, consequat vitae, eleifend ac, enim.

[accordion]
[section title="Transcript"]
Lorem ipsum dolor sit amet consectetuer.
[/section]
[/accordion]
Aenean massa cum sociis natoque penatibus.';
    $audio_post_v03['yaml_assertions']['intro'] = [
        'field' => 'intro',
        'value' => [
            [
                'type' => 'paragraph',
                'content' => [
                    [
                        'type' => 'text',
                        'text' => 'Donec pede justo, ',
                    ],
                    [
                        'type' => 'text',
                        'marks' => [
                            [
                                'type' => 'link',
                                'attrs' => [
                                    'href' => 'https://statamic.dev/',
                                    'target' => '_blank',
                                ],
                            ],
                        ],
                        'text' => 'fringilla vel',
                    ],
                    [
                        'type' => 'text',
                        'text' => ', aliquet nec, vulputate eget, arcu. In enim justo, rhoncus ut, imperdiet a, venenatis vitae, justo.',
                    ],
                ],
            ],
            [
                'type' => 'paragraph',
                'content' => [
                    [
                        'type' => 'text',
                        'text' => 'Nullam dictum felis eu pede mollis pretium. Integer tincidunt. Cras dapibus. Vivamus elementum semper nisi.',
                    ],
                ],
            ],
            [
                'type' => 'paragraph',
                'content' => [
                    [
                        'type' => 'text',
                        'text' => 'Aenean vulputate eleifend tellus. Aenean leo ligula, porttitor eu, consequat vitae, eleifend ac, enim.',
                    ],
                ],
            ],
            [
                'type' => 'paragraph',
                'content' => [
                    [
                        'type' => 'text',
                        'text' => 'Aenean massa cum sociis natoque penatibus.',
                    ],
                ],
            ],
        ],
        'type' => 'array',
    ];
    $audio_post_v03['yaml_assertions']['slug']['value'] = 'audio-post-entry-v03';
    $audio_post_v03['yaml_assertions']['audio segments'] = [
        'field' => 'segments',
        'value' => [
            [
                'id' => '#rowId(8)',
                'file' => 'heres-to-your-health/2024-06-12_sample-blog-post/heres-to-your-health_2024-06-12_sample-blog-post_123.mp3',
                'preload' => 'metadata',
                'loop' => false,
                'type' => 'local_file',
                'enabled' => true,
            ],
        ],
        'type' => 'array',
    ];

    // Pattern A: "wpautop intro" + "repeated <h3> segments" + "wpautop outro"
    $audio_post_v04 = $audio_post_v01;
    $audio_post_v04['base_test_name'] = 'audio post v04 (pattern a)';
    $audio_post_v04['xml_parameters']['entryVariantType'] = 'audio_v04';
    $audio_post_v04['xml_parameters']['contentEncoded'] = 'Lorem ipsum dolor sit amet, <a href="https://statamic.dev/" target="_blank">consectetuer adipiscing elit</a>. Aenean commodo ligula eget dolor. Aenean massa.

Cum sociis natoque penatibus et magnis dis parturient montes, nascetur ridiculus mus.

Donec quam felis, ultricies nec, pellentesque eu, pretium quis, sem. Nulla consequat massa quis enim.
<h3>Foo Bar</h3>
[audio mp3="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3"][/audio]

<a href="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3">Download this episode</a>

[accordion]
[section title="Transcript"]
Lorem ipsum dolor sit amet consectetuer.
[/section]
[/accordion]
<h3>Baz Qux</h3>
[audio mp3="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3"][/audio]

<a href="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3">Download this episode</a>

[accordion]
[section title="Transcript"]
Aenean commodo ligula eget dolor.
[/section]
[/accordion]
Aenean massa cum sociis natoque penatibus.';
    $audio_post_v04['yaml_assertions']['slug']['value'] = 'audio-post-entry-v04';
    $audio_post_v04['yaml_assertions']['intro']['value'] = [
        [
            'type' => 'paragraph',
            'content' => [
                [
                    'type' => 'text',
                    'text' => 'Lorem ipsum dolor sit amet, ',
                ],
                [
                    'type' => 'text',
                    'marks' => [
                        [
                            'type' => 'link',
                            'attrs' => [
                                'href' => 'https://statamic.dev/',
                                'target' => '_blank',
                            ],
                        ],
                    ],
                    'text' => 'consectetuer adipiscing elit',
                ],
                [
                    'type' => 'text',
                    'text' => '. Aenean commodo ligula eget dolor. Aenean massa.',
                ],
            ],
        ],
        [
            'type' => 'paragraph',
            'content' => [
                [
                    'type' => 'text',
                    'text' => 'Cum sociis natoque penatibus et magnis dis parturient montes, nascetur ridiculus mus.',
                ],
            ],
        ],
        [
            'type' => 'paragraph',
            'content' => [
                [
                    'type' => 'text',
                    'text' => 'Donec quam felis, ultricies nec, pellentesque eu, pretium quis, sem. Nulla consequat massa quis enim.',
                ],
            ],
        ],
        [
            'type' => 'paragraph',
            'content' => [
                [
                    'type' => 'text',
                    'text' => 'Aenean massa cum sociis natoque penatibus.',
                ],
            ],
        ],
    ];
    $audio_post_v04['yaml_assertions']['audio segments']['value'] = [
        [
            'id' => '#rowId(8)',
            'file' => 'heres-to-your-health/2024-06-12_sample-blog-post/heres-to-your-health_2024-06-12_sample-blog-post_foo-bar_123.mp3',
            'preload' => 'metadata',
            'loop' => false,
            'type' => 'local_file',
            'enabled' => true,
        ],
        [
            'id' => '#rowId(8)',
            'file' => 'heres-to-your-health/2024-06-12_sample-blog-post/heres-to-your-health_2024-06-12_sample-blog-post_baz-qux_123.mp3',
            'preload' => 'metadata',
            'loop' => false,
            'type' => 'local_file',
            'enabled' => true,
        ],
    ];

    // Pattern B: "repeated <h3> segments with <p> in accordion" + "wpautop outro"
    $audio_post_v05 = $audio_post_v01;
    $audio_post_v05['base_test_name'] = 'audio post v05 (pattern b)';
    $audio_post_v05['xml_parameters']['entryVariantType'] = 'audio_v05';
    $audio_post_v05['xml_parameters']['contentEncoded'] = '<h3>Foo Bar</h3>

[audio mp3="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3"][/audio]

<a href="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3">Download this episode</a>

[accordion]
[section title="Transcript"]
<p>Lorem ipsum dolor sit amet consectetuer.</p>
[/section]
[/accordion]

<h3>Baz Qux</h3>

[audio mp3="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3"][/audio]

<a href="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3">Download this episode</a>

[accordion]
[section title="Transcript"]
<p>Aenean commodo ligula eget dolor.</p>
[/section]
[/accordion]
Aenean massa cum sociis natoque penatibus.';
    $audio_post_v05['yaml_assertions']['slug']['value'] = 'audio-post-entry-v05';
    $audio_post_v05['yaml_assertions']['intro']['value'] = [
        [
            'type' => 'paragraph',
            'content' => [
                [
                    'type' => 'text',
                    'text' => 'Aenean massa cum sociis natoque penatibus.',
                ],
            ],
        ],
    ];
    $audio_post_v05['yaml_assertions']['audio segments']['value'] = [
        [
            'id' => '#rowId(8)',
            'file' => 'heres-to-your-health/2024-06-12_sample-blog-post/heres-to-your-health_2024-06-12_sample-blog-post_foo-bar_123.mp3',
            'preload' => 'metadata',
            'loop' => false,
            'type' => 'local_file',
            'enabled' => true,
        ],
        [
            'id' => '#rowId(8)',
            'file' => 'heres-to-your-health/2024-06-12_sample-blog-post/heres-to-your-health_2024-06-12_sample-blog-post_baz-qux_123.mp3',
            'preload' => 'metadata',
            'loop' => false,
            'type' => 'local_file',
            'enabled' => true,
        ],
    ];

    // Pattern C: "wpautop intro" + "repeated <h3> segments with segment intro" + "wpautop outro"
    $audio_post_v06 = $audio_post_v01;
    $audio_post_v06['base_test_name'] = 'audio post v06 (pattern c)';
    $audio_post_v06['xml_parameters']['entryVariantType'] = 'audio_v06';
    $audio_post_v06['xml_parameters']['contentEncoded'] = 'Lorem ipsum dolor sit amet, <a href="https://statamic.dev/" target="_blank">consectetuer adipiscing elit</a>. Aenean commodo ligula eget dolor. Aenean massa.

Cum sociis natoque penatibus et magnis dis parturient montes, nascetur ridiculus mus.

Donec quam felis, ultricies nec, pellentesque eu, pretium quis, sem. Nulla consequat massa quis enim.
<h3>Foo Bar</h3>
[audio mp3="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3"][/audio]

<a href="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3">Download this episode</a>

Donec pede justo, <a href="https://statamic.dev/" target="_blank">fringilla vel</a>, aliquet nec, vulputate eget, arcu. In enim justo, rhoncus ut, imperdiet a, venenatis vitae, justo.

Nullam dictum felis eu pede mollis pretium. Integer tincidunt. Cras dapibus. Vivamus elementum semper nisi.

Aenean vulputate eleifend tellus. Aenean leo ligula, porttitor eu, consequat vitae, eleifend ac, enim.

[accordion]
[section title="Transcript"]
Lorem ipsum dolor sit amet consectetuer.
[/section]
[/accordion]
<h3>Baz Qux</h3>
[audio mp3="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3"][/audio]

<a href="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3">Download this episode</a>

Donec pede justo, <a href="https://statamic.dev/" target="_blank">fringilla vel</a>, aliquet nec, vulputate eget, arcu. In enim justo, rhoncus ut, imperdiet a, venenatis vitae, justo.

Nullam dictum felis eu pede mollis pretium. Integer tincidunt. Cras dapibus. Vivamus elementum semper nisi.

Aenean vulputate eleifend tellus. Aenean leo ligula, porttitor eu, consequat vitae, eleifend ac, enim.

[accordion]
[section title="Transcript"]
Aenean commodo ligula eget dolor.
[/section]
[/accordion]
Aenean massa cum sociis natoque penatibus.';
    $audio_post_v06['yaml_assertions']['slug']['value'] = 'audio-post-entry-v06';
    $audio_post_v06['yaml_assertions']['intro']['value'] = [
        [
            'type' => 'paragraph',
            'content' => [
                [
                    'type' => 'text',
                    'text' => 'Lorem ipsum dolor sit amet, ',
                ],
                [
                    'type' => 'text',
                    'marks' => [
                        [
                            'type' => 'link',
                            'attrs' => [
                                'href' => 'https://statamic.dev/',
                                'target' => '_blank',
                            ],
                        ],
                    ],
                    'text' => 'consectetuer adipiscing elit',
                ],
                [
                    'type' => 'text',
                    'text' => '. Aenean commodo ligula eget dolor. Aenean massa.',
                ],
            ],
        ],
        [
            'type' => 'paragraph',
            'content' => [
                [
                    'type' => 'text',
                    'text' => 'Cum sociis natoque penatibus et magnis dis parturient montes, nascetur ridiculus mus.',
                ],
            ],
        ],
        [
            'type' => 'paragraph',
            'content' => [
                [
                    'type' => 'text',
                    'text' => 'Donec quam felis, ultricies nec, pellentesque eu, pretium quis, sem. Nulla consequat massa quis enim.',
                ],
            ],
        ],
        [
            'type' => 'paragraph',
            'content' => [
                [
                    'type' => 'text',
                    'text' => 'Aenean massa cum sociis natoque penatibus.',
                ],
            ],
        ],
    ];
    $audio_post_v06['yaml_assertions']['audio segments']['value'] = [
        [
            'id' => '#rowId(8)',
            'file' => 'heres-to-your-health/2024-06-12_sample-blog-post/heres-to-your-health_2024-06-12_sample-blog-post_foo-bar_123.mp3',
            'preload' => 'metadata',
            'loop' => false,
            'type' => 'local_file',
            'enabled' => true,
        ],
        [
            'id' => '#rowId(8)',
            'file' => 'heres-to-your-health/2024-06-12_sample-blog-post/heres-to-your-health_2024-06-12_sample-blog-post_baz-qux_123.mp3',
            'preload' => 'metadata',
            'loop' => false,
            'type' => 'local_file',
            'enabled' => true,
        ],
    ];

    // Pattern D: "intro with <p>" + "repeated <h3> segments" + "outro with <p>"
    $audio_post_v07 = $audio_post_v01;
    $audio_post_v07['base_test_name'] = 'audio post v07 (pattern d)';
    $audio_post_v07['xml_parameters']['entryVariantType'] = 'audio_v07';
    $audio_post_v07['xml_parameters']['contentEncoded'] = '<p>Lorem ipsum dolor sit amet, <a href="https://statamic.dev/" target="_blank">consectetuer adipiscing elit</a>. Aenean commodo ligula eget dolor. Aenean massa.</p>
<p>Cum sociis natoque penatibus et magnis dis parturient montes, nascetur ridiculus mus.</p>
<p>Donec quam felis, ultricies nec, pellentesque eu, pretium quis, sem. Nulla consequat massa quis enim.</p>
<h2>Broadcasts</h2>
<h3>Foo Bar</h3>
[audio mp3="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3"][/audio]

<a href="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3">Download this episode</a>

[accordion]
[section title="Transcript"]
Lorem ipsum dolor sit amet consectetuer.
[/section]
[/accordion]
<h3>Baz Qux</h3>
[audio mp3="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3"][/audio]

<a href="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3">Download this episode</a>

[accordion]
[section title="Transcript"]
Aenean commodo ligula eget dolor.
[/section]
[/accordion]
<p>Aenean massa cum sociis natoque penatibus.</p>';
    $audio_post_v07['yaml_assertions']['slug']['value'] = 'audio-post-entry-v07';
    $audio_post_v07['yaml_assertions']['intro']['value'] = [
        [
            'type' => 'paragraph',
            'content' => [
                [
                    'type' => 'text',
                    'text' => 'Lorem ipsum dolor sit amet, ',
                ],
                [
                    'type' => 'text',
                    'marks' => [
                        [
                            'type' => 'link',
                            'attrs' => [
                                'href' => 'https://statamic.dev/',
                                'target' => '_blank',
                            ],
                        ],
                    ],
                    'text' => 'consectetuer adipiscing elit',
                ],
                [
                    'type' => 'text',
                    'text' => '. Aenean commodo ligula eget dolor. Aenean massa.',
                ],
            ],
        ],
        [
            'type' => 'paragraph',
            'content' => [
                [
                    'type' => 'text',
                    'text' => 'Cum sociis natoque penatibus et magnis dis parturient montes, nascetur ridiculus mus.',
                ],
            ],
        ],
        [
            'type' => 'paragraph',
            'content' => [
                [
                    'type' => 'text',
                    'text' => 'Donec quam felis, ultricies nec, pellentesque eu, pretium quis, sem. Nulla consequat massa quis enim.',
                ],
            ],
        ],
        [
            'type' => 'paragraph',
            'content' => [
                [
                    'type' => 'text',
                    'text' => 'Aenean massa cum sociis natoque penatibus.',
                ],
            ],
        ],
    ];
    $audio_post_v07['yaml_assertions']['audio segments']['value'] = [
        [
            'id' => '#rowId(8)',
            'file' => 'heres-to-your-health/2024-06-12_sample-blog-post/heres-to-your-health_2024-06-12_sample-blog-post_foo-bar_123.mp3',
            'preload' => 'metadata',
            'loop' => false,
            'type' => 'local_file',
            'enabled' => true,
        ],
        [
            'id' => '#rowId(8)',
            'file' => 'heres-to-your-health/2024-06-12_sample-blog-post/heres-to-your-health_2024-06-12_sample-blog-post_baz-qux_123.mp3',
            'preload' => 'metadata',
            'loop' => false,
            'type' => 'local_file',
            'enabled' => true,
        ],
    ];

    // Pattern F: "single segment with no <h3> with segment intro" + "wpautop outro"
    $audio_post_v08 = $audio_post_v01;
    $audio_post_v08['base_test_name'] = 'audio post v08 (pattern f)';
    $audio_post_v08['xml_parameters']['entryVariantType'] = 'audio_v08';
    $audio_post_v08['xml_parameters']['contentEncoded'] = '[audio mp3="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3"][/audio]

<a href="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3">Download this episode</a>

Donec pede justo, <a href="https://statamic.dev/" target="_blank">fringilla vel</a>, aliquet nec, vulputate eget, arcu. In enim justo, rhoncus ut, imperdiet a, venenatis vitae, justo.

Nullam dictum felis eu pede mollis pretium. Integer tincidunt. Cras dapibus. Vivamus elementum semper nisi.

Aenean vulputate eleifend tellus. Aenean leo ligula, porttitor eu, consequat vitae, eleifend ac, enim.

[accordion]
[section title="Transcript"]
Lorem ipsum dolor sit amet consectetuer.
[/section]
[/accordion]
Aenean massa cum sociis natoque penatibus.';
    $audio_post_v08['yaml_assertions']['slug']['value'] = 'audio-post-entry-v08';
    $audio_post_v08['yaml_assertions']['intro']['value'] = [
        [
            'type' => 'paragraph',
            'content' => [
                [
                    'type' => 'text',
                    'text' => 'Donec pede justo, ',
                ],
                [
                    'type' => 'text',
                    'marks' => [
                        [
                            'type' => 'link',
                            'attrs' => [
                                'href' => 'https://statamic.dev/',
                                'target' => '_blank',
                            ],
                        ],
                    ],
                    'text' => 'fringilla vel',
                ],
                [
                    'type' => 'text',
                    'text' => ', aliquet nec, vulputate eget, arcu. In enim justo, rhoncus ut, imperdiet a, venenatis vitae, justo.',
                ],
            ],
        ],
        [
            'type' => 'paragraph',
            'content' => [
                [
                    'type' => 'text',
                    'text' => 'Nullam dictum felis eu pede mollis pretium. Integer tincidunt. Cras dapibus. Vivamus elementum semper nisi.',
                ],
            ],
        ],
        [
            'type' => 'paragraph',
            'content' => [
                [
                    'type' => 'text',
                    'text' => 'Aenean vulputate eleifend tellus. Aenean leo ligula, porttitor eu, consequat vitae, eleifend ac, enim.',
                ],
            ],
        ],
        [
            'type' => 'paragraph',
            'content' => [
                [
                    'type' => 'text',
                    'text' => 'Aenean massa cum sociis natoque penatibus.',
                ],
            ],
        ],
    ];
    $audio_post_v08['yaml_assertions']['audio segments']['value'] = [
        [
            'id' => '#rowId(8)',
            'file' => 'heres-to-your-health/2024-06-12_sample-blog-post/heres-to-your-health_2024-06-12_sample-blog-post_123.mp3',
            'preload' => 'metadata',
            'loop' => false,
            'type' => 'local_file',
            'enabled' => true,
        ],
    ];

    // Pattern G: "single segment with no <h3>" + "outro with <p>"
    $audio_post_v09 = $audio_post_v01;
    $audio_post_v09['base_test_name'] = 'audio post v09 (pattern g)';
    $audio_post_v09['xml_parameters']['entryVariantType'] = 'audio_v09';
    $audio_post_v09['xml_parameters']['contentEncoded'] = '<p>Lorem ipsum dolor sit amet, <a href="https://statamic.dev/" target="_blank">consectetuer adipiscing elit</a>. Aenean commodo ligula eget dolor. Aenean massa.</p>
<p>Cum sociis natoque penatibus et magnis dis parturient montes, nascetur ridiculus mus.</p>
<p>Donec quam felis, ultricies nec, pellentesque eu, pretium quis, sem. Nulla consequat massa quis enim.</p>
[audio mp3="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3"][/audio]
<a href="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3">Download this episode</a>
<p>Aenean massa cum sociis natoque penatibus.</p>';
    $audio_post_v09['yaml_assertions']['slug']['value'] = 'audio-post-entry-v09';
    $audio_post_v09['yaml_assertions']['intro']['value'] = [
        [
            'type' => 'paragraph',
            'content' => [
                [
                    'type' => 'text',
                    'text' => 'Lorem ipsum dolor sit amet, ',
                ],
                [
                    'type' => 'text',
                    'marks' => [
                        [
                            'type' => 'link',
                            'attrs' => [
                                'href' => 'https://statamic.dev/',
                                'target' => '_blank',
                            ],
                        ],
                    ],
                    'text' => 'consectetuer adipiscing elit',
                ],
                [
                    'type' => 'text',
                    'text' => '. Aenean commodo ligula eget dolor. Aenean massa.',
                ],
            ],
        ],
        [
            'type' => 'paragraph',
            'content' => [
                [
                    'type' => 'text',
                    'text' => 'Cum sociis natoque penatibus et magnis dis parturient montes, nascetur ridiculus mus.',
                ],
            ],
        ],
        [
            'type' => 'paragraph',
            'content' => [
                [
                    'type' => 'text',
                    'text' => 'Donec quam felis, ultricies nec, pellentesque eu, pretium quis, sem. Nulla consequat massa quis enim.',
                ],
            ],
        ],
        [
            'type' => 'paragraph',
            'content' => [
                [
                    'type' => 'text',
                    'text' => 'Aenean massa cum sociis natoque penatibus.',
                ],
            ],
        ],
    ];
    $audio_post_v09['yaml_assertions']['audio segments']['value'] = [
        [
            'id' => '#rowId(8)',
            'file' => 'heres-to-your-health/2024-06-12_sample-blog-post/heres-to-your-health_2024-06-12_sample-blog-post_123.mp3',
            'preload' => 'metadata',
            'loop' => false,
            'type' => 'local_file',
            'enabled' => true,
        ],
    ];

    // Pattern H: "single segment with no <h3>" + "wpautop outro"
    $audio_post_v10 = $audio_post_v01;
    $audio_post_v10['base_test_name'] = 'audio post v10 (pattern h)';
    $audio_post_v10['xml_parameters']['entryVariantType'] = 'audio_v10';
    $audio_post_v10['xml_parameters']['contentEncoded'] = '<p>Lorem ipsum dolor sit amet, <a href="https://statamic.dev/" target="_blank">consectetuer adipiscing elit</a>. Aenean commodo ligula eget dolor. Aenean massa.</p>
<p>Cum sociis natoque penatibus et magnis dis parturient montes, nascetur ridiculus mus.</p>
<p>Donec quam felis, ultricies nec, pellentesque eu, pretium quis, sem. Nulla consequat massa quis enim.</p>
[audio mp3="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3"][/audio]
<a href="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3">Download this episode</a>

Aenean massa cum sociis natoque penatibus.';
    $audio_post_v10['yaml_assertions']['slug']['value'] = 'audio-post-entry-v10';
    $audio_post_v10['yaml_assertions']['intro']['value'] = [
        [
            'type' => 'paragraph',
            'content' => [
                [
                    'type' => 'text',
                    'text' => 'Lorem ipsum dolor sit amet, ',
                ],
                [
                    'type' => 'text',
                    'marks' => [
                        [
                            'type' => 'link',
                            'attrs' => [
                                'href' => 'https://statamic.dev/',
                                'target' => '_blank',
                            ],
                        ],
                    ],
                    'text' => 'consectetuer adipiscing elit',
                ],
                [
                    'type' => 'text',
                    'text' => '. Aenean commodo ligula eget dolor. Aenean massa.',
                ],
            ],
        ],
        [
            'type' => 'paragraph',
            'content' => [
                [
                    'type' => 'text',
                    'text' => 'Cum sociis natoque penatibus et magnis dis parturient montes, nascetur ridiculus mus.',
                ],
            ],
        ],
        [
            'type' => 'paragraph',
            'content' => [
                [
                    'type' => 'text',
                    'text' => 'Donec quam felis, ultricies nec, pellentesque eu, pretium quis, sem. Nulla consequat massa quis enim.',
                ],
            ],
        ],
        [
            'type' => 'paragraph',
            'content' => [
                [
                    'type' => 'text',
                    'text' => 'Aenean massa cum sociis natoque penatibus.',
                ],
            ],
        ],
    ];
    $audio_post_v10['yaml_assertions']['audio segments']['value'] = [
        [
            'id' => '#rowId(8)',
            'file' => 'heres-to-your-health/2024-06-12_sample-blog-post/heres-to-your-health_2024-06-12_sample-blog-post_123.mp3',
            'preload' => 'metadata',
            'loop' => false,
            'type' => 'local_file',
            'enabled' => true,
        ],
    ];

    // Pattern I: "repeated <h3> segments with no segment intro or accordion" + "wpautop outro"
    $audio_post_v11 = $audio_post_v01;
    $audio_post_v11['base_test_name'] = 'audio post v11 (pattern i)';
    $audio_post_v11['xml_parameters']['entryVariantType'] = 'audio_v11';
    $audio_post_v11['xml_parameters']['contentEncoded'] = '<h3>Foo Bar</h3>
[audio mp3="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3"][/audio]

<a href="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3">Download this episode</a>
<h3>Baz Qux</h3>
[audio mp3="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3"][/audio]

<a href="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3">Download this episode</a>

Aenean massa cum sociis natoque penatibus.';
    $audio_post_v11['yaml_assertions']['slug']['value'] = 'audio-post-entry-v11';
    $audio_post_v11['yaml_assertions']['intro']['value'] = [
        [
            'type' => 'paragraph',
            'content' => [
                [
                    'type' => 'text',
                    'text' => 'Aenean massa cum sociis natoque penatibus.',
                ],
            ],
        ],
    ];
    $audio_post_v11['yaml_assertions']['audio segments']['value'] = [
        [
            'id' => '#rowId(8)',
            'file' => 'heres-to-your-health/2024-06-12_sample-blog-post/heres-to-your-health_2024-06-12_sample-blog-post_foo-bar_123.mp3',
            'preload' => 'metadata',
            'loop' => false,
            'type' => 'local_file',
            'enabled' => true,
        ],
        [
            'id' => '#rowId(8)',
            'file' => 'heres-to-your-health/2024-06-12_sample-blog-post/heres-to-your-health_2024-06-12_sample-blog-post_baz-qux_123.mp3',
            'preload' => 'metadata',
            'loop' => false,
            'type' => 'local_file',
            'enabled' => true,
        ],
    ];

    // Legacy (broken) MP3 URLs (//news.uams.edu//wp-content/uploads/)
    $audio_post_v12a = $audio_post_v01;
    $audio_post_v12a['base_test_name'] = 'audio post v12a';
    $audio_post_v12a['xml_parameters']['entryVariantType'] = 'audio_v12a';
    $audio_post_v12a['xml_parameters']['contentEncoded'] = 'Lorem ipsum dolor sit amet, <a href="https://statamic.dev/" target="_blank">consectetuer adipiscing elit</a>. Aenean commodo ligula eget dolor. Aenean massa.

Cum sociis natoque penatibus et magnis dis parturient montes, nascetur ridiculus mus.

Donec quam felis, ultricies nec, pellentesque eu, pretium quis, sem. Nulla consequat massa quis enim.
<h3>Foo Bar</h3>
[audio mp3="https://news.uams.edu//wp-content/uploads/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3"][/audio]

<a href="http://news.uams.edu//wp-content/uploads/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3">Download this episode</a>

Donec pede justo, <a href="https://statamic.dev/" target="_blank">fringilla vel</a>, aliquet nec, vulputate eget, arcu. In enim justo, rhoncus ut, imperdiet a, venenatis vitae, justo.

Nullam dictum felis eu pede mollis pretium. Integer tincidunt. Cras dapibus. Vivamus elementum semper nisi.

Aenean vulputate eleifend tellus. Aenean leo ligula, porttitor eu, consequat vitae, eleifend ac, enim.

[accordion]
[section title="Transcript"]
Lorem ipsum dolor sit amet consectetuer.
[/section]
[/accordion]
<h3>Baz Qux</h3>
[audio mp3="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-09-25-Teen-Health-Vaccinations.mp3"][/audio]

<a href="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-09-25-Teen-Health-Vaccinations.mp3">Download this episode</a>
[accordion]
[section title="Transcript"]
Aenean commodo ligula eget dolor.
[/section]
[/accordion]
Aenean massa cum sociis natoque penatibus.';
    $audio_post_v12a['yaml_assertions']['slug']['value'] = 'audio-post-entry-v12a';

    // Legacy (broken) MP3 URLs (//news.uams.edu/pload/media/)
    $audio_post_v12b = $audio_post_v01;
    $audio_post_v12b['base_test_name'] = 'audio post v12b';
    $audio_post_v12b['xml_parameters']['entryVariantType'] = 'audio_v12b';
    $audio_post_v12b['xml_parameters']['contentEncoded'] = 'Lorem ipsum dolor sit amet, <a href="https://statamic.dev/" target="_blank">consectetuer adipiscing elit</a>. Aenean commodo ligula eget dolor. Aenean massa.

Cum sociis natoque penatibus et magnis dis parturient montes, nascetur ridiculus mus.

Donec quam felis, ultricies nec, pellentesque eu, pretium quis, sem. Nulla consequat massa quis enim.
<h3>Foo Bar</h3>
[audio mp3="https://news.uams.edu/pload/media/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3"][/audio]

<a href="https://news.uams.edu/pload/media/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3">Download this episode</a>

Donec pede justo, <a href="https://statamic.dev/" target="_blank">fringilla vel</a>, aliquet nec, vulputate eget, arcu. In enim justo, rhoncus ut, imperdiet a, venenatis vitae, justo.

Nullam dictum felis eu pede mollis pretium. Integer tincidunt. Cras dapibus. Vivamus elementum semper nisi.

Aenean vulputate eleifend tellus. Aenean leo ligula, porttitor eu, consequat vitae, eleifend ac, enim.

[accordion]
[section title="Transcript"]
Lorem ipsum dolor sit amet consectetuer.
[/section]
[/accordion]
<h3>Baz Qux</h3>
[audio mp3="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-09-25-Teen-Health-Vaccinations.mp3"][/audio]

<a href="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-09-25-Teen-Health-Vaccinations.mp3">Download this episode</a>
[accordion]
[section title="Transcript"]
Aenean commodo ligula eget dolor.
[/section]
[/accordion]
Aenean massa cum sociis natoque penatibus.';
    $audio_post_v12b['yaml_assertions']['slug']['value'] = 'audio-post-entry-v12b';

    // Legacy (broken) MP3 URLs (//news.uams.edu/upload/media/)
    $audio_post_v12c = $audio_post_v01;
    $audio_post_v12c['base_test_name'] = 'audio post v12c';
    $audio_post_v12c['xml_parameters']['entryVariantType'] = 'audio_v12c';
    $audio_post_v12c['xml_parameters']['contentEncoded'] = 'Lorem ipsum dolor sit amet, <a href="https://statamic.dev/" target="_blank">consectetuer adipiscing elit</a>. Aenean commodo ligula eget dolor. Aenean massa.

Cum sociis natoque penatibus et magnis dis parturient montes, nascetur ridiculus mus.

Donec quam felis, ultricies nec, pellentesque eu, pretium quis, sem. Nulla consequat massa quis enim.
<h3>Foo Bar</h3>
[audio mp3="https://news.uams.edu/upload/media/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3"][/audio]

<a href="https://news.uams.edu/upload/media/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3">Download this episode</a>

Donec pede justo, <a href="https://statamic.dev/" target="_blank">fringilla vel</a>, aliquet nec, vulputate eget, arcu. In enim justo, rhoncus ut, imperdiet a, venenatis vitae, justo.

Nullam dictum felis eu pede mollis pretium. Integer tincidunt. Cras dapibus. Vivamus elementum semper nisi.

Aenean vulputate eleifend tellus. Aenean leo ligula, porttitor eu, consequat vitae, eleifend ac, enim.

[accordion]
[section title="Transcript"]
Lorem ipsum dolor sit amet consectetuer.
[/section]
[/accordion]
<h3>Baz Qux</h3>
[audio mp3="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-09-25-Teen-Health-Vaccinations.mp3"][/audio]

<a href="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-09-25-Teen-Health-Vaccinations.mp3">Download this episode</a>
[accordion]
[section title="Transcript"]
Aenean commodo ligula eget dolor.
[/section]
[/accordion]
Aenean massa cum sociis natoque penatibus.';
    $audio_post_v12c['yaml_assertions']['slug']['value'] = 'audio-post-entry-v12c';

    // Legacy (broken) MP3 URLs (//news.uamsweb.com//wp-content/uploads/)
    $audio_post_v12d = $audio_post_v01;
    $audio_post_v12d['base_test_name'] = 'audio post v12d';
    $audio_post_v12d['xml_parameters']['entryVariantType'] = 'audio_v12d';
    $audio_post_v12d['xml_parameters']['contentEncoded'] = 'Lorem ipsum dolor sit amet, <a href="https://statamic.dev/" target="_blank">consectetuer adipiscing elit</a>. Aenean commodo ligula eget dolor. Aenean massa.

Cum sociis natoque penatibus et magnis dis parturient montes, nascetur ridiculus mus.

Donec quam felis, ultricies nec, pellentesque eu, pretium quis, sem. Nulla consequat massa quis enim.
<h3>Foo Bar</h3>
[audio mp3="https://news.uamsweb.com//wp-content/uploads/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3"][/audio]

<a href="https://news.uamsweb.com//wp-content/uploads/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3">Download this episode</a>

Donec pede justo, <a href="https://statamic.dev/" target="_blank">fringilla vel</a>, aliquet nec, vulputate eget, arcu. In enim justo, rhoncus ut, imperdiet a, venenatis vitae, justo.

Nullam dictum felis eu pede mollis pretium. Integer tincidunt. Cras dapibus. Vivamus elementum semper nisi.

Aenean vulputate eleifend tellus. Aenean leo ligula, porttitor eu, consequat vitae, eleifend ac, enim.

[accordion]
[section title="Transcript"]
Lorem ipsum dolor sit amet consectetuer.
[/section]
[/accordion]
<h3>Baz Qux</h3>
[audio mp3="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-09-25-Teen-Health-Vaccinations.mp3"][/audio]

<a href="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-09-25-Teen-Health-Vaccinations.mp3">Download this episode</a>
[accordion]
[section title="Transcript"]
Aenean commodo ligula eget dolor.
[/section]
[/accordion]
Aenean massa cum sociis natoque penatibus.';
    $audio_post_v12d['yaml_assertions']['slug']['value'] = 'audio-post-entry-v12d';

    // Legacy (broken) MP3 URLs (//news.uamsweb.com/pload/media/)
    $audio_post_v12e = $audio_post_v01;
    $audio_post_v12e['base_test_name'] = 'audio post v12e';
    $audio_post_v12e['xml_parameters']['entryVariantType'] = 'audio_v12e';
    $audio_post_v12e['xml_parameters']['contentEncoded'] = 'Lorem ipsum dolor sit amet, <a href="https://statamic.dev/" target="_blank">consectetuer adipiscing elit</a>. Aenean commodo ligula eget dolor. Aenean massa.

Cum sociis natoque penatibus et magnis dis parturient montes, nascetur ridiculus mus.

Donec quam felis, ultricies nec, pellentesque eu, pretium quis, sem. Nulla consequat massa quis enim.
<h3>Foo Bar</h3>
[audio mp3="https://news.uamsweb.com/pload/media/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3"][/audio]

<a href="https://news.uamsweb.com/pload/media/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3">Download this episode</a>

Donec pede justo, <a href="https://statamic.dev/" target="_blank">fringilla vel</a>, aliquet nec, vulputate eget, arcu. In enim justo, rhoncus ut, imperdiet a, venenatis vitae, justo.

Nullam dictum felis eu pede mollis pretium. Integer tincidunt. Cras dapibus. Vivamus elementum semper nisi.

Aenean vulputate eleifend tellus. Aenean leo ligula, porttitor eu, consequat vitae, eleifend ac, enim.

[accordion]
[section title="Transcript"]
Lorem ipsum dolor sit amet consectetuer.
[/section]
[/accordion]
<h3>Baz Qux</h3>
[audio mp3="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-09-25-Teen-Health-Vaccinations.mp3"][/audio]

<a href="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-09-25-Teen-Health-Vaccinations.mp3">Download this episode</a>
[accordion]
[section title="Transcript"]
Aenean commodo ligula eget dolor.
[/section]
[/accordion]
Aenean massa cum sociis natoque penatibus.';
    $audio_post_v12e['yaml_assertions']['slug']['value'] = 'audio-post-entry-v12e';

    // Legacy (broken) MP3 URLs (//news.uamsweb.com/upload/media/)
    $audio_post_v12f = $audio_post_v01;
    $audio_post_v12f['base_test_name'] = 'audio post v12f';
    $audio_post_v12f['xml_parameters']['entryVariantType'] = 'audio_v12f';
    $audio_post_v12f['xml_parameters']['contentEncoded'] = 'Lorem ipsum dolor sit amet, <a href="https://statamic.dev/" target="_blank">consectetuer adipiscing elit</a>. Aenean commodo ligula eget dolor. Aenean massa.

Cum sociis natoque penatibus et magnis dis parturient montes, nascetur ridiculus mus.

Donec quam felis, ultricies nec, pellentesque eu, pretium quis, sem. Nulla consequat massa quis enim.
<h3>Foo Bar</h3>
[audio mp3="https://news.uamsweb.com/upload/media/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3"][/audio]

<a href="https://news.uamsweb.com/upload/media/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3">Download this episode</a>

Donec pede justo, <a href="https://statamic.dev/" target="_blank">fringilla vel</a>, aliquet nec, vulputate eget, arcu. In enim justo, rhoncus ut, imperdiet a, venenatis vitae, justo.

Nullam dictum felis eu pede mollis pretium. Integer tincidunt. Cras dapibus. Vivamus elementum semper nisi.

Aenean vulputate eleifend tellus. Aenean leo ligula, porttitor eu, consequat vitae, eleifend ac, enim.

[accordion]
[section title="Transcript"]
Lorem ipsum dolor sit amet consectetuer.
[/section]
[/accordion]
<h3>Baz Qux</h3>
[audio mp3="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-09-25-Teen-Health-Vaccinations.mp3"][/audio]

<a href="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-09-25-Teen-Health-Vaccinations.mp3">Download this episode</a>
[accordion]
[section title="Transcript"]
Aenean commodo ligula eget dolor.
[/section]
[/accordion]
Aenean massa cum sociis natoque penatibus.';
    $audio_post_v12f['yaml_assertions']['slug']['value'] = 'audio-post-entry-v12f';

    // Legacy (broken) MP3 URLs (//news.uamsweb.com/wp-content/uploads/)
    $audio_post_v12g = $audio_post_v01;
    $audio_post_v12g['base_test_name'] = 'audio post v12g';
    $audio_post_v12g['xml_parameters']['entryVariantType'] = 'audio_v12g';
    $audio_post_v12g['xml_parameters']['contentEncoded'] = 'Lorem ipsum dolor sit amet, <a href="https://statamic.dev/" target="_blank">consectetuer adipiscing elit</a>. Aenean commodo ligula eget dolor. Aenean massa.

Cum sociis natoque penatibus et magnis dis parturient montes, nascetur ridiculus mus.

Donec quam felis, ultricies nec, pellentesque eu, pretium quis, sem. Nulla consequat massa quis enim.
<h3>Foo Bar</h3>
[audio mp3="https://news.uamsweb.com/wp-content/uploads/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3"][/audio]

<a href="https://news.uamsweb.com/wp-content/uploads/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3">Download this episode</a>

Donec pede justo, <a href="https://statamic.dev/" target="_blank">fringilla vel</a>, aliquet nec, vulputate eget, arcu. In enim justo, rhoncus ut, imperdiet a, venenatis vitae, justo.

Nullam dictum felis eu pede mollis pretium. Integer tincidunt. Cras dapibus. Vivamus elementum semper nisi.

Aenean vulputate eleifend tellus. Aenean leo ligula, porttitor eu, consequat vitae, eleifend ac, enim.

[accordion]
[section title="Transcript"]
Lorem ipsum dolor sit amet consectetuer.
[/section]
[/accordion]
<h3>Baz Qux</h3>
[audio mp3="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-09-25-Teen-Health-Vaccinations.mp3"][/audio]

<a href="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-09-25-Teen-Health-Vaccinations.mp3">Download this episode</a>
[accordion]
[section title="Transcript"]
Aenean commodo ligula eget dolor.
[/section]
[/accordion]
Aenean massa cum sociis natoque penatibus.';
    $audio_post_v12g['yaml_assertions']['slug']['value'] = 'audio-post-entry-v12g';

    // Legacy (broken) MP3 URLs (//uamshealth.com/wp-content/uploads/)
    $audio_post_v12h = $audio_post_v01;
    $audio_post_v12h['base_test_name'] = 'audio post v12h';
    $audio_post_v12h['xml_parameters']['entryVariantType'] = 'audio_v12h';
    $audio_post_v12h['xml_parameters']['contentEncoded'] = 'Lorem ipsum dolor sit amet, <a href="https://statamic.dev/" target="_blank">consectetuer adipiscing elit</a>. Aenean commodo ligula eget dolor. Aenean massa.

Cum sociis natoque penatibus et magnis dis parturient montes, nascetur ridiculus mus.

Donec quam felis, ultricies nec, pellentesque eu, pretium quis, sem. Nulla consequat massa quis enim.
<h3>Foo Bar</h3>
[audio mp3="https://uamshealth.com/wp-content/uploads/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3"][/audio]

<a href="https://uamshealth.com/wp-content/uploads/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3">Download this episode</a>

Donec pede justo, <a href="https://statamic.dev/" target="_blank">fringilla vel</a>, aliquet nec, vulputate eget, arcu. In enim justo, rhoncus ut, imperdiet a, venenatis vitae, justo.

Nullam dictum felis eu pede mollis pretium. Integer tincidunt. Cras dapibus. Vivamus elementum semper nisi.

Aenean vulputate eleifend tellus. Aenean leo ligula, porttitor eu, consequat vitae, eleifend ac, enim.

[accordion]
[section title="Transcript"]
Lorem ipsum dolor sit amet consectetuer.
[/section]
[/accordion]
<h3>Baz Qux</h3>
[audio mp3="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-09-25-Teen-Health-Vaccinations.mp3"][/audio]

<a href="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-09-25-Teen-Health-Vaccinations.mp3">Download this episode</a>
[accordion]
[section title="Transcript"]
Aenean commodo ligula eget dolor.
[/section]
[/accordion]
Aenean massa cum sociis natoque penatibus.';
    $audio_post_v12h['yaml_assertions']['slug']['value'] = 'audio-post-entry-v12h';

    // Legacy (broken) MP3 URLs (/wp-content/uploads/)
    $audio_post_v12i = $audio_post_v01;
    $audio_post_v12i['base_test_name'] = 'audio post v12i';
    $audio_post_v12i['xml_parameters']['entryVariantType'] = 'audio_v12i';
    $audio_post_v12i['xml_parameters']['contentEncoded'] = 'Lorem ipsum dolor sit amet, <a href="https://statamic.dev/" target="_blank">consectetuer adipiscing elit</a>. Aenean commodo ligula eget dolor. Aenean massa.

Cum sociis natoque penatibus et magnis dis parturient montes, nascetur ridiculus mus.

Donec quam felis, ultricies nec, pellentesque eu, pretium quis, sem. Nulla consequat massa quis enim.
<h3>Foo Bar</h3>
[audio mp3="/wp-content/uploads/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3"][/audio]

<a href="/wp-content/uploads/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3">Download this episode</a>

Donec pede justo, <a href="https://statamic.dev/" target="_blank">fringilla vel</a>, aliquet nec, vulputate eget, arcu. In enim justo, rhoncus ut, imperdiet a, venenatis vitae, justo.

Nullam dictum felis eu pede mollis pretium. Integer tincidunt. Cras dapibus. Vivamus elementum semper nisi.

Aenean vulputate eleifend tellus. Aenean leo ligula, porttitor eu, consequat vitae, eleifend ac, enim.

[accordion]
[section title="Transcript"]
Lorem ipsum dolor sit amet consectetuer.
[/section]
[/accordion]
<h3>Baz Qux</h3>
[audio mp3="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-09-25-Teen-Health-Vaccinations.mp3"][/audio]

<a href="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-09-25-Teen-Health-Vaccinations.mp3">Download this episode</a>
[accordion]
[section title="Transcript"]
Aenean commodo ligula eget dolor.
[/section]
[/accordion]
Aenean massa cum sociis natoque penatibus.';
    $audio_post_v12i['yaml_assertions']['slug']['value'] = 'audio-post-entry-v12i';

    // Image in contentEncoded
    $audio_post_v13 = $audio_post_v01;
    $audio_post_v13['base_test_name'] = 'audio post v13';
    $audio_post_v13['xml_parameters']['entryVariantType'] = 'audio_v13';
    $audio_post_v13['xml_parameters']['contentEncoded'] = '<img class="img_style_1 alignright" src="https://communications.uams.edu/web/wp-content/uploads/sites/2/2020/05/fpo_200.jpg" alt="Foo bar baz qux" />

Lorem ipsum dolor sit amet, <a href="https://statamic.dev/" target="_blank">consectetuer adipiscing elit</a>. Aenean commodo ligula eget dolor. Aenean massa.

Cum sociis natoque penatibus et magnis dis parturient montes, nascetur ridiculus mus.

Donec quam felis, ultricies nec, pellentesque eu, pretium quis, sem. Nulla consequat massa quis enim.
<h3>Foo Bar</h3>
[audio mp3="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3"][/audio]

<a href="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-08-25-Teen-Health-Once-a-year.mp3">Download this episode</a>

Donec pede justo, <a href="https://statamic.dev/" target="_blank">fringilla vel</a>, aliquet nec, vulputate eget, arcu. In enim justo, rhoncus ut, imperdiet a, venenatis vitae, justo.

Nullam dictum felis eu pede mollis pretium. Integer tincidunt. Cras dapibus. Vivamus elementum semper nisi.

Aenean vulputate eleifend tellus. Aenean leo ligula, porttitor eu, consequat vitae, eleifend ac, enim.

[accordion]
[section title="Transcript"]
Lorem ipsum dolor sit amet consectetuer.
[/section]
[/accordion]
<h3>Baz Qux</h3>
[audio mp3="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-09-25-Teen-Health-Vaccinations.mp3"][/audio]

<a href="https://news.uams.edu/wp-content/uploads/2025/09/HTYH-09-09-25-Teen-Health-Vaccinations.mp3">Download this episode</a>
[accordion]
[section title="Transcript"]
Aenean commodo ligula eget dolor.
[/section]
[/accordion]
Aenean massa cum sociis natoque penatibus.';
    $audio_post_v13['yaml_assertions']['slug']['value'] = 'audio-post-entry-v13';

    $video_post_v01 = postReplaceYamlCase(
        $base,
        [
            'base_test_name' => 'video post',
            'xml_parameters' => [
                'postType' => 'post',
                'entryVariantType' => 'video_v01',
                'contentEncoded' => null,
                'postFormatNicename' => null,
                'postFormatValue' => null,
            ],
            'yaml_assertions' => [
                'blueprint' => [
                    'value' => 'post',
                ],
                'content' => [
                    'field' => 'content',
                    'value' => [
                        [
                            'type' => 'paragraph',
                            'content' => [
                                [
                                    'type' => 'text',
                                    'text' => 'Lorem ipsum dolor sit amet consectetuer.',
                                ],
                            ],
                        ],
                        [
                            'type' => 'paragraph',
                            'content' => [
                                [
                                    'type' => 'text',
                                    'text' => 'Aenean commodo ligula eget dolor.',
                                ],
                            ],
                        ],
                        [
                            'type' => 'paragraph',
                            'content' => [
                                [
                                    'type' => 'text',
                                    'text' => 'Aenean massa cum sociis natoque penatibus.',
                                ],
                            ],
                        ],
                    ],
                    'type' => 'array',
                ],
                'slug' => [
                    'value' => 'video-post-entry-v01',
                ],
            ],
        ]
    );

    // Gutenberg content
    $video_post_v02 = $video_post_v01;
    $video_post_v02['base_test_name'] = 'video post v02';
    $video_post_v02['xml_parameters']['entryVariantType'] = 'video_v02';
    $video_post_v02['xml_parameters']['contentEncoded'] = $standard_post_v02['xml_parameters']['contentEncoded'];
    $video_post_v02['yaml_assertions']['slug']['value'] = 'video-post-entry-v02';

    $gallery_post_v01 = postReplaceYamlCase(
        $base,
        [
            'base_test_name' => 'gallery post',
            'xml_parameters' => [
                'postType' => 'post',
                'entryVariantType' => 'gallery_v01',
                'contentEncoded' => null,
                'postFormatNicename' => null,
                'postFormatValue' => null,
            ],
            'yaml_assertions' => [
                'blueprint' => [
                    'value' => 'post',
                ],
                'content' => [
                    'field' => 'content',
                    'value' => [
                        [
                            'type' => 'paragraph',
                            'content' => [
                                [
                                    'type' => 'text',
                                    'text' => 'Lorem ipsum dolor sit amet consectetuer.',
                                ],
                            ],
                        ],
                        [
                            'type' => 'paragraph',
                            'content' => [
                                [
                                    'type' => 'text',
                                    'text' => 'Aenean commodo ligula eget dolor.',
                                ],
                            ],
                        ],
                        [
                            'type' => 'paragraph',
                            'content' => [
                                [
                                    'type' => 'text',
                                    'text' => 'Aenean massa cum sociis natoque penatibus.',
                                ],
                            ],
                        ],
                    ],
                    'type' => 'array',
                ],
                'slug' => [
                    'value' => 'gallery-post-entry-v01',
                ],
            ],
        ]
    );

    // Gutenberg content
    $gallery_post_v02 = $gallery_post_v01;
    $gallery_post_v02['base_test_name'] = 'gallery post v02';
    $gallery_post_v02['xml_parameters']['entryVariantType'] = 'gallery_v02';
    $gallery_post_v02['xml_parameters']['contentEncoded'] = $standard_post_v02['xml_parameters']['contentEncoded'];
    $gallery_post_v02['yaml_assertions']['slug']['value'] = 'gallery-post-entry-v02';

    $testCases = [];
    $entryVariantTypes = [
        $standard_post_v01,
        $standard_post_v02,
        $standard_post_v03,
        $standard_post_v04,
        $standard_post_v05,
        $standard_post_v06,
        $standard_post_v07,
        $standard_post_v08,
        $standard_post_v09,
        $news_release_v01,
        $news_release_v02,
        $audio_post_v01,
        $audio_post_v02,
        $audio_post_v03,
        $audio_post_v04,
        $audio_post_v05,
        $audio_post_v06,
        $audio_post_v07,
        $audio_post_v08,
        $audio_post_v09,
        $audio_post_v10,
        $audio_post_v11,
        $audio_post_v12a,
        $audio_post_v12b,
        $audio_post_v12c,
        $audio_post_v12d,
        $audio_post_v12e,
        $audio_post_v12f,
        $audio_post_v12g,
        $audio_post_v12h,
        $audio_post_v12i,
        $audio_post_v13,
        $video_post_v01,
        $video_post_v02,
        $gallery_post_v01,
        $gallery_post_v02,
    ];

    foreach ($entryVariantTypes as $entryVariantType) {
        $baseTestName = $entryVariantType['base_test_name'];

        // Collect every field assertion for this variant into a single case so the
        // import runs once per variant rather than once per field. Each field is
        // still asserted individually inside the test (wordpress-importer-archive#391).
        $fieldAssertions = [];

        foreach ($entryVariantType['yaml_assertions'] as $fieldName => $assertion) {
            $field = $assertion['field'] ?? null;
            $type = $assertion['type'] ?? null;
            // The case shape types `type` as a string, so only the field is checked
            if (! \is_string($field)) {
                throw new InvalidArgumentException(
                    "Invalid YAML assertion for '{$fieldName}' in '{$baseTestName}'."
                );
            }

            $fieldAssertions[] = [
                'field' => $field,
                'value' => $assertion['value'],
                'type' => $type,
            ];
        }

        $testCases[$baseTestName] = [
            'fieldAssertions' => $fieldAssertions,
            'postType' => $entryVariantType['xml_parameters']['postType'],
            'entryVariantType' => $entryVariantType['xml_parameters']['entryVariantType'],
            'contentEncoded' => $entryVariantType['xml_parameters']['contentEncoded'],
            'postFormatNicename' => $entryVariantType['xml_parameters']['postFormatNicename'],
            'postFormatValue' => $entryVariantType['xml_parameters']['postFormatValue'],
            'includeBoilerplate' => $entryVariantType['xml_parameters']['includeBoilerplate'],
            'newsReleasePdfUrl' => $entryVariantType['xml_parameters']['newsReleasePdfUrl'],
        ];
    }

    return $testCases;
}
