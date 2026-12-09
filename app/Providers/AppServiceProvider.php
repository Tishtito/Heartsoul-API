<?php

namespace App\Providers;

use App\Models\School;
use App\Models\SchoolClass;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Super Admins manage every school; Admins only the schools assigned to them.
        Gate::define('manage-school', fn (User $user, School|int $school) => $user->is_active
            && $user->canManageSchool($school instanceof School ? $school->id : $school));

        // The class teacher takes the register; Admins of the school may also open it.
        Gate::define('view-class', function (User $user, SchoolClass $class) {
            if ($user->canManageSchool($class->school_id) && ! $user->isTeacher()) {
                return true;
            }

            return $user->isTeacher() && $user->teacher && (int) $class->class_teacher_id === (int) $user->teacher->id;
        });

        Gate::define('take-register', fn (User $user, SchoolClass $class) => $user->isTeacher()
            && $user->teacher
            && (int) $class->class_teacher_id === (int) $user->teacher->id);
    }
}
