<?php

declare(strict_types=1);

/**
 * Data provider for individual YAML field validation tests.
 *
 * Each field is tested separately to make it easier to identify
 * which specific fields are failing during import validation.
 *
 * @return array<string, array<string, mixed>> Test cases keyed by label
 */
function pageBuilderYamlFieldValidationProvider(): array
{
    /** @var array<string, array<string, mixed>> $testCases */
    $testCases = [];
    $entryVariantTypes = [];

    // Create base page for all blocks
    $base = [
        'xml_parameters' => [
            'postType' => 'page',
            'entryVariantType' => null,
            'uniqueSlug' => null,
            'acfName' => 'acf/logo-list',
            'acfData' => [],
        ],
        'yaml_assertions' => [
            'blueprint' => [
                'field' => 'blueprint',
                'value' => 'landing_page',
                'type' => 'string',
            ],
            'title' => [
                'field' => 'title',
                'value' => 'Sample Page',
                'type' => 'string',
            ],
            'slug' => [
                'field' => 'slug',
                'value' => 'logo-list-page-entry-v01',
                'type' => 'string',
            ],
            'page builder enabled' => [
                'field' => 'page_builder.0.enabled',
                'value' => true,
                'type' => 'boolean',
            ],
            'password protected' => [
                'field' => 'password_protected',
                'value' => false,
                'type' => 'boolean',
            ],
        ],
    ];

    // Create base page for logo list block
    $base_logo_list_block = $base;
    $base_logo_list_block['xml_parameters']['entryVariantType'] = 'logo_list_v01';
    $base_logo_list_block['xml_parameters']['acfData'] = [
        'heading' => 'Sample Logo List Block',
        'hide_heading' => '0',
        'description' => 'This is a sample logo list block for testing purposes.',
        'background_color' => 'bg-auto',
        'filter_ids' => '["200"]',
        'filter_logic' => 'IN',
        'labels_ids' => '["100"]',
        'labels_logic' => 'IN',
        'featured' => '0',
        'layout' => 'grid',
        'width' => 'alignfull',
        'titles' => '0',
        'labels' => '1',
        'shortdescr' => '0',
        'links' => '1',
        'links_target' => '1',
        'order' => '["title|ASC"]',
        'max' => '',
        'more' => '0',
        'more_text' => '',
        'more_button_text' => '',
        'more_button_url' => '',
        'more_button_description' => '',
    ];
    $base_logo_list_block['yaml_assertions'] = \array_merge(
        $base_logo_list_block['yaml_assertions'],
        [
            'page builder id' => [
                'field' => 'page_builder.0.id',
                'value' => '#rowId(8)',
                'type' => 'string',
            ],
            'page builder type' => [
                'field' => 'page_builder.0.type',
                'value' => 'uamsweb_block_logo_list',
                'type' => 'string',
            ],
            'page builder block heading' => [
                'field' => 'page_builder.0.block_heading',
                'value' => 'Sample Logo List Block',
                'type' => 'string',
            ],
            'page builder hide block heading' => [
                'field' => 'page_builder.0.hide_block_heading',
                'value' => false,
                'type' => 'boolean',
            ],
            'page builder block description' => [
                'field' => 'page_builder.0.block_description',
                'value' => 'This is a sample logo list block for testing purposes.',
                'type' => 'string',
            ],
            'page builder background color' => [
                'field' => 'page_builder.0.background_color',
                'value' => 'bg-auto',
                'type' => 'string',
            ],
            'page builder logo list filter category terms' => [
                'field' => 'page_builder.0.logo_list_filter_category',
                // The page import now runs the logo list term pass, so the
                // category resolves to its `logos_item_categories` entry id,
                // generated per import and matched by shape (wordpress-importer-archive#1220)
                'value' => [
                    '#rowId(36)',
                ],
                'type' => 'array',
            ],
            'page builder logo list filter category logic' => [
                'field' => 'page_builder.0.logo_list_filter_category_logic',
                'value' => 'any',
                'type' => 'string',
            ],
            'page builder logo list filter label terms' => [
                'field' => 'page_builder.0.logo_list_filter_label',
                // A `logos_item_labels` entry id, matched by shape (wordpress-importer-archive#1220)
                'value' => [
                    '#rowId(36)',
                ],
                'type' => 'array',
            ],
            'page builder logo list filter label logic' => [
                'field' => 'page_builder.0.logo_list_filter_label_logic',
                'value' => 'any',
                'type' => 'string',
            ],
            'page builder logo list featured' => [
                'field' => 'page_builder.0.logo_list_featured',
                'value' => false,
                'type' => 'boolean',
            ],
            'page builder logo list layout' => [
                'field' => 'page_builder.0.logo_list_layout',
                'value' => 'grid',
                'type' => 'string',
            ],
            'page builder logo list width' => [
                'field' => 'page_builder.0.logo_list_width',
                'value' => 'alignfull',
                'type' => 'string',
            ],
            'page builder logo list titles' => [
                'field' => 'page_builder.0.logo_list_titles',
                'value' => false,
                'type' => 'boolean',
            ],
            'page builder logo list labels' => [
                'field' => 'page_builder.0.logo_list_labels',
                'value' => true,
                'type' => 'boolean',
            ],
            'page builder logo list shortdescr' => [
                'field' => 'page_builder.0.logo_list_shortdescr',
                'value' => false,
                'type' => 'boolean',
            ],
            'page builder logo list links' => [
                'field' => 'page_builder.0.logo_list_links',
                'value' => true,
                'type' => 'boolean',
            ],
            'page builder logo list links target' => [
                'field' => 'page_builder.0.logo_list_links_target',
                'value' => true,
                'type' => 'boolean',
            ],
            'page builder logo list sort' => [
                'field' => 'page_builder.0.logo_list_sort',
                'value' => [
                    [
                        'id' => '#rowId(8)',
                        'type' => 'sort_option',
                        'sort_by' => 'title',
                        'sort_order' => 'asc',
                        'enabled' => true,
                    ],
                ],
                'type' => 'array',
            ],
            'page builder more query' => [
                'field' => 'page_builder.0.more_query',
                'value' => false,
                'type' => 'boolean',
            ],
        ]
    );

    // Logo List Block v01 (base)
    $logo_list_block_v01 = $base_logo_list_block;
    $logo_list_block_v01['base_test_name'] = 'logo list block v01';
    $entryVariantTypes[] = $logo_list_block_v01;

    // Logo List Block v02 (hide_heading = 1)
    $logo_list_block_v02 = $base_logo_list_block;
    $logo_list_block_v02['base_test_name'] = 'logo list block v02';
    $logo_list_block_v02['xml_parameters']['entryVariantType'] = 'logo_list_v02';
    $logo_list_block_v02['xml_parameters']['acfData']['hide_heading'] = '1';
    $logo_list_block_v02['yaml_assertions']['page builder hide block heading']['value'] = true;
    $logo_list_block_v02['yaml_assertions']['slug']['value'] = 'logo-list-page-entry-v02';
    $entryVariantTypes[] = $logo_list_block_v02;

    // Logo List Block v03a (background_color = 'bg-white')
    $logo_list_block_v03a = $base_logo_list_block;
    $logo_list_block_v03a['base_test_name'] = 'logo list block v03a';
    $logo_list_block_v03a['xml_parameters']['entryVariantType'] = 'logo_list_v03a';
    $logo_list_block_v03a['xml_parameters']['acfData']['background_color'] = 'bg-white';
    $logo_list_block_v03a['yaml_assertions']['page builder background color']['value'] = 'bg-white';
    $logo_list_block_v03a['yaml_assertions']['slug']['value'] = 'logo-list-page-entry-v03a';
    $entryVariantTypes[] = $logo_list_block_v03a;

    // Logo List Block v03b (background_color = 'bg-gray')
    $logo_list_block_v03b = $base_logo_list_block;
    $logo_list_block_v03b['base_test_name'] = 'logo list block v03b';
    $logo_list_block_v03b['xml_parameters']['entryVariantType'] = 'logo_list_v03b';
    $logo_list_block_v03b['xml_parameters']['acfData']['background_color'] = 'bg-gray';
    $logo_list_block_v03b['yaml_assertions']['page builder background color']['value'] = 'bg-gray';
    $logo_list_block_v03b['yaml_assertions']['slug']['value'] = 'logo-list-page-entry-v03b';
    $entryVariantTypes[] = $logo_list_block_v03b;

    // Logo List Block v04 (filter_logic = 'AND')
    $logo_list_block_v04 = $base_logo_list_block;
    $logo_list_block_v04['base_test_name'] = 'logo list block v04';
    $logo_list_block_v04['xml_parameters']['entryVariantType'] = 'logo_list_v04';
    $logo_list_block_v04['xml_parameters']['acfData']['filter_logic'] = 'AND';
    $logo_list_block_v04['yaml_assertions']['page builder logo list filter category logic']['value'] = 'all';
    $logo_list_block_v04['yaml_assertions']['slug']['value'] = 'logo-list-page-entry-v04';
    $entryVariantTypes[] = $logo_list_block_v04;

    // Logo List Block v05 (labels_logic = 'AND')
    $logo_list_block_v05 = $base_logo_list_block;
    $logo_list_block_v05['base_test_name'] = 'logo list block v05';
    $logo_list_block_v05['xml_parameters']['entryVariantType'] = 'logo_list_v05';
    $logo_list_block_v05['xml_parameters']['acfData']['labels_logic'] = 'AND';
    $logo_list_block_v05['yaml_assertions']['page builder logo list filter label logic']['value'] = 'all';
    $logo_list_block_v05['yaml_assertions']['slug']['value'] = 'logo-list-page-entry-v05';
    $entryVariantTypes[] = $logo_list_block_v05;

    // Logo List Block v06 (featured = '1')
    $logo_list_block_v06 = $base_logo_list_block;
    $logo_list_block_v06['base_test_name'] = 'logo list block v06';
    $logo_list_block_v06['xml_parameters']['entryVariantType'] = 'logo_list_v06';
    $logo_list_block_v06['xml_parameters']['acfData']['featured'] = '1';
    $logo_list_block_v06['yaml_assertions']['page builder logo list featured']['value'] = true;
    $logo_list_block_v06['yaml_assertions']['slug']['value'] = 'logo-list-page-entry-v06';
    $entryVariantTypes[] = $logo_list_block_v06;

    // Logo List Block v07 (layout = 'vertical')
    $logo_list_block_v07 = $base_logo_list_block;
    $logo_list_block_v07['base_test_name'] = 'logo list block v07';
    $logo_list_block_v07['xml_parameters']['entryVariantType'] = 'logo_list_v07';
    $logo_list_block_v07['xml_parameters']['acfData']['layout'] = 'vertical';
    unset($logo_list_block_v07['xml_parameters']['acfData']['width']);
    unset($logo_list_block_v07['xml_parameters']['acfData']['titles']);
    unset($logo_list_block_v07['xml_parameters']['acfData']['shortdescr']);
    $logo_list_block_v07['yaml_assertions']['page builder logo list layout']['value'] = 'vertical';
    unset($logo_list_block_v07['yaml_assertions']['page builder logo list width']);
    unset($logo_list_block_v07['yaml_assertions']['page builder logo list titles']);
    unset($logo_list_block_v07['yaml_assertions']['page builder logo list shortdescr']);
    $logo_list_block_v07['yaml_assertions']['slug']['value'] = 'logo-list-page-entry-v07';
    $entryVariantTypes[] = $logo_list_block_v07;

    // Logo List Block v08a (width = 'aligncenter')
    $logo_list_block_v08a = $base_logo_list_block;
    $logo_list_block_v08a['base_test_name'] = 'logo list block v08a';
    $logo_list_block_v08a['xml_parameters']['entryVariantType'] = 'logo_list_v08a';
    $logo_list_block_v08a['xml_parameters']['acfData']['width'] = 'aligncenter';
    $logo_list_block_v08a['yaml_assertions']['page builder logo list width']['value'] = 'aligncenter';
    $logo_list_block_v08a['yaml_assertions']['slug']['value'] = 'logo-list-page-entry-v08a';
    $entryVariantTypes[] = $logo_list_block_v08a;

    // Logo List Block v08b (width = 'alignwide')
    $logo_list_block_v08b = $base_logo_list_block;
    $logo_list_block_v08b['base_test_name'] = 'logo list block v08b';
    $logo_list_block_v08b['xml_parameters']['entryVariantType'] = 'logo_list_v08b';
    $logo_list_block_v08b['xml_parameters']['acfData']['width'] = 'alignwide';
    $logo_list_block_v08b['yaml_assertions']['page builder logo list width']['value'] = 'alignwide';
    $logo_list_block_v08b['yaml_assertions']['slug']['value'] = 'logo-list-page-entry-v08b';
    $entryVariantTypes[] = $logo_list_block_v08b;

    // Logo List Block v09 (titles = '1')
    $logo_list_block_v09 = $base_logo_list_block;
    $logo_list_block_v09['base_test_name'] = 'logo list block v09';
    $logo_list_block_v09['xml_parameters']['entryVariantType'] = 'logo_list_v09';
    $logo_list_block_v09['xml_parameters']['acfData']['titles'] = '1';
    $logo_list_block_v09['yaml_assertions']['page builder logo list titles']['value'] = true;
    $logo_list_block_v09['yaml_assertions']['slug']['value'] = 'logo-list-page-entry-v09';
    $entryVariantTypes[] = $logo_list_block_v09;

    // Logo List Block v10 (labels = '0')
    $logo_list_block_v10 = $base_logo_list_block;
    $logo_list_block_v10['base_test_name'] = 'logo list block v10';
    $logo_list_block_v10['xml_parameters']['entryVariantType'] = 'logo_list_v10';
    $logo_list_block_v10['xml_parameters']['acfData']['labels'] = '0';
    $logo_list_block_v10['yaml_assertions']['page builder logo list labels']['value'] = false;
    $logo_list_block_v10['yaml_assertions']['slug']['value'] = 'logo-list-page-entry-v10';
    $entryVariantTypes[] = $logo_list_block_v10;

    // Logo List Block v11 (shortdescr = '1')
    $logo_list_block_v11 = $base_logo_list_block;
    $logo_list_block_v11['base_test_name'] = 'logo list block v11';
    $logo_list_block_v11['xml_parameters']['entryVariantType'] = 'logo_list_v11';
    $logo_list_block_v11['xml_parameters']['acfData']['shortdescr'] = '1';
    $logo_list_block_v11['yaml_assertions']['page builder logo list shortdescr']['value'] = true;
    $logo_list_block_v11['yaml_assertions']['slug']['value'] = 'logo-list-page-entry-v11';
    $entryVariantTypes[] = $logo_list_block_v11;

    // Logo List Block v12 (links = '0')
    $logo_list_block_v12 = $base_logo_list_block;
    $logo_list_block_v12['base_test_name'] = 'logo list block v12';
    $logo_list_block_v12['xml_parameters']['entryVariantType'] = 'logo_list_v12';
    $logo_list_block_v12['xml_parameters']['acfData']['links'] = '0';
    unset($logo_list_block_v12['xml_parameters']['acfData']['links_target']);
    $logo_list_block_v12['yaml_assertions']['page builder logo list links']['value'] = false;
    unset($logo_list_block_v12['yaml_assertions']['page builder logo list links target']);
    $logo_list_block_v12['yaml_assertions']['slug']['value'] = 'logo-list-page-entry-v12';
    $entryVariantTypes[] = $logo_list_block_v12;

    // Logo List Block v13 (links_target = '0')
    $logo_list_block_v13 = $base_logo_list_block;
    $logo_list_block_v13['base_test_name'] = 'logo list block v13';
    $logo_list_block_v13['xml_parameters']['entryVariantType'] = 'logo_list_v13';
    $logo_list_block_v13['xml_parameters']['acfData']['links_target'] = '0';
    $logo_list_block_v13['yaml_assertions']['page builder logo list links target']['value'] = false;
    $logo_list_block_v13['yaml_assertions']['slug']['value'] = 'logo-list-page-entry-v13';
    $entryVariantTypes[] = $logo_list_block_v13;

    // Logo List Block v14a (order = '["meta_value|ASC"]')
    $logo_list_block_v14a = $base_logo_list_block;
    $logo_list_block_v14a['base_test_name'] = 'logo list block v14a';
    $logo_list_block_v14a['xml_parameters']['entryVariantType'] = 'logo_list_v14a';
    $logo_list_block_v14a['xml_parameters']['acfData']['order'] = '["meta_value|ASC"]';
    $logo_list_block_v14a['yaml_assertions']['page builder logo list sort']['value'] = [
        [
            'id' => '#rowId(8)',
            'type' => 'sort_option',
            'sort_by' => 'logo_title',
            'sort_order' => 'asc',
            'enabled' => true,
        ],
    ];
    $logo_list_block_v14a['yaml_assertions']['slug']['value'] = 'logo-list-page-entry-v14a';
    $entryVariantTypes[] = $logo_list_block_v14a;

    // Logo List Block v14b (order = '["menu_order|ASC"]')
    $logo_list_block_v14b = $base_logo_list_block;
    $logo_list_block_v14b['base_test_name'] = 'logo list block v14b';
    $logo_list_block_v14b['xml_parameters']['entryVariantType'] = 'logo_list_v14b';
    $logo_list_block_v14b['xml_parameters']['acfData']['order'] = '["menu_order|ASC"]';
    $logo_list_block_v14b['yaml_assertions']['page builder logo list sort']['value'] = [
        [
            'id' => '#rowId(8)',
            'type' => 'sort_option',
            'sort_by' => 'order_values',
            'sort_key' => 'default-general',
            'sort_order' => 'asc',
            'enabled' => true,
        ],
    ];
    $logo_list_block_v14b['yaml_assertions']['slug']['value'] = 'logo-list-page-entry-v14b';
    $entryVariantTypes[] = $logo_list_block_v14b;

    // Logo List Block v14c (order = '["menu_order|DESC"]')
    $logo_list_block_v14c = $base_logo_list_block;
    $logo_list_block_v14c['base_test_name'] = 'logo list block v14c';
    $logo_list_block_v14c['xml_parameters']['entryVariantType'] = 'logo_list_v14c';
    $logo_list_block_v14c['xml_parameters']['acfData']['order'] = '["menu_order|DESC"]';
    $logo_list_block_v14c['yaml_assertions']['page builder logo list sort']['value'] = [
        [
            'id' => '#rowId(8)',
            'type' => 'sort_option',
            'sort_by' => 'order_values',
            'sort_key' => 'default-general',
            'sort_order' => 'desc',
            'enabled' => true,
        ],
    ];
    $logo_list_block_v14c['yaml_assertions']['slug']['value'] = 'logo-list-page-entry-v14c';
    $entryVariantTypes[] = $logo_list_block_v14c;

    // Logo List Block v14d (order = '["rand|ASC"]')
    $logo_list_block_v14d = $base_logo_list_block;
    $logo_list_block_v14d['base_test_name'] = 'logo list block v14d';
    $logo_list_block_v14d['xml_parameters']['entryVariantType'] = 'logo_list_v14d';
    $logo_list_block_v14d['xml_parameters']['acfData']['order'] = '["rand|ASC"]';
    $logo_list_block_v14d['yaml_assertions']['page builder logo list sort']['value'] = [
        [
            'id' => '#rowId(8)',
            'type' => 'sort_option',
            'sort_by' => 'random',
            'enabled' => true,
        ],
    ];
    $logo_list_block_v14d['yaml_assertions']['slug']['value'] = 'logo-list-page-entry-v14d';
    $entryVariantTypes[] = $logo_list_block_v14d;

    // Logo List Block v14e (order = '["title|DESC"]')
    $logo_list_block_v14e = $base_logo_list_block;
    $logo_list_block_v14e['base_test_name'] = 'logo list block v14e';
    $logo_list_block_v14e['xml_parameters']['entryVariantType'] = 'logo_list_v14e';
    $logo_list_block_v14e['xml_parameters']['acfData']['order'] = '["title|DESC"]';
    $logo_list_block_v14e['yaml_assertions']['page builder logo list sort']['value'] = [
        [
            'id' => '#rowId(8)',
            'type' => 'sort_option',
            'sort_by' => 'title',
            'sort_order' => 'desc',
            'enabled' => true,
        ],
    ];
    $logo_list_block_v14e['yaml_assertions']['slug']['value'] = 'logo-list-page-entry-v14e';
    $entryVariantTypes[] = $logo_list_block_v14e;

    // Logo List Block v14f (order = '["rand|DESC"]')
    $logo_list_block_v14f = $base_logo_list_block;
    $logo_list_block_v14f['base_test_name'] = 'logo list block v14f';
    $logo_list_block_v14f['xml_parameters']['entryVariantType'] = 'logo_list_v14f';
    $logo_list_block_v14f['xml_parameters']['acfData']['order'] = '["rand|DESC"]';
    $logo_list_block_v14f['yaml_assertions']['page builder logo list sort']['value'] = [
        [
            'id' => '#rowId(8)',
            'type' => 'sort_option',
            'sort_by' => 'random',
            'enabled' => true,
        ],
    ];
    $logo_list_block_v14f['yaml_assertions']['slug']['value'] = 'logo-list-page-entry-v14f';
    $entryVariantTypes[] = $logo_list_block_v14f;

    // Logo List Block v15a (order = '["menu_order|DESC","title|DESC"]')
    $logo_list_block_v15a = $base_logo_list_block;
    $logo_list_block_v15a['base_test_name'] = 'logo list block v15a';
    $logo_list_block_v15a['xml_parameters']['entryVariantType'] = 'logo_list_v15a';
    $logo_list_block_v15a['xml_parameters']['acfData']['order'] = '["menu_order|DESC","title|DESC"]';
    $logo_list_block_v15a['yaml_assertions']['page builder logo list sort']['value'] = [
        [
            'id' => '#rowId(8)',
            'type' => 'sort_option',
            'sort_by' => 'order_values',
            'sort_key' => 'default-general',
            'sort_order' => 'desc',
            'enabled' => true,
        ],
        [
            'id' => '#rowId(8)',
            'type' => 'sort_option',
            'sort_by' => 'title',
            'sort_order' => 'desc',
            'enabled' => true,
        ],
    ];
    $logo_list_block_v15a['yaml_assertions']['slug']['value'] = 'logo-list-page-entry-v15a';
    $entryVariantTypes[] = $logo_list_block_v15a;

    // Logo List Block v15b (order = '["title|ASC","menu_order|ASC","rand|ASC"]')
    $logo_list_block_v15b = $base_logo_list_block;
    $logo_list_block_v15b['base_test_name'] = 'logo list block v15b';
    $logo_list_block_v15b['xml_parameters']['entryVariantType'] = 'logo_list_v15b';
    $logo_list_block_v15b['xml_parameters']['acfData']['order'] = '["title|ASC","menu_order|ASC","rand|ASC"]';
    $logo_list_block_v15b['yaml_assertions']['page builder logo list sort']['value'] = [
        [
            'id' => '#rowId(8)',
            'type' => 'sort_option',
            'sort_by' => 'title',
            'sort_order' => 'asc',
            'enabled' => true,
        ],
        [
            'id' => '#rowId(8)',
            'type' => 'sort_option',
            'sort_by' => 'order_values',
            'sort_key' => 'default-general',
            'sort_order' => 'asc',
            'enabled' => true,
        ],
        [
            'id' => '#rowId(8)',
            'type' => 'sort_option',
            'sort_by' => 'random',
            'enabled' => true,
        ],
    ];
    $logo_list_block_v15b['yaml_assertions']['slug']['value'] = 'logo-list-page-entry-v15b';
    $entryVariantTypes[] = $logo_list_block_v15b;

    // Logo List Block v15c (order = '["meta_value|ASC","menu_order|DESC","title|ASC","rand|ASC"]')
    $logo_list_block_v15c = $base_logo_list_block;
    $logo_list_block_v15c['base_test_name'] = 'logo list block v15c';
    $logo_list_block_v15c['xml_parameters']['entryVariantType'] = 'logo_list_v15c';
    $logo_list_block_v15c['xml_parameters']['acfData']['order'] = '["meta_value|ASC","menu_order|DESC","title|ASC","rand|ASC"]';
    $logo_list_block_v15c['yaml_assertions']['page builder logo list sort']['value'] = [
        [
            'id' => '#rowId(8)',
            'type' => 'sort_option',
            'sort_by' => 'logo_title',
            'sort_order' => 'asc',
            'enabled' => true,
        ],
        [
            'id' => '#rowId(8)',
            'type' => 'sort_option',
            'sort_by' => 'order_values',
            'sort_key' => 'default-general',
            'sort_order' => 'desc',
            'enabled' => true,
        ],
        [
            'id' => '#rowId(8)',
            'type' => 'sort_option',
            'sort_by' => 'title',
            'sort_order' => 'asc',
            'enabled' => true,
        ],
        [
            'id' => '#rowId(8)',
            'type' => 'sort_option',
            'sort_by' => 'random',
            'enabled' => true,
        ],
    ];
    $logo_list_block_v15c['yaml_assertions']['slug']['value'] = 'logo-list-page-entry-v15c';
    $entryVariantTypes[] = $logo_list_block_v15c;

    // Logo List Block v16 (max = '2')
    $logo_list_block_v16 = $base_logo_list_block;
    $logo_list_block_v16['base_test_name'] = 'logo list block v16';
    $logo_list_block_v16['xml_parameters']['entryVariantType'] = 'logo_list_v16';
    $logo_list_block_v16['xml_parameters']['acfData']['max'] = '2';
    // ---
    // The handle is `logo_list_max`, not `max`. `LogoListParser` reads the ACF
    // attribute `block_logo_list_max` and writes `logo_list_max`, matching
    // `handle: logo_list_max` in the host app's `uamsweb_block_logo_list.yaml`
    // fieldset and its `logo_list_*` siblings. `page_builder.0.max` never existed,
    // so `getNestedValue()` returned null and this row failed rather than
    // asserting anything (wordpress-importer-archive#482). It is an integer, because the parser casts
    // through `getOptionalIntAttribute()`.
    // ---
    $logo_list_block_v16['yaml_assertions']['page builder max'] = [
        'field' => 'page_builder.0.logo_list_max',
        'value' => 2,
        'type' => 'integer',
    ];
    $logo_list_block_v16['yaml_assertions']['slug']['value'] = 'logo-list-page-entry-v16';
    $entryVariantTypes[] = $logo_list_block_v16;

    // Logo List Block v17a (more = '1'; more_button_target = '1')
    $logo_list_block_v17a = $base_logo_list_block;
    $logo_list_block_v17a['base_test_name'] = 'logo list block v17a';
    $logo_list_block_v17a['xml_parameters']['entryVariantType'] = 'logo_list_v17a';
    $logo_list_block_v17a['xml_parameters']['acfData']['more'] = '1';
    $logo_list_block_v17a['xml_parameters']['acfData']['more_text'] = 'Lorem ipsum dolor sit amet';
    $logo_list_block_v17a['xml_parameters']['acfData']['more_button_text'] = 'Aenean commodo';
    $logo_list_block_v17a['xml_parameters']['acfData']['more_button_url'] = [
        'url' => 'https://www.google.com/',
        'target' => '_blank',
    ];
    $logo_list_block_v17a['xml_parameters']['acfData']['more_button_description'] = 'Ligula eget dolor';
    $logo_list_block_v17a['yaml_assertions']['page builder more query']['value'] = true;
    $logo_list_block_v17a['yaml_assertions']['page builder more heading'] = [
        'field' => 'page_builder.0.more_heading',
        'value' => 'Lorem ipsum dolor sit amet',
        'type' => 'string',
    ];
    $logo_list_block_v17a['yaml_assertions']['page builder more button text'] = [
        'field' => 'page_builder.0.more_button_text',
        'value' => 'Aenean commodo',
        'type' => 'string',
    ];
    $logo_list_block_v17a['yaml_assertions']['page builder more button url'] = [
        'field' => 'page_builder.0.more_button_url',
        'value' => 'https://www.google.com/',
        'type' => 'string',
    ];
    $logo_list_block_v17a['yaml_assertions']['page builder more button target'] = [
        'field' => 'page_builder.0.more_button_target',
        'value' => true,
        'type' => 'boolean',
    ];
    $logo_list_block_v17a['yaml_assertions']['page builder more button link description'] = [
        'field' => 'page_builder.0.more_button_link_description',
        'value' => 'Ligula eget dolor',
        'type' => 'string',
    ];
    $logo_list_block_v17a['yaml_assertions']['slug']['value'] = 'logo-list-page-entry-v17a';
    $entryVariantTypes[] = $logo_list_block_v17a;

    // Logo List Block v17b (more = '1'; more_button_target = '0')
    $logo_list_block_v17b = $logo_list_block_v17a;
    $logo_list_block_v17b['base_test_name'] = 'logo list block v17b';
    $logo_list_block_v17b['xml_parameters']['entryVariantType'] = 'logo_list_v17b';
    $logo_list_block_v17b['xml_parameters']['acfData']['more_button_url'] = [
        'url' => 'https://www.google.com/',
        'target' => '',
    ];
    $logo_list_block_v17b['yaml_assertions']['page builder more button target']['value'] = false;
    $logo_list_block_v17b['yaml_assertions']['slug']['value'] = 'logo-list-page-entry-v17b';
    $entryVariantTypes[] = $logo_list_block_v17b;

    // Loop through entry variant types and add to test cases
    foreach ($entryVariantTypes as $entryVariantType) {
        $baseTestName = $entryVariantType['base_test_name'];

        // Collect every valid field assertion for this variant into a single case so
        // the import runs once per variant rather than once per field. Each field is
        // still asserted individually inside the test (wordpress-importer-archive#391).
        $fieldAssertions = [];

        foreach ($entryVariantType['yaml_assertions'] as $assertion) {
            if (
                ! \is_array($assertion)
                || ! isset($assertion['field'], $assertion['value'], $assertion['type'])
            ) {
                continue;
            }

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
            'uniqueSlug' => $entryVariantType['xml_parameters']['uniqueSlug'],
            'acfName' => $entryVariantType['xml_parameters']['acfName'],
            'acfData' => $entryVariantType['xml_parameters']['acfData'],
        ];
    }

    return $testCases;
}
