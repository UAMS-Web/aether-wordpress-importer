<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations;

use Statamic\Entries\Entry;
use Statamic\Facades\Entry as EntryFacade;

/**
 * The `organizations` entries chosen for WordPress values that matching cannot reach (wordpress-importer#1037).
 *
 * A college, a department and a program are not service lines (#1059), the pediatric
 * sections are academic divisions titled unlike their WordPress terms (#1057), and the two
 * brands are slugged in WordPress unlike any title they could be matched by, so each value
 * names its entry's id. An id is used only
 * while the site holds that entry, so a value whose entry is absent is still reported.
 */
final class PinnedOrganizations
{
    /**
     * The entry each `service_line` term slug names, whatever role the entry holds.
     *
     * @var array<string, string>
     */
    public const array SERVICE_LINES = [
        'college-of-medicine' => 'f26c8fc0-1674-5eb9-ba0c-818c78c6297b',
        // Departments and a program that a service line term names, whose entries hold another role (#1059)
        'kids-first' => 'f652037f-9b6b-52ea-839f-4a02b23a83c4',
        'department-of-pediatrics' => '3a91dd78-ec80-514c-b921-7eacded0d6ce',
        'department-of-anesthesiology' => 'd222ee46-c16b-5930-b655-cf1fb8a5e483',
        'department-of-surgery' => 'eef54bfb-8768-52cb-bf85-87992d76986c',
        'department-of-orthopaedic-surgery-and-rehabilitation' => 'f2ebc6cf-5c4e-5ebf-9157-de8de474f2c2',
        'department-of-otolaryngology' => '3828d64c-298e-59c1-83ec-4152cb157b98',
        // The institutional department that a dietitian's service line names (#1061)
        'dietitians' => 'd0204b98-059c-42f4-8e24-2d2bcc02dbfe',
        // A program under the Section for Children at Risk (#1058)
        'family-treatment-program' => '17b913bb-8873-4a9c-b6f4-a0d50ad3ddab',
        // The pediatric sections, named "Division of" in WordPress and "Section of" on the site (#1057)
        'section-of-adolescent-medicine' => '18ba59df-9a8d-52bb-a1f8-fa4fefe2b214',
        'section-of-allergy-and-immunology' => '295ba7a3-6458-5ef7-8f61-9258463af39a',
        'section-of-children-at-risk' => '1b9a5c25-aa86-5a87-bdff-b2b3e25f9ea5',
        'section-of-clinical-informatics' => '1ba18d5d-0e71-5f82-923d-c4398df6afe6',
        'section-of-community-pediatrics' => '25348fa0-60f0-525b-81e1-aec91ca818fb',
        'section-of-developmental-pediatrics' => '1215fde3-5952-530d-9f22-b29f6efe4726',
        'section-of-general-pediatrics' => '12963494-d258-5334-94e9-0d9e8494ac9f',
        'section-of-genetics-and-metabolism' => 'd3127509-3c28-50b4-a804-1bba455b1509',
        'section-of-neonatology' => 'dad71173-179d-546a-ba18-7a2b8cf147bf',
        'section-of-pediatric-cardiology' => '4c4d3696-c4d2-5b24-865b-cff46cef668d',
        'section-of-pediatric-critical-care-medicine' => 'ccf99117-80f4-5055-8ca7-f1a9b64be53e',
        'section-of-pediatric-emergency-medicine-pharmacology-and-toxicology' => '675fe481-944c-5083-bbf2-1695922abc4e',
        'section-of-pediatric-endocrinology' => 'd23ef007-6e3c-504a-81e4-58b4b368326e',
        'section-of-pediatric-gastroenterology-hepatology-and-nutrition' => '96d7aede-b66d-569b-888b-7e8dcabf2951',
        'section-of-pediatric-hematology-and-oncology' => 'bffe841c-7da0-57df-888f-432abe0dfa26',
        'section-of-pediatric-hospital-medicine' => 'c7736663-c9ee-5bf6-a81f-acbeba872f3c',
        'section-of-pediatric-infectious-diseases' => '7b7f656e-5af6-5865-8079-0b467f383a2b',
        'section-of-pediatric-nephrology' => '3f86d81d-89ae-5481-8e5d-b4c733bdd63e',
        'section-of-pediatric-neurology' => 'b2fcc3d3-ee50-5add-8586-01ab6d05c848',
        'section-of-pediatric-physical-medicine-and-rehabilitation' => 'c971dec3-221c-52a7-8995-6a4a6c0edcea',
        'section-of-pediatric-psychology' => '39bc77c8-44ee-5aea-a458-879c4ed842cb',
        'section-of-pediatric-pulmonology' => '07277b2b-1e7a-5eff-91bf-3e1654f21794',
        'section-of-pediatric-rheumatology' => 'e8f4e1dc-a483-589a-84ec-0391fe482f4d',
    ];

    /**
     * The entry each `brand_organization` term slug names.
     *
     * @var array<string, string>
     */
    public const array BRANDS = [
        'baptist-health' => 'da29bc86-b61a-4d0b-8f29-7d74aca834df',
        'dhs' => 'ae6d806b-00b3-4d00-99e9-94659b6a3221',
    ];

    /**
     * Whether the site holds the organization an id names.
     *
     * @param  string  $id  The entry id
     * @return bool True when the id is an `organizations` entry
     */
    public static function holds(
        string $id
    ): bool {
        $entry = EntryFacade::find($id);

        return $entry instanceof Entry && $entry->collectionHandle() === 'organizations';
    }
}
