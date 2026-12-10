<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers;

/**
 * Maps a Find-a-Doc provider's `physician_contact_information` repeater onto the
 * `person` blueprint's contact fields (wordpress-importer#8).
 *
 * Each row's `type` picks the field by `FIELDS`: a phone to `telephone`, a mobile number
 * to `telephone_mobile`, a fax to `fax`, and an email to `email`. Each field holds one
 * value, so a second row of a type is reported. A phone is stored in E.164, as the
 * `phone` fieldtype stores it, when it has ten digits or eleven starting with 1; any
 * other phone, an email that is not one, and an `sms` row (which has no field) are
 * reported. A row with no information is skipped.
 */
final class ProviderContactMapper
{
    /**
     * Each WordPress contact type, as its Statamic field.
     *
     * @var array<string, string>
     */
    public const array FIELDS = [
        'phone' => 'telephone',
        'mobile' => 'telephone_mobile',
        'fax' => 'fax',
        'email' => 'email',
    ];

    /**
     * Map a provider's contact information.
     *
     * @param  array<string, string>  $meta  The provider's postmeta, one value per key
     * @return array{data: array<string, string>, unreadable: list<string>} The fields, and each value left out
     */
    public function map(array $meta): array
    {
        $data = [];
        $unreadable = [];
        $count = trim($meta['physician_contact_information'] ?? '');

        foreach (ctype_digit($count) && (int) $count > 0 ? range(0, (int) $count - 1) : [] as $index) {
            $type = trim($meta["physician_contact_information_{$index}_type"] ?? '');
            $value = trim($meta["physician_contact_information_{$index}_information"] ?? '');

            if ($value === '') {
                continue;
            }

            $field = self::FIELDS[$type] ?? null;

            if ($field === null) {
                $unreadable[] = "physician_contact_information: '{$value}' has the type '{$type}', which has no field";

                continue;
            }

            if (isset($data[$field])) {
                $unreadable[] = "physician_contact_information: kept the first {$type}, and left out '{$value}', because {$field} holds one";

                continue;
            }

            $normalized = $field === 'email' ? self::email($value) : self::phone($value);

            if ($normalized === null) {
                $unreadable[] = "physician_contact_information: '{$value}' is not a valid {$type}";

                continue;
            }

            $data[$field] = $normalized;
        }

        return ['data' => $data, 'unreadable' => $unreadable];
    }

    /**
     * A U.S. phone number in E.164.
     *
     * @param  string  $value  The number as written
     * @return ?string The number, or null when it is not ten digits or eleven starting with 1
     */
    private static function phone(string $value): ?string
    {
        $digits = preg_replace('/\D/', '', $value) ?? '';

        if (\strlen($digits) === 11 && str_starts_with($digits, '1')) {
            $digits = substr($digits, 1);
        }

        return \strlen($digits) === 10 ? "+1{$digits}" : null;
    }

    /**
     * An email address.
     *
     * @param  string  $value  The address as written
     * @return ?string The address, or null when it is not one
     */
    private static function email(string $value): ?string
    {
        return filter_var($value, FILTER_VALIDATE_EMAIL) === false ? null : $value;
    }
}
