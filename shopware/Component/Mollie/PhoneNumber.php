<?php
declare(strict_types=1);

namespace Mollie\Shopware\Component\Mollie;

final class PhoneNumber
{
    /**
     * E.164 phone numbers start with a "+", a non-zero country code and hold 7 to 15 digits.
     */
    public const E164_PATTERN = '/^\+[1-9]\d{6,14}$/';

    /**
     * Calling codes of the countries Mollie supports (EEA, CH, GB).
     */
    private const COUNTRY_CALLING_CODES = [
        'AT' => '+43', 'BE' => '+32', 'BG' => '+359', 'CH' => '+41', 'CY' => '+357',
        'CZ' => '+420', 'DE' => '+49', 'DK' => '+45', 'EE' => '+372', 'ES' => '+34',
        'FI' => '+358', 'FR' => '+33', 'GB' => '+44', 'GR' => '+30', 'HR' => '+385',
        'HU' => '+36', 'IE' => '+353', 'IS' => '+354', 'IT' => '+39', 'LI' => '+423',
        'LT' => '+370', 'LU' => '+352', 'LV' => '+371', 'MT' => '+356', 'NL' => '+31',
        'NO' => '+47', 'PL' => '+48', 'PT' => '+351', 'RO' => '+40', 'SE' => '+46',
        'SI' => '+386', 'SK' => '+421',
    ];

    /**
     * National trunk prefixes that are dropped in the international format. Default is "0",
     * Italy keeps its leading zero, Lithuania still accepts the old "8".
     */
    private const TRUNK_PREFIXES = [
        'HU' => ['06'],
        'IT' => [],
        'LT' => ['8', '0'],
    ];

    public static function isValidE164(string $phone): bool
    {
        return preg_match(self::E164_PATTERN, $phone) === 1;
    }

    /**
     * Tries to convert a customer-entered phone number to E.164: separators and a "(0)" infix
     * are stripped, an international "00" prefix becomes "+" and a number in national format
     * gets its trunk prefix replaced by the calling code of the address country. Returns an empty
     * string when the number cannot be converted to a valid E.164 representation.
     */
    public static function toE164(string $phone, string $countryIso): string
    {
        $phone = str_replace('(0)', '', trim($phone));
        $phone = (string) preg_replace('/[\s\/\-\(\)\.]+/', '', $phone);

        if ($phone === '') {
            return '';
        }

        if (strncmp($phone, '00', 2) === 0) {
            $phone = '+' . substr($phone, 2);
        }

        if (strncmp($phone, '+', 1) === 0) {
            return self::isValidE164($phone) ? $phone : '';
        }

        $countryIso = strtoupper($countryIso);
        $callingCode = self::COUNTRY_CALLING_CODES[$countryIso] ?? null;
        if ($callingCode === null) {
            return '';
        }

        // country code typed without "+" or "00", e.g. "37061234567"
        if (strncmp($phone, substr($callingCode, 1), strlen($callingCode) - 1) === 0) {
            $phone = '+' . $phone;

            return self::isValidE164($phone) ? $phone : '';
        }

        foreach (self::TRUNK_PREFIXES[$countryIso] ?? ['0'] as $trunkPrefix) {
            if (strncmp($phone, $trunkPrefix, strlen($trunkPrefix)) === 0) {
                $phone = substr($phone, strlen($trunkPrefix));
                break;
            }
        }
        $phone = $callingCode . $phone;

        return self::isValidE164($phone) ? $phone : '';
    }
}
