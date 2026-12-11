<?php

declare(strict_types=1);

/**
 * Tests that a location's description is split into the lead and the description sections
 * (wordpress-importer#7, decision 13 of its field mapping).
 *
 * @command  php vendor/bin/pest tests/Unit/Locations/LocationDescriptionMapperTest.php
 */

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationDescriptionMapper;

/**
 * A mapper whose set ids count up from 1.
 *
 * @return LocationDescriptionMapper The mapper
 */
function ldmMapper(): LocationDescriptionMapper
{
    $id = 0;

    return new LocationDescriptionMapper(static function () use (&$id): string {
        return 'id'.++$id;
    });
}

it('keeps a description with no heading whole, as the lead', function (): void {
    expect(ldmMapper()->map(['location_about' => " <p>About the clinic.</p>\n"]))->toBe([
        'lead' => '<p>About the clinic.</p>',
        'sets' => [],
        'bodies' => [],
        'unreadable' => [],
    ]);
});

it('cuts the description at each heading into the lead and a section per heading', function (): void {
    $result = ldmMapper()->map(['location_about' => "<p>Lead.</p>\n<h3 class=\"x\">Our  &amp;&nbsp;\nPatients&apos; Services</h3>\n<p>One.</p>\n<h3>Hours</h3><p>Two.</p>"]);

    expect($result)->toBe([
        'lead' => '<p>Lead.</p>',
        'sets' => [
            ['id' => 'id1', 'type' => 'section', 'enabled' => true, 'heading' => "Our & Patients' Services"],
            ['id' => 'id2', 'type' => 'section', 'enabled' => true, 'heading' => 'Hours'],
        ],
        'bodies' => [0 => '<p>One.</p>', 1 => '<p>Two.</p>'],
        'unreadable' => [],
    ]);
});

it('keeps a deeper heading in the section above it, as an h4', function (): void {
    $result = ldmMapper()->map(['location_about' => '<h2>Care</h2><p>A.</p><h3>Detail</h3><p>B.</p><H6>Fine</H6><h2>More</h2><p>C.</p>']);

    expect($result['lead'])->toBe('')
        ->and(array_column($result['sets'], 'heading'))->toBe(['Care', 'More'])
        ->and($result['bodies'])->toBe([0 => '<p>A.</p><h4>Detail</h4><p>B.</p><h4>Fine</h4>', 1 => '<p>C.</p>']);
});

it('starts a section at a deeper heading that comes before any other', function (): void {
    $result = ldmMapper()->map(['location_about' => '<p>Lead.</p><h4>First</h4><p>A.</p><h3>Second</h3><p>B.</p><h4>Third</h4><p>C.</p>']);

    expect(array_column($result['sets'], 'heading'))->toBe(['First', 'Second'])
        ->and($result['bodies'])->toBe([0 => '<p>A.</p>', 1 => '<p>B.</p><h4>Third</h4><p>C.</p>']);
});

it('reports a heading with nothing under it, and leaves it out', function (): void {
    $result = ldmMapper()->map(['location_about' => "<p>Lead.</p><h3>Empty</h3>\n<p>&nbsp;</p><h3>Full</h3><p>B.</p>"]);

    expect($result['sets'])->toBe([['id' => 'id1', 'type' => 'section', 'enabled' => true, 'heading' => 'Full']])
        ->and($result['bodies'])->toBe([0 => '<p>B.</p>'])
        ->and($result['unreadable'])->toBe(["location_about: the heading 'Empty' has no text under it"]);
});

it('adds the affiliation as its own set after the sections', function (): void {
    $result = ldmMapper()->map(['location_about' => '<h3>A</h3><p>One.</p>', 'location_affiliation' => ' <p>South Arkansas Regional Hospital</p> ']);

    expect($result['sets'])->toBe([
        ['id' => 'id1', 'type' => 'section', 'enabled' => true, 'heading' => 'A'],
        ['id' => 'id2', 'type' => 'affiliation', 'enabled' => true],
    ])->and($result['bodies'])->toBe([0 => '<p>One.</p>', 1 => '<p>South Arkansas Regional Hospital</p>']);
});

it('writes nothing for an empty description and affiliation', function (): void {
    expect(ldmMapper()->map(['location_about' => '  ', 'location_affiliation' => '']))->toBe(['lead' => '', 'sets' => [], 'bodies' => [], 'unreadable' => []])
        ->and(new LocationDescriptionMapper()->map([]))->toBe(['lead' => '', 'sets' => [], 'bodies' => [], 'unreadable' => []]);
});

it('gives each set a random 8-character id by default', function (): void {
    $sets = new LocationDescriptionMapper()->map(['location_about' => '<h3>A</h3><p>One.</p>', 'location_affiliation' => 'Two'])['sets'];

    expect($sets[0]['id'])->toMatch('/^[A-Za-z0-9]{8}$/')
        ->and($sets[1]['id'])->toMatch('/^[A-Za-z0-9]{8}$/')
        ->and($sets[0]['id'])->not->toBe($sets[1]['id']);
});
