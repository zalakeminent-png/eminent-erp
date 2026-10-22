<?php

namespace App\Support;

/**
 * Indian GSTIN helpers. The first two digits are the state code and
 * characters 3–12 are the holder's PAN.
 */
final class Gst
{
    public const PATTERN = '/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][0-9A-Z]Z[0-9A-Z]$/';

    public const STATES = [
        '01' => 'Jammu and Kashmir', '02' => 'Himachal Pradesh', '03' => 'Punjab', '04' => 'Chandigarh',
        '05' => 'Uttarakhand', '06' => 'Haryana', '07' => 'Delhi', '08' => 'Rajasthan', '09' => 'Uttar Pradesh',
        '10' => 'Bihar', '11' => 'Sikkim', '12' => 'Arunachal Pradesh', '13' => 'Nagaland', '14' => 'Manipur',
        '15' => 'Mizoram', '16' => 'Tripura', '17' => 'Meghalaya', '18' => 'Assam', '19' => 'West Bengal',
        '20' => 'Jharkhand', '21' => 'Odisha', '22' => 'Chhattisgarh', '23' => 'Madhya Pradesh', '24' => 'Gujarat',
        '26' => 'Dadra and Nagar Haveli and Daman and Diu', '27' => 'Maharashtra', '29' => 'Karnataka', '30' => 'Goa',
        '31' => 'Lakshadweep', '32' => 'Kerala', '33' => 'Tamil Nadu', '34' => 'Puducherry',
        '35' => 'Andaman and Nicobar Islands', '36' => 'Telangana', '37' => 'Andhra Pradesh', '38' => 'Ladakh',
        '97' => 'Other Territory', '99' => 'Other Country',
    ];

    /** Upper-cases and strips spaces; returns null for blank input. */
    public static function normalize(?string $gstin): ?string
    {
        $value = strtoupper(preg_replace('/\s+/', '', (string) $gstin));

        return $value === '' ? null : $value;
    }

    public static function isValid(?string $gstin): bool
    {
        return $gstin !== null && preg_match(self::PATTERN, $gstin) === 1 && isset(self::STATES[substr($gstin, 0, 2)]);
    }

    /** @return array{pan: string, state_code: string, state: string}|null */
    public static function derive(?string $gstin): ?array
    {
        if (! self::isValid($gstin)) {
            return null;
        }
        $code = substr($gstin, 0, 2);

        return ['pan' => substr($gstin, 2, 10), 'state_code' => $code, 'state' => self::STATES[$code]];
    }
}
