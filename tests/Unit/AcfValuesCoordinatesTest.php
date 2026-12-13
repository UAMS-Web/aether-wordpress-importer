<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Facilities\AcfValues;

it('reads an ACF map as the GPS field coordinate array', function (mixed $map, array $coordinate): void {
    expect(AcfValues::coordinates($map))->toBe($coordinate);
})->with([
    'floats, with a zoom' => [['address' => '4301 W Markham St', 'lat' => 34.7468996, 'lng' => -92.3183232, 'zoom' => 16], ['lat' => 34.7468996, 'lng' => -92.3183232, 'zoom' => 16]],
    'numeric strings, the way the ACF map serializes them' => [['lat' => '34.7468996', 'lng' => '-92.3183232', 'zoom' => '17'], ['lat' => 34.7468996, 'lng' => -92.3183232, 'zoom' => 17]],
    'no zoom' => [['lat' => 34.75, 'lng' => -92.32], ['lat' => 34.75, 'lng' => -92.32]],
    'a zoom that is not a number is left out' => [['lat' => 34.75, 'lng' => -92.32, 'zoom' => 'close'], ['lat' => 34.75, 'lng' => -92.32]],
    'a blank zoom is left out' => [['lat' => 34.75, 'lng' => -92.32, 'zoom' => ''], ['lat' => 34.75, 'lng' => -92.32]],
    'whole degrees' => [['lat' => 35, 'lng' => '-92'], ['lat' => 35.0, 'lng' => -92.0]],
]);

it('rounds each coordinate to the seven places the GPS field stores', function (): void {
    expect(AcfValues::coordinates(['lat' => 34.75023551138094, 'lng' => '-92.32021216577821']))
        ->toBe(['lat' => 34.7502355, 'lng' => -92.3202122]);
});

it('answers null for a map without a numeric latitude and longitude', function (mixed $map): void {
    expect(AcfValues::coordinates($map))->toBeNull();
})->with([
    'not an array' => ['34.7, -92.3'],
    'null' => [null],
    'no latitude' => [['lng' => -92.3]],
    'no longitude' => [['lat' => 34.7]],
    'a blank latitude' => [['lat' => '', 'lng' => -92.3]],
    'a longitude that is not a number' => [['lat' => 34.7, 'lng' => 'west']],
]);
