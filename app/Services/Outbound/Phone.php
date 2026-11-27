<?php

namespace App\Services\Outbound;

/** Turns a store phone into the +<country><number> form Brevo needs for SMS, or null if it can't be sure. */
class Phone
{
    /** Calling codes for the countries Shopify stores most often come from. */
    private const CODES = [
        'US' => '1', 'CA' => '1', 'GB' => '44', 'IE' => '353', 'AU' => '61', 'NZ' => '64', 'IN' => '91',
        'DE' => '49', 'FR' => '33', 'NL' => '31', 'BE' => '32', 'ES' => '34', 'IT' => '39', 'PT' => '351',
        'CH' => '41', 'AT' => '43', 'SE' => '46', 'DK' => '45', 'NO' => '47', 'FI' => '358', 'PL' => '48',
        'AE' => '971', 'SA' => '966', 'SG' => '65', 'MY' => '60', 'PH' => '63', 'ID' => '62', 'PK' => '92',
        'ZA' => '27', 'BR' => '55', 'MX' => '52', 'JP' => '81', 'HK' => '852', 'IL' => '972', 'TR' => '90',
    ];

    public static function e164(?string $phone, ?string $country): ?string
    {
        $phone = trim((string) $phone);
        if ($phone === '') {
            return null;
        }

        $digits = preg_replace('/\D/', '', $phone);

        if (str_starts_with($phone, '+')) {
            $number = $digits;
        } elseif (str_starts_with($digits, '00')) {
            $number = substr($digits, 2);
        } elseif ($code = self::CODES[strtoupper((string) $country)] ?? null) {
            $national = ltrim($digits, '0');
            // Already written with the country code, e.g. "1 415 555 0100" for the US.
            $number = str_starts_with($national, $code) && strlen($national) > 10 ? $national : $code.$national;
        } else {
            return null;
        }

        return preg_match('/^[1-9]\d{7,14}$/', $number) ? '+'.$number : null;
    }
}
