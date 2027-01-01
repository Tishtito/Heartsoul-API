<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Schools may be split into campuses. Schools without any keep a null campus_id everywhere. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('campuses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->string('name'); // Karen Campus
            $table->string('address')->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('email')->nullable();
            $table->string('head_teacher')->nullable();
            $table->timestamps();
            $table->unique(['school_id', 'name']);
        });

        Schema::create('campus_curriculum', function (Blueprint $table) {
            $table->foreignId('campus_id')->constrained('campuses')->cascadeOnDelete();
            $table->foreignId('curriculum_id')->constrained('curricula')->cascadeOnDelete();
            $table->primary(['campus_id', 'curriculum_id']);
        });

        // Admins given only some campuses of a school. Whole-school access stays in admin_school.
        Schema::create('admin_campus', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('campus_id')->constrained('campuses')->cascadeOnDelete();
            $table->primary(['user_id', 'campus_id']);
        });

        Schema::table('teachers', function (Blueprint $table) {
            $table->foreignId('campus_id')->nullable()->after('school_id')->constrained('campuses')->restrictOnDelete();
        });

        Schema::table('school_classes', function (Blueprint $table) {
            $table->foreignId('campus_id')->nullable()->after('school_id')->constrained('campuses')->restrictOnDelete();
        });

        // Two steps, in this order: MySQL uses the old index for the school_id foreign key
        // and refuses to drop it until the new one exists.
        Schema::table('school_classes', function (Blueprint $table) {
            $table->unique(['school_id', 'campus_id', 'grade_id', 'stream', 'academic_year_id'], 'school_classes_campus_unique');
        });
        Schema::table('school_classes', function (Blueprint $table) {
            $table->dropUnique('school_classes_unique');
        });

        Schema::table('import_batches', function (Blueprint $table) {
            $table->foreignId('campus_id')->nullable()->after('school_id')->constrained('campuses')->nullOnDelete();
        });
    }

    /** Fails if two campuses of a school have the same class: those rows no longer fit the old unique key. */
    public function down(): void
    {
        Schema::table('school_classes', function (Blueprint $table) {
            $table->unique(['school_id', 'grade_id', 'stream', 'academic_year_id'], 'school_classes_unique');
        });
        Schema::table('school_classes', function (Blueprint $table) {
            $table->dropUnique('school_classes_campus_unique');
        });

        foreach (['import_batches', 'school_classes', 'teachers'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropForeign(['campus_id']);
                $table->dropColumn('campus_id');
            });
        }

        Schema::dropIfExists('admin_campus');
        Schema::dropIfExists('campus_curriculum');
        Schema::dropIfExists('campuses');
    }
};
