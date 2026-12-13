<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderPublicationMapper;

/**
 * A publication mapper whose row ids count up from `r1`.
 *
 * @return ProviderPublicationMapper The mapper
 */
function providerPublicationMapper(): ProviderPublicationMapper
{
    $next = 0;

    return new ProviderPublicationMapper(static function () use (&$next): string {
        $next++;

        return "r{$next}";
    });
}

it('maps the author name, the count and each selected PMID', function (): void {
    expect(providerPublicationMapper()->map([
        'physician_pubmed_author_id' => "O'Brien, John A",
        'physician_author_number' => '9',
        'physician_select_publications' => '3',
        'physician_select_publications_0_pubmed_id_pmid' => '31234567',
        'physician_select_publications_1_pubmed_id_pmid' => 'https://www.ncbi.nlm.nih.gov/pmc/articles/PMC1234567/',
        'physician_select_publications_2_pubmed_id_pmid' => ' 1 ',
    ]))->toBe([
        'data' => [
            'pubmed_author_id' => "o'brien, john a",
            'research_publication_display_count' => 9,
            'research_publication_select' => [
                ['id' => 'r1', 'type' => 'new_set', 'enabled' => true, 'pmid' => '31234567'],
                ['id' => 'r2', 'type' => 'new_set', 'enabled' => true, 'pmid' => '1'],
            ],
        ],
        'unreadable' => ["physician_select_publications: row 1 has 'https://www.ncbi.nlm.nih.gov/pmc/articles/PMC1234567/', which is not a PMID"],
    ]);
});

it('reports an author id that is not a name, and the selections it hides', function (string $author): void {
    expect(providerPublicationMapper()->map([
        'physician_pubmed_author_id' => $author,
        'physician_author_number' => '5',
        'physician_select_publications' => '2',
        'physician_select_publications_0_pubmed_id_pmid' => '31234567',
    ]))->toBe([
        'data' => [],
        'unreadable' => [
            "physician_pubmed_author_id: '".html_entity_decode($author)."' is not a PubMed author name",
            'physician_select_publications: 2 selected publications, shown only with a PubMed author name',
        ],
    ]);
})->with([
    'a number' => '12345678',
    'a search URL' => 'https://pubmed.ncbi.nlm.nih.gov/?term=Smith+JA&amp;sort=date',
    'initials with periods' => 'smith j.a.',
]);

it('imports nothing without an author id, reporting only selections', function (): void {
    expect(providerPublicationMapper()->map(['physician_author_number' => '1', 'physician_select_publications' => '1']))
        ->toBe(['data' => [], 'unreadable' => ['physician_select_publications: 1 selected publication, shown only with a PubMed author name']])
        ->and(providerPublicationMapper()->map(['physician_author_number' => '1']))
        ->toBe(['data' => [], 'unreadable' => []]);
});

it('reports a count that is not an option, and leaves a blank one unset', function (): void {
    expect(providerPublicationMapper()->map(['physician_pubmed_author_id' => 'mccoy lh', 'physician_author_number' => '7']))
        ->toBe(['data' => ['pubmed_author_id' => 'mccoy lh'], 'unreadable' => ["physician_author_number: '7' is not 1, 3, 5 or 9"]])
        ->and(providerPublicationMapper()->map(['physician_pubmed_author_id' => 'mccoy lh', 'physician_author_number' => '']))
        ->toBe(['data' => ['pubmed_author_id' => 'mccoy lh'], 'unreadable' => []]);
});

it('keeps each display count the field offers', function (int $count): void {
    expect(providerPublicationMapper()->map(['physician_pubmed_author_id' => 'mccoy lh', 'physician_author_number' => (string) $count])['data'])
        ->toBe(['pubmed_author_id' => 'mccoy lh', 'research_publication_display_count' => $count]);
})->with([1, 3, 5, 9]);

it('decodes an apostrophe entity in the author name', function (): void {
    expect(providerPublicationMapper()->map(['physician_pubmed_author_id' => 'O&apos;Brien, John'])['data'])
        ->toBe(['pubmed_author_id' => "o'brien, john"]);
});

it('skips a selection row that is blank or was never saved', function (): void {
    expect(providerPublicationMapper()->map([
        'physician_pubmed_author_id' => 'mccoy lh',
        'physician_select_publications' => '2',
        'physician_select_publications_0_pubmed_id_pmid' => ' ',
    ]))->toBe(['data' => ['pubmed_author_id' => 'mccoy lh'], 'unreadable' => []]);
});

it('gives each row a random 8-character id by default', function (): void {
    $rows = (new ProviderPublicationMapper)->map([
        'physician_pubmed_author_id' => 'mccoy lh',
        'physician_select_publications' => '1',
        'physician_select_publications_0_pubmed_id_pmid' => '31234567',
    ])['data']['research_publication_select'] ?? [];

    expect($rows)->toHaveCount(1)
        ->and(data_get($rows, '0.id'))->toMatch('/^[A-Za-z0-9]{8}$/');
});

it('reads an author id and a display count written with spaces around them', function (): void {
    expect(providerPublicationMapper()->map(['physician_pubmed_author_id' => ' McCoy LH ', 'physician_author_number' => ' 5 ']))
        ->toBe(['data' => ['pubmed_author_id' => 'mccoy lh', 'research_publication_display_count' => 5], 'unreadable' => []]);
});

it('reads no selected publications for a count that is not digits, and reports it (#780)', function (): void {
    expect(providerPublicationMapper()->map([
        'physician_pubmed_author_id' => "O'Brien, John A",
        'physician_select_publications' => 'three',
        'physician_select_publications_0_pubmed_id_pmid' => '31234567',
    ]))->toBe([
        'data' => ['pubmed_author_id' => "o'brien, john a"],
        'unreadable' => ["physician_select_publications: row count 'three' is not digits"],
    ]);
});
