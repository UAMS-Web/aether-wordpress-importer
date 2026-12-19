<?php

declare(strict_types=1);

use Statamic\Entries\Collection;
use Statamic\Entries\Entry;
use Statamic\Facades\Search;
use Statamic\Fields\Blueprint;

/**
 * Data provider for individual YAML field validation tests.
 *
 * Each field is tested separately to make it easier to identify
 * which specific fields are failing during import validation.
 *
 * @return array<string, array<string, mixed>> Map of variant label to its XML parameters and per-field assertions
 */
function kbYamlFieldValidationProvider(): array
{
    // Base variables

    // General base variable

    $base = [
        'xml_parameters' => [
            'postType' => 'kb',
            'entryVariantType' => null,
            'entrySlug' => null,
        ],
        'yaml_assertions' => [
            'blueprint' => [
                'field' => 'blueprint',
                'value' => 'article',
                'type' => 'string',
            ],
            'title' => [
                'field' => 'title',
                'value' => 'Sample Article 1',
                'type' => 'string',
            ],
            'slug' => [
                'field' => 'slug',
                'value' => 'sample-article-1',
                'type' => 'string',
            ],
            'title_options' => [
                'field' => 'title_options',
                'value' => null, // Uses blueprint default
                'type' => 'optional_string',
            ],
            'header_graphic' => [
                'field' => 'header_graphic',
                'value' => [
                    'body' => null,
                    'image' => null,
                ],
                'type' => 'optional_array',
            ],
            'title_short' => [
                'field' => 'title_short',
                'value' => null,
                'type' => 'optional_string',
            ],
            'excerpt' => [
                'field' => 'excerpt',
                'value' => null,
                'type' => 'optional_string',
            ],
            'featured_image_16_9' => [
                'field' => 'featured_image_16_9',
                'value' => null,
                'type' => 'optional_string',
            ],
            'restriction_query' => [
                'field' => 'restriction_query',
                'value' => null,
                'type' => 'optional_boolean',
            ],
            'restriction_message' => [
                'field' => 'restriction_message',
                'value' => null,
                'type' => 'optional_string',
            ],
            'restriction_category' => [
                'field' => 'restriction_category',
                'value' => null,
                'type' => 'optional_array',
            ],
            'restriction_users' => [
                'field' => 'restriction_users',
                'value' => null,
                'type' => 'optional_array',
            ],
            'restriction_user_roles' => [
                'field' => 'restriction_user_roles',
                'value' => null,
                'type' => 'optional_array',
            ],
            'restriction_user_groups' => [
                'field' => 'restriction_user_groups',
                'value' => null,
                'type' => 'optional_array',
            ],
            'date' => [
                'field' => 'date',
                'value' => null,
                'type' => 'field_exists',
            ],
            'template' => [
                'field' => 'template',
                'value' => null,
                'type' => 'field_exists',
            ],
            'ancestor_restriction_enabled' => [
                'field' => 'ancestor_restriction_enabled',
                'value' => null,
                'type' => 'optional_boolean',
            ],
            'import_wordpress_notes' => [
                'field' => 'import_wordpress_notes',
                'value' => null,
                'type' => 'optional_array',
            ],
        ],
        'json_parameters' => [
            'kb_page' => '123',
            'home_sections_switch' => false,
            'home_sections' => 'search,topics',
            'home_topics_limit' => '-1',
            'home_topics_show_description' => true,
            'show_all_label' => 'Show All',
            'search_title' => 'Search the Knowledge Base',
            'search_placeholder' => 'e.g., Guidelines',
            'last_modified_date_text' => 'Last modified:',
            'show_reading_estimate' => false,
            'show_related_articles' => true,
            'related_articles_label' => 'Related Articles',
            'show_article_author' => false,
            'article_attach_label' => 'Attachments',
            'show_topic_description' => true,
            'show_search_page_last_edit' => true,
            'show_search_page_excerpt' => true,
            'topic_articles_per_page' => '-1',
            'add_topic_search' => false,
            'breadcrumbs_home_label' => 'Knowledge Base',
            'toc_dynamic_enable' => false,
            'toc_headings_exclude' => '',
            'toc_label' => 'In This Article',
            'restrict_on' => false,
            'restrict_article_role' => '[\"guest\"]',
            'restrict_article_message' => 'The content you are trying to access is for certain users only. Please log in to view it.',
            'cpt_topic_label_name' => 'Topics',
        ],
    ];

    // Article base variable

    $base_article = $base;
    $base_article['base_test_name'] = 'article entry with ';
    $base_article['xml_parameters']['entryVariantType'] = 'article';
    $base_article['xml_parameters']['entrySlug'] = 'sample-article-1';
    $base_article['yaml_assertions']['title_options']['type'] = 'field_exists';
    unset($base_article['yaml_assertions']['header_graphic']);
    unset($base_article['yaml_assertions']['title_short']);
    $base_article['yaml_assertions']['restriction_query']['value'] = false;
    $base_article['yaml_assertions']['restriction_query']['type'] = 'boolean';
    $base_article['yaml_assertions']['content'] = [
        'field' => 'content',
        'value' => [
            [
                'type' => 'paragraph',
                'content' => [
                    [
                        'type' => 'text',
                        'text' => 'This is sample article content for testing purposes.',
                    ],
                ],
                'attrs' => [
                    'id' => null,
                ],
            ],
        ],
        'type' => 'array',
    ];
    $base_article['yaml_assertions']['original_wordpress_url'] = [
        'field' => 'original_wordpress_url',
        'value' => 'https://example.com/kb/sample-article-1/',
        'type' => 'string',
    ];
    $base_article['yaml_assertions']['tags'] = [
        'field' => 'tags',
        // A `knowledge_base_tags` entry id, generated per import, so matched by
        // shape (wordpress-importer-archive#1220)
        'value' => ['#rowId(36)'],
        'type' => 'array',
    ];
    $base_article['yaml_assertions']['secondary_topic'] = [
        'field' => 'secondary_topic',
        'value' => null,
        'type' => 'optional_array',
    ];
    $base_article['yaml_assertions']['attachment'] = [
        'field' => 'attachment',
        'value' => null,
        'type' => 'optional_array',
    ];
    $base_article['yaml_assertions']['related_articles'] = [
        'field' => 'related_articles',
        'value' => null,
        'type' => 'optional_array',
    ];

    // Topic base variable

    $base_topic = $base;
    $base_topic['base_test_name'] = 'topic entry with ';
    $base_topic['xml_parameters']['entryVariantType'] = 'topic';
    $base_topic['xml_parameters']['entrySlug'] = 'sample-topic-1';
    $base_topic['yaml_assertions']['blueprint']['value'] = 'topic';
    $base_topic['yaml_assertions']['title']['value'] = 'Sample Topic 1';
    $base_topic['yaml_assertions']['slug']['value'] = 'sample-topic-1';

    // Knowledge Base base variable

    $base_knowledge_base = $base;
    $base_knowledge_base['base_test_name'] = 'knowledge base entry with ';
    $base_knowledge_base['xml_parameters']['entryVariantType'] = 'knowledge_base';
    // Since wordpress-importer-archive#331 the KB root entry adopts the MinervaKB home page's slug
    // ('kb-home', derived from the kb_page) and embeds its WordPress ID,
    // rather than using the literal 'kb' slug.
    $base_knowledge_base['xml_parameters']['entrySlug'] = 'kb-home';
    $base_knowledge_base['yaml_assertions']['blueprint']['value'] = 'knowledge_base';
    $base_knowledge_base['yaml_assertions']['title']['value'] = 'University of Arkansas for Medical Sciences Knowledge Base';
    $base_knowledge_base['yaml_assertions']['slug']['value'] = 'kb-home';
    $base_knowledge_base['yaml_assertions']['knowledge_base_search_query'] = [
        'field' => 'knowledge_base_search_query',
        'value' => true,
        'type' => 'boolean',
    ];
    $base_knowledge_base['yaml_assertions']['topic_label'] = [
        'field' => 'topic_label',
        'value' => 'Topics',
        'type' => 'string',
    ];
    $base_knowledge_base['yaml_assertions']['topic_limit'] = [
        'field' => 'topic_limit',
        'value' => -1,
        'type' => 'integer',
    ];
    $base_knowledge_base['yaml_assertions']['show_all_topics_label'] = [
        'field' => 'show_all_topics_label',
        'value' => 'Show All',
        'type' => 'string',
    ];
    $base_knowledge_base['yaml_assertions']['topic_description_query'] = [
        'field' => 'topic_description_query',
        'value' => true,
        'type' => 'boolean',
    ];
    $base_knowledge_base['yaml_assertions']['topic_image_query'] = [
        'field' => 'topic_image_query',
        'value' => true,
        'type' => 'boolean',
    ];
    $base_knowledge_base['yaml_assertions']['restriction_enabled'] = [
        'field' => 'restriction_enabled',
        'value' => false,
        'type' => 'boolean',
    ];
    $base_knowledge_base['yaml_assertions']['knowledge_base_search_title'] = [
        'field' => 'knowledge_base_search_title',
        'value' => 'Search the Knowledge Base',
        'type' => 'string',
    ];
    $base_knowledge_base['yaml_assertions']['knowledge_base_search_placeholder'] = [
        'field' => 'knowledge_base_search_placeholder',
        'value' => 'e.g., Guidelines',
        'type' => 'string',
    ];
    $base_knowledge_base['yaml_assertions']['restriction_global_query'] = [
        'field' => 'restriction_global_query',
        'value' => null,
        'type' => 'optional_boolean',
    ];
    $base_knowledge_base['yaml_assertions']['topic_search_query'] = [
        'field' => 'topic_search_query',
        'value' => false,
        'type' => 'boolean',
    ];
    $base_knowledge_base['yaml_assertions']['topic_search_bar_title'] = [
        'field' => 'topic_search_bar_title',
        'value' => null,
        'type' => 'optional_string',
    ];
    $base_knowledge_base['yaml_assertions']['topic_search_placeholder'] = [
        'field' => 'topic_search_placeholder',
        'value' => null,
        'type' => 'optional_string',
    ];
    $base_knowledge_base['yaml_assertions']['subtopic_label'] = [
        'field' => 'subtopic_label',
        'value' => 'Subtopics',
        'type' => 'string',
    ];
    $base_knowledge_base['yaml_assertions']['subtopic_limit'] = [
        'field' => 'subtopic_limit',
        'value' => -1,
        'type' => 'integer',
    ];
    $base_knowledge_base['yaml_assertions']['subtopic_description_query'] = [
        'field' => 'subtopic_description_query',
        'value' => true,
        'type' => 'boolean',
    ];
    $base_knowledge_base['yaml_assertions']['subtopic_image_query'] = [
        'field' => 'subtopic_image_query',
        'value' => true,
        'type' => 'boolean',
    ];
    $base_knowledge_base['yaml_assertions']['show_all_subtopics_label'] = [
        'field' => 'show_all_subtopics_label',
        'value' => 'Show All',
        'type' => 'string',
    ];
    $base_knowledge_base['yaml_assertions']['topic_article_label'] = [
        'field' => 'topic_article_label',
        'value' => 'Articles',
        'type' => 'string',
    ];
    $base_knowledge_base['yaml_assertions']['topic_article_count'] = [
        'field' => 'topic_article_count',
        'value' => -1,
        'type' => 'integer',
    ];
    $base_knowledge_base['yaml_assertions']['topic_article_show_all_label'] = [
        'field' => 'topic_article_show_all_label',
        'value' => 'Show All',
        'type' => 'string',
    ];
    $base_knowledge_base['yaml_assertions']['topic_article_last_modified_query'] = [
        'field' => 'topic_article_last_modified_query',
        'value' => false,
        'type' => 'boolean',
    ];
    $base_knowledge_base['yaml_assertions']['topic_article_description_query'] = [
        'field' => 'topic_article_description_query',
        'value' => true,
        'type' => 'boolean',
    ];
    $base_knowledge_base['yaml_assertions']['topic_article_image_query'] = [
        'field' => 'topic_article_image_query',
        'value' => true,
        'type' => 'boolean',
    ];
    $base_knowledge_base['yaml_assertions']['article_last_modified_query'] = [
        'field' => 'article_last_modified_query',
        'value' => true,
        'type' => 'boolean',
    ];
    $base_knowledge_base['yaml_assertions']['article_last_modified_label'] = [
        'field' => 'article_last_modified_label',
        'value' => null,
        'type' => 'optional_string',
    ];
    $base_knowledge_base['yaml_assertions']['article_creator_query'] = [
        'field' => 'article_creator_query',
        'value' => false,
        'type' => 'boolean',
    ];
    $base_knowledge_base['yaml_assertions']['article_estimated_reading_time_query'] = [
        'field' => 'article_estimated_reading_time_query',
        'value' => false,
        'type' => 'boolean',
    ];
    $base_knowledge_base['yaml_assertions']['toc_query'] = [
        'field' => 'toc_query',
        'value' => false,
        'type' => 'boolean',
    ];
    $base_knowledge_base['yaml_assertions']['toc_heading_exclude'] = [
        'field' => 'toc_heading_exclude',
        'value' => null,
        'type' => 'optional_array',
    ];
    $base_knowledge_base['yaml_assertions']['toc_label'] = [
        'field' => 'toc_label',
        'value' => null,
        'type' => 'optional_string',
    ];
    $base_knowledge_base['yaml_assertions']['attachments_label'] = [
        'field' => 'attachments_label',
        'value' => 'Attachments',
        'type' => 'string',
    ];
    $base_knowledge_base['yaml_assertions']['related_articles_query'] = [
        'field' => 'related_articles_query',
        'value' => true,
        'type' => 'boolean',
    ];
    $base_knowledge_base['yaml_assertions']['related_articles_label'] = [
        'field' => 'related_articles_label',
        'value' => 'Related Articles',
        'type' => 'string',
    ];
    $base_knowledge_base['yaml_assertions']['hide_from_menu'] = [
        'field' => 'hide_from_menu',
        'value' => false,
        'type' => 'boolean',
    ];
    $base_knowledge_base['yaml_assertions']['nav_alt_name'] = [
        'field' => 'nav_alt_name',
        'value' => null,
        'type' => 'optional_string',
    ];

    // ---
    // Note: parent field will be tested dynamically since it depends on entry IDs
    // that are generated at runtime. We'll need to handle this in the test method.
    // ---

    // Initialize entry variant types array
    $entryVariantTypes = [];

    // Construct entry variant types

    // Article entry with defaults

    $article_default = $base_article;
    $article_default['base_test_name'] .= 'defaults';

    // Add Article entry with defaults to test cases
    $entryVariantTypes[] = $article_default;

    // Article entry with non-default tags

    $article_tags = $base_article;
    $article_tags['base_test_name'] .= 'tags';
    $article_tags['xml_parameters']['entrySlug'] = 'sample-article-2';
    $article_tags['yaml_assertions'] = []; // Clear 'yaml_assertions' so we don't have to test all the defaults
    $article_tags['yaml_assertions']['tags'] = $base_article['yaml_assertions']['tags'];
    $article_tags['yaml_assertions']['tags']['value'] = [
        '#rowId(36)',
        '#rowId(36)',
    ];

    // Add Article entry with non-default tags to test cases
    $entryVariantTypes[] = $article_tags;

    // Article entry with non-default secondary_topic

    $article_secondary_topic = $base_article;
    $article_secondary_topic['base_test_name'] .= 'secondary_topic';
    $article_secondary_topic['xml_parameters']['entrySlug'] = 'sample-article-3';
    $article_secondary_topic['yaml_assertions'] = []; // Clear 'yaml_assertions' so we don't have to test all the defaults
    $article_secondary_topic['yaml_assertions']['secondary_topic'] = $base_article['yaml_assertions']['secondary_topic'];
    $article_secondary_topic['yaml_assertions']['secondary_topic']['value'] = [
        '00000000-0000-0000-0000-000000000000', // Placeholder - will be resolved to actual topic entry ID at test time
    ];

    // Add Article entry with non-default secondary_topic to test cases
    $entryVariantTypes[] = $article_secondary_topic;

    // Article entry with non-default attachment external file with label and no size

    $article_attachment_external_file_with_label = $base_article;
    $article_attachment_external_file_with_label['base_test_name'] .= 'attachment external file with label and no size';
    $article_attachment_external_file_with_label['xml_parameters']['entrySlug'] = 'sample-article-4';
    $article_attachment_external_file_with_label['yaml_assertions'] = []; // Clear 'yaml_assertions' so we don't have to test all the defaults
    $article_attachment_external_file_with_label['yaml_assertions']['attachment'] = $base_article['yaml_assertions']['attachment'];
    $article_attachment_external_file_with_label['yaml_assertions']['attachment']['value'] = [
        [
            'id' => '#rowId(8)',
            'type' => 'external_file',
            'enabled' => true,
            'label' => 'BAR',
            'url' => 'https://news.uams.edu/wp-content/uploads/2025/09/REL-Fall-Career-Expo-2025.pdf',
        ],
    ];

    // Add Article entry with non-default attachment to test cases
    $entryVariantTypes[] = $article_attachment_external_file_with_label;

    // Article entry with non-default attachment external file with label and size

    $article_attachment_external_file_with_label_and_size = $base_article;
    $article_attachment_external_file_with_label_and_size['base_test_name'] .= 'attachment external file with label and size';
    $article_attachment_external_file_with_label_and_size['xml_parameters']['entrySlug'] = 'sample-article-5';
    $article_attachment_external_file_with_label_and_size['yaml_assertions'] = []; // Clear 'yaml_assertions' so we don't have to test all the defaults
    $article_attachment_external_file_with_label_and_size['yaml_assertions']['attachment'] = $base_article['yaml_assertions']['attachment'];
    $article_attachment_external_file_with_label_and_size['yaml_assertions']['attachment']['value'] = [
        [
            'id' => '#rowId(8)',
            'type' => 'external_file',
            'enabled' => true,
            'label' => 'BAR',
            'url' => 'https://news.uams.edu/wp-content/uploads/2025/09/REL-Fall-Career-Expo-2025.pdf',
        ],
    ];

    // Add Article entry with non-default attachment to test cases
    $entryVariantTypes[] = $article_attachment_external_file_with_label_and_size;

    // Article entry with non-default attachment external file with size and no label

    $article_attachment_external_file_with_size = $base_article;
    $article_attachment_external_file_with_size['base_test_name'] .= 'attachment external file with size and no label';
    $article_attachment_external_file_with_size['xml_parameters']['entrySlug'] = 'sample-article-6';
    $article_attachment_external_file_with_size['yaml_assertions'] = []; // Clear 'yaml_assertions' so we don't have to test all the defaults
    $article_attachment_external_file_with_size['yaml_assertions']['attachment'] = $base_article['yaml_assertions']['attachment'];
    $article_attachment_external_file_with_size['yaml_assertions']['attachment']['value'] = [
        [
            'id' => '#rowId(8)',
            'type' => 'external_file',
            'enabled' => true,
            'label' => 'https://news.uams.edu/wp-content/uploads/2025/09/REL-Fall-Career-Expo-2025.pdf',
            'url' => 'https://news.uams.edu/wp-content/uploads/2025/09/REL-Fall-Career-Expo-2025.pdf',
        ],
    ];

    // Add Article entry with non-default attachment to test cases
    $entryVariantTypes[] = $article_attachment_external_file_with_size;

    // Article entry with non-default attachment external file with URL only

    $article_attachment_external_file_with_url_only = $base_article;
    $article_attachment_external_file_with_url_only['base_test_name'] .= 'attachment external file with url only';
    $article_attachment_external_file_with_url_only['xml_parameters']['entrySlug'] = 'sample-article-7';
    $article_attachment_external_file_with_url_only['yaml_assertions'] = []; // Clear 'yaml_assertions' so we don't have to test all the defaults
    $article_attachment_external_file_with_url_only['yaml_assertions']['attachment'] = $base_article['yaml_assertions']['attachment'];
    $article_attachment_external_file_with_url_only['yaml_assertions']['attachment']['value'] = [
        [
            'id' => '#rowId(8)',
            'type' => 'external_file',
            'enabled' => true,
            'label' => 'https://news.uams.edu/wp-content/uploads/2025/09/REL-Fall-Career-Expo-2025.pdf',
            'url' => 'https://news.uams.edu/wp-content/uploads/2025/09/REL-Fall-Career-Expo-2025.pdf',
        ],
    ];

    // Add Article entry with non-default attachment to test cases
    $entryVariantTypes[] = $article_attachment_external_file_with_url_only;

    // Article entry with non-default attachment asset with no label override

    $article_attachment_asset_no_label = $base_article;
    $article_attachment_asset_no_label['base_test_name'] .= 'attachment asset with no label override';
    $article_attachment_asset_no_label['xml_parameters']['entrySlug'] = 'sample-article-8';
    $article_attachment_asset_no_label['yaml_assertions'] = []; // Clear 'yaml_assertions' so we don't have to test all the defaults
    $article_attachment_asset_no_label['yaml_assertions']['attachment'] = $base_article['yaml_assertions']['attachment'];
    $article_attachment_asset_no_label['yaml_assertions']['attachment']['value'] = [
        [
            'id' => '#rowId(8)',
            'asset' => 'default/2025-09-rel-fall-career-expo-2025.pdf',
            'type' => 'asset',
            'enabled' => true,
        ],
    ];

    // Add Article entry with non-default attachment to test cases
    $entryVariantTypes[] = $article_attachment_asset_no_label;

    // Article entry with non-default short excerpt

    $article_excerpt_short = $base_article;
    $article_excerpt_short['base_test_name'] .= 'excerpt short';
    $article_excerpt_short['xml_parameters']['entrySlug'] = 'sample-article-9';
    $article_excerpt_short['yaml_assertions'] = []; // Clear 'yaml_assertions' so we don't have to test all the defaults
    $article_excerpt_short['yaml_assertions']['excerpt'] = $base_article['yaml_assertions']['excerpt'];
    $article_excerpt_short['yaml_assertions']['excerpt']['value'] = 'BAR';

    // Add Article entry with non-default excerpt to test cases
    $entryVariantTypes[] = $article_excerpt_short;

    // Article entry with non-default excerpt longer than 160 characters

    $article_excerpt_long = $base_article;
    $article_excerpt_long['base_test_name'] .= 'excerpt long';
    $article_excerpt_long['xml_parameters']['entrySlug'] = 'sample-article-10';
    $article_excerpt_long['yaml_assertions'] = []; // Clear 'yaml_assertions' so we don't have to test all the defaults
    $article_excerpt_long['yaml_assertions']['excerpt'] = $base_article['yaml_assertions']['excerpt'];
    $article_excerpt_long['yaml_assertions']['excerpt']['value'] = 'Lorem ipsum dolor sit amet, consectetuer adipiscing elit. Aenean commodo ligula eget dolor. Aenean massa. Cum sociis natoque penatibus et magnis dis parturie...';
    $article_excerpt_long['yaml_assertions']['import_wordpress_notes'] = $base_article['yaml_assertions']['import_wordpress_notes'];
    $article_excerpt_long['yaml_assertions']['import_wordpress_notes']['value'] = [
        'Original excerpt value: Lorem ipsum dolor sit amet, consectetuer adipiscing elit. Aenean commodo ligula eget dolor. Aenean massa. Cum sociis natoque penatibus et magnis dis parturient montes, nascetur ridiculus mus. Donec quam felis, ultricies nec, pellentesque eu, pretium quis, sem. Nulla consequat massa quis enim.',
    ];

    // Add Article entry with non-default excerpt to test cases
    $entryVariantTypes[] = $article_excerpt_long;

    // ---
    // Article entry with non-default featured image. The handle is load-bearing:
    // `UAMS-Web/uams-statamic-archive#1553` retired the single `featured_image` field from
    // the `knowledge_bases` blueprints, so an import that writes it produces an
    // orphaned key that never resolves to an asset (wordpress-importer-archive#433).
    // ---

    $article_featured_image = $base_article;
    $article_featured_image['base_test_name'] .= 'featured_image_16_9';
    $article_featured_image['xml_parameters']['entrySlug'] = 'sample-article-11';
    $article_featured_image['yaml_assertions'] = []; // Clear 'yaml_assertions' so we don't have to test all the defaults
    $article_featured_image['yaml_assertions']['featured_image_16_9'] = $base_article['yaml_assertions']['featured_image_16_9'];
    $article_featured_image['yaml_assertions']['featured_image_16_9']['value'] = 'default/2020-05-fpo_100.jpg';

    // ---
    // `string`, not the inherited `optional_string`: this variant exists to prove the
    // image lands. When wordpress-importer-archive#433 chose `string`, `optional_string` skipped its comparison
    // entirely on an absent field, so it passed whether or not the importer wrote
    // anything; wordpress-importer-archive#609 closed that hole. `string` stays because it is still the stricter
    // statement of intent — this variant must never tolerate absence.
    // ---
    $article_featured_image['yaml_assertions']['featured_image_16_9']['type'] = 'string';

    // The retired handle must not be written alongside it
    $article_featured_image['yaml_assertions']['featured_image'] = [
        'field' => 'featured_image',
        'value' => null,
        'type' => 'field_missing',
    ];

    // ---
    // Attachment 998 carries no postmeta, so the imported asset lands with no
    // `creator` and the toggle must stay on the blueprint default. Writing it
    // `false` would be the inert toggle wordpress-importer-archive#439 exists to prevent, so assert the key
    // is absent rather than falsy.
    // ---
    $article_featured_image['yaml_assertions']['featured_image_credit_query'] = [
        'field' => 'featured_image_credit_query',
        'value' => null,
        'type' => 'field_missing',
    ];

    // Add Article entry with non-default featured image to test cases
    $entryVariantTypes[] = $article_featured_image;

    // ---
    // Article entry whose featured image carries a photo credit. wordpress-importer-archive#433 repointed the
    // KB featured image onto `featured_image_16_9`, which lifted the reason this
    // collection was excluded from the wordpress-importer-archive#439 credit rule; wordpress-importer-archive#603 extended the rule to
    // it. Before that, a credited WordPress image imported with its attribution
    // hidden.
    // ---

    $article_featured_image_credited = $base_article;
    $article_featured_image_credited['base_test_name'] .= 'featured_image_credit_query';
    $article_featured_image_credited['xml_parameters']['entrySlug'] = 'sample-article-15';
    $article_featured_image_credited['yaml_assertions'] = []; // Clear 'yaml_assertions' so we don't have to test all the defaults

    // The image has to have landed, or the toggle beside it would be inert.
    $article_featured_image_credited['yaml_assertions']['featured_image_16_9'] = $base_article['yaml_assertions']['featured_image_16_9'];
    $article_featured_image_credited['yaml_assertions']['featured_image_16_9']['value'] = 'default/2020-05-fpo_100.jpg';
    $article_featured_image_credited['yaml_assertions']['featured_image_16_9']['type'] = 'string';

    // And the credit the WordPress site displayed is surfaced rather than hidden.
    $article_featured_image_credited['yaml_assertions']['featured_image_credit_query'] = [
        'field' => 'featured_image_credit_query',
        'value' => true,
        'type' => 'boolean',
    ];

    // Add Article entry with a credited featured image to test cases
    $entryVariantTypes[] = $article_featured_image_credited;

    // Article entry with non-default related_articles

    $article_related_articles = $base_article;
    $article_related_articles['base_test_name'] .= 'related_articles';
    $article_related_articles['xml_parameters']['entrySlug'] = 'sample-article-12';
    $article_related_articles['yaml_assertions'] = []; // Clear 'yaml_assertions' so we don't have to test all the defaults
    $article_related_articles['yaml_assertions']['related_articles'] = $base_article['yaml_assertions']['related_articles'];
    $article_related_articles['yaml_assertions']['related_articles']['value'] = [
        '00000000-0000-0000-0000-000000000000', // Placeholder - will be resolved to actual topic entry ID at test time
    ];

    // Add Article entry with non-default related_articles to test cases
    $entryVariantTypes[] = $article_related_articles;

    // Article entry with non-default restriction

    $article_restriction = $base_article;
    $article_restriction['base_test_name'] .= 'restriction';
    $article_restriction['xml_parameters']['entrySlug'] = 'sample-article-14';
    $article_restriction['json_parameters']['restrict_on'] = true;
    $article_restriction['yaml_assertions'] = []; // Clear 'yaml_assertions' so we don't have to test all the defaults
    $article_restriction['yaml_assertions']['restriction_query'] = $base_article['yaml_assertions']['restriction_query'];
    $article_restriction['yaml_assertions']['restriction_query']['value'] = true;
    $article_restriction['yaml_assertions']['restriction_category'] = $base_article['yaml_assertions']['restriction_category'];
    $article_restriction['yaml_assertions']['restriction_category']['value'] = [
        'user_roles',
    ];
    $article_restriction['yaml_assertions']['restriction_user_roles'] = $base_article['yaml_assertions']['restriction_user_roles'];
    $article_restriction['yaml_assertions']['import_wordpress_notes'] = $base_article['yaml_assertions']['import_wordpress_notes'];
    $article_restriction['yaml_assertions']['import_wordpress_notes']['value'] = [
        'restriction_user_roles: "editor"',
    ];

    // Add Article entry with non-default restriction to test cases
    $entryVariantTypes[] = $article_restriction;

    // Topic with defaults

    $topic_default = $base_topic;
    $topic_default['base_test_name'] .= 'defaults';

    // Add topic with defaults entry to test cases
    $entryVariantTypes[] = $topic_default;

    // Topic entry with non-default wp:term_description

    $topic_term_description = $base_topic;
    $topic_term_description['base_test_name'] .= 'term_description';
    $topic_term_description['xml_parameters']['entrySlug'] = 'sample-topic-3';
    $topic_term_description['yaml_assertions'] = []; // Clear 'yaml_assertions' so we don't have to test all the defaults
    $topic_term_description['yaml_assertions']['excerpt'] = $base_topic['yaml_assertions']['excerpt'];
    $topic_term_description['yaml_assertions']['excerpt']['value'] = 'This is a sample topic description for testing purposes.';

    // Add Topic entry with non-default wp:term_description to test cases
    $entryVariantTypes[] = $topic_term_description;

    // Nested topic entry (child of another topic) with defaults

    $topic_nested_default = $base_topic;
    $topic_nested_default['base_test_name'] = 'topic entry nested with defaults';
    $topic_nested_default['xml_parameters']['entrySlug'] = 'sample-topic-1a';
    $topic_nested_default['yaml_assertions'] = []; // Clear 'yaml_assertions' so we don't have to test all the defaults
    $topic_nested_default['yaml_assertions']['title'] = $base_topic['yaml_assertions']['title'];
    $topic_nested_default['yaml_assertions']['title']['value'] = 'Sample Topic 1A';
    $topic_nested_default['yaml_assertions']['slug'] = $base_topic['yaml_assertions']['slug'];
    $topic_nested_default['yaml_assertions']['slug']['value'] = 'sample-topic-1a';

    // Add nested topic entry to test cases
    $entryVariantTypes[] = $topic_nested_default;

    // Knowledge Base entry with defaults

    $knowledge_base_default = $base_knowledge_base;
    $knowledge_base_default['base_test_name'] .= 'defaults';

    // Add knowledge base entry with defaults to test cases
    $entryVariantTypes[] = $knowledge_base_default;

    // Knowledge Base entry with non-default breadcrumbs_home_label

    $knowledge_base_breadcrumbs_home_label = $base_knowledge_base;
    $knowledge_base_breadcrumbs_home_label['base_test_name'] .= 'breadcrumbs_home_label';
    $knowledge_base_breadcrumbs_home_label['json_parameters']['breadcrumbs_home_label'] = 'BAR';
    $knowledge_base_breadcrumbs_home_label['yaml_assertions'] = []; // Clear 'yaml_assertions' so we don't have to test all the defaults
    $knowledge_base_breadcrumbs_home_label['yaml_assertions']['title'] = $base_knowledge_base['yaml_assertions']['title'];
    $knowledge_base_breadcrumbs_home_label['yaml_assertions']['title']['value'] = 'University of Arkansas for Medical Sciences BAR';
    $knowledge_base_breadcrumbs_home_label['yaml_assertions']['nav_alt_name'] = $base_knowledge_base['yaml_assertions']['nav_alt_name'];

    // Add Knowledge Base entry with non-default breadcrumbs_home_label to test cases
    $entryVariantTypes[] = $knowledge_base_breadcrumbs_home_label;

    // ---
    // Knowledge Base entry with home_sections_switch set to true and home_sections
    // containing "search"
    // ---

    $knowledge_base_home_sections_search = $base_knowledge_base;
    $knowledge_base_home_sections_search['base_test_name'] .= 'home_sections_switch with search';
    $knowledge_base_home_sections_search['json_parameters']['home_sections_switch'] = true;
    $knowledge_base_home_sections_search['yaml_assertions'] = []; // Clear 'yaml_assertions' so we don't have to test all the defaults
    $knowledge_base_home_sections_search['yaml_assertions']['knowledge_base_search_query'] = $base_knowledge_base['yaml_assertions']['knowledge_base_search_query'];

    // ---
    // Add Knowledge Base entry with home_sections_switch set to true and
    // home_sections containing "search" to test cases
    // ---
    $entryVariantTypes[] = $knowledge_base_home_sections_search;

    // ---
    // Knowledge Base entry with home_sections_switch set to true and home_sections
    // not containing "search"
    // ---

    $knowledge_base_home_sections_no_search = $base_knowledge_base;
    $knowledge_base_home_sections_no_search['base_test_name'] .= 'home_sections_switch without search';
    $knowledge_base_home_sections_no_search['json_parameters']['home_sections_switch'] = true;
    $knowledge_base_home_sections_no_search['json_parameters']['home_sections'] = 'topics';
    $knowledge_base_home_sections_no_search['yaml_assertions'] = []; // Clear 'yaml_assertions' so we don't have to test all the defaults
    $knowledge_base_home_sections_no_search['yaml_assertions']['knowledge_base_search_query'] = $base_knowledge_base['yaml_assertions']['knowledge_base_search_query'];
    $knowledge_base_home_sections_no_search['yaml_assertions']['knowledge_base_search_query']['value'] = false;

    // ---
    // Add Knowledge Base entry with home_sections_switch set to true and
    // home_sections not containing "search" to test cases
    // ---
    $entryVariantTypes[] = $knowledge_base_home_sections_no_search;

    // Knowledge Base entry with non-default search_title

    $knowledge_base_search_title = $base_knowledge_base;
    $knowledge_base_search_title['base_test_name'] .= 'search_title';
    $knowledge_base_search_title['json_parameters']['search_title'] = 'BAR';
    $knowledge_base_search_title['yaml_assertions'] = []; // Clear 'yaml_assertions' so we don't have to test all the defaults
    $knowledge_base_search_title['yaml_assertions']['knowledge_base_search_title'] = $base_knowledge_base['yaml_assertions']['knowledge_base_search_title'];
    $knowledge_base_search_title['yaml_assertions']['knowledge_base_search_title']['value'] = 'BAR';

    // Add Knowledge Base entry with non-default search_title to test cases
    $entryVariantTypes[] = $knowledge_base_search_title;

    // Knowledge Base entry with non-default search_placeholder

    $knowledge_base_search_placeholder = $base_knowledge_base;
    $knowledge_base_search_placeholder['base_test_name'] .= 'search_placeholder';
    $knowledge_base_search_placeholder['json_parameters']['search_placeholder'] = 'BAR';
    $knowledge_base_search_placeholder['yaml_assertions'] = []; // Clear 'yaml_assertions' so we don't have to test all the defaults
    $knowledge_base_search_placeholder['yaml_assertions']['knowledge_base_search_placeholder'] = $base_knowledge_base['yaml_assertions']['knowledge_base_search_placeholder'];
    $knowledge_base_search_placeholder['yaml_assertions']['knowledge_base_search_placeholder']['value'] = 'BAR';

    // Add Knowledge Base entry with non-default search_placeholder to test cases
    $entryVariantTypes[] = $knowledge_base_search_placeholder;

    // Knowledge Base entry with non-default cpt_topic_label_name

    $knowledge_base_cpt_topic_label_name = $base_knowledge_base;
    $knowledge_base_cpt_topic_label_name['base_test_name'] .= 'cpt_topic_label_name';
    $knowledge_base_cpt_topic_label_name['json_parameters']['cpt_topic_label_name'] = 'BAR';
    $knowledge_base_cpt_topic_label_name['yaml_assertions'] = []; // Clear 'yaml_assertions' so we don't have to test all the defaults
    $knowledge_base_cpt_topic_label_name['yaml_assertions']['topic_label'] = $base_knowledge_base['yaml_assertions']['topic_label'];
    $knowledge_base_cpt_topic_label_name['yaml_assertions']['topic_label']['value'] = 'BAR';

    // Add Knowledge Base entry with non-default cpt_topic_label_name to test cases
    $entryVariantTypes[] = $knowledge_base_cpt_topic_label_name;

    // Knowledge Base entry with non-default home_topics_limit

    $knowledge_base_home_topics_limit = $base_knowledge_base;
    $knowledge_base_home_topics_limit['base_test_name'] .= 'home_topics_limit';
    $knowledge_base_home_topics_limit['json_parameters']['home_topics_limit'] = '42';
    $knowledge_base_home_topics_limit['yaml_assertions'] = []; // Clear 'yaml_assertions' so we don't have to test all the defaults
    $knowledge_base_home_topics_limit['yaml_assertions']['topic_limit'] = $base_knowledge_base['yaml_assertions']['topic_limit'];
    $knowledge_base_home_topics_limit['yaml_assertions']['topic_limit']['value'] = 42;

    // Add Knowledge Base entry with non-default home_topics_limit to test cases
    $entryVariantTypes[] = $knowledge_base_home_topics_limit;

    // Knowledge Base entry with non-default show_all_label

    $knowledge_base_show_all_label = $base_knowledge_base;
    $knowledge_base_show_all_label['base_test_name'] .= 'show_all_label';
    $knowledge_base_show_all_label['json_parameters']['show_all_label'] = 'BAR';
    $knowledge_base_show_all_label['yaml_assertions'] = []; // Clear 'yaml_assertions' so we don't have to test all the defaults
    $knowledge_base_show_all_label['yaml_assertions']['show_all_topics_label'] = $base_knowledge_base['yaml_assertions']['show_all_topics_label'];
    $knowledge_base_show_all_label['yaml_assertions']['show_all_topics_label']['value'] = 'BAR';

    // Add Knowledge Base entry with non-default show_all_label to test cases
    $entryVariantTypes[] = $knowledge_base_show_all_label;

    // Knowledge Base entry with non-default home_topics_show_description

    $knowledge_base_home_topics_show_description = $base_knowledge_base;
    $knowledge_base_home_topics_show_description['base_test_name'] .= 'home_topics_show_description';
    $knowledge_base_home_topics_show_description['json_parameters']['home_topics_show_description'] = false;
    $knowledge_base_home_topics_show_description['yaml_assertions'] = []; // Clear 'yaml_assertions' so we don't have to test all the defaults
    $knowledge_base_home_topics_show_description['yaml_assertions']['topic_description_query'] = $base_knowledge_base['yaml_assertions']['topic_description_query'];
    $knowledge_base_home_topics_show_description['yaml_assertions']['topic_description_query']['value'] = false;

    // ---
    // Add Knowledge Base entry with non-default home_topics_show_description to test
    // cases
    // ---
    $entryVariantTypes[] = $knowledge_base_home_topics_show_description;

    // Knowledge Base entry with content restriction enabled but non-global

    $knowledge_base_restrict_on = $base_knowledge_base;
    $knowledge_base_restrict_on['base_test_name'] .= 'restrict_on not global';
    $knowledge_base_restrict_on['json_parameters']['restrict_on'] = true;
    $knowledge_base_restrict_on['json_parameters']['restrict_article_role'] = [
        'guest',
    ]; // double-check expected value format here (array or string?)
    $knowledge_base_restrict_on['yaml_assertions'] = []; // Clear 'yaml_assertions' so we don't have to test all the defaults
    $knowledge_base_restrict_on['yaml_assertions']['restriction_enabled'] = $base_knowledge_base['yaml_assertions']['restriction_enabled'];
    $knowledge_base_restrict_on['yaml_assertions']['restriction_enabled']['value'] = true;

    // Add Knowledge Base entry with content restriction enabled but non-global to test cases
    $entryVariantTypes[] = $knowledge_base_restrict_on;

    // Knowledge Base entry with content restriction enabled but non-global

    $knowledge_base_restrict_on_global = $base_knowledge_base;
    $knowledge_base_restrict_on_global['base_test_name'] .= 'restrict_on global';
    $knowledge_base_restrict_on_global['json_parameters']['restrict_on'] = true;
    $knowledge_base_restrict_on_global['json_parameters']['restrict_article_role'] = [
        'editor',
    ]; // double-check expected value format here (array or string?)
    $knowledge_base_restrict_on_global['yaml_assertions'] = []; // Clear 'yaml_assertions' so we don't have to test all the defaults
    $knowledge_base_restrict_on_global['yaml_assertions']['restriction_enabled'] = $base_knowledge_base['yaml_assertions']['restriction_enabled'];
    $knowledge_base_restrict_on_global['yaml_assertions']['restriction_enabled']['value'] = true;
    $knowledge_base_restrict_on_global['yaml_assertions']['restriction_global_query'] = $base_knowledge_base['yaml_assertions']['restriction_global_query'];
    $knowledge_base_restrict_on_global['yaml_assertions']['restriction_global_query']['value'] = true;
    $knowledge_base_restrict_on_global['yaml_assertions']['restriction_message'] = $base_knowledge_base['yaml_assertions']['restriction_message'];
    $knowledge_base_restrict_on_global['yaml_assertions']['restriction_message']['value'] = 'The content you are trying to access is for certain users only. Please log in to view it.';
    $knowledge_base_restrict_on_global['yaml_assertions']['restriction_category'] = $base_knowledge_base['yaml_assertions']['restriction_category'];
    $knowledge_base_restrict_on_global['yaml_assertions']['restriction_category']['value'] = [
        'user_roles',
    ];
    $knowledge_base_restrict_on_global['yaml_assertions']['restriction_user_roles'] = $base_knowledge_base['yaml_assertions']['restriction_user_roles'];
    $knowledge_base_restrict_on_global['yaml_assertions']['import_wordpress_notes'] = $base_knowledge_base['yaml_assertions']['import_wordpress_notes'];
    $knowledge_base_restrict_on_global['yaml_assertions']['import_wordpress_notes']['value'] = [
        'restriction_user_roles: "editor"',
    ];

    // Add Knowledge Base entry with content restriction enabled but non-global to test cases
    $entryVariantTypes[] = $knowledge_base_restrict_on_global;

    // Knowledge Base entry with non-default restrict_article_message

    $knowledge_base_restrict_article_message = $base_knowledge_base;
    $knowledge_base_restrict_article_message['base_test_name'] .= 'restrict_article_message';

    // These two once targeted `$knowledge_base_restrict_on_global`, which had already
    // been appended to `$entryVariantTypes` above — and PHP copies arrays by value, so
    // both writes were dead. This variant therefore never enabled `restrict_on`, the
    // importer's restriction extraction never ran for it, and its `restriction_message`
    // expectation could not be met by any correct importer. See wordpress-importer-archive#609.
    $knowledge_base_restrict_article_message['json_parameters']['restrict_on'] = true;
    $knowledge_base_restrict_article_message['json_parameters']['restrict_article_role'] = [
        'editor',
    ];
    $knowledge_base_restrict_article_message['json_parameters']['restrict_article_message'] = 'BAR';
    $knowledge_base_restrict_article_message['yaml_assertions'] = []; // Clear 'yaml_assertions' so we don't have to test all the defaults
    $knowledge_base_restrict_article_message['yaml_assertions']['restriction_message'] = $base_knowledge_base['yaml_assertions']['restriction_message'];
    $knowledge_base_restrict_article_message['yaml_assertions']['restriction_message']['value'] = 'BAR';

    // Add Knowledge Base entry with non-default restrict_article_message to test cases
    $entryVariantTypes[] = $knowledge_base_restrict_article_message;

    // Knowledge Base entry with non-default add_topic_search

    $knowledge_base_add_topic_search = $base_knowledge_base;
    $knowledge_base_add_topic_search['base_test_name'] .= 'add_topic_search';
    $knowledge_base_add_topic_search['json_parameters']['add_topic_search'] = true;
    $knowledge_base_add_topic_search['yaml_assertions'] = []; // Clear 'yaml_assertions' so we don't have to test all the defaults
    $knowledge_base_add_topic_search['yaml_assertions']['topic_search_query'] = $base_knowledge_base['yaml_assertions']['topic_search_query'];
    $knowledge_base_add_topic_search['yaml_assertions']['topic_search_query']['value'] = true;

    // Add Knowledge Base entry with non-default add_topic_search to test cases
    $entryVariantTypes[] = $knowledge_base_add_topic_search;

    // Knowledge Base entry with non-default show_topic_description

    $knowledge_base_show_topic_description = $base_knowledge_base;
    $knowledge_base_show_topic_description['base_test_name'] .= 'show_topic_description';
    $knowledge_base_show_topic_description['json_parameters']['show_topic_description'] = false;
    $knowledge_base_show_topic_description['yaml_assertions'] = []; // Clear 'yaml_assertions' so we don't have to test all the defaults
    $knowledge_base_show_topic_description['yaml_assertions']['subtopic_description_query'] = $base_knowledge_base['yaml_assertions']['subtopic_description_query'];
    $knowledge_base_show_topic_description['yaml_assertions']['subtopic_description_query']['value'] = false;

    // Add Knowledge Base entry with non-default show_topic_description to test cases
    $entryVariantTypes[] = $knowledge_base_show_topic_description;

    // Knowledge Base entry with non-default topic_articles_per_page

    $knowledge_base_topic_articles_per_page = $base_knowledge_base;
    $knowledge_base_topic_articles_per_page['base_test_name'] .= 'topic_articles_per_page';
    $knowledge_base_topic_articles_per_page['json_parameters']['topic_articles_per_page'] = '42';
    $knowledge_base_topic_articles_per_page['yaml_assertions'] = []; // Clear 'yaml_assertions' so we don't have to test all the defaults
    $knowledge_base_topic_articles_per_page['yaml_assertions']['topic_article_count'] = $base_knowledge_base['yaml_assertions']['topic_article_count'];
    $knowledge_base_topic_articles_per_page['yaml_assertions']['topic_article_count']['value'] = 42;

    // Add Knowledge Base entry with non-default topic_articles_per_page to test cases
    $entryVariantTypes[] = $knowledge_base_topic_articles_per_page;

    // Knowledge Base entry with non-default show_search_page_excerpt

    $knowledge_base_show_search_page_excerpt = $base_knowledge_base;
    $knowledge_base_show_search_page_excerpt['base_test_name'] .= 'show_search_page_excerpt';
    $knowledge_base_show_search_page_excerpt['json_parameters']['show_search_page_excerpt'] = false;
    $knowledge_base_show_search_page_excerpt['yaml_assertions'] = []; // Clear 'yaml_assertions' so we don't have to test all the defaults
    $knowledge_base_show_search_page_excerpt['yaml_assertions']['topic_article_description_query'] = $base_knowledge_base['yaml_assertions']['topic_article_description_query'];
    $knowledge_base_show_search_page_excerpt['yaml_assertions']['topic_article_description_query']['value'] = false;

    // Add Knowledge Base entry with non-default show_search_page_excerpt to test cases
    $entryVariantTypes[] = $knowledge_base_show_search_page_excerpt;

    // Knowledge Base entry with non-default show_search_page_last_edit

    $knowledge_base_show_search_page_last_edit = $base_knowledge_base;
    $knowledge_base_show_search_page_last_edit['base_test_name'] .= 'show_search_page_last_edit';
    $knowledge_base_show_search_page_last_edit['yaml_assertions'] = []; // Clear 'yaml_assertions' so we don't have to test all the defaults
    $knowledge_base_show_search_page_last_edit['yaml_assertions']['article_last_modified_query'] = $base_knowledge_base['yaml_assertions']['article_last_modified_query'];

    // ---
    // Add Knowledge Base entry with non-default show_search_page_last_edit to test
    // cases
    // ---
    $entryVariantTypes[] = $knowledge_base_show_search_page_last_edit;

    // Knowledge Base entry with non-default last_modified_date_text

    $knowledge_base_last_modified_date_text = $base_knowledge_base;
    $knowledge_base_last_modified_date_text['base_test_name'] .= 'last_modified_date_text';
    $knowledge_base_last_modified_date_text['json_parameters']['last_modified_date_text'] = 'BAR';
    $knowledge_base_last_modified_date_text['yaml_assertions'] = []; // Clear 'yaml_assertions' so we don't have to test all the defaults
    $knowledge_base_last_modified_date_text['yaml_assertions']['article_last_modified_label'] = $base_knowledge_base['yaml_assertions']['article_last_modified_label'];
    $knowledge_base_last_modified_date_text['yaml_assertions']['article_last_modified_label']['value'] = 'BAR';

    // Add Knowledge Base entry with non-default last_modified_date_text to test cases
    $entryVariantTypes[] = $knowledge_base_last_modified_date_text;

    // Knowledge Base entry with non-default show_article_author

    $knowledge_base_show_article_author = $base_knowledge_base;
    $knowledge_base_show_article_author['base_test_name'] .= 'show_article_author';
    $knowledge_base_show_article_author['json_parameters']['show_article_author'] = true;
    $knowledge_base_show_article_author['yaml_assertions'] = []; // Clear 'yaml_assertions' so we don't have to test all the defaults
    $knowledge_base_show_article_author['yaml_assertions']['article_creator_query'] = $base_knowledge_base['yaml_assertions']['article_creator_query'];
    $knowledge_base_show_article_author['yaml_assertions']['article_creator_query']['value'] = true;

    // Add Knowledge Base entry with non-default show_article_author to test cases
    $entryVariantTypes[] = $knowledge_base_show_article_author;

    // Knowledge Base entry with non-default show_reading_estimate

    $knowledge_base_show_reading_estimate = $base_knowledge_base;
    $knowledge_base_show_reading_estimate['base_test_name'] .= 'show_reading_estimate';
    $knowledge_base_show_reading_estimate['json_parameters']['show_reading_estimate'] = true;
    $knowledge_base_show_reading_estimate['yaml_assertions'] = []; // Clear 'yaml_assertions' so we don't have to test all the defaults
    $knowledge_base_show_reading_estimate['yaml_assertions']['article_estimated_reading_time_query'] = $base_knowledge_base['yaml_assertions']['article_estimated_reading_time_query'];
    $knowledge_base_show_reading_estimate['yaml_assertions']['article_estimated_reading_time_query']['value'] = true;

    // Add Knowledge Base entry with non-default show_reading_estimate to test cases
    $entryVariantTypes[] = $knowledge_base_show_reading_estimate;

    // Knowledge Base entry with non-default toc_dynamic_enable

    $knowledge_base_toc_dynamic_enable = $base_knowledge_base;
    $knowledge_base_toc_dynamic_enable['base_test_name'] .= 'toc_dynamic_enable';
    $knowledge_base_toc_dynamic_enable['json_parameters']['toc_dynamic_enable'] = true;
    $knowledge_base_toc_dynamic_enable['yaml_assertions'] = []; // Clear 'yaml_assertions' so we don't have to test all the defaults
    $knowledge_base_toc_dynamic_enable['yaml_assertions']['toc_query'] = $base_knowledge_base['yaml_assertions']['toc_query'];
    $knowledge_base_toc_dynamic_enable['yaml_assertions']['toc_query']['value'] = true;

    // Add Knowledge Base entry with non-default toc_dynamic_enable to test cases
    $entryVariantTypes[] = $knowledge_base_toc_dynamic_enable;

    // ---
    // Knowledge Base entry with non-default toc_dynamic_enable and
    // toc_headings_exclude
    // ---

    $knowledge_base_toc_headings_exclude = $base_knowledge_base;
    $knowledge_base_toc_headings_exclude['base_test_name'] .= 'toc_headings_exclude';
    $knowledge_base_toc_headings_exclude['json_parameters']['toc_dynamic_enable'] = true;
    $knowledge_base_toc_headings_exclude['json_parameters']['toc_headings_exclude'] = [
        'h2',
    ]; // double-check expected value format here (array or string?)
    $knowledge_base_toc_headings_exclude['yaml_assertions'] = []; // Clear 'yaml_assertions' so we don't have to test all the defaults
    $knowledge_base_toc_headings_exclude['yaml_assertions']['toc_query'] = $base_knowledge_base['yaml_assertions']['toc_query'];
    $knowledge_base_toc_headings_exclude['yaml_assertions']['toc_query']['value'] = true;
    $knowledge_base_toc_headings_exclude['yaml_assertions']['toc_heading_exclude'] = $base_knowledge_base['yaml_assertions']['toc_heading_exclude'];
    $knowledge_base_toc_headings_exclude['yaml_assertions']['toc_heading_exclude']['value'] = ['h2'];

    // ---
    // Add Knowledge Base entry with non-default toc_dynamic_enable and
    // toc_headings_exclude to test cases
    // ---
    $entryVariantTypes[] = $knowledge_base_toc_headings_exclude;

    // Knowledge Base entry with non-default toc_label

    $knowledge_base_toc_label = $base_knowledge_base;
    $knowledge_base_toc_label['base_test_name'] .= 'toc_label';
    $knowledge_base_toc_label['json_parameters']['toc_dynamic_enable'] = true;
    $knowledge_base_toc_label['json_parameters']['toc_label'] = 'BAR';
    $knowledge_base_toc_label['yaml_assertions'] = []; // Clear 'yaml_assertions' so we don't have to test all the defaults
    $knowledge_base_toc_label['yaml_assertions']['toc_query'] = $base_knowledge_base['yaml_assertions']['toc_query'];
    $knowledge_base_toc_label['yaml_assertions']['toc_query']['value'] = true;
    $knowledge_base_toc_label['yaml_assertions']['toc_label'] = $base_knowledge_base['yaml_assertions']['toc_label'];
    $knowledge_base_toc_label['yaml_assertions']['toc_label']['value'] = 'BAR';

    // Add Knowledge Base entry with non-default toc_label to test cases
    $entryVariantTypes[] = $knowledge_base_toc_label;

    // Knowledge Base entry with non-default article_attach_label

    $knowledge_base_article_attach_label = $base_knowledge_base;
    $knowledge_base_article_attach_label['base_test_name'] .= 'article_attach_label';
    $knowledge_base_article_attach_label['json_parameters']['article_attach_label'] = 'BAR';
    $knowledge_base_article_attach_label['yaml_assertions'] = []; // Clear 'yaml_assertions' so we don't have to test all the defaults
    $knowledge_base_article_attach_label['yaml_assertions']['attachments_label'] = $base_knowledge_base['yaml_assertions']['attachments_label'];
    $knowledge_base_article_attach_label['yaml_assertions']['attachments_label']['value'] = 'BAR';

    // Add Knowledge Base entry with non-default article_attach_label to test cases
    $entryVariantTypes[] = $knowledge_base_article_attach_label;

    // Knowledge Base entry with non-default show_related_articles

    $knowledge_base_show_related_articles = $base_knowledge_base;
    $knowledge_base_show_related_articles['base_test_name'] .= 'show_related_articles';
    $knowledge_base_show_related_articles['json_parameters']['show_related_articles'] = false;
    $knowledge_base_show_related_articles['yaml_assertions'] = []; // Clear 'yaml_assertions' so we don't have to test all the defaults
    $knowledge_base_show_related_articles['yaml_assertions']['related_articles_query'] = $base_knowledge_base['yaml_assertions']['related_articles_query'];
    $knowledge_base_show_related_articles['yaml_assertions']['related_articles_query']['value'] = false;

    // Add Knowledge Base entry with non-default show_related_articles to test cases
    $entryVariantTypes[] = $knowledge_base_show_related_articles;

    // Knowledge Base entry with non-default related_articles_label

    $knowledge_base_related_articles_label = $base_knowledge_base;
    $knowledge_base_related_articles_label['base_test_name'] .= 'related_articles_label';
    $knowledge_base_related_articles_label['json_parameters']['related_articles_label'] = 'BAR';
    $knowledge_base_related_articles_label['yaml_assertions'] = []; // Clear 'yaml_assertions' so we don't have to test all the defaults
    $knowledge_base_related_articles_label['yaml_assertions']['related_articles_label'] = $base_knowledge_base['yaml_assertions']['related_articles_label'];
    $knowledge_base_related_articles_label['yaml_assertions']['related_articles_label']['value'] = 'BAR';

    // Add Knowledge Base entry with non-default related_articles_label to test cases
    $entryVariantTypes[] = $knowledge_base_related_articles_label;

    // Construct test cases

    // Initialize test cases array
    $testCases = [];

    // Loop through entry variant types and construct test cases
    foreach ($entryVariantTypes as $entryVariantType) {
        // Construct base test name
        $baseTestName = $entryVariantType['base_test_name'];

        // Collect every field assertion for this variant into a single case so the
        // KB import runs once per variant instead of once per field (wordpress-importer-archive#391).
        $fieldAssertions = [];

        foreach ($entryVariantType['yaml_assertions'] as $assertion) {
            $fieldAssertions[] = [
                'field' => $assertion['field'],
                'value' => $assertion['value'],
                'type' => $assertion['type'],
            ];
        }

        $testCases[$baseTestName] = [
            'fieldAssertions' => $fieldAssertions,
            'postType' => $entryVariantType['xml_parameters']['postType'],
            'entryVariantType' => $entryVariantType['xml_parameters']['entryVariantType'],
            'entrySlug' => $entryVariantType['xml_parameters']['entrySlug'],
            'jsonParameters' => $entryVariantType['json_parameters'],
        ];
    }

    return $testCases;
}
