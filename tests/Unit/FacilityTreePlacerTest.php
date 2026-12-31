<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Facilities\FacilityTreePlacer;

test('an imported entry goes under its parent and a curated entry keeps its place', function (): void {
    $tree = [
        ['entry' => 'curated', 'children' => [['entry' => 'curated-child']]],
        ['entry' => 'campus'],
    ];

    expect(new FacilityTreePlacer()->place($tree, ['tower' => 'campus']))->toBe([
        ['entry' => 'curated', 'children' => [['entry' => 'curated-child']]],
        ['entry' => 'campus', 'children' => [['entry' => 'tower']]],
    ]);
});

test('an imported entry moves out of where it was, taking the curated entries under it', function (): void {
    $tree = [
        ['entry' => 'tower', 'children' => [['entry' => 'wing']]],
        ['entry' => 'campus'],
    ];

    expect(new FacilityTreePlacer()->place($tree, ['tower' => 'campus']))->toBe([
        ['entry' => 'campus', 'children' => [['entry' => 'tower', 'children' => [['entry' => 'wing']]]]],
    ]);
});

test('an entry with no parent named keeps its place, and a new one or one whose parent is missing goes to the root', function (): void {
    $tree = [['entry' => 'campus', 'children' => [['entry' => 'tower'], ['entry' => '7']]]];
    $parents = ['tower' => null, '7' => null, 'annex' => null, 'deck' => 'gone'];

    expect(new FacilityTreePlacer()->place($tree, $parents))->toBe([
        ['entry' => 'campus', 'children' => [['entry' => 'tower'], ['entry' => '7']]],
        ['entry' => 'annex'],
        ['entry' => 'deck'],
    ])
        ->and(new FacilityTreePlacer()->parentsOf($tree, $parents))->toBe(['campus' => null, 'tower' => 'campus', 7 => 'campus', 'annex' => null, 'deck' => 'gone']);
});

test('a place the entry only kept gives way to the parent named for the entry above it', function (string ...$order): void {
    $named = ['campus' => 'tower', 'tower' => null, 'wing' => null];
    $parents = [];

    foreach ($order as $id) {
        $parents[$id] = $named[$id] ?? null;
    }

    $tree = [['entry' => 'campus', 'children' => [['entry' => 'tower', 'children' => [['entry' => 'wing']]]]]];
    $placer = new FacilityTreePlacer;

    // The tower is now above the campus. The wing stays under the tower
    expect($placer->place($tree, $parents))->toBe([
        ['entry' => 'tower', 'children' => [
            ['entry' => 'campus'],
            ['entry' => 'wing'],
        ]],
    ])
        ->and($placer->cycles())->toBe([]);
})->with([
    'the entry above comes first' => ['campus', 'tower', 'wing'],
    'the entry above comes last' => ['wing', 'tower', 'campus'],
]);

test('siblings keep their order and an entry new to the tree comes after them', function (): void {
    $tree = [['entry' => 'campus', 'children' => [['entry' => 'b'], ['entry' => 'a']]]];

    expect(new FacilityTreePlacer()->place($tree, ['a' => 'campus', 'c' => 'campus', 'b' => 'campus']))->toBe([
        ['entry' => 'campus', 'children' => [['entry' => 'b'], ['entry' => 'a'], ['entry' => 'c']]],
    ]);
});

test('placing the same parents again changes nothing', function (): void {
    $placer = new FacilityTreePlacer;
    $parents = ['campus' => null, 'tower' => 'campus', 'deck' => 'tower'];
    $once = $placer->place([['entry' => 'other']], $parents);

    expect($placer->place($once, $parents))->toBe($once);
});

test('an entry whose parent sits under it goes to the root and is reported', function (): void {
    $tree = [['entry' => 'tower', 'children' => [['entry' => 'curated']]]];
    $placer = new FacilityTreePlacer;

    expect($placer->place($tree, ['tower' => 'curated']))->toBe([
        ['entry' => 'tower', 'children' => [['entry' => 'curated']]],
    ])
        ->and($placer->cycles())->toBe(['tower']);

    $placer->place($tree, []);

    expect($placer->cycles())->toBe([]);
});

test('a node naming no entry is dropped and a node\'s other keys are kept', function (): void {
    $tree = [['title' => 'no entry'], ['entry' => 7, 'note' => 'kept', 'children' => [['entry' => 'x']]]];

    expect(new FacilityTreePlacer()->place($tree, []))->toBe([
        ['entry' => '7', 'note' => 'kept', 'children' => [['entry' => 'x']]],
    ]);
});

it('places an entry whose id PHP reads as a number', function (): void {
    expect(new FacilityTreePlacer()->place([['entry' => '7']], ['5' => '7']))->toBe([
        ['entry' => '7', 'children' => [['entry' => '5']]],
    ]);
});

it('stops at a loop of parents that does not reach the entry it is placing', function (): void {
    $placer = new FacilityTreePlacer;

    expect($placer->place([], ['z' => 'x', 'x' => 'y', 'y' => 'x']))->toBe([
        ['entry' => 'x', 'children' => [['entry' => 'z'], ['entry' => 'y']]],
    ])->and($placer->cycles())->toBe(['x']);
});
