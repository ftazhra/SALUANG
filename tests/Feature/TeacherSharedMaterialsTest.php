<?php

namespace Tests\Feature;

use App\Models\Chapter;
use App\Models\SubchapterMedia;
use App\Models\User;
use App\Services\SchoolAccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TeacherSharedMaterialsTest extends TestCase
{
    use RefreshDatabase;

    public function test_same_school_ipa_teachers_can_fully_manage_shared_chapters_and_keep_creator_attribution(): void
    {
        Storage::fake('material_public');
        $owner = $this->createTeacher('material-owner', 'SMP Negeri 21 Banjarmasin');
        $viewer = $this->createTeacher('material-viewer', 'SMP Negeri 21 Banjarmasin');
        $otherSchoolTeacher = $this->createTeacher('material-other-school', 'Sekolah Lain');

        $sharedChapter = $this->createChapter($owner, 1, true);
        $publishedSubchapter = $sharedChapter->subchapters()->create([
            'nomor_subbab' => 1,
            'judul' => 'Materi terbit',
            'konten' => 'Teks pembelajaran bersama.',
            'is_published' => true,
            'created_by' => $owner->id,
        ]);
        $draftSubchapter = $sharedChapter->subchapters()->create([
            'nomor_subbab' => 2,
            'judul' => 'Materi draft',
            'konten' => 'Belum dipublikasikan.',
            'is_published' => false,
            'created_by' => $owner->id,
        ]);
        Storage::disk('material_public')->put('shared/image.png', 'image');
        SubchapterMedia::create([
            'subchapter_id' => $publishedSubchapter->id,
            'media_type' => 'image',
            'source' => 'upload',
            'storage_path' => 'shared/image.png',
            'title' => 'Gambar bersama',
        ]);
        SubchapterMedia::create([
            'subchapter_id' => $publishedSubchapter->id,
            'media_type' => 'video',
            'source' => 'youtube',
            'youtube_video_id' => 'abc123def45',
            'title' => 'Video bersama',
        ]);
        Storage::disk('material_public')->put('shared/library.mp4', 'video');
        $draftVideo = SubchapterMedia::create([
            'subchapter_id' => $draftSubchapter->id,
            'media_type' => 'video',
            'source' => 'upload',
            'storage_path' => 'shared/library.mp4',
            'title' => 'Video pustaka Guru lain',
        ]);

        $ownDraft = $this->createChapter($viewer, 2, false);
        $ownDraftSubchapter = $ownDraft->subchapters()->create([
            'nomor_subbab' => 1,
            'judul' => 'Draft milik sendiri',
            'konten' => 'Konten pribadi.',
            'is_published' => false,
        ]);
        $ownerDraft = $this->createChapter($owner, 3, false);
        $this->createChapter($otherSchoolTeacher, 4, true);

        $this->actingAs($viewer)->getJson('/guru/chapters')
            ->assertOk()
            ->assertJsonCount(3, 'chapters')
            ->assertJsonPath('chapters.0.id', $sharedChapter->id)
            ->assertJsonPath('chapters.0.can_manage', true)
            ->assertJsonPath('chapters.0.is_owner', false)
            ->assertJsonPath('chapters.0.owner_name', $owner->name)
            ->assertJsonPath('chapters.0.subchapters.0.id', $publishedSubchapter->id)
            ->assertJsonPath('chapters.0.subchapters.0.can_manage', true)
            ->assertJsonPath('chapters.0.subchapters.0.is_owner', false)
            ->assertJsonPath('chapters.0.subchapters.0.konten', 'Teks pembelajaran bersama.')
            ->assertJsonPath(
                'chapters.0.subchapters.0.media.0.url',
                Storage::disk('material_public')->url('shared/image.png')
            )
            ->assertJsonPath(
                'chapters.0.subchapters.0.media.1.embed_url',
                'https://www.youtube-nocookie.com/embed/abc123def45'
            )
            ->assertJsonPath('video_library.0.id', $draftVideo->id)
            ->assertJsonPath('video_library.0.title', 'Video pustaka Guru lain')
            ->assertJsonCount(2, 'chapters.0.subchapters')
            ->assertJsonPath('chapters.1.id', $ownDraft->id)
            ->assertJsonPath('chapters.1.can_manage', true)
            ->assertJsonPath('chapters.1.is_owner', true)
            ->assertJsonPath('chapters.1.subchapters.0.id', $ownDraftSubchapter->id)
            ->assertJsonPath('chapters.2.id', $ownerDraft->id)
            ->assertJsonPath('chapters.2.can_manage', true)
            ->assertJsonPath('chapters.2.is_owner', false)
            ->assertJsonPath('chapters.2.is_published', false);

        $this->actingAs($viewer)
            ->getJson("/guru/chapters/{$sharedChapter->id}")
            ->assertOk()
            ->assertJsonPath('chapter.id', $sharedChapter->id)
            ->assertJsonPath('chapter.can_manage', true)
            ->assertJsonPath('chapter.is_owner', false)
            ->assertJsonPath('chapter.owner_name', $owner->name)
            ->assertJsonPath('chapter.subchapters.0.id', $publishedSubchapter->id)
            ->assertJsonPath('chapter.subchapters.1.id', $draftSubchapter->id)
            ->assertJsonPath('chapter.subchapters.1.can_manage', true);

        $this->actingAs($viewer)
            ->putJson('/guru/chapters/' . $sharedChapter->id, [
                'nomor_bab' => 3,
                'judul' => 'Nomor Bab milik Bab lain',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['nomor_bab']);

        $this->actingAs($viewer)
            ->putJson('/guru/chapters/' . $sharedChapter->id, [
                'nomor_bab' => 1,
                'judul' => 'Bab kolaborasi diperbarui',
            ])
            ->assertOk()
            ->assertJsonPath('chapter.user_id', $owner->id)
            ->assertJsonPath('chapter.judul', 'Bab kolaborasi diperbarui');

        $this->actingAs($viewer)
            ->putJson(
                '/guru/chapters/' . $sharedChapter->id
                . '/subchapters/' . $publishedSubchapter->id,
                [
                    'nomor_subbab' => 1,
                    'judul' => 'Subbab dikelola Guru kolaborator',
                    'konten' => 'Konten diperbarui tanpa memindahkan atribusi.',
                    'is_published' => false,
                ]
            )
            ->assertOk()
            ->assertJsonPath('subchapter.created_by', $owner->id)
            ->assertJsonPath('subchapter.can_manage', true);

        $this->actingAs($viewer)
            ->putJson(
                '/guru/chapters/' . $sharedChapter->id
                . '/subchapters/' . $publishedSubchapter->id,
                [
                    'nomor_subbab' => 1,
                    'judul' => 'Subbab dikelola Guru kolaborator',
                    'image_action' => 'remove',
                    'video_action' => 'remove',
                ]
            )
            ->assertOk()
            ->assertJsonPath('subchapter.created_by', $owner->id);

        $this->assertDatabaseHas('chapters', [
            'id' => $sharedChapter->id,
            'user_id' => $owner->id,
            'judul' => 'Bab kolaborasi diperbarui',
        ]);
        $this->assertDatabaseHas('subchapters', [
            'id' => $publishedSubchapter->id,
            'chapter_id' => $sharedChapter->id,
            'created_by' => $owner->id,
            'is_published' => false,
            'konten' => 'Konten diperbarui tanpa memindahkan atribusi.',
        ]);
        $this->assertDatabaseMissing('subchapter_media', [
            'subchapter_id' => $publishedSubchapter->id,
        ]);
        Storage::disk('material_public')->assertMissing('shared/image.png');

        $this->actingAs($otherSchoolTeacher)
            ->getJson("/guru/chapters/{$sharedChapter->id}")
            ->assertNotFound();
        $this->actingAs($otherSchoolTeacher)
            ->putJson('/guru/chapters/' . $sharedChapter->id, [
                'nomor_bab' => 1,
                'judul' => 'Perubahan lintas sekolah',
            ])
            ->assertNotFound();
        $this->deleteJson(
            '/guru/chapters/' . $sharedChapter->id
            . '/subchapters/' . $publishedSubchapter->id
        )->assertNotFound();
    }

    public function test_same_school_collaborator_can_delete_shared_chapter_and_orphan_media_safely(): void
    {
        Storage::fake('material_public');
        $owner = $this->createTeacher(
            'material-delete-owner',
            'SMP Negeri 21 Banjarmasin'
        );
        $collaborator = $this->createTeacher(
            'material-delete-collaborator',
            'SMP Negeri 21 Banjarmasin'
        );
        $student = User::create([
            'name' => 'Siswa Uji Penghapusan',
            'username' => 'student-material-delete',
            'password' => 'secret123',
            'role' => 'siswa',
            'kelas' => 'VII A',
            'sekolah' => 'SMP Negeri 21 Banjarmasin',
        ]);
        $chapter = $this->createChapter($owner, 1, true);
        $subchapter = $chapter->subchapters()->create([
            'nomor_subbab' => 1,
            'judul' => 'Subbab yang dihapus',
            'konten' => 'Konten lama.',
            'is_published' => true,
        ]);
        $remainingChapter = $this->createChapter($owner, 2, true);
        $remainingSubchapter = $remainingChapter->subchapters()->create([
            'nomor_subbab' => 1,
            'judul' => 'Subbab yang tetap memakai media',
            'konten' => 'Konten tetap.',
            'is_published' => true,
        ]);
        Storage::disk('material_public')->put('shared/delete-only.png', 'delete');
        Storage::disk('material_public')->put('shared/reused.png', 'reused');
        SubchapterMedia::create([
            'subchapter_id' => $subchapter->id,
            'media_type' => 'image',
            'source' => 'upload',
            'storage_path' => 'shared/delete-only.png',
        ]);
        SubchapterMedia::create([
            'subchapter_id' => $subchapter->id,
            'media_type' => 'video',
            'source' => 'upload',
            'storage_path' => 'shared/reused.png',
        ]);
        SubchapterMedia::create([
            'subchapter_id' => $remainingSubchapter->id,
            'media_type' => 'video',
            'source' => 'upload',
            'storage_path' => 'shared/reused.png',
        ]);
        $now = now();
        DB::table('student_subchapter_progress')->insert([
            'user_id' => $student->id,
            'subchapter_id' => $subchapter->id,
            'status' => 'completed',
            'opened_at' => $now,
            'completed_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('student_quiz_attempts')->insert([
            'user_id' => $student->id,
            'subchapter_id' => $subchapter->id,
            'status' => 'completed',
            'answers' => '{}',
            'score' => 100,
            'correct_answers' => 1,
            'total_questions' => 1,
            'completed_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $assessmentResultId = DB::table('student_assessment_results')->insertGetId([
            'user_id' => $student->id,
            'assessment_type' => 'quiz',
            'chapter_id' => $chapter->id,
            'subchapter_id' => $subchapter->id,
            'total_questions' => 1,
            'correct_answers' => 1,
            'score' => 100,
            'completed_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->actingAs($collaborator)
            ->deleteJson("/guru/chapters/{$chapter->id}")
            ->assertOk()
            ->assertJsonPath('message', 'Bab berhasil dihapus.');

        $this->assertDatabaseMissing('chapters', ['id' => $chapter->id]);
        $this->assertDatabaseMissing('subchapters', ['id' => $subchapter->id]);
        $this->assertDatabaseMissing('subchapter_media', [
            'subchapter_id' => $subchapter->id,
        ]);
        $this->assertDatabaseMissing('student_subchapter_progress', [
            'subchapter_id' => $subchapter->id,
        ]);
        $this->assertDatabaseMissing('student_quiz_attempts', [
            'subchapter_id' => $subchapter->id,
        ]);
        $this->assertDatabaseHas('student_assessment_results', [
            'id' => $assessmentResultId,
            'chapter_id' => null,
            'subchapter_id' => null,
            'score' => 100,
        ]);
        $this->assertDatabaseHas('subchapter_media', [
            'subchapter_id' => $remainingSubchapter->id,
            'storage_path' => 'shared/reused.png',
        ]);
        Storage::disk('material_public')->assertMissing('shared/delete-only.png');
        Storage::disk('material_public')->assertExists('shared/reused.png');
    }

    public function test_material_endpoints_return_json_for_success_validation_and_not_found(): void
    {
        $teacher = $this->createTeacher(
            'material-json-teacher',
            'SMP Negeri 21 Banjarmasin'
        );
        $chapter = $this->createChapter($teacher, 1, true);

        $success = $this->actingAs($teacher)
            ->getJson('/guru/chapters')
            ->assertOk()
            ->assertJsonPath('chapters.0.id', $chapter->id);
        $this->assertStringContainsString(
            'application/json',
            (string) $success->headers->get('Content-Type')
        );

        $validation = $this->postJson('/guru/chapters', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['nomor_bab', 'judul']);
        $this->assertStringContainsString(
            'application/json',
            (string) $validation->headers->get('Content-Type')
        );

        $missing = $this->getJson('/guru/chapters/999999')
            ->assertNotFound()
            ->assertJsonStructure(['message']);
        $this->assertStringContainsString(
            'application/json',
            (string) $missing->headers->get('Content-Type')
        );
    }

    public function test_same_school_teacher_can_publish_contributions_without_duplicating_shared_chapter(): void
    {
        $owner = $this->createTeacher(
            'material-collaboration-owner',
            'SMPN 21 Banjarmasin'
        );
        $contributor = $this->createTeacher(
            'material-collaboration-contributor',
            'SMP Negeri 21 Banjarmasin'
        );
        $otherSchoolTeacher = $this->createTeacher(
            'material-collaboration-other-school',
            'SMP Negeri 22 Banjarmasin'
        );
        $newTeacher = $this->createTeacher(
            'material-collaboration-new-teacher',
            'SMP Negeri 21 Banjarmasin'
        );
        $nonIpaTeacher = $this->createTeacher(
            'material-collaboration-non-ipa',
            'SMP Negeri 21 Banjarmasin'
        );
        $newTeacher->update([
            'mata_pelajaran' => 'I.P.A.',
            'is_approved' => true,
        ]);
        $nonIpaTeacher->update([
            'mata_pelajaran' => 'Matematika',
            'is_approved' => true,
        ]);
        $chapter = $this->createChapter($owner, 6, true);
        $ownersSubchapter = $chapter->subchapters()->create([
            'nomor_subbab' => 1,
            'judul' => 'Materi asli Ibu Ayu',
            'konten' => 'Konten asli tetap utuh.',
            'is_published' => true,
        ]);

        $this->actingAs($contributor)
            ->getJson('/guru/chapters')
            ->assertOk()
            ->assertJsonCount(1, 'chapters')
            ->assertJsonPath('chapters.0.id', $chapter->id)
            ->assertJsonPath('chapters.0.can_manage', true)
            ->assertJsonPath('chapters.0.is_owner', false)
            ->assertJsonPath('chapters.0.can_contribute', true)
            ->assertJsonPath('chapters.0.owner_name', $owner->name)
            ->assertJsonCount(1, 'chapters.0.subchapters')
            ->assertJsonPath('chapters.0.subchapters.0.can_manage', true)
            ->assertJsonPath('chapters.0.subchapters.0.is_owner', false);

        $draftResponse = $this->postJson(
            "/guru/chapters/{$chapter->id}/subchapters",
            [
                'nomor_subbab' => 2,
                'judul' => 'Kontribusi draft Fatimah',
                'konten' => 'Materi baru.',
                'is_published' => false,
            ]
        )
            ->assertCreated()
            ->assertJsonPath('subchapter.chapter_id', $chapter->id)
            ->assertJsonPath('subchapter.created_by', $contributor->id)
            ->assertJsonPath('subchapter.can_manage', true);
        $draftId = $draftResponse->json('subchapter.id');

        $student = User::create([
            'name' => 'Siswa Uji Materi Bersama',
            'username' => 'student-material-collaboration',
            'password' => 'secret123',
            'role' => 'siswa',
            'kelas' => 'VII A',
            'sekolah' => 'SMP Negeri 21 Banjarmasin',
        ]);
        $studentChapters = $this->actingAs($student)
            ->getJson('/siswa/materials')
            ->assertOk()
            ->json('chapters');
        $this->assertSame(
            [$chapter->id],
            collect($studentChapters)
                ->where('nomor_bab', 6)
                ->pluck('id')
                ->all()
        );
        $studentChapter = collect($studentChapters)
            ->firstWhere('id', $chapter->id);
        $this->assertSame(
            [$ownersSubchapter->id],
            collect($studentChapter['subchapters'])
                ->pluck('id')
                ->all()
        );

        $this->actingAs($contributor)
            ->putJson(
                "/guru/chapters/{$chapter->id}/subchapters/{$draftId}",
                [
                    'nomor_subbab' => 2,
                    'judul' => 'Kontribusi Fatimah diterbitkan',
                    'konten' => 'Materi baru.',
                    'is_published' => true,
                ]
            )
            ->assertOk();
        $this->actingAs($student)
            ->getJson('/siswa/materials')
            ->assertOk()
            ->assertJsonCount(1, 'chapters')
            ->assertJsonCount(2, 'chapters.0.subchapters');

        $secondContribution = $this->actingAs($contributor)
            ->postJson(
                "/guru/chapters/{$chapter->id}/subchapters",
                [
                    'nomor_subbab' => 3,
                    'judul' => 'Kontribusi kedua Fatimah',
                    'konten' => 'Konten kedua.',
                    'is_published' => false,
                ]
            )
            ->assertCreated()
            ->json('subchapter.id');
        $this->actingAs($owner)
            ->putJson(
                "/guru/chapters/{$chapter->id}/subchapters/{$secondContribution}",
                [
                    'nomor_subbab' => 3,
                    'judul' => 'Kontribusi kedua dikelola Ibu Ayu',
                    'konten' => 'Konten kedua tetap teratribusi.',
                    'is_published' => false,
                ]
            )
            ->assertOk();
        $this->deleteJson(
            "/guru/chapters/{$chapter->id}/subchapters/{$secondContribution}"
        )->assertOk();

        $this->actingAs($otherSchoolTeacher)
            ->postJson(
                "/guru/chapters/{$chapter->id}/subchapters",
                [
                    'nomor_subbab' => 4,
                    'judul' => 'Kontribusi lintas sekolah',
                ]
            )
            ->assertNotFound();
        $this->putJson(
            "/guru/chapters/{$chapter->id}/subchapters/{$draftId}",
            [
                'nomor_subbab' => 2,
                'judul' => 'Edit lintas sekolah',
            ]
        )->assertNotFound();

        $this->assertDatabaseCount('chapters', 1);
        $this->assertDatabaseHas('chapters', [
            'id' => $chapter->id,
            'user_id' => $owner->id,
        ]);
        $this->assertDatabaseHas('subchapters', [
            'id' => $ownersSubchapter->id,
            'created_by' => $owner->id,
            'konten' => 'Konten asli tetap utuh.',
        ]);
        $this->assertDatabaseHas('subchapters', [
            'id' => $draftId,
            'chapter_id' => $chapter->id,
            'created_by' => $contributor->id,
            'is_published' => true,
        ]);
        $this->assertDatabaseMissing('subchapters', [
            'id' => $secondContribution,
        ]);
    }

    public function test_approved_same_school_ipa_teachers_with_different_subject_labels_can_collaborate(): void
    {
        $owner = $this->createTeacher(
            'material-owner-different-subject-label',
            'SMP Negeri 21 Banjarmasin'
        );
        $contributor = $this->createTeacher(
            'material-contributor-different-subject-label',
            'SMP Negeri 21 Banjarmasin'
        );
        $otherSchoolTeacher = $this->createTeacher(
            'material-other-school-different-subject-label',
            'SMP Negeri 22 Banjarmasin'
        );
        $newTeacher = $this->createTeacher(
            'material-new-teacher-different-subject-label',
            'SMP Negeri 21 Banjarmasin'
        );
        $nonIpaTeacher = $this->createTeacher(
            'material-non-ipa-different-subject-label',
            'SMP Negeri 21 Banjarmasin'
        );
        $pendingTeacher = $this->createTeacher(
            'material-pending-ipa-teacher',
            'SMP Negeri 21 Banjarmasin'
        );
        $owner->update([
            'mata_pelajaran' => 'Ilmu Pengetahuan Alam',
            'is_approved' => true,
        ]);
        $contributor->update([
            'mata_pelajaran' => 'IPA',
            'is_approved' => true,
        ]);
        $newTeacher->update([
            'mata_pelajaran' => 'I.P.A.',
            'is_approved' => true,
        ]);
        $nonIpaTeacher->update([
            'mata_pelajaran' => 'Matematika',
            'is_approved' => true,
        ]);
        $pendingTeacher->update([
            'mata_pelajaran' => 'IPA',
            'is_approved' => false,
        ]);

        $chapter = $this->createChapter($owner, 6, true);
        $chapter->subchapters()->create([
            'nomor_subbab' => 1,
            'judul' => 'Ekologi',
            'konten' => 'Materi terbit.',
            'is_published' => true,
        ]);

        $this->actingAs($contributor)
            ->getJson('/guru/chapters')
            ->assertOk()
            ->assertJsonCount(1, 'chapters')
            ->assertJsonPath('chapters.0.id', $chapter->id)
            ->assertJsonPath('chapters.0.can_manage', true)
            ->assertJsonPath('chapters.0.can_contribute', true)
            ->assertJsonPath('chapters.0.owner_name', $owner->name);

        $this->postJson(
            "/guru/chapters/{$chapter->id}/subchapters",
            [
                'nomor_subbab' => 2,
                'judul' => 'Kontribusi Guru IPA',
                'konten' => 'Materi tambahan.',
                'is_published' => false,
            ]
        )
            ->assertCreated()
            ->assertJsonPath('subchapter.chapter_id', $chapter->id)
            ->assertJsonPath('subchapter.created_by', $contributor->id);

        $this->actingAs($newTeacher)
            ->getJson('/guru/chapters')
            ->assertOk()
            ->assertJsonCount(1, 'chapters')
            ->assertJsonPath('chapters.0.id', $chapter->id);
        $this->postJson(
            "/guru/chapters/{$chapter->id}/subchapters",
            [
                'nomor_subbab' => 3,
                'judul' => 'Kontribusi Guru IPA baru',
                'konten' => 'Materi Guru IPA baru.',
                'is_published' => false,
            ]
        )
            ->assertCreated()
            ->assertJsonPath('subchapter.chapter_id', $chapter->id)
            ->assertJsonPath('subchapter.created_by', $newTeacher->id);

        $this->actingAs($nonIpaTeacher)
            ->getJson('/guru/chapters')
            ->assertForbidden();
        $this->postJson(
            "/guru/chapters/{$chapter->id}/subchapters",
            [
                'nomor_subbab' => 4,
                'judul' => 'Kontribusi non-IPA',
            ]
        )->assertForbidden();
        $this->putJson("/guru/chapters/{$chapter->id}", [
            'nomor_bab' => 6,
            'judul' => 'Perubahan non-IPA',
        ])->assertForbidden();
        $this->deleteJson("/guru/chapters/{$chapter->id}")
            ->assertForbidden();

        $this->actingAs($pendingTeacher)
            ->getJson('/guru/chapters')
            ->assertForbidden();
        $this->postJson(
            "/guru/chapters/{$chapter->id}/subchapters",
            [
                'nomor_subbab' => 5,
                'judul' => 'Kontribusi Guru yang menunggu persetujuan',
            ]
        )->assertForbidden();

        $this->actingAs($otherSchoolTeacher)
            ->getJson('/guru/chapters')
            ->assertOk()
            ->assertJsonCount(0, 'chapters');
        $this->postJson(
            "/guru/chapters/{$chapter->id}/subchapters",
            [
                'nomor_subbab' => 5,
                'judul' => 'Kontribusi sekolah lain',
            ]
        )->assertNotFound();

        $this->assertDatabaseHas('chapters', [
            'id' => $chapter->id,
            'user_id' => $owner->id,
        ]);
        $this->assertDatabaseCount('chapters', 1);
    }

    public function test_material_index_uses_new_controller_and_limits_shared_materials_by_school(): void
    {
        $this->assertSame(
            \App\Http\Controllers\Guru\CollaborativeMaterialController::class
                . '@show',
            Route::getRoutes()
                ->getByName('guru.chapters.show')
                ->getActionName()
        );
        $this->assertSame(
            \App\Http\Controllers\Guru\CollaborativeMaterialController::class
                . '@update',
            Route::getRoutes()
                ->getByName('guru.chapters.update')
                ->getActionName()
        );
        $this->assertSame(
            \App\Http\Controllers\Guru\CollaborativeMaterialController::class
                . '@updateSubchapter',
            Route::getRoutes()
                ->getByName('guru.subchapters.update')
                ->getActionName()
        );

        $ownerAyu = $this->createTeacher(
            'material-index-owner-ayu',
            'SMP Negeri 21 Banjarmasin'
        );
        $ownerDewi = $this->createTeacher(
            'material-index-owner-dewi',
            'SMPN 21 Banjarmasin'
        );
        $viewer = $this->createTeacher(
            'material-index-viewer',
            'SMP Negeri 21 Banjarmasin'
        );
        $otherSchoolTeacher = $this->createTeacher(
            'material-index-other-school',
            'SMP Negeri 22 Banjarmasin'
        );
        $ownerAyu->update(['mata_pelajaran' => 'Ilmu Pengetahuan Alam']);
        $ownerDewi->update(['mata_pelajaran' => 'IPA']);
        $chapterSix = $this->createChapter($ownerAyu, 6, true);
        $chapterFive = $this->createChapter($ownerDewi, 5, true);
        $draftChapter = $this->createChapter($ownerAyu, 7, false);

        $response = $this->actingAs($viewer)
            ->getJson('/guru/chapters')
            ->assertOk()
            ->assertJsonCount(3, 'chapters')
            ->assertJsonPath('chapters.0.id', $chapterFive->id)
            ->assertJsonPath('chapters.1.id', $chapterSix->id)
            ->assertJsonPath('chapters.2.id', $draftChapter->id)
            ->assertJsonPath('chapters.2.is_published', false)
            ->assertJsonPath('chapters.0.can_manage', true)
            ->assertJsonPath('chapters.0.owner_name', $ownerDewi->name)
            ->assertJsonMissingPath('build_marker')
            ->assertJsonMissingPath('chapter_diagnostics')
            ->assertHeader('X-SALUANG-AUTH-USER-ID', (string) $viewer->id)
            ->assertHeader(
                'X-SALUANG-CHAPTERS-ROUTE-BUILD',
                'saluang-guru-chapters-route-20261124-c'
            )
            ->assertHeader(
                'X-SALUANG-CHAPTERS-ROUTE-ACTION',
                'App\\Http\\Controllers\\Guru\\MaterialChapterIndexController@index'
            );

        $this->assertSame(
            [$chapterFive->id, $chapterSix->id, $draftChapter->id],
            collect($response->json('chapters'))->pluck('id')->all()
        );

        $this->actingAs($otherSchoolTeacher)
            ->getJson('/guru/chapters')
            ->assertOk()
            ->assertJsonCount(0, 'chapters')
            ->assertHeader('X-SALUANG-AUTH-USER-ID', (string) $otherSchoolTeacher->id);

        $student = User::create([
            'name' => 'Siswa Bukan Guru',
            'username' => 'material-index-non-guru',
            'password' => 'secret123',
            'role' => 'siswa',
            'sekolah' => 'SMP Negeri 21 Banjarmasin',
        ]);
        $this->actingAs($student)
            ->getJson('/guru/chapters')
            ->assertForbidden()
            ->assertHeaderMissing('X-SALUANG-AUTH-USER-ID');
    }

    public function test_school_and_ipa_variants_are_normalized_for_any_school(): void
    {
        $owner = $this->createTeacher(
            'material-generic-school-owner',
            'SMP Negeri 4 Banjarbaru'
        );
        $viewer = $this->createTeacher(
            'material-generic-school-viewer',
            'S.M.P.N. 4, Banjarbaru'
        );
        $newTeacher = $this->createTeacher(
            'material-generic-school-new-teacher',
            'Sekolah Menengah Pertama Negeri 4 Banjarbaru'
        );
        $differentSchool = $this->createTeacher(
            'material-generic-school-outsider',
            'SMPN 5 Banjarbaru'
        );
        $owner->update(['mata_pelajaran' => 'Ilmu Pengetahuan Alam']);
        $viewer->update(['mata_pelajaran' => 'I.P.A.']);
        $newTeacher->update(['mata_pelajaran' => 'I P A']);

        $chapter = $this->createChapter($owner, 1, true);
        $schoolAccess = app(SchoolAccessService::class);
        $this->assertTrue($schoolAccess->sameSchool($owner, $viewer));
        $this->assertTrue($schoolAccess->sameSchool($owner, $newTeacher));
        $this->assertFalse($schoolAccess->sameSchool($owner, $differentSchool));

        foreach ([$viewer, $newTeacher] as $teacher) {
            $this->actingAs($teacher)
                ->getJson('/guru/chapters')
                ->assertOk()
                ->assertJsonCount(1, 'chapters')
                ->assertJsonPath('chapters.0.id', $chapter->id)
                ->assertJsonPath('chapters.0.can_manage', true)
                ->assertJsonPath('chapters.0.is_owner', false);
        }

        $this->actingAs($differentSchool)
            ->getJson('/guru/chapters')
            ->assertOk()
            ->assertJsonCount(0, 'chapters');
    }

    private function createTeacher(string $username, string $school): User
    {
        return User::create([
            'name' => $username,
            'username' => $username,
            'nip_nipk' => strtoupper($username),
            'password' => 'secret123',
            'role' => 'guru',
            'sekolah' => $school,
            'mata_pelajaran' => 'IPA',
            'is_approved' => true,
        ]);
    }

    private function createChapter(
        User $teacher,
        int $number,
        bool $published
    ): Chapter {
        return Chapter::create([
            'user_id' => $teacher->id,
            'nomor_bab' => $number,
            'judul' => 'Bab ' . $number,
            'deskripsi' => 'Deskripsi Bab ' . $number,
            'is_published' => $published,
        ]);
    }
}
