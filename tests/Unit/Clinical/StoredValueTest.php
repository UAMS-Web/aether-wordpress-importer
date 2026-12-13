<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Clinical\StoredValue;

/**
 * Tests that a serialized postmeta value is read without rebuilding objects, and that a
 * damaged one reads as false without a warning reaching anything (wordpress-importer#3,
 * wordpress-importer#4).
 */
describe('reading a stored value', function (): void {
    it('reads a list and leaves an object a plain incomplete class', function (): void {
        expect(StoredValue::unserialize(serialize(['501', '502'])))->toBe(['501', '502'])
            ->and(StoredValue::unserialize(serialize(new ArrayObject)))->toBeInstanceOf(__PHP_Incomplete_Class::class);
    });

    it('reads a damaged value as false, and no handler or PHP sees its warning', function (): void {
        $seen = [];
        set_error_handler(static function (int $level, string $message) use (&$seen): bool {
            $seen[] = $message;

            return true;
        });
        error_clear_last();

        try {
            $value = StoredValue::unserialize('a:2:{i:0;s:3:"501";');
        } finally {
            restore_error_handler();
        }

        expect($value)->toBeFalse()
            ->and($seen)->toBe([])
            ->and(error_get_last())->toBeNull();
    });

    it('hands error handling back to the handler it found', function (): void {
        $seen = [];
        set_error_handler(static function (int $level, string $message) use (&$seen): bool {
            $seen[] = $message;

            return true;
        });

        try {
            StoredValue::unserialize('a:2:{i:0;s:3:"501";');
            trigger_error('after the read', E_USER_NOTICE);
        } finally {
            restore_error_handler();
        }

        expect($seen)->toBe(['after the read']);
    });
});
