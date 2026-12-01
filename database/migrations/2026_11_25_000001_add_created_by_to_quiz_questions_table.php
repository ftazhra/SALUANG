<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quiz_questions', function (Blueprint $table) {
            $table->foreignId('created_by')
                ->nullable()
                ->after('subchapter_id')
                ->constrained('users')
                ->nullOnDelete();
            $table->index(
                ['created_by', 'subchapter_id'],
                'quiz_questions_creator_subchapter_index'
            );
        });

        DB::table('quiz_questions')
            ->orderBy('id')
            ->chunkById(100, function ($questions): void {
                foreach ($questions as $question) {
                    $subchapter = DB::table('subchapters')
                        ->where('id', $question->subchapter_id)
                        ->first(['created_by', 'chapter_id']);
                    $chapter = $subchapter
                        ? DB::table('chapters')
                            ->where('id', $subchapter->chapter_id)
                            ->first(['user_id'])
                        : null;
                    $creatorId = $subchapter->created_by ?? $chapter?->user_id;

                    if ($creatorId !== null) {
                        DB::table('quiz_questions')
                            ->where('id', $question->id)
                            ->update(['created_by' => $creatorId]);
                    }
                }
            });
    }

    public function down(): void
    {
        Schema::table('quiz_questions', function (Blueprint $table) {
            $table->dropIndex('quiz_questions_creator_subchapter_index');
            $table->dropConstrainedForeignId('created_by');
        });
    }
};
