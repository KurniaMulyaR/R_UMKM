<?php

namespace App\Support;

class InboxPhone
{
    /** Normalise an Indonesian phone number to the international digits WhatsApp uses (62812...). */
    public static function international(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if (str_starts_with($digits, '0')) {
            return '62'.substr($digits, 1);
        }
        if (str_starts_with($digits, '8')) {
            return '62'.$digits;
        }

        return $digits;
    }

    /**
     * Every spelling a customer's phone might have been stored with.
     *
     * @return array<int, string>
     */
    public static function variants(string $phone): array
    {
        $international = self::international($phone);
        if ($international === '') {
            return [];
        }
        $national = str_starts_with($international, '62') ? substr($international, 2) : $international;

        return array_values(array_unique(['0'.$national, $international, '+'.$international, $national]));
    }

    /** The format used when a contact is created automatically (matches how staff type numbers). */
    public static function local(string $phone): string
    {
        $international = self::international($phone);

        return str_starts_with($international, '62') ? '0'.substr($international, 2) : $international;
    }
}
