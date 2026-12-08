<?php

declare(strict_types=1);

/**
 * The synthetic migration API fixtures under `tests/Fixtures/migration-api/`
 * match the payload shapes in `docs/migration-api-contract.md` (#70).
 *
 * The fixtures are built by `scripts/build-migration-api-fixtures.mjs` from the
 * shape of a private capture, with invented values. These tests pin two
 * things: that the set of fixtures is exactly the post types and taxonomies
 * the capture served, so a type with no capture has no fixture, and that each
 * record carries the members the contract documents, with their types.
 *
 * @command  php vendor/bin/pest tests/Unit/MigrationApiFixtureShapeTest.php
 */

/**
 * The directory the fixtures live in.
 *
 * @return string The absolute path of `tests/Fixtures/migration-api`
 */
function migrationApiFixtureDir(): string
{
    return __DIR__.'/../Fixtures/migration-api';
}

/**
 * The post types the 2026-11 capture served on at least one site.
 *
 * @var list<string>
 */
const MIGRATION_API_CAPTURED_POST_TYPES = [
    'attachment', 'clinical-resource', 'condition', 'expertise', 'kb', 'location',
    'logo-list-item', 'nav_menu_item', 'page', 'post', 'provider', 'redirect_rule',
    'tablepress_table', 'treatment', 'uamspeople', 'wp_block', 'wp_global_styles',
];

/**
 * The taxonomies the 2026-11 capture served on at least one site.
 *
 * @var list<string>
 */
const MIGRATION_API_CAPTURED_TAXONOMIES = [
    'academic_admin_title', 'academic_college', 'academic_department', 'academic_position',
    'academic_title', 'affiliation', 'association', 'board', 'brand_organization',
    'brand_organization_uams', 'building', 'category', 'certifying_body', 'clinical_admin_title',
    'clinical_title', 'degree', 'educationtype', 'gmb_cat_location', 'gmb_cat_provider',
    'institute_affiliation', 'kbtag', 'kbtopic', 'language', 'location_type', 'logo-list-category',
    'logo-list-label', 'nav_menu', 'parking', 'patient_type', 'portal', 'post_tag', 'recognition',
    'region', 'residency_year', 'school', 'service_line', 'uamspeople-categories',
];

/**
 * The members every post record carries, from the contract's *Posts* section.
 *
 * @var list<string>
 */
const MIGRATION_API_POST_MEMBERS = [
    'id', 'type', 'slug', 'status', 'title', 'author', 'date_created', 'date_created_gmt',
    'date_modified', 'date_modified_gmt', 'content', 'excerpt', 'parent', 'menu_order', 'guid',
    'link', 'is_sticky', 'ping_status', 'comment_status', 'post_password', 'terms', 'attachment',
    'meta', 'acf', 'identifiers',
];

/**
 * The members every term record carries, from the contract's *Terms* section.
 *
 * @var list<string>
 */
const MIGRATION_API_TERM_MEMBERS = [
    'id', 'taxonomy', 'name', 'slug', 'description', 'parent', 'parent_slug', 'term_taxonomy_id',
    'count', 'link', 'meta', 'acf',
];

/**
 * Read one fixture file as a list of records.
 *
 * @param  string  $kind  `posts` or `terms`
 * @param  string  $name  The post type or taxonomy
 * @return list<array<string, mixed>> The fixture's records
 */
function migrationApiFixture(string $kind, string $name): array
{
    // Decode strictly, so a malformed fixture fails here rather than reading as empty
    $records = json_decode((string) file_get_contents(migrationApiFixtureDir()."/{$kind}/{$name}.json"), true, 512, JSON_THROW_ON_ERROR);

    expect($records)->toBeArray()->toBeList()->not->toBeEmpty();

    /** @var list<array<string, mixed>> $records */
    return $records;
}

/**
 * The fixture names present on disk for one kind.
 *
 * @param  string  $kind  `posts` or `terms`
 * @return list<string> The names, sorted
 */
function migrationApiFixtureNames(string $kind): array
{
    // glob() answers false on an error, which is not the same as no fixtures
    $files = glob(migrationApiFixtureDir()."/{$kind}/*.json");
    if ($files === false) {
        throw new RuntimeException("Cannot list the {$kind} fixtures.");
    }

    $names = array_map(static fn (string $file): string => basename($file, '.json'), $files);
    sort($names);

    return $names;
}

/**
 * Assert that a value is a JSON object as decoded (a string-keyed array) or
 * the empty array PHP serves for an empty map, and return it.
 *
 * @param  mixed  $value  The decoded value
 * @param  string  $what  A label for the failure message
 * @return array<string, mixed> The map
 */
function expectMigrationApiMap(mixed $value, string $what): array
{
    if (! is_array($value)) {
        throw new UnexpectedValueException($what.' should be a map, got '.get_debug_type($value).'.');
    }

    $map = [];
    foreach ($value as $key => $member) {
        expect($key)->toBeString($what.' should be keyed by name');
        $map[(string) $key] = $member;
    }

    return $map;
}

it('has a fixture for each captured post type, and no other', function (): void {
    expect(migrationApiFixtureNames('posts'))->toBe(MIGRATION_API_CAPTURED_POST_TYPES);
});

it('has a fixture for each captured taxonomy, and no other', function (): void {
    expect(migrationApiFixtureNames('terms'))->toBe(MIGRATION_API_CAPTURED_TAXONOMIES);
});

it('gives each post record the documented members and types', function (string $type): void {
    foreach (migrationApiFixture('posts', $type) as $record) {
        // Exactly the documented members, so an added or dropped member fails here
        expect(array_keys($record))->toEqualCanonicalizing(MIGRATION_API_POST_MEMBERS);

        expect($record['id'])->toBeInt()
            ->and($record['type'])->toBe($type)
            ->and($record['parent'])->toBeInt()
            ->and($record['menu_order'])->toBeInt()
            ->and($record['is_sticky'])->toBeBool();

        foreach (['slug', 'status', 'title', 'content', 'excerpt', 'guid', 'link', 'ping_status', 'comment_status', 'post_password', 'date_created', 'date_created_gmt', 'date_modified', 'date_modified_gmt'] as $member) {
            expect($record[$member])->toBeString("{$type}.{$member} should be a string");
        }

        // The author is a reference, not the full author record
        expect($record['author'])->toBeArray()->toHaveKeys(['id', 'login', 'display_name']);

        // Terms are grouped by taxonomy, each a list of term references
        foreach (expectMigrationApiMap($record['terms'], "{$type}.terms") as $taxonomy => $refs) {
            if (! is_array($refs) || ! array_is_list($refs)) {
                throw new UnexpectedValueException("{$type}.terms.{$taxonomy} should be a list.");
            }

            foreach ($refs as $ref) {
                expect($ref)->toBeArray()->toHaveKeys(['term_id', 'slug', 'name', 'parent', 'description']);
            }
        }

        // Meta maps each key to a list of values, as get_post_meta() without a key returns
        foreach (expectMigrationApiMap($record['meta'], "{$type}.meta") as $key => $values) {
            expect($values)->toBeList("{$type}.meta.{$key} should be a list");
        }

        // The ACF view carries values by field key and by field name
        expect($record['acf'])->toBeArray()->toHaveKeys(['keys', 'names', 'defaulted', 'name_collisions']);

        // Only attachments carry the attachment member
        if ($type === 'attachment') {
            expect($record['attachment'])->toBeArray()->toHaveKeys(['url', 'mime_type', 'file', 'alt', 'metadata']);
        } else {
            expect($record['attachment'])->toBeNull();
        }

        expect($record['identifiers'] === null || is_array($record['identifiers']))->toBeTrue("{$type}.identifiers should be null or a map");
    }
})->with(MIGRATION_API_CAPTURED_POST_TYPES);

it('gives each term record the documented members and types', function (string $taxonomy): void {
    foreach (migrationApiFixture('terms', $taxonomy) as $record) {
        expect(array_keys($record))->toEqualCanonicalizing(MIGRATION_API_TERM_MEMBERS);

        expect($record['id'])->toBeInt()
            ->and($record['taxonomy'])->toBe($taxonomy)
            ->and($record['parent'])->toBeInt()
            ->and($record['term_taxonomy_id'])->toBeInt()
            ->and($record['count'])->toBeInt();

        foreach (['name', 'slug', 'description', 'parent_slug', 'link'] as $member) {
            expect($record[$member])->toBeString("{$taxonomy}.{$member} should be a string");
        }

        expectMigrationApiMap($record['meta'], "{$taxonomy}.meta");
        expect($record['acf'])->toBeArray()->toHaveKeys(['keys', 'names', 'defaulted', 'name_collisions']);
    }
})->with(MIGRATION_API_CAPTURED_TAXONOMIES);
