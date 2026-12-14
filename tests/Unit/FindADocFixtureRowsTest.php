<?php

declare(strict_types=1);

/**
 * The Find-a-Doc fixtures carry a filled row for each repeater their importer
 * reads, and a declared choice in each choice field (#776).
 *
 * `tests/Fixtures/migration-api/posts-policy.json` lists, for each of the six
 * Find-a-Doc post types, the repeaters the importer reads and the declared
 * choices of each choice field, taken from the plugin's ACF JSON.
 * `scripts/build-migration-api-fixtures.mjs` builds the fixtures from it.
 * These tests check the committed fixtures against the policy, so a fixture
 * rebuilt without it, or edited by hand, fails here.
 *
 * @command  php vendor/bin/pest tests/Unit/FindADocFixtureRowsTest.php
 */

/**
 * The Find-a-Doc post types the policy covers.
 *
 * @var list<string>
 */
const FIND_A_DOC_FIXTURE_TYPES = ['clinical-resource', 'condition', 'expertise', 'location', 'provider', 'treatment'];

/**
 * Decode a JSON file into an array, failing the test when it is not one.
 *
 * @param  string  $path  The file to read
 * @return array<mixed> The decoded array
 */
function findADocJson(string $path): array
{
    $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    expect($decoded)->toBeArray("{$path} is not a JSON object or array");

    return is_array($decoded) ? $decoded : [];
}

/**
 * The posts policy, keyed by post type.
 *
 * @return array<string, array{repeaters: array<string, list<string>>, choices: array<string, array{choices: list<string>, multiple: bool}>, values?: array<string, string>}> Each type's repeaters, choice fields and set values
 */
function findADocPolicy(): array
{
    /** @var array{types: array<string, array{repeaters: array<string, list<string>>, choices: array<string, array{choices: list<string>, multiple: bool}>, values?: array<string, string>}>} $policy */
    $policy = findADocJson(__DIR__.'/../Fixtures/migration-api/posts-policy.json');

    return $policy['types'];
}

/**
 * The meta of each record in a post type's fixture, flattened to its first value.
 *
 * @param  string  $type  The post type
 * @return list<array<string, string>> One meta map per record
 */
function findADocFixtureMeta(string $type): array
{
    $records = [];
    foreach (findADocJson(__DIR__."/../Fixtures/migration-api/posts/{$type}.json") as $record) {
        $meta = is_array($record) && is_array($record['meta'] ?? null) ? $record['meta'] : [];
        $flat = [];
        foreach ($meta as $key => $values) {
            $first = is_array($values) ? ($values[0] ?? null) : null;
            $flat[(string) $key] = is_string($first) ? $first : '';
        }
        $records[] = $flat;
    }

    return $records;
}

/**
 * The repeaters whose row count or first row a record's meta is missing.
 *
 * @param  array<string, string>  $meta  A record's meta
 * @param  array<string, list<string>>  $repeaters  Each repeater and the sub-fields of its rows
 * @return list<string> One message per missing count or sub-field
 */
function findADocMissingRows(array $meta, array $repeaters): array
{
    $missing = [];
    foreach ($repeaters as $repeater => $subs) {
        // A repeater's count is the number of rows, and the importer reads none below 1
        if (preg_match('/^[1-9]\d*$/', $meta[$repeater] ?? '') !== 1) {
            $missing[] = "{$repeater}: no row count";
        }
        foreach ($subs as $sub) {
            if (($meta["{$repeater}_0_{$sub}"] ?? '') === '') {
                $missing[] = "{$repeater}_0_{$sub}: missing";
            }
        }
    }

    return $missing;
}

/**
 * The choice fields in a record's meta whose value is not one of their declared choices.
 *
 * @param  array<string, string>  $meta  A record's meta
 * @param  array<string, array{choices: list<string>, multiple: bool}>  $choices  Each choice field's declared choices
 * @return list<string> One message per undeclared value
 */
function findADocUndeclaredChoices(array $meta, array $choices): array
{
    $undeclared = [];
    foreach ($choices as $key => $field) {
        if (! array_key_exists($key, $meta)) {
            continue;
        }
        // A field that holds several choices is stored as a serialized array, and anything else is not one
        $serialized = preg_match('/^a:\d+:\{.*\}$/s', $meta[$key]) === 1;
        $values = $field['multiple']
            ? ($serialized ? unserialize($meta[$key], ['allowed_classes' => false]) : null)
            : [$meta[$key]];
        if (! is_array($values) || $values === []) {
            $undeclared[] = "{$key}: '{$meta[$key]}' is not a serialized list of choices";

            continue;
        }
        foreach ($values as $value) {
            if (! is_string($value) || ! in_array($value, $field['choices'], true)) {
                $undeclared[] = "{$key}: '".(is_string($value) ? $value : gettype($value))."' is not a declared choice";
            }
        }
    }

    return $undeclared;
}

/**
 * The choice fields a record's meta should carry and does not.
 *
 * A choice field inside a repeater row is expected only when the record holds that repeater.
 *
 * @param  array<string, string>  $meta  A record's meta
 * @param  array<string, array{choices: list<string>, multiple: bool}>  $choices  Each choice field's declared choices
 * @return list<string> The missing keys
 */
function findADocMissingChoices(array $meta, array $choices): array
{
    $missing = [];
    foreach (array_keys($choices) as $key) {
        // A row of a repeater the record does not hold has nowhere to be
        if (preg_match('/^(.*?)_0_/', $key, $row) === 1 && ! array_key_exists($row[1], $meta)) {
            continue;
        }
        if (! array_key_exists($key, $meta)) {
            $missing[] = $key;
        }
    }

    return $missing;
}

it('covers exactly the six Find-a-Doc post types', function (): void {
    $types = array_keys(findADocPolicy());
    sort($types);

    expect($types)->toBe(FIND_A_DOC_FIXTURE_TYPES);
});

it('gives every repeater the importer reads a row count and a filled first row, in every record', function (): void {
    $failures = [];
    $records = 0;
    $checked = 0;
    foreach (findADocPolicy() as $type => $entry) {
        foreach (findADocFixtureMeta($type) as $index => $meta) {
            $records++;
            $checked += count($entry['repeaters']);
            foreach (findADocMissingRows($meta, $entry['repeaters']) as $missing) {
                $failures[] = "{$type} record {$index}: {$missing}";
            }
        }
    }

    expect($failures)->toBe([])
        // The control: two records of each of the six types, each with repeaters to check
        ->and($records)->toBe(12)
        ->and($checked)->toBeGreaterThanOrEqual(12);
});

it('carries every choice field the policy declares, unless it is a row of a repeater the record lacks', function (): void {
    $failures = [];
    foreach (findADocPolicy() as $type => $entry) {
        foreach (findADocFixtureMeta($type) as $index => $meta) {
            foreach (findADocMissingChoices($meta, $entry['choices']) as $key) {
                $failures[] = "{$type} record {$index}: {$key} is missing";
            }
        }
    }

    expect($failures)->toBe([]);
});

it('holds each value the policy sets, such as a switch that gates a repeater', function (): void {
    $failures = [];
    $checked = 0;
    foreach (findADocPolicy() as $type => $entry) {
        foreach (findADocFixtureMeta($type) as $index => $meta) {
            foreach ($entry['values'] ?? [] as $key => $value) {
                $checked++;
                if (($meta[$key] ?? null) !== $value) {
                    $failures[] = "{$type} record {$index}: {$key} is not '{$value}'";
                }
            }
        }
    }

    expect($failures)->toBe([])
        ->and($checked)->toBeGreaterThan(0);
});

it('holds a declared choice in every choice field, in every record', function (): void {
    $failures = [];
    $checked = 0;
    foreach (findADocPolicy() as $type => $entry) {
        foreach (findADocFixtureMeta($type) as $index => $meta) {
            $checked += count(array_intersect_key($entry['choices'], $meta));
            foreach (findADocUndeclaredChoices($meta, $entry['choices']) as $undeclared) {
                $failures[] = "{$type} record {$index}: {$undeclared}";
            }
        }
    }

    expect($failures)->toBe([])
        // The control: the fixtures carry choice fields, so an empty failure list means something
        ->and($checked)->toBeGreaterThan(0);
});

it('reports a missing row count, a missing sub-field and a count of zero', function (): void {
    $repeaters = ['physician_awards' => ['title', 'year']];

    expect(findADocMissingRows(['physician_awards' => '1', 'physician_awards_0_title' => 'A', 'physician_awards_0_year' => '2020'], $repeaters))->toBe([])
        ->and(findADocMissingRows(['physician_awards_0_title' => 'A', 'physician_awards_0_year' => '2020'], $repeaters))->toBe(['physician_awards: no row count'])
        ->and(findADocMissingRows(['physician_awards' => '0', 'physician_awards_0_title' => 'A', 'physician_awards_0_year' => '2020'], $repeaters))->toBe(['physician_awards: no row count'])
        ->and(findADocMissingRows(['physician_awards' => '1', 'physician_awards_0_title' => 'A'], $repeaters))->toBe(['physician_awards_0_year: missing']);
});

it('reports a missing choice field, but not a row of a repeater the record lacks', function (): void {
    $choices = [
        'kind' => ['choices' => ['a'], 'multiple' => false],
        'cta_0_action' => ['choices' => ['b'], 'multiple' => false],
    ];

    expect(findADocMissingChoices(['kind' => 'a'], $choices))->toBe([])
        ->and(findADocMissingChoices([], $choices))->toBe(['kind'])
        ->and(findADocMissingChoices(['kind' => 'a', 'cta' => '1'], $choices))->toBe(['cta_0_action']);
});

it('reports a value outside the declared choices, single or serialized', function (): void {
    $choices = [
        'clinical_resource_type' => ['choices' => ['text', 'video'], 'multiple' => false],
        'schema_medicinesystem' => ['choices' => ['0', '1'], 'multiple' => true],
    ];

    expect(findADocUndeclaredChoices(['clinical_resource_type' => 'video', 'schema_medicinesystem' => 'a:1:{i:0;s:1:"1";}'], $choices))->toBe([])
        ->and(findADocUndeclaredChoices(['clinical_resource_type' => 'example clinical_resource_type 1'], $choices))->toBe(["clinical_resource_type: 'example clinical_resource_type 1' is not a declared choice"])
        ->and(findADocUndeclaredChoices(['schema_medicinesystem' => 'a:1:{i:0;s:1:"7";}'], $choices))->toBe(["schema_medicinesystem: '7' is not a declared choice"])
        ->and(findADocUndeclaredChoices(['schema_medicinesystem' => '1'], $choices))->toBe(["schema_medicinesystem: '1' is not a serialized list of choices"])
        ->and(findADocUndeclaredChoices(['unrelated' => 'x'], $choices))->toBe([]);
});
