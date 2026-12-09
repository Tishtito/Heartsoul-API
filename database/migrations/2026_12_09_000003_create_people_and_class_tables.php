<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('teachers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->string('staff_no', 50);
            $table->string('gender', 10)->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['school_id', 'staff_no']);
        });

        Schema::create('school_classes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('grade_id')->constrained()->restrictOnDelete();
            $table->string('stream', 50)->nullable(); // Blue, East, A ...
            $table->foreignId('academic_year_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('class_teacher_id')->nullable()->constrained('teachers')->nullOnDelete();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['school_id', 'grade_id', 'stream', 'academic_year_id'], 'school_classes_unique');
        });

        Schema::create('class_teacher_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_class_id')->constrained()->cascadeOnDelete();
            $table->foreignId('teacher_id')->constrained()->cascadeOnDelete();
            $table->date('from_date');
            $table->date('to_date')->nullable();
            $table->timestamps();
        });

        Schema::create('learners', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('school_class_id')->nullable()->constrained()->nullOnDelete();
            $table->string('admission_no', 50);
            $table->string('first_name');
            $table->string('last_name');
            $table->string('gender', 10)->nullable();
            $table->date('date_of_birth')->nullable();
            $table->string('status', 20)->default('active'); // active | transferred | left
            $table->date('left_date')->nullable();
            $table->string('left_reason')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['school_id', 'admission_no']);
            $table->index(['school_class_id', 'status']);
        });

        Schema::create('guardians', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('phone', 30)->index();
            $table->string('email')->nullable();
            $table->timestamps();
        });

        Schema::create('guardian_learner', function (Blueprint $table) {
            $table->foreignId('guardian_id')->constrained()->cascadeOnDelete();
            $table->foreignId('learner_id')->constrained()->cascadeOnDelete();
            $table->string('relationship', 30)->nullable(); // Mother, Father, Guardian ...
            $table->boolean('is_primary')->default(false);
            $table->primary(['guardian_id', 'learner_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('guardian_learner');
        Schema::dropIfExists('guardians');
        Schema::dropIfExists('learners');
        Schema::dropIfExists('class_teacher_history');
        Schema::dropIfExists('school_classes');
        Schema::dropIfExists('teachers');
    }
};
