<?php

namespace Tests\Feature;

use App\Models\Chapter;
use App\Models\EvaluationQuestion;
use App\Models\User;
use App\Services\EvaluationBankSelectionService;
use App\Services\EvaluationResultService;
use App\Services\ParentDashboardService;
use App\Services\SchoolAccessService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SingleEvaluationTest extends TestCase
{
    use RefreshDatabase;

    public function test_student_evaluation_screen_has_one_start_action_without_teacher_list(): void
    {
        $student = $this->createUser('siswa', 'single-eval-screen-student');

        $response = $this->actingAs($student)
            ->get('/dashboard')
            ->assertOk()
            ->assertSee('Mulai Evaluasi')
            ->assertSee('15 Soal')
            ->assertSee('45 Menit')
            ->assertDontSee('Evaluasi yang tersedia')
            ->assertDontSee('Pilih Evaluasi Guru yang tersedia untukmu.')
            ->assertDontSee('Riwayat Evaluasi Sebelumnya')
            ->assertDontSee('sd-eval-teacher-options');
        $response->assertSee('id="sd-eval-quiz-next"', false)
            ->assertDontSee('id="sd-eval-quiz-finish"', false);
        $response->assertSee('data-eval-open="quiz" disabled', false);
        $this->assertSame(
            1,
            substr_count($response->getContent(), 'data-eval-open="quiz"')
        );
        $this->assertSame(
            1,
            substr_count($response->getContent(), 'Kembali ke Evaluasi')
        );
    }

    public function test_teacher_evaluation_editor_has_no_question_type_dropdown(): void
    {
        $teacher = $this->createUser('guru', 'single-eval-editor-teacher');

        $this->actingAs($teacher)
            ->get('/dashboard')
            ->assertOk()
            ->assertDontSee('<select id="geQuestionType"', false)
            ->assertSee('<input type="hidden" id="geQuestionType"', false);
    }

    public function test_soft_deleted_student_cannot_access_evaluation_endpoints(): void
    {
        $teacher = $this->createUser('guru', 'soft-delete-eval-teacher');
        $student = $this->createUser('siswa', 'soft-delete-eval-student');
        foreach (range(1, 15) as $number) {
            $this->actingAs($teacher)
                ->postJson('/guru/evaluations/questions', $this->question($number))
                ->assertCreated();
        }

        $student->delete();
        $this->actingAs($student)
            ->getJson('/siswa/evaluations/teachers')
            ->assertForbidden();
        $this->postJson("/siswa/evaluations/teachers/{$teacher->id}/start")
            ->assertForbidden();
        $this->assertDatabaseCount('evaluation_attempts', 0);
    }

    public function test_all_fifteen_questions_are_mcq_and_attempts_autosave_retry_and_lock_at_kkm(): void
    {
        $teacher = $this->createUser('guru', 'single-eval-teacher');
        $student = $this->createUser('siswa', 'single-eval-student');

        foreach (range(1, 15) as $number) {
            $this->actingAs($teacher)
                ->postJson('/guru/evaluations/questions', $this->question($number))
                ->assertCreated()
                ->assertJsonPath('question.tipe_soal', 'pilihan_ganda');
        }

        $this->actingAs($teacher)
            ->getJson('/guru/evaluations/questions')
            ->assertOk()
            ->assertJsonCount(15, 'questions');

        $this->postJson('/guru/evaluations/questions', $this->question(16))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['nomor_soal']);
        $this->assertSame(
            15,
            DB::table('evaluation_questions')->where('user_id', $teacher->id)->count()
        );

        $invalidType = $this->question(1);
        $invalidType['tipe_soal'] = 'drag_drop';
        $this->postJson('/guru/evaluations/questions', $invalidType)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['tipe_soal']);

        $initialQuestion = DB::table('evaluation_questions')
            ->where('user_id', $teacher->id)
            ->where('nomor_soal', 1)
            ->first();

        $this->completeLearningFixture($teacher, $student);
        $this->actingAs($student)
            ->getJson('/siswa/evaluations/teachers')
            ->assertOk()
            ->assertJsonPath('default_teacher_id', $teacher->id)
            ->assertJsonPath('ready', true);

        $this->actingAs($student)
            ->getJson("/siswa/evaluations/teachers/{$teacher->id}/state")
            ->assertOk()
            ->assertJsonPath('ready', true)
            ->assertJsonPath('kkm', 70);

        $this->travelTo(now());
        $startTime = now();
        $started = $this->postJson("/siswa/evaluations/teachers/{$teacher->id}/start")
            ->assertOk()
            ->assertJsonCount(15, 'questions');
        $this->assertSame(
            15,
            collect($started->json('questions'))
                ->where('tipe_soal', 'pilihan_ganda')
                ->count()
        );
        $attemptId = (int) $started->json('attempt_id');
        $this->assertSame(
            $startTime->copy()->addMinutes(45)->timestamp,
            Carbon::parse($started->json('ends_at'))->timestamp
        );

        $updatedQuestion = $this->question(1);
        $updatedQuestion['pertanyaan'] = 'Perubahan setelah attempt dimulai';
        $this->actingAs($teacher)
            ->putJson("/guru/evaluations/questions/{$initialQuestion->id}", $updatedQuestion)
            ->assertOk();

        $answers = array_fill_keys(array_map('strval', range(1, 15)), 'B');
        foreach (range(1, 10) as $number) {
            $answers[(string) $number] = 'A';
        }
        $this->actingAs($student)
            ->putJson("/siswa/evaluations/teachers/{$teacher->id}/answers", [
                'attempt_id' => $attemptId,
                'answers' => $answers,
            ])
            ->assertOk();

        $this->putJson("/siswa/evaluations/teachers/{$teacher->id}/answers", [
            'attempt_id' => $attemptId + 1,
            'answers' => array_fill_keys(array_map('strval', range(1, 15)), 'B'),
        ])->assertStatus(409);
        $otherStudent = $this->createUser('siswa', 'single-eval-other-student');
        $this->actingAs($otherStudent)
            ->putJson("/siswa/evaluations/teachers/{$teacher->id}/answers", [
                'attempt_id' => $attemptId,
                'answers' => $answers,
            ])->assertStatus(409);
        $this->actingAs($student);

        $this->getJson("/siswa/evaluations/teachers/{$teacher->id}/state")
            ->assertOk()
            ->assertJsonPath('status', 'active')
            ->assertJsonPath('attempt.id', $attemptId)
            ->assertJsonPath('attempt.answers.1', 'A')
            ->assertJsonPath('questions.0.pertanyaan', 'Pertanyaan 1');

        $this->postJson("/siswa/evaluations/teachers/{$teacher->id}/finish", [
            'attempt_id' => $attemptId,
        ])
            ->assertOk()
            ->assertJsonPath('correct_count', 10)
            ->assertJsonPath('score', 67);
        $this->assertDatabaseCount('evaluation_attempts', 1);
        $this->assertDatabaseHas('evaluation_attempts', [
            'id' => $attemptId,
            'score' => 67,
        ]);
        $this->putJson("/siswa/evaluations/teachers/{$teacher->id}/answers", [
            'attempt_id' => $attemptId,
            'answers' => $answers,
        ])->assertStatus(409);

        $retryStarted = $this->postJson("/siswa/evaluations/teachers/{$teacher->id}/start")
            ->assertOk();
        $retryId = (int) $retryStarted->json('attempt_id');
        $retryAnswers = array_fill_keys(array_map('strval', range(1, 15)), 'B');
        foreach (range(1, 11) as $number) {
            $retryAnswers[(string) $number] = 'A';
        }
        $this->putJson("/siswa/evaluations/teachers/{$teacher->id}/answers", [
            'attempt_id' => $retryId,
            'answers' => $retryAnswers,
        ])
            ->assertOk();
        $this->postJson("/siswa/evaluations/teachers/{$teacher->id}/finish", [
            'attempt_id' => $retryId,
        ])
            ->assertOk()
            ->assertJsonPath('correct_count', 11)
            ->assertJsonPath('score', 73);

        $this->assertDatabaseCount('evaluation_attempts', 2);
        $this->assertDatabaseHas('evaluation_attempts', ['id' => $retryId, 'score' => 73]);
        $this->getJson("/siswa/evaluations/teachers/{$teacher->id}/state")
            ->assertOk()
            ->assertJsonPath('passed', true)
            ->assertJsonPath('can_retry', false);
        $this->postJson("/siswa/evaluations/teachers/{$teacher->id}/start")->assertStatus(409);
    }

    public function test_attempt_with_forty_four_minutes_left_saves_and_only_expires_after_its_utc_deadline(): void
    {
        $teacher = $this->createUser('guru', 'utc-evaluation-teacher');
        $student = $this->createUser('siswa', 'utc-evaluation-student');
        foreach (range(1, 15) as $number) {
            $this->actingAs($teacher)
                ->postJson('/guru/evaluations/questions', $this->question($number))
                ->assertCreated();
        }

        $this->completeLearningFixture($teacher, $student);
        $this->travelTo(Carbon::parse('2026-11-20T01:00:00Z'));
        $started = $this->actingAs($student)
            ->postJson("/siswa/evaluations/teachers/{$teacher->id}/start")
            ->assertOk();
        $attemptId = (int) $started->json('attempt_id');
        $this->assertSame('+00:00', config('database.connections.mysql.timezone'));
        $this->assertSame(
            now('UTC')->copy()->addMinutes(45)->timestamp,
            Carbon::parse($started->json('ends_at'))->timestamp
        );
        $this->assertSame(
            now('UTC')->timestamp,
            Carbon::parse($started->json('server_now'))->timestamp
        );

        DB::table('evaluation_attempts')->where('id', $attemptId)->update([
            'ends_at' => now('UTC')->addMinutes(44),
        ]);
        $answers = ['1' => 'A'];
        $this->putJson("/siswa/evaluations/teachers/{$teacher->id}/answers", [
            'attempt_id' => $attemptId,
            'answers' => $answers,
        ])->assertOk();
        $this->getJson("/siswa/evaluations/teachers/{$teacher->id}/state")
            ->assertOk()
            ->assertJsonPath('status', 'active')
            ->assertJsonPath('attempt.id', $attemptId)
            ->assertJsonPath('attempt.answers.1', 'A');

        $this->travel(45)->minutes();
        $this->putJson("/siswa/evaluations/teachers/{$teacher->id}/answers", [
            'attempt_id' => $attemptId,
            'answers' => ['1' => 'B'],
        ])->assertStatus(409)
            ->assertJsonPath('message', 'Waktu evaluasi habis. Jawaban terakhir sebelum batas waktu sudah dinilai.');

        $this->assertDatabaseHas('evaluation_attempts', [
            'id' => $attemptId,
            'submitted_at' => now('UTC')->toDateTimeString(),
        ]);
        $savedAnswers = json_decode(
            DB::table('evaluation_attempts')->where('id', $attemptId)->value('answers'),
            true
        );
        $this->assertSame('A', $savedAnswers['1']);
    }

    public function test_published_evaluation_with_formative_activity_types_is_not_startable(): void
    {
        $teacher = $this->createUser('guru', 'mixed-eval-teacher');
        $student = $this->createUser('siswa', 'mixed-eval-student');

        foreach (range(1, 15) as $number) {
            $this->actingAs($teacher)
                ->postJson('/guru/evaluations/questions', $this->question($number))
                ->assertCreated();
        }
        DB::table('evaluation_questions')
            ->where('user_id', $teacher->id)
            ->whereBetween('nomor_soal', [6, 10])
            ->update(['tipe_soal' => 'drag_drop']);
        DB::table('evaluation_questions')
            ->where('user_id', $teacher->id)
            ->whereBetween('nomor_soal', [11, 15])
            ->update(['tipe_soal' => 'menghubungkan']);

        $this->actingAs($student)
            ->getJson('/siswa/evaluations/teachers')
            ->assertOk()
            ->assertJsonPath('default_teacher_id', null)
            ->assertJsonPath('ready', false)
            ->assertJsonPath(
                'message',
                'Belum ada bank Evaluasi Akhir valid. Bank harus memiliki tepat 15 soal pilihan ganda A–D lengkap dan terpublikasi.'
            );
        $this->getJson("/siswa/evaluations/teachers/{$teacher->id}/state")
            ->assertNotFound();
        $this->postJson("/siswa/evaluations/teachers/{$teacher->id}/start")
            ->assertNotFound();

        $this->assertDatabaseCount('evaluation_attempts', 0);
    }

    public function test_unpublished_or_incomplete_banks_are_not_selectable(): void
    {
        $teacher = $this->createUser('guru', 'incomplete-eval-teacher');
        $manager = $this->createUser('guru', 'incomplete-eval-manager');
        $student = $this->createUser('siswa', 'incomplete-eval-student');
        config(['app.evaluation_manager_teacher_id' => $manager->id]);

        $this->actingAs($student)
            ->getJson('/siswa/evaluations/teachers')
            ->assertOk()
            ->assertJsonPath('default_teacher_id', null)
            ->assertJsonPath('ready', false)
            ->assertJsonPath(
                'message',
                'Belum ada soal Evaluasi Akhir yang diterbitkan Guru di sekolah ini.'
            );

        foreach (range(1, 15) as $number) {
            $question = $this->question($number);
            $question['is_published'] = $number < 15;
            $this->actingAs($teacher)
                ->postJson('/guru/evaluations/questions', $question)
                ->assertCreated();
        }

        $this->actingAs($student)
            ->getJson('/siswa/evaluations/teachers')
            ->assertOk()
            ->assertJsonPath('default_teacher_id', null)
            ->assertJsonPath('ready', false)
            ->assertJsonPath(
                'message',
                'Belum ada bank Evaluasi Akhir valid. Bank harus memiliki tepat 15 soal pilihan ganda A–D lengkap dan terpublikasi.'
            );
        $this->actingAs($teacher)
            ->getJson('/guru/evaluations/questions')
            ->assertOk()
            ->assertJsonPath('can_manage', true)
            ->assertJsonCount(15, 'questions');
        $this->actingAs($manager)
            ->putJson('/guru/evaluations/active-bank', [
                'teacher_id' => $teacher->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('teacher_id');
        $this->assertDatabaseCount('school_evaluation_settings', 0);
        $this->actingAs($student)
            ->postJson("/siswa/evaluations/teachers/{$teacher->id}/start")
            ->assertNotFound();
        $this->assertDatabaseCount('evaluation_attempts', 0);
    }

    public function test_designated_teacher_can_create_and_repair_bank_independently_of_student_readiness(): void
    {
        $teacher = $this->createUser('guru', 'evaluation-bank-owner');
        $student = $this->createUser('siswa', 'evaluation-bank-student');
        config(['app.evaluation_manager_teacher_id' => $teacher->id]);

        $this->actingAs($teacher)
            ->getJson('/guru/evaluations/questions')
            ->assertOk()
            ->assertJsonPath('can_manage', true)
            ->assertJsonCount(0, 'questions');

        foreach (range(1, 15) as $number) {
            $this->postJson('/guru/evaluations/questions', $this->question($number))
                ->assertCreated();
        }

        $question = EvaluationQuestion::query()
            ->where('user_id', $teacher->id)
            ->where('nomor_soal', 1)
            ->firstOrFail();

        $this->actingAs($teacher)
            ->getJson('/guru/evaluations/questions')
            ->assertOk()
            ->assertJsonPath('can_manage', true)
            ->assertJsonCount(15, 'questions');
        $this->completeLearningFixture($teacher, $student);
        $this->actingAs($student)
            ->getJson('/siswa/evaluations/teachers')
            ->assertOk()
            ->assertJsonPath('default_teacher_id', $teacher->id)
            ->assertJsonPath('ready', true);

        $unpublished = $this->question(1);
        $unpublished['is_published'] = false;
        $this->actingAs($teacher)
            ->putJson("/guru/evaluations/questions/{$question->id}", $unpublished)
            ->assertOk();
        $this->getJson('/guru/evaluations/questions')
            ->assertOk()
            ->assertJsonPath('can_manage', true)
            ->assertJsonCount(15, 'questions');
        $this->actingAs($student)
            ->getJson('/siswa/evaluations/teachers')
            ->assertOk()
            ->assertJsonPath('default_teacher_id', null)
            ->assertJsonPath('ready', false);

        $this->actingAs($teacher)
            ->putJson("/guru/evaluations/questions/{$question->id}", $this->question(1))
            ->assertOk();
    }

    public function test_same_school_teacher_can_manage_active_bank_and_keep_creator_attribution(): void
    {
        $bankOwner = $this->createUser('guru', 'shared-eval-bank-owner');
        $collaborator = $this->createUser('guru', 'shared-eval-collaborator');
        $student = $this->createUser('siswa', 'shared-eval-student');
        config(['app.evaluation_default_teacher_id' => $bankOwner->id]);

        $this->actingAs($collaborator)
            ->getJson('/guru/evaluations/questions')
            ->assertOk()
            ->assertJsonPath('bank_teacher_id', $bankOwner->id)
            ->assertJsonPath('can_manage', true)
            ->assertJsonCount(0, 'questions');

        $created = $this->postJson(
            '/guru/evaluations/questions',
            $this->question(1)
        )
            ->assertCreated()
            ->assertJsonPath('question.user_id', $bankOwner->id)
            ->assertJsonPath('question.created_by', $collaborator->id);
        $questionId = (int) $created->json('question.id');

        $this->actingAs($bankOwner)
            ->getJson('/guru/evaluations/questions')
            ->assertOk()
            ->assertJsonPath('bank_teacher_id', $bankOwner->id)
            ->assertJsonPath('can_manage', true)
            ->assertJsonPath('questions.0.created_by', $collaborator->id);

        $updated = $this->question(1);
        $updated['pertanyaan'] = 'Diperbarui oleh pemilik bank';
        $this->actingAs($bankOwner)
            ->putJson("/guru/evaluations/questions/{$questionId}", $updated)
            ->assertOk()
            ->assertJsonPath('question.user_id', $bankOwner->id)
            ->assertJsonPath('question.created_by', $collaborator->id);

        $this->actingAs($collaborator)
            ->getJson('/guru/evaluations/questions')
            ->assertOk()
            ->assertJsonPath('questions.0.pertanyaan', 'Diperbarui oleh pemilik bank');
        $this->actingAs($student)
            ->getJson('/siswa/evaluations/teachers')
            ->assertOk()
            ->assertJsonPath('default_teacher_id', null)
            ->assertJsonPath('ready', false);
    }

    public function test_pending_non_ipa_and_other_school_teachers_cannot_manage_evaluations(): void
    {
        $owner = $this->createUser('guru', 'approved-eval-bank-owner');
        $pending = $this->createUser('guru', 'pending-eval-teacher');
        $nonIpa = $this->createUser('guru', 'non-ipa-eval-teacher');
        $otherSchool = $this->createUser('guru', 'other-school-eval-teacher');
        $pending->update(['is_approved' => false]);
        $nonIpa->update(['mata_pelajaran' => 'Matematika']);
        $otherSchool->update(['sekolah' => 'Sekolah Berbeda']);
        $this->assertFalse((bool) $pending->fresh()->is_approved);
        $this->assertFalse(
            app(SchoolAccessService::class)
                ->isAuthorizedIpaTeacher($pending->fresh())
        );
        config(['app.evaluation_default_teacher_id' => $owner->id]);

        $this->actingAs($owner)
            ->postJson('/guru/evaluations/questions', $this->question(1))
            ->assertCreated();

        foreach ([$pending, $nonIpa] as $unauthorizedTeacher) {
            $this->actingAs($unauthorizedTeacher)
                ->getJson('/guru/evaluations/questions')
                ->assertForbidden();
            $this->postJson('/guru/evaluations/questions', $this->question(2))
                ->assertForbidden();
        }
        $this->actingAs($otherSchool)
            ->getJson('/guru/evaluations/questions')
            ->assertOk()
            ->assertJsonPath('bank_teacher_id', null)
            ->assertJsonPath('can_manage', false)
            ->assertJsonCount(0, 'questions');
        $this->postJson('/guru/evaluations/questions', $this->question(2))
            ->assertStatus(409);

        $this->assertDatabaseCount('evaluation_questions', 1);
        $this->assertDatabaseHas('evaluation_questions', [
            'user_id' => $owner->id,
            'created_by' => $owner->id,
        ]);
    }

    public function test_owners_can_manage_their_banks_when_multiple_ready_banks_are_unresolved(): void
    {
        $firstTeacher = $this->createUser('guru', 'ambiguous-bank-owner-one');
        $secondTeacher = $this->createUser('guru', 'ambiguous-bank-owner-two');

        foreach ([$firstTeacher, $secondTeacher] as $teacher) {
            $this->seedEvaluationBank($teacher, 15);
        }

        config(['app.evaluation_default_teacher_id' => null]);
        foreach ([$firstTeacher, $secondTeacher] as $teacher) {
            $this->actingAs($teacher)
                ->getJson('/guru/evaluations/questions')
                ->assertOk()
                ->assertJsonPath('can_manage', true)
                ->assertJsonCount(15, 'questions');
        }
    }

    public function test_teacher_can_explicitly_convert_legacy_questions_before_student_attempt(): void
    {
        $teacher = $this->createUser('guru', 'convert-eval-teacher');
        $otherTeacher = $this->createUser('guru', 'convert-eval-other-teacher');
        $otherTeacher->update(['sekolah' => 'Sekolah Lain']);
        $unassignedStudent = $this->createUser('siswa', 'convert-eval-unassigned-student');

        foreach (range(1, 15) as $number) {
            $question = $this->question($number);
            $question['is_published'] = false;
            $this->actingAs($teacher)
                ->postJson('/guru/evaluations/questions', $question)
                ->assertCreated();
        }

        DB::table('evaluation_questions')
            ->where('user_id', $teacher->id)
            ->whereBetween('nomor_soal', [6, 10])
            ->update([
                'tipe_soal' => 'drag_drop',
                'konten_soal' => json_encode([
                    'items' => [['id' => 'item-1', 'label' => 'Gambar lama']],
                    'targets' => [['id' => 'target-1', 'label' => 'Kategori lama']],
                ]),
                'kunci_jawaban' => json_encode(['pairs' => ['item-1' => 'target-1']]),
            ]);
        DB::table('evaluation_questions')
            ->where('user_id', $teacher->id)
            ->whereBetween('nomor_soal', [11, 15])
            ->update([
                'tipe_soal' => 'menghubungkan',
                'konten_soal' => json_encode([
                    'items' => [['id' => 'item-2', 'label' => 'Pasangan lama']],
                    'targets' => [['id' => 'target-2', 'label' => 'Tujuan lama']],
                ]),
                'kunci_jawaban' => json_encode(['pairs' => ['item-2' => 'target-2']]),
            ]);

        $legacy = DB::table('evaluation_questions')
            ->where('user_id', $teacher->id)
            ->where('nomor_soal', 6)
            ->first();
        $this->assertSame('drag_drop', $legacy->tipe_soal);
        $this->assertSame(
            'Gambar lama',
            json_decode($legacy->konten_soal, true)['items'][0]['label']
        );

        $this->actingAs($otherTeacher)
            ->putJson("/guru/evaluations/questions/{$legacy->id}", $this->question(6))
            ->assertNotFound();
        $this->assertDatabaseHas('evaluation_questions', [
            'id' => $legacy->id,
            'user_id' => $teacher->id,
            'tipe_soal' => 'drag_drop',
            'is_published' => false,
        ]);
        $incompleteConversion = $this->question(6);
        unset($incompleteConversion['konten_soal']);
        $this->actingAs($teacher)
            ->putJson("/guru/evaluations/questions/{$legacy->id}", $incompleteConversion)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('konten_soal');
        $this->assertDatabaseHas('evaluation_questions', [
            'id' => $legacy->id,
            'user_id' => $teacher->id,
            'tipe_soal' => 'drag_drop',
            'is_published' => false,
        ]);

        foreach (range(1, 15) as $number) {
            $payload = $this->question($number);
            $payload['pertanyaan'] = "Soal pilihan ganda hasil konversi {$number}";
            $this->actingAs($teacher)
                ->putJson('/guru/evaluations/questions/'
                    . DB::table('evaluation_questions')
                    ->where('user_id', $teacher->id)
                    ->where('nomor_soal', $number)
                    ->value('id'), $payload)
                ->assertOk()
                ->assertJsonPath('question.tipe_soal', 'pilihan_ganda')
                ->assertJsonPath('question.is_published', true);
        }

        $this->assertSame(
            15,
            DB::table('evaluation_questions')
                ->where('user_id', $teacher->id)
                ->where('tipe_soal', 'pilihan_ganda')
                ->where('is_published', true)
                ->count()
        );
        $archive = DB::table('evaluation_question_archives')
            ->where('question_id', $legacy->id)
            ->first();
        $this->assertNotNull($archive);
        $archivedQuestion = json_decode($archive->question_snapshot, true);
        $this->assertSame('drag_drop', $archivedQuestion['tipe_soal']);
        $this->assertSame(
            'Gambar lama',
            json_decode($archivedQuestion['konten_soal'], true)['items'][0]['label']
        );
        $this->completeLearningFixture($teacher, $unassignedStudent);
        $this->actingAs($unassignedStudent)
            ->getJson('/siswa/evaluations/teachers')
            ->assertOk()
            ->assertJsonPath('default_teacher_id', $teacher->id)
            ->assertJsonPath('ready', true);

        $path = "/siswa/evaluations/teachers/{$teacher->id}";
        $started = $this->postJson("{$path}/start")
            ->assertOk()
            ->assertJsonCount(15, 'questions');
        $attemptId = (int) $started->json('attempt_id');
        $this->putJson("{$path}/answers", [
            'answers' => array_fill_keys(array_map('strval', range(1, 15)), 'A'),
        ])->assertOk();
        $this->postJson("{$path}/finish")
            ->assertOk()
            ->assertJsonPath('score', 100);
        $this->assertDatabaseHas('evaluation_attempts', [
            'id' => $attemptId,
            'user_id' => $unassignedStudent->id,
            'teacher_id' => $teacher->id,
            'score' => 100,
        ]);
    }

    public function test_teacherless_historical_attempt_is_preserved_without_automatic_attribution(): void
    {
        $teacher = $this->createUser('guru', 'historical-eval-teacher');
        $student = $this->createUser('siswa', 'historical-eval-student');
        $this->assignTeacher($teacher, $student);
        $chapter = Chapter::create([
            'user_id' => $teacher->id,
            'nomor_bab' => 6,
            'judul' => 'Bab VI',
            'is_published' => true,
        ]);
        $now = now();
        $bankId = DB::table('evaluation_banks')->insertGetId([
            'chapter_id' => $chapter->id,
            'teacher_id' => $teacher->id,
            'class_name' => 'VII A',
            'title' => 'Arsip Evaluasi',
            'is_published' => false,
            'active_slot' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $snapshot = $this->legacySnapshot($teacher);
        $attemptId = DB::table('evaluation_attempts')->insertGetId([
            'user_id' => $student->id,
            'chapter_id' => $chapter->id,
            'evaluation_bank_id' => $bankId,
            'question_snapshot' => json_encode($snapshot),
            'answers' => json_encode(new \stdClass),
            'ends_at' => $now->copy()->addMinutes(30),
            'submitted_at' => null,
            'score' => null,
            'correct_count' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->actingAs($student)
            ->getJson("/siswa/evaluations/teachers/{$teacher->id}/state")
            ->assertNotFound();

        $this->assertDatabaseHas('evaluation_attempts', [
            'id' => $attemptId,
            'evaluation_bank_id' => $bankId,
            'teacher_id' => null,
            'submitted_at' => null,
            'score' => null,
        ]);
        $savedSnapshot = json_decode(
            DB::table('evaluation_attempts')->where('id', $attemptId)->value('question_snapshot'),
            true
        );
        $this->assertSame($snapshot, $savedSnapshot);
    }

    public function test_shared_default_evaluation_is_selected_explicitly_and_other_banks_are_not_mixed(): void
    {
        $firstTeacher = $this->createUser('guru', 'multi-eval-teacher-one');
        $secondTeacher = $this->createUser('guru', 'multi-eval-teacher-two');
        $unassignedTeacher = $this->createUser('guru', 'multi-eval-teacher-three');
        $manager = $this->createUser('guru', 'multi-eval-manager');
        $otherSchoolTeacher = $this->createUser('guru', 'multi-eval-other-school');
        $otherSchoolTeacher->update(['sekolah' => 'Sekolah Berbeda']);
        $student = $this->createUser('siswa', 'multi-eval-student');
        $parent = $this->createUser('orang_tua', 'multi-eval-parent');
        $this->assignTeacher($firstTeacher, $student);
        $this->assignTeacher($secondTeacher, $student);
        $this->linkParent($student, $parent);
        config(['app.evaluation_manager_teacher_id' => $manager->id]);

        foreach ([$firstTeacher, $secondTeacher] as $teacher) {
            $this->seedEvaluationBank($teacher, 15, 15, "{$teacher->username} soal ");
        }

        config(['app.evaluation_default_teacher_id' => $firstTeacher->id]);
        $this->completeLearningFixture($firstTeacher, $student);
        $this->actingAs($student)
            ->getJson('/siswa/evaluations/teachers')
            ->assertOk()
            ->assertJsonPath('default_teacher_id', $firstTeacher->id)
            ->assertJsonPath('ready', true);

        config(['app.evaluation_default_teacher_id' => null]);
        $this->actingAs($student)
            ->getJson('/siswa/evaluations/teachers')
            ->assertOk()
            ->assertJsonPath('default_teacher_id', null)
            ->assertJsonPath('ready', false)
            ->assertJsonPath(
                'message',
                'Ada beberapa bank Evaluasi Akhir yang valid. Guru penanggung jawab perlu menetapkan satu bank.'
            );

        $this->actingAs($firstTeacher)
            ->putJson('/guru/evaluations/active-bank', [
                'teacher_id' => $secondTeacher->id,
            ])
            ->assertForbidden();

        $this->actingAs($manager)
            ->getJson('/guru/evaluations/banks')
            ->assertOk()
            ->assertJsonPath('can_manage', true)
            ->assertJsonCount(2, 'banks');

        $this->actingAs($manager)
            ->putJson('/guru/evaluations/active-bank', [
                'teacher_id' => $secondTeacher->id,
            ])
            ->assertOk()
            ->assertJsonPath('active_teacher_id', $secondTeacher->id);
        $this->actingAs($manager)
            ->putJson('/guru/evaluations/active-bank', [
                'teacher_id' => $otherSchoolTeacher->id,
            ])
            ->assertNotFound();
        $this->assertDatabaseHas('school_evaluation_settings', [
            'school_identity' => 'sekolah uji',
            'active_teacher_id' => $secondTeacher->id,
            'updated_by' => $manager->id,
        ]);

        $activeQuestions = $this->actingAs($firstTeacher)
            ->getJson('/guru/evaluations/questions')
            ->assertOk()
            ->assertJsonPath('bank_teacher_id', $secondTeacher->id)
            ->assertJsonPath('can_manage', true)
            ->assertJsonCount(15, 'questions');
        $activeQuestionId = (int) $activeQuestions->json('questions.0.id');
        $activeQuestion = $this->question(1);
        $activeQuestion['pertanyaan'] = 'multi-eval-teacher-two soal 1';
        $this->putJson(
            "/guru/evaluations/questions/{$activeQuestionId}",
            $activeQuestion
        )->assertOk();
        $this->assertDatabaseHas('evaluation_questions', [
            'id' => $activeQuestionId,
            'user_id' => $secondTeacher->id,
            'created_by' => $secondTeacher->id,
        ]);

        config(['app.evaluation_default_teacher_id' => $firstTeacher->id]);
        $this->actingAs($student)
            ->getJson('/siswa/evaluations/teachers')
            ->assertOk()
            ->assertJsonPath('default_teacher_id', $secondTeacher->id)
            ->assertJsonPath('ready', true);

        $firstPath = "/siswa/evaluations/teachers/{$firstTeacher->id}";
        $secondPath = "/siswa/evaluations/teachers/{$secondTeacher->id}";
        $this->getJson("{$firstPath}/state")->assertNotFound();
        $this->getJson("{$secondPath}/state")
            ->assertOk()
            ->assertJsonPath('ready', true)
            ->assertJsonPath('passed', false);

        $secondStart = $this->postJson("{$secondPath}/start")
            ->assertOk()
            ->assertJsonCount(15, 'questions');
        $this->assertStringContainsString(
            'multi-eval-teacher-two',
            $secondStart->json('questions.0.pertanyaan')
        );
        $this->assertDatabaseHas('evaluation_attempts', [
            'id' => $secondStart->json('attempt_id'),
            'user_id' => $student->id,
            'teacher_id' => $secondTeacher->id,
        ]);
        $this->postJson("{$firstPath}/start")->assertNotFound();
        $this->putJson("{$secondPath}/answers", [
            'answers' => array_fill_keys(array_map('strval', range(1, 15)), 'A'),
        ])->assertOk();
        $this->postJson("{$secondPath}/finish")
            ->assertOk()
            ->assertJsonPath('score', 100);

        $this->getJson("{$secondPath}/state")
            ->assertOk()
            ->assertJsonPath('passed', true)
            ->assertJsonPath('attempt.score', 100);
        $this->postJson("{$secondPath}/start")->assertStatus(409);
        $this->assertDatabaseCount('evaluation_attempts', 1);

        $this->actingAs($manager)
            ->putJson('/guru/evaluations/active-bank', [
                'teacher_id' => $firstTeacher->id,
            ])
            ->assertOk();
        $this->actingAs($student)
            ->getJson("{$secondPath}/state")
            ->assertOk()
            ->assertJsonPath('passed', true);
        $this->assertDatabaseHas('evaluation_attempts', [
            'id' => $secondStart->json('attempt_id'),
            'teacher_id' => $secondTeacher->id,
            'score' => 100,
        ]);

        $results = app(EvaluationResultService::class);
        // Authorized teachers share visibility, not bank ownership or attempts.
        foreach ([$firstTeacher, $secondTeacher, $unassignedTeacher, $manager] as $viewer) {
            $sharedResults = $results->completedForTeacher((int) $viewer->id, [$student->id]);
            $this->assertCount(1, $sharedResults);
            $this->assertSame((int) $secondTeacher->id, $sharedResults[0]['teacher_id']);
            $this->assertSame((int) $secondStart->json('attempt_id'), $sharedResults[0]['id']);
            $this->assertSame(100.0, (float) $sharedResults[0]['score']);
        }
        $this->assertSame([], $results->completedForTeacher((int) $otherSchoolTeacher->id, [$student->id]));
        $parentDashboard = app(ParentDashboardService::class)->dashboard($parent);
        $this->assertEqualsCanonicalizing(
            [$firstTeacher->id, $secondTeacher->id, $unassignedTeacher->id, $manager->id],
            array_column($parentDashboard['finalGrades'], 'teacher_id')
        );
        foreach ($parentDashboard['finalGrades'] as $summary) {
            $this->assertSame(100.0, (float) $summary['evaluation_score']);
            $this->assertNull($summary['final_score']);
        }
        $this->assertEqualsCanonicalizing(
            [$secondTeacher->id],
            array_column($parentDashboard['learningResults'], 'teacher_id')
        );
        $this->assertDatabaseCount('evaluation_attempts', 1);
        $this->getJson("/siswa/evaluations/teachers/{$unassignedTeacher->id}/state")
            ->assertNotFound();
    }

    public function test_default_evaluation_selection_uses_one_ready_bank_in_the_students_school(): void
    {
        $student = $this->createUser('siswa', 'school-scoped-eval-student');
        $schoolTeacher = $this->createUser('guru', 'school-scoped-eval-teacher');
        $incompleteSchoolTeacher = $this->createUser('guru', 'school-scoped-eval-incomplete');
        $otherSchoolTeacherA = $this->createUser('guru', 'school-scoped-eval-other-a');
        $otherSchoolTeacherB = $this->createUser('guru', 'school-scoped-eval-other-b');

        $student->update(['sekolah' => 'SMP Negeri 21 Banjarmasin']);
        $schoolTeacher->update(['sekolah' => 'SMPN 21 Banjarmasin']);
        $incompleteSchoolTeacher->update(['sekolah' => 'SMP Negeri 21 Banjarmasin']);
        $otherSchoolTeacherA->update(['sekolah' => 'SMP Negeri 22 Banjarmasin']);
        $otherSchoolTeacherB->update(['sekolah' => 'SMP Negeri 22 Banjarmasin']);

        $this->seedEvaluationBank($schoolTeacher, 15);
        $this->seedEvaluationBank($incompleteSchoolTeacher, 14);
        $this->seedEvaluationBank($otherSchoolTeacherA, 15);
        $this->seedEvaluationBank($otherSchoolTeacherB, 15);

        config(['app.evaluation_default_teacher_id' => null]);
        $this->completeLearningFixture($schoolTeacher, $student);
        $this->actingAs($student)
            ->getJson('/siswa/evaluations/teachers')
            ->assertOk()
            ->assertJsonPath('default_teacher_id', $schoolTeacher->id)
            ->assertJsonPath('ready', true)
            ->assertJsonPath('message', null);

        config(['app.evaluation_default_teacher_id' => $otherSchoolTeacherA->id]);
        $this->actingAs($student)
            ->getJson('/siswa/evaluations/teachers')
            ->assertOk()
            ->assertJsonPath('default_teacher_id', null)
            ->assertJsonPath('ready', false);

        config(['app.evaluation_default_teacher_id' => null]);
        $this->postJson("/siswa/evaluations/teachers/{$schoolTeacher->id}/start")
            ->assertOk()
            ->assertJsonCount(15, 'questions');
        $this->postJson("/siswa/evaluations/teachers/{$otherSchoolTeacherA->id}/start")
            ->assertNotFound();
    }

    public function test_one_ready_bank_is_auto_selected_when_school_settings_table_is_missing(): void
    {
        $teacher = $this->createUser('guru', 'missing-settings-ready-bank');
        $student = $this->createUser('siswa', 'missing-settings-ready-student');

        foreach (range(1, 15) as $number) {
            $this->actingAs($teacher)
                ->postJson('/guru/evaluations/questions', $this->question($number))
                ->assertCreated();
        }

        config(['app.evaluation_default_teacher_id' => null]);
        Schema::shouldReceive('hasTable')
            ->once()
            ->with('school_evaluation_settings')
            ->andReturn(false);

        $selection = app(EvaluationBankSelectionService::class)
            ->resolveActiveTeacher($student);

        $this->assertSame($teacher->id, $selection['teacher_id']);
        $this->assertSame('automatic', $selection['source']);
    }

    public function test_multiple_ready_banks_fail_closed_when_settings_table_is_missing(): void
    {
        $firstTeacher = $this->createUser('guru', 'missing-settings-bank-one');
        $secondTeacher = $this->createUser('guru', 'missing-settings-bank-two');
        $student = $this->createUser('siswa', 'missing-settings-multi-student');

        $this->seedEvaluationBank($firstTeacher, 15);
        $this->seedEvaluationBank($secondTeacher, 15);

        config(['app.evaluation_default_teacher_id' => null]);
        Schema::shouldReceive('hasTable')
            ->twice()
            ->with('school_evaluation_settings')
            ->andReturn(false);

        $selection = app(EvaluationBankSelectionService::class)
            ->resolveActiveTeacher($student);

        $this->assertNull($selection['teacher_id']);
        $this->assertSame('selection_required', $selection['source']);
        $this->assertStringContainsString('Terapkan migrasi', $selection['message']);
    }

    public function test_ambiguous_legacy_attempts_are_preserved_without_teacher_attribution(): void
    {
        $firstTeacher = $this->createUser('guru', 'ambiguous-eval-teacher-one');
        $secondTeacher = $this->createUser('guru', 'ambiguous-eval-teacher-two');
        $student = $this->createUser('siswa', 'ambiguous-eval-student');
        $this->assignTeacher($firstTeacher, $student);
        $this->assignTeacher($secondTeacher, $student);
        foreach (range(1, 15) as $number) {
            $this->actingAs($firstTeacher)
                ->postJson('/guru/evaluations/questions', $this->question($number))
                ->assertCreated();
        }

        $snapshot = [];
        foreach (range(1, 15) as $number) {
            $snapshot[] = [
                'id' => $number,
                'user_id' => $number <= 8 ? $firstTeacher->id : $secondTeacher->id,
                'nomor_soal' => $number,
            ];
        }

        $attemptId = DB::table('evaluation_attempts')->insertGetId([
            'user_id' => $student->id,
            'teacher_id' => null,
            'question_snapshot' => json_encode($snapshot),
            'answers' => json_encode([]),
            'ends_at' => now()->subMinute(),
            'submitted_at' => now(),
            'score' => 100,
            'correct_count' => 15,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $unambiguousSnapshotId = DB::table('evaluation_attempts')->insertGetId([
            'user_id' => $student->id,
            'teacher_id' => null,
            'question_snapshot' => json_encode(array_map(
                fn(int $number) => [
                    'user_id' => $firstTeacher->id,
                    'nomor_soal' => $number,
                ],
                range(1, 15)
            )),
            'answers' => json_encode([]),
            'ends_at' => now()->subMinute(),
            'submitted_at' => now(),
            'score' => 100,
            'correct_count' => 15,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $otherStudent = $this->createUser('siswa', 'other-legacy-eval-student');
        DB::table('evaluation_attempts')->insert([
            'user_id' => $otherStudent->id,
            'teacher_id' => null,
            'question_snapshot' => json_encode([]),
            'answers' => json_encode([]),
            'ends_at' => now()->subMinute(),
            'submitted_at' => now(),
            'score' => 80,
            'correct_count' => 12,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->completeLearningFixture($firstTeacher, $student);
        $teacherResponse = $this->actingAs($student)
            ->getJson('/siswa/evaluations/teachers')
            ->assertOk()
            ->assertJsonPath('default_teacher_id', $firstTeacher->id)
            ->assertJsonPath('ready', true);
        $this->assertArrayNotHasKey('previous_attempts', $teacherResponse->json());
        $legacyResults = app(EvaluationResultService::class)
            ->completedForStudent((int) $student->id);
        $this->assertCount(2, $legacyResults);
        $this->assertSame(
            [$firstTeacher->id, null],
            array_column($legacyResults, 'teacher_id')
        );
        $this->assertSame(
            ['verified', 'unverified'],
            array_column($legacyResults, 'attribution_status')
        );
        $this->assertDatabaseHas('evaluation_attempts', [
            'id' => $attemptId,
            'teacher_id' => null,
            'score' => 100,
        ]);
        $this->assertDatabaseHas('evaluation_attempts', [
            'id' => $unambiguousSnapshotId,
            'teacher_id' => null,
            'score' => 100,
        ]);
        $this->actingAs($student);
        $this->postJson("/siswa/evaluations/teachers/{$firstTeacher->id}/start")
            ->assertOk()
            ->assertJsonCount(15, 'questions');
    }

    public function test_deleting_evaluation_question_archives_its_snapshot(): void
    {
        $teacher = $this->createUser('guru', 'evaluation-delete-archive-teacher');
        $collaborator = $this->createUser('guru', 'evaluation-delete-collaborator');
        config(['app.evaluation_default_teacher_id' => $teacher->id]);
        $question = $this->question(1);
        $question['is_published'] = false;

        $created = $this->actingAs($teacher)
            ->postJson('/guru/evaluations/questions', $question)
            ->assertCreated();
        $questionId = (int) $created->json('question.id');

        $this->actingAs($collaborator)
            ->deleteJson("/guru/evaluations/questions/{$questionId}")
            ->assertOk();

        $this->assertDatabaseHas('evaluation_question_archives', [
            'question_id' => $questionId,
            'teacher_id' => $collaborator->id,
        ]);
        $archive = DB::table('evaluation_question_archives')
            ->where('question_id', $questionId)
            ->first();
        $this->assertSame(
            $teacher->id,
            json_decode($archive->question_snapshot, true)['created_by']
        );
        $this->assertDatabaseMissing('evaluation_questions', [
            'id' => $questionId,
        ]);
    }

    private function seedEvaluationBank(
        User $teacher,
        int $count,
        ?int $publishedCount = null,
        string $questionPrefix = ''
    ): void {
        $publishedCount ??= $count;

        foreach (range(1, $count) as $number) {
            $question = $this->question($number);
            $question['pertanyaan'] = $questionPrefix === ''
                ? $question['pertanyaan']
                : $questionPrefix . $number;
            $question['is_published'] = $number <= $publishedCount;

            EvaluationQuestion::create([
                ...$question,
                'user_id' => $teacher->id,
                'created_by' => $teacher->id,
            ]);
        }
    }

    private function question(int $number): array
    {
        return [
            'nomor_soal' => $number,
            'tipe_soal' => 'pilihan_ganda',
            'pertanyaan' => "Pertanyaan {$number}",
            'konten_soal' => [
                'pilihan_a' => 'Pilihan A',
                'pilihan_b' => 'Pilihan B',
                'pilihan_c' => 'Pilihan C',
                'pilihan_d' => 'Pilihan D',
            ],
            'kunci_jawaban' => ['jawaban' => 'A'],
            'pembahasan' => '',
            'is_published' => true,
        ];
    }

    private function legacySnapshot(User $teacher): array
    {
        $snapshot = [];
        foreach (range(1, 15) as $number) {
            if ($number <= 5) {
                $snapshot[] = [
                    'id' => $number,
                    'user_id' => $teacher->id,
                    'nomor_soal' => $number,
                    'tipe_soal' => 'pilihan_ganda',
                    'pertanyaan' => "Soal lama {$number}",
                    'konten_soal' => [
                        'pilihan_a' => 'A',
                        'pilihan_b' => 'B',
                        'pilihan_c' => 'C',
                        'pilihan_d' => 'D',
                    ],
                    'kunci_jawaban' => ['jawaban' => 'A'],
                ];

                continue;
            }

            $snapshot[] = [
                'id' => $number,
                'user_id' => $teacher->id,
                'chapter_id' => 1,
                'nomor_soal' => $number,
                'tipe_soal' => $number <= 10 ? 'drag_drop' : 'menghubungkan',
                'pertanyaan' => "Soal lama {$number}",
                'konten_soal' => [
                    'items' => [['id' => "item-{$number}", 'label' => 'Objek']],
                    'targets' => [['id' => "target-{$number}", 'label' => 'Kategori']],
                ],
                'kunci_jawaban' => [
                    'pairs' => ["item-{$number}" => "target-{$number}"],
                ],
            ];
        }

        return $snapshot;
    }

    // These bank/attempt scenarios require a student who has completed learning.
    // Keep the production prerequisite enabled; use isolated test data only.
    private function completeLearningFixture(User $teacher, User $student): void
    {
        $chapter = Chapter::create([
            'user_id' => $teacher->id,
            'nomor_bab' => 6,
            'judul' => 'Bab VI',
            'is_published' => true,
        ]);
        $subchapter = \App\Models\Subchapter::create([
            'chapter_id' => $chapter->id,
            'nomor_subbab' => 1,
            'judul' => 'Materi uji',
            'konten' => 'Materi uji',
            'is_published' => true,
        ]);
        \App\Models\StudentSubchapterProgress::create([
            'user_id' => $student->id,
            'subchapter_id' => $subchapter->id,
            'status' => 'completed',
            'opened_at' => now()->subMinute(),
            'completed_at' => now(),
        ]);
    }

    private function createUser(string $role, string $username): User
    {
        return User::create([
            'name' => ucfirst($role) . ' SALUANG',
            'username' => $username,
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

    private function assignTeacher(User $teacher, User $student): void
    {
        $student->update(['kelas' => 'VII A']);
        DB::table('teacher_class_assignments')->insert([
            'teacher_id' => $teacher->id,
            'class_name' => 'VII A',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function linkParent(User $student, User $parent): void
    {
        DB::table('student_guardians')->insert([
            'student_id' => $student->id,
            'guardian_id' => $parent->id,
            'relationship' => 'orang_tua',
            'status' => 'approved',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
