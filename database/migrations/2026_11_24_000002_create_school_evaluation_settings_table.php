<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('school_evaluation_settings', function (Blueprint $table) {
            $table->id();
            $table->string('school_identity', 191)->unique();
            $table->foreignId('active_teacher_id')
                ->constrained('users')
                ->restrictOnDelete();
            $table->foreignId('updated_by')
                ->constrained('users')
                ->restrictOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('school_evaluation_settings');
    }
};
