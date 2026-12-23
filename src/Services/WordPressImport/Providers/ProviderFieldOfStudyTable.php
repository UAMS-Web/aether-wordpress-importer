<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers;

/**
 * The `fields_of_study` terms each post-secondary Specialty value is decided to become
 * (#1111), from the table supplied on 2026-12-22: 101 distinct values, each keyed by
 * its trimmed, lowercased text. A value in the table takes these terms ahead of a title
 * match; `ProviderEducationMapper` applies it.
 *
 * The slugs are read as the table gives them, with a `[new term]` marker dropped (the
 * terms of uams-operations#294) and `spanish` read as the existing `spanish-language`.
 */
final class ProviderFieldOfStudyTable
{
    /**
     * Each value's term slugs, by its trimmed, lowercased text.
     *
     * A method rather than a constant, so a coverage driver records the table as run and
     * a mutation of an entry is tested rather than reported uncovered.
     *
     * @return array<string, non-empty-list<string>> The slugs, by value
     */
    public static function terms(): array
    {
        return [
            'anatomy' => ['anatomy'],
            'athletic training' => ['athletic-training'],
            'biochemistry' => ['biochemistry'],
            'biochemistry and molecular biology' => ['biochemistry', 'molecular-biology'],
            'biochemistry and pharmacology' => ['biochemistry', 'pharmacology'],
            'biochemistry/molecular biology' => ['biochemistry', 'molecular-biology'],
            'bioethics and health policy' => ['bioethics', 'health-policy'],
            'biological sciences' => ['biological-sciences'],
            'biology' => ['biology'],
            'biology; finance' => ['biology', 'finance'],
            'biology; health sciences' => ['biology', 'health-sciences'],
            'biology; history' => ['biology', 'history'],
            'biology; psychology' => ['biology', 'psychology'],
            'biology; spanish' => ['biology', 'spanish-language'],
            'biomedical engineering' => ['biomedical-engineering'],
            'biomedical science' => ['biomedical-science'],
            'biomedical sciences' => ['biomedical-science'],
            'biomedical sciences; psychology' => ['biomedical-science', 'psychology'],
            'cell and molecular biology' => ['cell-and-molecular-biology'],
            'chemical engineering' => ['chemical-engineering'],
            'chemistry' => ['chemistry'],
            'chemistry; biology' => ['chemistry', 'biology'],
            'clinical nutrition' => ['clinical-nutrition'],
            'clinical psychology' => ['clinical-psychology'],
            'communication disorders' => ['communication-sciences-and-disorders'],
            'communication disorders; applied linguistics' => ['communication-sciences-and-disorders', 'applied-linguistics'],
            'communication science and disorders' => ['communication-sciences-and-disorders'],
            'communications disorders' => ['communication-sciences-and-disorders'],
            'communicative sciences and disorders; human development and family sciences' => ['communication-sciences-and-disorders'],
            'counseling psychology' => ['counseling-psychology'],
            'dietetics' => ['dietetics'],
            'dietetics/nutrition; honors interdisciplinary studies' => ['dietetics', 'nutrition', 'interdisciplinary-studies'],
            'education (medical - higher education)' => ['higher-education'],
            'environmental science' => ['environmental-science'],
            'epidemiology' => ['epidemiology'],
            'exercise and sports science' => ['exercise-science', 'sports-science'],
            'family and consumer science' => ['family-and-consumer-sciences'],
            'family and consumer sciences' => ['family-and-consumer-sciences'],
            'family consumer science' => ['family-and-consumer-sciences'],
            'food science and human nutrition' => ['food-science', 'human-nutrition'],
            'food, human nutrition, and hospitality' => ['food-science', 'human-nutrition', 'hospitality'],
            'general studies' => ['general-studies'],
            'genetics' => ['genetics'],
            'health and exercise science' => ['health-sciences', 'exercise-science'],
            'health and human performance' => ['health-sciences', 'human-performance'],
            'health and rehabilitation sciences' => ['health-sciences'],
            'health sciences' => ['health-sciences'],
            'home economics' => ['family-and-consumer-sciences'],
            'human biology' => ['human-biology'],
            'human environmental sciences' => ['human-environmental-sciences'],
            'human environmental sciences; human nutrition and hospitality innovation' => ['human-environmental-sciences', 'human-nutrition', 'hospitality-innovation'],
            'human genetics' => ['human-genetics'],
            'interdisciplinary biomedical sciences' => ['behavioral-sciences'],
            'interdisciplinary studies' => ['interdisciplinary-studies'],
            'kinesiology' => ['kinesiology'],
            'kinesiology - sports medicine' => ['kinesiology', 'sports-medicine'],
            'kinesiology and exercise science' => ['kinesiology', 'exercise-science'],
            'kinesiology, athletic training' => ['kinesiology', 'athletic-training'],
            'maternal and child health' => ['maternal-and-child-health'],
            'medical and molecular genetics/genetic counseling' => ['medical-genetics', 'molecular-genetics', 'genetic-counseling'],
            'medical sciences' => ['medical-science'],
            'medical sciences; physician assistant studies' => ['medical-science'],
            'medicine' => ['medicine'],
            'microbiology' => ['microbiology'],
            'midwifery' => ['midwifery'],
            'molecular and cellular biology' => ['cell-and-molecular-biology'],
            'molecular biology' => ['molecular-biology'],
            'molecular medicine' => ['molecular-medicine'],
            'neurobiology' => ['neurobiology'],
            'neurobiology and developmental sciences' => ['neurobiology', 'developmental-science'],
            'neuroscience' => ['neuroscience'],
            'neurosciences' => ['neuroscience'],
            'nurse-midwifery' => ['midwifery'],
            'nursing' => ['nursing'],
            'nutrition' => ['nutrition'],
            'nutrition and dietetics' => ['nutrition', 'dietetics'],
            'occupational therapy' => ['occupational-therapy'],
            'pharmacology' => ['pharmacology'],
            'philosophy and religion' => ['philosophy-and-religious-studies'],
            'physical therapy' => ['physical-therapy'],
            'physician assistant' => ['physician-assistant-studies'],
            'physician assistant studies' => ['physician-assistant-studies'],
            'physiology' => ['physiology'],
            'pre-medicine' => ['pre-medicine'],
            'psychology' => ['psychology'],
            'psychology; chemistry' => ['psychology', 'chemistry'],
            'psychology; english' => ['psychology', 'english'],
            'psychology; history' => ['psychology', 'history'],
            'psychology; spanish' => ['psychology', 'spanish-language'],
            'public health' => ['public-health'],
            'public health, cell and molecular biology' => ['public-health', 'cell-and-molecular-biology'],
            'public health, epidemiology' => ['public-health', 'epidemiology'],
            'registered nursing' => ['registered-nursing'],
            'school psychology' => ['school-psychology'],
            'science' => ['science'],
            'sociology and anthropology' => ['sociology', 'anthropology'],
            'spanish' => ['spanish-language'],
            'speech language pathology' => ['speech-language-pathology'],
            'speech-language pathology' => ['speech-language-pathology'],
            'tropical medicine' => ['tropical-medicine'],
            'zoology' => ['zoology'],
        ];
    }
}
