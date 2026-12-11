<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Tokens issued before sign-ins expired had no expiry. Give them the normal lifetime
 * counted from now, so nobody is signed out on deploy day but no token lives forever.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('personal_access_tokens')
            ->whereNull('expires_at')
            ->update(['expires_at' => now()->addDays(config('attendance.token_lifetime_days', 30))]);
    }

    public function down(): void
    {
        // Nothing to undo: the old tokens simply keep their expiry.
    }
};
