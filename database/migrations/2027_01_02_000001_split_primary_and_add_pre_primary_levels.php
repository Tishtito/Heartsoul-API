<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Levels become Kindergarten, PP1, PP2, Lower Primary, Upper Primary, Junior School.
 * Schools offering Primary get both halves; schools offering Kindergarten also get PP1 and PP2.
 */
return new class extends Migration
{
    private const PRESET_GRADES = [
        'PP1' => ['PP1'],
        'PP2' => ['PP2'],
        'Lower Primary' => ['Grade 1', 'Grade 2', 'Grade 3', 'Year 1', 'Year 2', 'Year 3'],
        'Upper Primary' => ['Grade 4', 'Grade 5', 'Grade 6', 'Year 4', 'Year 5', 'Year 6'],
    ];

    public function up(): void
    {
        // A new database has no levels yet: the seeder creates the new list.
        if (DB::table('levels')->doesntExist()) {
            return;
        }

        DB::transaction(function () {
            // Make room for the new levels; ones added in Settings stay after the standard list.
            DB::table('levels')->where('sort_order', '>=', 3)->increment('sort_order', 3);

            $ids = [];
            foreach (array_keys(self::PRESET_GRADES) as $i => $name) {
                $ids[$name] = $this->level($name, $i + 2);
                DB::table('grades')->where('is_custom', false)->whereIn('name', self::PRESET_GRADES[$name])
                    ->update(['level_id' => $ids[$name]]);
            }

            $this->offerWherever('Kindergarten', [$ids['PP1'], $ids['PP2']]);
            $this->offerWherever('Primary', [$ids['Lower Primary'], $ids['Upper Primary']]);

            // Removes it from schools too; a custom grade under it is kept without a level.
            DB::table('levels')->where('name', 'Primary')->delete();
        });
    }

    public function down(): void
    {
        if (DB::table('levels')->doesntExist()) {
            return;
        }

        DB::transaction(function () {
            $primary = $this->level('Primary', 2);
            $kindergarten = $this->level('Kindergarten', 1);

            foreach (self::PRESET_GRADES as $name => $grades) {
                $into = str_ends_with($name, 'Primary') ? $primary : $kindergarten;
                $this->offerWherever($name, [$into]);
                DB::table('grades')->whereIn('level_id', DB::table('levels')->where('name', $name)->pluck('id'))
                    ->update(['level_id' => $into]);
                DB::table('levels')->where('name', $name)->delete();
            }

            DB::table('levels')->where('sort_order', '>=', 6)->decrement('sort_order', 3);
        });
    }

    /** Id of the level, created if needed (one may have been added by hand in Settings). */
    private function level(string $name, int $order): int
    {
        DB::table('levels')->updateOrInsert(['name' => $name], ['sort_order' => $order, 'created_at' => now(), 'updated_at' => now()]);

        return (int) DB::table('levels')->where('name', $name)->value('id');
    }

    /** Give every school that offers one level some others as well. */
    private function offerWherever(string $existing, array $levelIds): void
    {
        $schoolIds = DB::table('school_level')
            ->whereIn('level_id', DB::table('levels')->where('name', $existing)->pluck('id'))
            ->pluck('school_id');

        foreach ($levelIds as $levelId) {
            DB::table('school_level')->insertOrIgnore(
                $schoolIds->map(fn ($id) => ['school_id' => $id, 'level_id' => $levelId])->all()
            );
        }
    }
};
