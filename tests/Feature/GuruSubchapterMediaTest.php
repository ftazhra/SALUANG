<?php

namespace Tests\Feature;

use App\Models\Chapter;
use App\Models\SubchapterMedia;
use App\Models\User;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class GuruSubchapterMediaTest extends TestCase
{
    use RefreshDatabase;

    public function test_subchapter_migration_matches_the_verified_schema_and_cascades(): void
    {
        $columns = collect(Schema::getColumns('subchapters'))
            ->keyBy('name');
        $indexes = collect(Schema::getIndexes('subchapters'));
        $foreignKeys = collect(Schema::getForeignKeys('subchapters'));

        $this->assertEqualsCanonicalizing(
            [
                'id',
                'chapter_id',
                'created_by',
                'nomor_subbab',
                'judul',
                'konten',
                'is_published',
                'created_at',
                'updated_at',
            ],
            $columns->keys()
                ->reject(fn (string $name) => $name === 'content_blocks_enabled')
                ->values()
                ->all()
        );
        $this->assertArrayHasKey('content_blocks_enabled', $columns);
        $this->assertTrue($columns['konten']['nullable']);
        $this->assertSame(
            '0',
            trim((string) $columns['content_blocks_enabled']['default'], "'\"")
        );
        $this->assertSame(
            '0',
            trim((string) $columns['is_published']['default'], "'\"")
        );
        $this->assertTrue($indexes->contains(
            fn (array $index) =>
                $index['unique']
                && $index['columns'] === ['chapter_id', 'nomor_subbab']
        ));
        $this->assertTrue($foreignKeys->contains(
            fn (array $foreignKey) =>
                $foreignKey['columns'] === ['chapter_id']
                && $foreignKey['foreign_table'] === 'chapters'
                && $foreignKey['foreign_columns'] === ['id']
                && $foreignKey['on_delete'] === 'cascade'
        ));
        $this->assertTrue($foreignKeys->contains(
            fn (array $foreignKey) =>
                $foreignKey['columns'] === ['created_by']
                && $foreignKey['foreign_table'] === 'users'
                && $foreignKey['foreign_columns'] === ['id']
                && $foreignKey['on_delete'] === 'restrict'
        ));

        $guru = $this->createUser('guru');
        $chapter = $this->createChapter($guru);
        $subchapter = $chapter->subchapters()->create(
            $this->subchapterPayload()
        );
        $this->assertSame($guru->id, $subchapter->created_by);

        $chapter->delete();

        $this->assertDatabaseMissing('subchapters', [
            'id' => $subchapter->id,
        ]);
    }

    public function test_guru_can_upload_an_image_and_save_a_youtube_video(): void
    {
        Storage::fake('material_public');

        $guru = $this->createUser('guru');
        $chapter = $this->createChapter($guru, true);

        $response = $this->actingAs($guru)
            ->withHeader('Accept', 'application/json')
            ->post(
            "/guru/chapters/{$chapter->id}/subchapters",
            array_merge($this->subchapterPayload(), [
                'image_action' => 'upload',
                'image_file' => UploadedFile::fake()->image('ekosistem.png'),
                'image_title' => 'Ekosistem sungai',
                'image_caption' => 'Ilustrasi sungai.',
                'video_action' => 'youtube',
                'youtube_url' => 'https://youtu.be/abcdefghijk',
                'video_title' => 'Video pengantar',
                'video_caption' => 'Tonton sebelum membaca.',
            ])
        );

        $response->assertCreated();
        $this->assertDatabaseHas('subchapter_media', [
            'media_type' => 'image',
            'source' => 'upload',
            'title' => 'Ekosistem sungai',
        ]);
        $this->assertDatabaseHas('subchapter_media', [
            'media_type' => 'video',
            'source' => 'youtube',
            'youtube_video_id' => 'abcdefghijk',
        ]);

        $image = SubchapterMedia::query()
            ->where('media_type', 'image')
            ->firstOrFail();
        $this->materialDisk()->assertExists($image->storage_path);
        $this->assertSame(
            $this->materialDisk()->url($image->storage_path),
            $image->url
        );
    }

    public function test_video_library_uses_material_disk_and_keeps_other_disks_untouched(): void
    {
        Storage::fake('material_public');
        Storage::fake('public');

        $guru = $this->createUser('guru');
        $chapter = $this->createChapter($guru, true);
        $librarySubchapter = $chapter->subchapters()->create(
            $this->subchapterPayload()
        );
        $targetSubchapter = $chapter->subchapters()->create(
            $this->subchapterPayload(2)
        );
        $path = 'subchapter-media/library-video.mp4';
        $this->materialDisk()->put($path, 'video');
        Storage::disk('public')->put($path, 'unrelated legacy file');
        $libraryVideo = $librarySubchapter->media()->create([
            'media_type' => 'video',
            'source' => 'upload',
            'storage_path' => $path,
            'title' => 'Video pustaka',
        ]);

        $this->actingAs($guru)->getJson('/guru/chapters')
            ->assertOk()
            ->assertJsonFragment([
                'id' => $libraryVideo->id,
                'title' => 'Video pustaka',
            ]);

        $this->actingAs($guru)->putJson(
            "/guru/chapters/{$chapter->id}/subchapters/{$targetSubchapter->id}",
            array_merge($this->subchapterPayload(2), [
                'image_action' => 'none',
                'video_action' => 'library',
                'video_library_id' => $libraryVideo->id,
            ])
        )->assertOk();

        $this->assertSame($path, $targetSubchapter->fresh()
            ->media()
            ->where('media_type', 'video')
            ->value('storage_path'));

        $this->actingAs($guru)->putJson(
            "/guru/chapters/{$chapter->id}/subchapters/{$targetSubchapter->id}",
            array_merge($this->subchapterPayload(2), [
                'image_action' => 'none',
                'video_action' => 'remove',
            ])
        )->assertOk();

        $this->materialDisk()->assertExists($path);
        Storage::disk('public')->assertExists($path);
    }

    public function test_media_removal_deletes_only_from_material_disk(): void
    {
        Storage::fake('material_public');
        Storage::fake('public');

        $guru = $this->createUser('guru');
        $chapter = $this->createChapter($guru, true);
        $subchapter = $chapter->subchapters()->create(
            $this->subchapterPayload()
        );
        $path = 'subchapter-media/same-relative-path.mp4';
        $this->materialDisk()->put($path, 'material video');
        Storage::disk('public')->put($path, 'legacy file');
        $subchapter->media()->create([
            'media_type' => 'video',
            'source' => 'upload',
            'storage_path' => $path,
            'title' => 'Video uji',
        ]);

        $this->actingAs($guru)->putJson(
            "/guru/chapters/{$chapter->id}/subchapters/{$subchapter->id}",
            array_merge($this->subchapterPayload(), [
                'image_action' => 'none',
                'video_action' => 'remove',
            ])
        )->assertOk();

        $this->materialDisk()->assertMissing($path);
        Storage::disk('public')->assertExists($path);
    }

    public function test_guru_can_replace_uploaded_video_without_losing_old_file_before_save(): void
    {
        Storage::fake('material_public');

        $guru = $this->createUser('guru');
        $chapter = $this->createChapter($guru, true);
        $subchapter = $chapter->subchapters()->create(
            $this->subchapterPayload()
        );
        $oldPath = 'subchapter-media/old-video.mp4';
        $this->materialDisk()->put($oldPath, 'old video');

        $subchapter->media()->create([
            'media_type' => 'video',
            'source' => 'upload',
            'storage_path' => $oldPath,
            'title' => 'Video lama',
        ]);

        $invalidReplacement = $this->actingAs($guru)
            ->withHeader('Accept', 'application/json')
            ->post(
            "/guru/chapters/{$chapter->id}/subchapters/{$subchapter->id}",
            array_merge($this->subchapterPayload(), [
                '_method' => 'PUT',
                'image_action' => 'none',
                'video_action' => 'upload',
                'video_file' => UploadedFile::fake()->create(
                    'dokumen.pdf',
                    10,
                    'application/pdf'
                ),
            ])
        );

        $invalidReplacement->assertUnprocessable();
        $this->materialDisk()->assertExists($oldPath);

        $replacement = $this->actingAs($guru)
            ->withHeader('Accept', 'application/json')
            ->post(
            "/guru/chapters/{$chapter->id}/subchapters/{$subchapter->id}",
            array_merge($this->subchapterPayload(), [
                '_method' => 'PUT',
                'image_action' => 'none',
                'video_action' => 'upload',
                'video_file' => UploadedFile::fake()->create(
                    'video-baru.mp4',
                    100,
                    'video/mp4'
                ),
                'video_title' => 'Video pengganti',
            ])
        );

        $replacement->assertOk();
        $this->materialDisk()->assertMissing($oldPath);
        $this->assertDatabaseHas('subchapter_media', [
            'subchapter_id' => $subchapter->id,
            'media_type' => 'video',
            'title' => 'Video pengganti',
        ]);
    }

    public function test_guru_can_remove_media_from_owned_subchapter(): void
    {
        Storage::fake('material_public');

        $guru = $this->createUser('guru');
        $chapter = $this->createChapter($guru, true);
        $subchapter = $chapter->subchapters()->create(
            $this->subchapterPayload()
        );
        $imagePath = 'subchapter-media/gambar-lama.png';
        $this->materialDisk()->put($imagePath, 'image');

        $subchapter->media()->create([
            'media_type' => 'image',
            'source' => 'upload',
            'storage_path' => $imagePath,
            'title' => 'Gambar lama',
        ]);

        $response = $this->actingAs($guru)
            ->post(
                "/guru/chapters/{$chapter->id}/subchapters/{$subchapter->id}",
                array_merge($this->subchapterPayload(), [
                    '_method' => 'PUT',
                    'image_action' => 'remove',
                    'video_action' => 'none',
                ])
            );

        $response->assertOk();
        $this->assertDatabaseMissing('subchapter_media', [
            'subchapter_id' => $subchapter->id,
            'media_type' => 'image',
        ]);
        $this->materialDisk()->assertMissing($imagePath);
    }

    public function test_guru_cannot_upload_an_unsupported_image_or_video(): void
    {
        Storage::fake('material_public');

        $guru = $this->createUser('guru');
        $chapter = $this->createChapter($guru);

        $response = $this->actingAs($guru)
            ->withHeader('Accept', 'application/json')
            ->post(
            "/guru/chapters/{$chapter->id}/subchapters",
            array_merge($this->subchapterPayload(), [
                'image_action' => 'upload',
                'image_file' => UploadedFile::fake()->create(
                    'vektor.svg',
                    5,
                    'image/svg+xml'
                ),
                'video_action' => 'upload',
                'video_file' => UploadedFile::fake()->create(
                    'video.webm',
                    20,
                    'video/webm'
                ),
            ])
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors([
                'image_file',
                'video_file',
            ]);
        $this->assertDatabaseCount('subchapters', 0);
        $this->assertDatabaseCount('subchapter_media', 0);
    }

    public function test_guru_cannot_use_a_non_youtube_url(): void
    {
        $guru = $this->createUser('guru');
        $chapter = $this->createChapter($guru);

        $response = $this->actingAs($guru)->postJson(
            "/guru/chapters/{$chapter->id}/subchapters",
            array_merge($this->subchapterPayload(), [
                'image_action' => 'none',
                'video_action' => 'youtube',
                'youtube_url' => 'https://example.com/watch?v=abcdefghijk',
            ])
        );

        $response->assertUnprocessable()
            ->assertJsonPath(
                'message',
                'Gunakan URL video YouTube yang valid dan dapat dikenali.'
            );
        $this->assertDatabaseCount('subchapters', 0);
    }

    public function test_guru_can_save_standard_short_and_shorts_youtube_urls(): void
    {
        $guru = $this->createUser('guru');
        $chapter = $this->createChapter($guru);
        $subchapter = $chapter->subchapters()->create(
            $this->subchapterPayload()
        );

        foreach ([
            'https://www.youtube.com/watch?v=abcdefghijk',
            'https://youtu.be/abcdefghijk',
            'https://www.youtube.com/shorts/abcdefghijk',
        ] as $youtubeUrl) {
            $response = $this->actingAs($guru)->putJson(
                "/guru/chapters/{$chapter->id}/subchapters/{$subchapter->id}",
                array_merge($this->subchapterPayload(), [
                    'image_action' => 'none',
                    'video_action' => 'youtube',
                    'youtube_url' => $youtubeUrl,
                ])
            );

            $response->assertOk();
            $this->assertDatabaseHas('subchapter_media', [
                'subchapter_id' => $subchapter->id,
                'media_type' => 'video',
                'source' => 'youtube',
                'youtube_video_id' => 'abcdefghijk',
            ]);
        }
    }

    public function test_only_published_subchapter_media_is_returned_to_students(): void
    {
        Storage::fake('material_public');

        $guru = $this->createUser('guru');
        $student = $this->createUser('siswa');
        $publishedChapter = $this->createChapter($guru, true);
        $publishedSubchapter = $publishedChapter->subchapters()->create(
            array_merge($this->subchapterPayload(), [
                'is_published' => true,
            ])
        );
        $publishedSubchapter->media()->create([
            'media_type' => 'video',
            'source' => 'youtube',
            'youtube_video_id' => 'abcdefghijk',
            'title' => 'Video publik',
        ]);

        $draftChapter = $this->createChapter($guru, false, 2);
        $draftSubchapter = $draftChapter->subchapters()->create(
            array_merge($this->subchapterPayload(2), [
                'is_published' => false,
            ])
        );
        $draftSubchapter->media()->create([
            'media_type' => 'video',
            'source' => 'youtube',
            'youtube_video_id' => 'lmnopqrstuv',
            'title' => 'Video draft',
        ]);

        $response = $this->actingAs($student)->getJson('/siswa/materials');

        $response->assertOk()
            ->assertJsonPath(
                'chapters.0.subchapters.0.media.0.embed_url',
                'https://www.youtube-nocookie.com/embed/abcdefghijk'
            )
            ->assertJsonMissing(['title' => 'Video draft'])
            ->assertJsonMissingPath(
                'chapters.0.subchapters.0.media.0.youtube_video_id'
            );
    }

    public function test_same_school_guru_can_edit_shared_subchapter_media(): void
    {
        $owner = $this->createUser('guru', 'guru-pemilik');
        $otherGuru = $this->createUser('guru', 'guru-lain');
        $chapter = $this->createChapter($owner);
        $subchapter = $chapter->subchapters()->create(
            array_merge($this->subchapterPayload(), [
                'created_by' => $owner->id,
            ])
        );

        $payload = $this->subchapterPayload();
        $payload['judul'] = 'Materi diperbarui oleh kolaborator';
        $response = $this->actingAs($otherGuru)
            ->withHeader('Accept', 'application/json')
            ->post(
                "/guru/chapters/{$chapter->id}/subchapters/{$subchapter->id}",
                array_merge($payload, [
                '_method' => 'PUT',
                'image_action' => 'none',
                'video_action' => 'none',
                ])
            );

        $response->assertOk()
            ->assertJsonPath('subchapter.created_by', $owner->id)
            ->assertJsonPath('subchapter.judul', 'Materi diperbarui oleh kolaborator');
        $this->assertDatabaseHas('subchapters', [
            'id' => $subchapter->id,
            'created_by' => $owner->id,
            'judul' => 'Materi diperbarui oleh kolaborator',
        ]);
        $this->assertDatabaseCount('subchapter_media', 0);
    }

    private function materialDisk(): FilesystemAdapter
    {
        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk('material_public');
        return $disk;
    }

    private function createUser(string $role, string $username = ''): User
    {
        static $userNumber = 0;
        $userNumber++;

        return User::create([
            'name' => ucfirst($role) . ' SALUANG',
            'username' => $username ?: "{$role}-media-{$userNumber}",
            'password' => 'secret123',
            'role' => $role,
            'email' => null,
            'mata_pelajaran' => $role === 'guru' ? 'IPA' : null,
            'is_approved' => $role === 'guru',
            'sekolah' => in_array($role, ['guru', 'siswa'], true)
                ? 'Sekolah Uji'
                : null,
        ]);
    }

    private function createChapter(
        User $guru,
        bool $published = false,
        int $number = 1
    ): Chapter {
        return Chapter::create([
            'user_id' => $guru->id,
            'nomor_bab' => $number,
            'judul' => 'Materi IPA',
            'deskripsi' => 'Materi kelas VII.',
            'pengantar' => 'Pengantar Bab.',
            'tujuan_pembelajaran' => ['Memahami materi.'],
            'pertanyaan_pemantik' => 'Apa yang kamu ketahui?',
            'is_published' => $published,
        ]);
    }

    private function subchapterPayload(int $number = 1): array
    {
        return [
            'nomor_subbab' => $number,
            'judul' => 'Subbab IPA',
            'konten' => '<p>Isi materi dari Guru.</p>',
            'is_published' => false,
        ];
    }
}
