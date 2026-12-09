<?php

namespace App\Http\Controllers;

use Illuminate\Support\Str;

abstract class Controller
{
    /** A temporary password for new or reset accounts: easy to read out, hard to guess. */
    protected function temporaryPassword(): string
    {
        return Str::upper(Str::random(4)).'-'.random_int(1000, 9999);
    }

    /** Normalise Kenyan phone numbers to 2547XXXXXXXX / 2541XXXXXXXX so logins and searches match. */
    public static function normalisePhone(?string $phone): ?string
    {
        if ($phone === null || trim($phone) === '') {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $phone);

        if (str_starts_with($digits, '0') && strlen($digits) === 10) {
            return '254'.substr($digits, 1);
        }

        if (strlen($digits) === 9 && in_array($digits[0], ['7', '1'], true)) {
            return '254'.$digits;
        }

        return $digits;
    }
}
