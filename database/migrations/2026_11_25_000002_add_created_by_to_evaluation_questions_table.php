<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('evaluation_questions', function (Blueprint $table) {
            $table->foreignId('created_by')
                ->nullable()
                ->after('user_id')
                ->constrained('users')
                ->nullOnDelete();
            $table->index(
                ['created_by', 'user_id'],
                'evaluation_questions_creator_bank_index'
            );
        });

        DB::table('evaluation_questions')
            ->whereNull('created_by')
            ->update(['created_by' => DB::raw('user_id')]);
    }

    public function down(): void
    {
        Schema::table('evaluation_questions', function (Blueprint $table) {
            $table->dropIndex('evaluation_questions_creator_bank_index');
            $table->dropConstrainedForeignId('created_by');
        });
    }
};
