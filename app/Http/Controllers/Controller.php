<?php

namespace App\Http\Controllers;

use App\Models\School;
use App\Models\SchoolClass;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;

abstract class Controller
{
    /** A temporary password for new or reset accounts: easy to read out, hard to guess. */
    protected function temporaryPassword(): string
    {
        return Str::upper(Str::random(4)).'-'.random_int(1000, 9999);
    }

    /**
     * Rules for a `campus_id` input: one of the school's campuses this user manages.
     * Schools without campuses take none.
     */
    protected function campusRules(School $school, User $user, bool $updating = false): array
    {
        if (! $school->hasCampuses()) {
            return ['prohibited'];
        }

        return [...($updating ? ['sometimes'] : []), 'required', 'integer',
            Rule::in($school->campuses()->visibleTo($user)->pluck('id')->all())];
    }

    /** A class of this school that the user manages. */
    protected function classRule(int $schoolId, User $user): In
    {
        return Rule::in(SchoolClass::where('school_id', $schoolId)->visibleTo($user)->pluck('id')->all());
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
