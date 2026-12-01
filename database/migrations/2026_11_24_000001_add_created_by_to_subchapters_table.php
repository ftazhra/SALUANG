<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subchapters', function (Blueprint $table) {
            $table->foreignId('created_by')
                ->nullable()
                ->after('chapter_id')
                ->constrained('users')
                ->restrictOnDelete();
            $table->index(
                ['created_by', 'chapter_id'],
                'subchapters_creator_chapter_index'
            );
        });

        DB::table('subchapters')
            ->whereNull('created_by')
            ->update([
                'created_by' => DB::raw(
                    '(SELECT chapters.user_id FROM chapters WHERE chapters.id = subchapters.chapter_id)'
                ),
            ]);
    }

    public function down(): void
    {
        $hasContributorContent = DB::table('subchapters')
            ->join('chapters', 'chapters.id', '=', 'subchapters.chapter_id')
            ->whereNotNull('subchapters.created_by')
            ->whereColumn('subchapters.created_by', '!=', 'chapters.user_id')
            ->exists();

        if ($hasContributorContent) {
            throw new \RuntimeException(
                'Subbab kontribusi Guru lain harus dipindahkan atau diarsipkan sebelum rollback atribusi.'
            );
        }

        Schema::table('subchapters', function (Blueprint $table) {
            $table->dropIndex('subchapters_creator_chapter_index');
            $table->dropConstrainedForeignId('created_by');
        });
    }
};
