<?php

namespace Tests\Feature;

use App\Models\Chapter;
use App\Models\Subchapter;
use App\Models\User;
use App\Services\ParentDashboardService;
use App\Services\StudentGradeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class EvaluationResultsIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_grade_uses_best_quiz_per_published_subchapter_and_waits_for_all_components(): void
    {
        $teacher = $this->createUser('guru', 'guru-final-grade');
        $completeStudent = $this->createUser('siswa', 'siswa-final-grade-complete');
        $incompleteStudent = $this->createUser('siswa', 'siswa-final-grade-incomplete');
        $parent = $this->createUser('orang_tua', 'parent-final-grade');
        $completeStudent->update(['kelas' => 'VII A']);
        $incompleteStudent->update(['kelas' => 'VII A']);

        $chapter = Chapter::create([
            'user_id' => $teacher->id,
            'nomor_bab' => 6,
            'judul' => 'Bab VI Nilai',
            'is_published' => true,
        ]);
        $subchapters = collect([1, 2])->map(fn(int $number) => Subchapter::create([
            'chapter_id' => $chapter->id,
            'nomor_subbab' => $number,
            'judul' => "Subbab {$number}",
            'is_published' => true,
        ]));
        DB::table('teacher_class_assignments')->insert([
            'teacher_id' => $teacher->id,
            'class_name' => 'VII A',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ($subchapters as $subchapter) {
            DB::table('quiz_questions')->insert([
                'subchapter_id' => $subchapter->id,
                'nomor_soal' => 1,
                'activity_type' => 'multiple_choice',
                'activity_payload' => null,
                'pertanyaan' => "Soal {$subchapter->nomor_subbab}",
                'pilihan_a' => 'A',
                'pilihan_b' => 'B',
                'pilihan_c' => 'C',
                'pilihan_d' => 'D',
                'kunci_jawaban' => 'A',
                'pembahasan' => null,
                'is_published' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $recordQuiz = function (User $student, Subchapter $subchapter, float $score, \Carbon\CarbonInterface $completedAt) use ($chapter): void {
            DB::table('student_assessment_results')->insert([
                'user_id' => $student->id,
                'assessment_type' => 'quiz',
                'chapter_id' => $chapter->id,
                'subchapter_id' => $subchapter->id,
                'total_questions' => 10,
                'correct_answers' => (int) round($score / 10),
                'score' => $score,
                'completed_at' => $completedAt,
                'created_at' => $completedAt,
                'updated_at' => $completedAt,
            ]);
        };
        $recordQuiz($completeStudent, $subchapters[0], 100, now()->subDays(2));
        $recordQuiz($completeStudent, $subchapters[0], 60, now()->subDay());
        $recordQuiz($completeStudent, $subchapters[1], 80, now());
        $recordQuiz($incompleteStudent, $subchapters[0], 90, now());
        $evaluationId = $this->createCompletedAttempt(
            $completeStudent,
            $teacher,
            true,
            $chapter->id
        );
        $this->createCompletedAttempt(
            $incompleteStudent,
            $teacher,
            true,
            $chapter->id
        );
        DB::table('evaluation_questions')
            ->where('user_id', $teacher->id)
            ->where('nomor_soal', 1)
            ->update([
                'pertanyaan' => 'Pertanyaan aktif 1',
                'updated_at' => now(),
            ]);
        DB::table('evaluation_attempts')->where('id', $evaluationId)->update([
            'score' => 90,
            'correct_count' => 13,
        ]);
        $this->link($completeStudent, $parent, 'approved');

        $response = $this->actingAs($teacher)
            ->getJson('/guru/student-grades')
            ->assertOk()
            ->assertJsonPath('grading_configured', true);
        $students = collect($response->json('data'))->keyBy('id');

        $detailResults = $this->getJson("/guru/student-grades/{$completeStudent->id}")
            ->assertOk()
            ->json('results');
        $quizRows = collect($detailResults)
            ->where('assessment_type', 'quiz')
            ->values();
        $this->assertCount(2, $quizRows);
        $subchapterTwo = $quizRows->firstWhere('subchapter_id', $subchapters[1]->id);
        $this->assertSame('Bab VI Nilai', $subchapterTwo['chapter_name']);
        $this->assertSame('Subbab 2', $subchapterTwo['subchapter_name']);
        $this->assertSame(10, $subchapterTwo['total_questions']);
        $this->assertSame(8, $subchapterTwo['correct_answers']);
        $this->assertSame(80.0, (float) $subchapterTwo['score']);
        $subchapterOne = $quizRows->firstWhere('subchapter_id', $subchapters[0]->id);
        $this->assertSame(100.0, (float) $subchapterOne['score']);
        $this->assertSame(2, $subchapterOne['attempt_count']);
        $this->assertSame(3, DB::table('student_assessment_results')
            ->where('user_id', $completeStudent->id)
            ->count());

        $complete = $students[$completeStudent->id];
        $this->assertSame(90.0, (float) $complete['quiz_score']);
        $this->assertSame(90.0, (float) $complete['evaluation_score']);
        $this->assertSame(90.0, (float) $complete['final_score']);
        $this->assertSame('tuntas', $complete['completion_status']);
        $this->assertSame(2, $complete['quiz_completed_count']);
        $this->assertSame(2, $complete['quiz_required_count']);
        $this->actingAs($completeStudent)
            ->getJson('/siswa/progress')
            ->assertOk()
            ->assertJsonPath('final_grades.0.final_score', 90)
            ->assertJsonPath('final_grades.0.completion_status', 'tuntas');
        $parentDashboard = app(ParentDashboardService::class)->dashboard($parent);
        $this->assertSame(90.0, (float) $parentDashboard['finalGrades'][0]['final_score']);
        $this->assertSame(90.0, (float) $parentDashboard['stats']['average']);

        $incomplete = $students[$incompleteStudent->id];
        $this->assertNull($incomplete['final_score']);
        $this->assertSame('belum_dinilai', $incomplete['completion_status']);
        $this->assertTrue($incomplete['evaluation_completed']);
        $this->assertSame('Kuis wajib belum lengkap', $incomplete['pending_reason']);

        // A second authorized IPA teacher must see the identical school grade.
        $teacher->update(['mata_pelajaran' => 'IPA', 'is_approved' => true]);
        $colleague = $this->createUser('guru', 'guru-shared-grade-colleague');
        $colleague->update(['mata_pelajaran' => 'Ilmu Pengetahuan Alam', 'is_approved' => true]);
        $this->actingAs($colleague)
            ->getJson("/guru/student-grades/{$completeStudent->id}")
            ->assertOk()
            ->assertJsonPath('student.grading.final_score', 90)
            ->assertJsonPath('student.grading.quiz_required_count', 2)
            ->assertJsonCount(3, 'results');
        $sharedRows = collect($this->getJson('/guru/student-grades')->assertOk()->json('data'))->keyBy('id');
        $this->assertSame($complete['final_score'], $sharedRows[$completeStudent->id]['final_score']);
        $outsider = $this->createUser('guru', 'guru-shared-grade-outsider');
        $outsider->update(['mata_pelajaran' => 'IPA', 'is_approved' => true, 'sekolah' => 'Sekolah Lain']);
        $this->actingAs($outsider)->getJson("/guru/student-grades/{$completeStudent->id}")->assertNotFound();
        $this->assertSame(3, DB::table('student_assessment_results')->where('user_id', $completeStudent->id)->count());
    }

    public function test_legacy_repeated_evaluations_80_7_0_0_return_one_best_row_and_keep_attempts(): void
    {
        $teacher = $this->createUser('guru', 'guru-legacy-best-row');
        $student = $this->createUser('siswa', 'student-legacy-best-row');
        $student->update(['kelas' => 'VII A']);
        DB::table('teacher_class_assignments')->insert([
            'teacher_id' => $teacher->id,
            'class_name' => 'VII A',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $attemptIds = [];
        foreach ([80, 7, 0, 0] as $index => $score) {
            $attemptIds[] = $this->createCompletedAttempt(
                $student,
                $teacher,
                false
            );
            DB::table('evaluation_attempts')
                ->where('id', $attemptIds[$index])
                ->update([
                    'score' => $score,
                    'correct_count' => (int) round($score * 15 / 100),
                    'submitted_at' => now()->subMinutes(4 - $index),
                    'updated_at' => now()->subMinutes(4 - $index),
                ]);
        }

        $results = $this->actingAs($teacher)
            ->getJson("/guru/student-grades/{$student->id}")
            ->assertOk()
            ->json('results');
        $this->assertCount(1, $results);
        $this->assertSame('evaluation', $results[0]['assessment_type']);
        $this->assertSame(80.0, (float) $results[0]['score']);
        $this->assertSame(4, $results[0]['attempt_count']);
        $this->assertSame($attemptIds[0], $results[0]['id']);
        $this->assertDatabaseCount('evaluation_attempts', 4);
        foreach ([80, 7, 0, 0] as $index => $score) {
            $this->assertDatabaseHas('evaluation_attempts', [
                'id' => $attemptIds[$index],
                'score' => $score,
            ]);
        }
    }

    public function test_excel_export_logs_a_redacted_failure_stage_and_rethrows_the_error(): void
    {
        $teacher = $this->createUser('guru', 'guru-excel-diagnostic');
        $grades = \Mockery::mock(StudentGradeService::class);
        $grades->shouldReceive('overview')
            ->once()
            ->andThrow(new \RuntimeException(
                'ZipArchive failed at C:\\private\\report.xlsx token=secret-value'
            ));
        $this->app->instance(StudentGradeService::class, $grades);
        Log::shouldReceive('error')
            ->once()
            ->withArgs(function (string $message, array $context): bool {
                return $message === 'Student grade Excel export failed.'
                    && $context['stage'] === 'load_grade_data'
                    && $context['exception'] === \RuntimeException::class
                    && str_contains($context['message'], '[path]')
                    && str_contains($context['message'], 'token=[redacted]')
                    && !str_contains($context['message'], 'secret-value');
            });

        $this->withoutExceptionHandling();
        $this->expectException(\RuntimeException::class);
        $this->actingAs($teacher)->get('/guru/student-grades/export/excel');
    }

    public function test_repeated_quiz_and_evaluation_use_best_completed_score_without_losing_history(): void
    {
        $teacher = $this->createUser('guru', 'guru-best-attempt-grade');
        $student = $this->createUser('siswa', 'student-best-attempt-grade');
        $parent = $this->createUser('orang_tua', 'parent-best-attempt-grade');
        $student->update(['kelas' => 'VII A']);
        DB::table('teacher_class_assignments')->insert([
            'teacher_id' => $teacher->id,
            'class_name' => 'VII A',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $chapter = Chapter::create([
            'user_id' => $teacher->id,
            'nomor_bab' => 11,
            'judul' => 'Bab Baru untuk Regresi',
            'is_published' => true,
        ]);
        $subchapter = Subchapter::create([
            'chapter_id' => $chapter->id,
            'nomor_subbab' => 2,
            'judul' => 'Subbab Baru',
            'is_published' => true,
        ]);
        DB::table('quiz_questions')->insert([
            'subchapter_id' => $subchapter->id,
            'nomor_soal' => 1,
            'activity_type' => 'multiple_choice',
            'activity_payload' => null,
            'pertanyaan' => 'Soal bab baru',
            'pilihan_a' => 'A',
            'pilihan_b' => 'B',
            'pilihan_c' => 'C',
            'pilihan_d' => 'D',
            'kunci_jawaban' => 'A',
            'pembahasan' => null,
            'is_published' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $quizIds = [];
        foreach ([60, 90, 75] as $index => $score) {
            $completedAt = now()->subDays(4 - $index);
            $quizIds[] = DB::table('student_assessment_results')->insertGetId([
                'user_id' => $student->id,
                'assessment_type' => 'quiz',
                'chapter_id' => $chapter->id,
                'subchapter_id' => $subchapter->id,
                'total_questions' => 20,
                'correct_answers' => (int) ($score * 20 / 100),
                'score' => $score,
                'completed_at' => $completedAt,
                'created_at' => $completedAt,
                'updated_at' => $completedAt,
            ]);
        }

        $evaluationIds = [];
        foreach ([60, 90, 75] as $index => $score) {
            $evaluationIds[] = $this->createCompletedAttempt(
                $student,
                $teacher,
                false,
                $chapter->id
            );
            DB::table('evaluation_attempts')
                ->where('id', $evaluationIds[$index])
                ->update([
                    'score' => $score,
                    'correct_count' => (int) round($score * 15 / 100),
                    'submitted_at' => now()->subDays(3 - $index),
                    'updated_at' => now()->subDays(3 - $index),
                ]);
        }
        $this->link($student, $parent, 'approved');

        $grade = collect($this->actingAs($teacher)
            ->getJson('/guru/student-grades')
            ->assertOk()
            ->json('data'))->firstWhere('id', $student->id);
        $this->assertSame(90.0, (float) $grade['quiz_score']);
        $this->assertSame(90.0, (float) $grade['evaluation_score']);
        $this->assertSame(90.0, (float) $grade['final_score']);
        $this->assertSame(1, $grade['quiz_completed_count']);

        $detail = $this->getJson("/guru/student-grades/{$student->id}")
            ->assertOk()
            ->json('results');
        $quizHistory = collect($detail)->where('assessment_type', 'quiz')->values();
        $evaluationHistory = collect($detail)->where('assessment_type', 'evaluation')->values();
        $this->assertCount(1, $quizHistory);
        $this->assertCount(1, $evaluationHistory);
        $this->assertSame($quizIds[1], $quizHistory[0]['id']);
        $this->assertSame(90.0, (float) $quizHistory[0]['score']);
        $this->assertSame(3, $quizHistory[0]['attempt_count']);
        $this->assertSame(90.0, (float) $evaluationHistory[0]['score']);
        $this->assertSame(3, $evaluationHistory[0]['attempt_count']);
        $this->assertSame(
            $evaluationIds[1],
            $evaluationHistory[0]['id']
        );
        $this->assertDatabaseCount('student_assessment_results', 3);
        $this->assertDatabaseCount('evaluation_attempts', 3);

        $parentResults = app(ParentDashboardService::class)
            ->dashboard($parent)['learningResults'];
        $this->assertCount(1, collect($parentResults)->where('type', 'kuis'));
        $this->assertCount(1, collect($parentResults)->where('type', 'evaluasi'));
        $this->assertSame(
            [90.0, 90.0],
            collect($parentResults)
                ->whereIn('type', ['kuis', 'evaluasi'])
                ->pluck('score')
                ->map(fn($score) => (float) $score)
                ->sort()
                ->values()
                ->all()
        );

        $excel = $this->get('/guru/student-grades/export/excel')->assertOk();
        $workbook = $this->downloadedWorkbook($excel);
        $this->assertSame(
            90.0,
            (float) $workbook->getActiveSheet()->getCell('D4')->getValue()
        );
        $workbook->disconnectWorksheets();

        $tieQuizAt = now()->addSecond();
        $quizIds[] = DB::table('student_assessment_results')->insertGetId([
            'user_id' => $student->id,
            'assessment_type' => 'quiz',
            'chapter_id' => $chapter->id,
            'subchapter_id' => $subchapter->id,
            'total_questions' => 20,
            'correct_answers' => 18,
            'score' => 90,
            'completed_at' => $tieQuizAt,
            'created_at' => $tieQuizAt,
            'updated_at' => $tieQuizAt,
        ]);
        $lastEvaluationId = $evaluationIds[2];
        DB::table('evaluation_attempts')->where('id', $lastEvaluationId)->update([
            'score' => 90,
            'correct_count' => 14,
            'submitted_at' => now()->addSecond(),
            'updated_at' => now()->addSecond(),
        ]);
        $tieDetail = collect($this->getJson("/guru/student-grades/{$student->id}")
            ->assertOk()
            ->json('results'));
        $quizTieHistory = $tieDetail->where('assessment_type', 'quiz')->values();
        $this->assertSame(
            $quizIds[3],
            $quizTieHistory[0]['id']
        );
        $this->assertSame(4, $quizTieHistory[0]['attempt_count']);
        $evaluationHistory = $tieDetail->where('assessment_type', 'evaluation')->values();
        $this->assertSame(
            $lastEvaluationId,
            $evaluationHistory[0]['id']
        );
        $this->assertSame(3, $evaluationHistory[0]['attempt_count']);
        $this->assertSame(
            90.0,
            (float) app(\App\Services\StudentGradeService::class)
                ->summaryForStudent((int) $teacher->id, (int) $student->id)['evaluation_score']
        );
        $this->assertSame(
            90.0,
            (float) app(\App\Services\StudentGradeService::class)
                ->summaryForStudent((int) $teacher->id, (int) $student->id)['quiz_score']
        );
        $this->assertDatabaseCount('student_assessment_results', 4);
        $this->assertDatabaseCount('evaluation_attempts', 3);

        $unrelatedTeacher = $this->createUser('guru', 'guru-best-attempt-other-school');
        $unrelatedTeacher->update(['sekolah' => 'Sekolah Lain']);
        $this->actingAs($unrelatedTeacher)
            ->getJson("/guru/student-grades/{$student->id}")
            ->assertNotFound();
    }

    public function test_evaluation_alone_does_not_replace_the_missing_fifty_percent_quiz_component(): void
    {
        $teacher = $this->createUser('guru', 'guru-grade-without-quiz');
        $student = $this->createUser('siswa', 'student-grade-without-quiz');
        $student->update(['kelas' => 'VII A']);
        DB::table('teacher_class_assignments')->insert([
            'teacher_id' => $teacher->id,
            'class_name' => 'VII A',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->createCompletedAttempt($student, $teacher, true);

        $summary = app(\App\Services\StudentGradeService::class)
            ->summaryForStudent((int) $teacher->id, (int) $student->id);

        $this->assertSame(100.0, $summary['evaluation_score']);
        $this->assertNull($summary['quiz_score']);
        $this->assertNull($summary['final_score']);
        $this->assertSame(
            'Belum ada nilai Kuis untuk bobot 50%',
            $summary['pending_reason']
        );
    }

    public function test_teacher_quiz_detail_calculates_score_from_completed_question_counts(): void
    {
        $teacher = $this->createUser('guru', 'teacher-quiz-count-score');
        $student = $this->createUser('siswa', 'student-quiz-count-score');
        $student->update(['kelas' => 'VII A']);
        DB::table('teacher_class_assignments')->insert([
            'teacher_id' => $teacher->id,
            'class_name' => 'VII A',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $chapter = Chapter::create([
            'user_id' => $teacher->id,
            'nomor_bab' => 8,
            'judul' => 'Bab Snapshot',
            'is_published' => true,
        ]);
        $subchapter = Subchapter::create([
            'chapter_id' => $chapter->id,
            'nomor_subbab' => 3,
            'judul' => 'Subbab Snapshot',
            'is_published' => true,
        ]);
        DB::table('student_assessment_results')->insert([
            'user_id' => $student->id,
            'assessment_type' => 'quiz',
            'chapter_id' => $chapter->id,
            'subchapter_id' => $subchapter->id,
            'total_questions' => 3,
            'correct_answers' => 2,
            'score' => 0,
            'completed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($teacher)
            ->getJson("/guru/student-grades/{$student->id}")
            ->assertOk()
            ->assertJsonCount(1, 'results')
            ->assertJsonPath('results.0.chapter_name', 'Bab Snapshot')
            ->assertJsonPath('results.0.subchapter_name', 'Subbab Snapshot')
            ->assertJsonPath('results.0.total_questions', 3)
            ->assertJsonPath('results.0.correct_answers', 2)
            ->assertJsonPath('results.0.score', 66.67);

        $studentProgress = $this->actingAs($student)
            ->getJson('/siswa/progress')
            ->assertOk();
        $this->assertTrue(collect($studentProgress->json('activities'))
            ->contains(fn(array $activity) => str_contains(
                $activity['description'] ?? '',
                'Nilai 66.67'
            )));

        $parent = $this->createUser('orang_tua', 'parent-quiz-count-score');
        $this->link($student, $parent, 'approved');
        $parentQuiz = collect(app(ParentDashboardService::class)
            ->dashboard($parent)['learningResults'])
            ->firstWhere('id', DB::table('student_assessment_results')
                ->where('user_id', $student->id)
                ->value('id'));
        $this->assertNotNull($parentQuiz);
        $this->assertSame(66.67, (float) $parentQuiz['score']);
        $this->assertDatabaseHas('student_assessment_results', [
            'user_id' => $student->id,
            'score' => 0,
            'correct_answers' => 2,
            'total_questions' => 3,
        ]);
    }

    public function test_archived_evaluation_attempt_remains_in_history_but_does_not_count_for_grading(): void
    {
        $teacher = $this->createUser('guru', 'guru-archived-evaluation');
        $student = $this->createUser('siswa', 'siswa-archived-evaluation');
        $freshStudent = $this->createUser('siswa', 'siswa-fresh-evaluation');
        $parent = $this->createUser('orang_tua', 'parent-archived-evaluation');
        $student->update(['name' => 'Siswa Arsip']);
        $freshStudent->update(['name' => 'Siswa Baru']);
        $student->update(['kelas' => 'VII B']);
        $freshStudent->update(['kelas' => 'VII B']);

        $chapter = Chapter::create([
            'user_id' => $teacher->id,
            'nomor_bab' => 6,
            'judul' => 'Bab VI Arsip Evaluasi',
            'is_published' => true,
        ]);
        $subchapter = Subchapter::create([
            'chapter_id' => $chapter->id,
            'nomor_subbab' => 1,
            'judul' => 'Subbab Aktif',
            'is_published' => true,
        ]);
        DB::table('teacher_class_assignments')->insert([
            'teacher_id' => $teacher->id,
            'class_name' => 'VII B',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->link($student, $parent, 'approved');
        DB::table('quiz_questions')->insert([
            'subchapter_id' => $subchapter->id,
            'nomor_soal' => 1,
            'activity_type' => 'multiple_choice',
            'activity_payload' => null,
            'pertanyaan' => 'Soal Kuis',
            'pilihan_a' => 'A',
            'pilihan_b' => 'B',
            'pilihan_c' => 'C',
            'pilihan_d' => 'D',
            'kunci_jawaban' => 'A',
            'pembahasan' => null,
            'is_published' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('student_assessment_results')->insert([
            'user_id' => $student->id,
            'assessment_type' => 'quiz',
            'chapter_id' => $chapter->id,
            'subchapter_id' => $subchapter->id,
            'total_questions' => 10,
            'correct_answers' => 8,
            'score' => 80,
            'completed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('student_assessment_results')->insert([
            'user_id' => $freshStudent->id,
            'assessment_type' => 'quiz',
            'chapter_id' => $chapter->id,
            'subchapter_id' => $subchapter->id,
            'total_questions' => 10,
            'correct_answers' => 8,
            'score' => 80,
            'completed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $attemptId = $this->createCompletedAttempt(
            $student,
            $teacher,
            true,
            $chapter->id
        );
        $snapshot = json_decode(
            DB::table('evaluation_attempts')->where('id', $attemptId)->value('question_snapshot'),
            true
        );
        $archivedQuestionId = (int) $snapshot[0]['id'];
        $submittedAt = now()->subMinute();
        DB::table('evaluation_attempts')->where('id', $attemptId)->update([
            'submitted_at' => $submittedAt,
        ]);
        DB::table('evaluation_question_archives')->insert([
            'question_id' => $archivedQuestionId,
            'teacher_id' => $teacher->id,
            'question_snapshot' => json_encode([
                'id' => 88001,
                '_attempt_id_cutoff' => $attemptId,
            ]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $freshAttemptId = $this->createCompletedAttempt(
            $freshStudent,
            $teacher,
            false,
            $chapter->id
        );
        DB::table('evaluation_attempts')->where('id', $freshAttemptId)->update([
            'submitted_at' => now(),
        ]);

        $results = app(\App\Services\EvaluationResultService::class)
            ->completedForTeacher((int) $teacher->id, [(int) $student->id]);
        $this->assertCount(1, $results);
        $this->assertFalse($results[0]['valid_for_grading']);
        $this->assertSame([], app(\App\Services\EvaluationResultService::class)
            ->validCompletedForTeacher((int) $teacher->id, [(int) $student->id]));
        $this->assertSame([], app(\App\Services\EvaluationResultService::class)
            ->latestByStudentForTeacher((int) $teacher->id, [(int) $student->id]));
        $freshLatest = app(\App\Services\EvaluationResultService::class)
            ->latestByStudentForTeacher((int) $teacher->id, [(int) $freshStudent->id]);
        $this->assertTrue($freshLatest[$freshStudent->id]['valid_for_grading']);

        $studentGrade = collect($this->actingAs($teacher)
            ->getJson('/guru/student-grades')
            ->assertOk()
            ->json('data'))->firstWhere('id', $student->id);
        $this->assertNull($studentGrade['evaluation_score']);
        $this->assertNull($studentGrade['final_score']);
        $this->assertSame('belum_dinilai', $studentGrade['completion_status']);
        $this->getJson("/guru/student-grades/{$student->id}")
            ->assertOk()
            ->assertJsonMissing([
                'assessment_type' => 'evaluation',
                'score' => 100,
            ]);
        $studentProgress = $this->actingAs($student)
            ->getJson('/siswa/progress')
            ->assertOk()
            ->assertJsonPath('completed_evaluations', 0)
            ->assertJsonPath('final_grades.0.quiz_score', 80)
            ->assertJsonPath('final_grades.0.evaluation_score', null)
            ->assertJsonPath('final_grades.0.final_score', null)
            ->assertJsonPath('final_grades.0.completion_status', 'belum_dinilai');
        $this->assertFalse(collect($studentProgress->json('activities'))
            ->contains(fn(array $activity) => $activity['type'] === 'evaluation'));
        $parentDashboard = app(ParentDashboardService::class)->dashboard($parent);
        $this->assertSame($student->id, $parentDashboard['child']->id);
        $this->assertSame(80.0, (float) $parentDashboard['learningResults'][0]['score']);
        $this->assertSame('kuis', $parentDashboard['learningResults'][0]['type']);
        $this->assertSame([], collect($parentDashboard['learningResults'])
            ->where('type', 'evaluasi')
            ->values()
            ->all());
        $excel = $this->actingAs($teacher)
            ->get('/guru/student-grades/export/excel')
            ->assertOk();
        $workbook = $this->downloadedWorkbook($excel);
        $sheet = $workbook->getActiveSheet();
        $studentRow = null;
        for ($row = 4; $row <= $sheet->getHighestRow(); $row++) {
            if ($sheet->getCell("A{$row}")->getValue() === $student->name) {
                $studentRow = $row;
                break;
            }
        }
        $this->assertNotNull($studentRow);
        $this->assertNull($sheet->getCell("D{$studentRow}")->getValue());
        $this->assertSame('Belum Dinilai', $sheet->getCell("E{$studentRow}")->getValue());
        $this->assertSame('Riwayat tersedia', $sheet->getCell("F{$studentRow}")->getValue());
        $workbook->disconnectWorksheets();
        $freshGrade = collect($this->actingAs($teacher)
            ->getJson('/guru/student-grades')
            ->assertOk()
            ->json('data'))->firstWhere('id', $freshStudent->id);
        $this->assertSame(0.0, (float) $freshGrade['evaluation_score']);
        $this->assertSame(40.0, (float) $freshGrade['final_score']);
        $this->assertDatabaseHas('evaluation_attempts', [
            'id' => $attemptId,
            'score' => 100,
        ]);
    }

    public function test_unpublished_bank_without_a_replacement_is_not_used_for_grading(): void
    {
        $teacher = $this->createUser('guru', 'guru-active-evaluation-bank');
        $student = $this->createUser('siswa', 'student-active-evaluation-bank');
        $student->update(['kelas' => 'VII C']);
        $chapter = Chapter::create([
            'user_id' => $teacher->id,
            'nomor_bab' => 6,
            'judul' => 'Bab VI Bank Aktif',
            'is_published' => true,
        ]);
        $bankId = DB::table('evaluation_banks')->insertGetId([
            'chapter_id' => $chapter->id,
            'teacher_id' => $teacher->id,
            'class_name' => 'VII C',
            'title' => 'Evaluasi Aktif',
            'is_published' => true,
            'active_slot' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $attemptId = $this->createCompletedAttempt(
            $student,
            $teacher,
            true,
            $chapter->id,
            $bankId
        );
        $results = app(\App\Services\EvaluationResultService::class);
        $this->assertSame(
            $attemptId,
            $results->validCompletedForStudent((int) $student->id)[0]['id']
        );

        DB::table('evaluation_banks')->where('id', $bankId)->update([
            'is_published' => false,
            'active_slot' => null,
            'updated_at' => now(),
        ]);
        $this->assertSame([], $results->validCompletedForStudent((int) $student->id));
        $this->assertDatabaseHas('evaluation_attempts', [
            'id' => $attemptId,
            'score' => 100,
        ]);
    }

    public function test_republished_bank_versions_share_best_score_as_one_logical_evaluation(): void
    {
        $teacher = $this->createUser('guru', 'guru-republished-evaluation-bank');
        $student = $this->createUser('siswa', 'student-republished-evaluation-bank');
        $parent = $this->createUser('orang_tua', 'parent-republished-evaluation-bank');
        $student->update(['kelas' => 'VII A']);
        DB::table('teacher_class_assignments')->insert([
            'teacher_id' => $teacher->id,
            'class_name' => 'VII A',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $chapter = Chapter::create([
            'user_id' => $teacher->id,
            'nomor_bab' => 14,
            'judul' => 'Bab Bank Berulang',
            'is_published' => true,
        ]);
        $oldBankId = DB::table('evaluation_banks')->insertGetId([
            'chapter_id' => $chapter->id,
            'teacher_id' => $teacher->id,
            'class_name' => 'VII A',
            'title' => 'Evaluasi Lama',
            'is_published' => true,
            'active_slot' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $oldAttemptId = $this->createCompletedAttempt(
            $student,
            $teacher,
            false,
            $chapter->id,
            $oldBankId
        );
        DB::table('evaluation_attempts')->where('id', $oldAttemptId)->update([
            'score' => 80,
            'correct_count' => 12,
            'submitted_at' => now()->subMinute(),
        ]);
        DB::table('evaluation_banks')->where('id', $oldBankId)->update([
            'is_published' => false,
            'active_slot' => null,
        ]);

        $newBankId = DB::table('evaluation_banks')->insertGetId([
            'chapter_id' => $chapter->id,
            'teacher_id' => $teacher->id,
            'class_name' => 'VII A',
            'title' => 'Evaluasi Diterbitkan Ulang',
            'is_published' => true,
            'active_slot' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $newAttemptId = $this->createCompletedAttempt(
            $student,
            $teacher,
            false,
            $chapter->id,
            $newBankId
        );
        DB::table('evaluation_attempts')->where('id', $newAttemptId)->update([
            'score' => 7,
            'correct_count' => 1,
            'submitted_at' => now(),
        ]);
        $this->link($student, $parent, 'approved');

        $results = $this->actingAs($teacher)
            ->getJson("/guru/student-grades/{$student->id}")
            ->assertOk()
            ->json('results');
        $this->assertCount(1, $results);
        $this->assertSame($oldAttemptId, $results[0]['id']);
        $this->assertSame($oldBankId, $results[0]['evaluation_bank_id']);
        $this->assertSame(80.0, (float) $results[0]['score']);
        $this->assertSame(2, $results[0]['attempt_count']);
        $summary = app(\App\Services\StudentGradeService::class)
            ->summaryForStudent((int) $teacher->id, (int) $student->id);
        $this->assertSame(80.0, (float) $summary['evaluation_score']);
        $parentEvaluations = collect(
            app(ParentDashboardService::class)->dashboard($parent)['learningResults']
        )->where('type', 'evaluasi');
        $this->assertCount(1, $parentEvaluations);
        $this->assertSame(80.0, (float) $parentEvaluations->first()['score']);
        $this->assertSame(2, $parentEvaluations->first()['attempt_count']);
        $this->assertDatabaseCount('evaluation_attempts', 2);
    }

    public function test_different_chapter_banks_remain_separate_evaluations(): void
    {
        $teacher = $this->createUser('guru', 'guru-two-evaluation-banks');
        $student = $this->createUser('siswa', 'student-two-evaluation-banks');
        $student->update(['kelas' => 'VII A']);
        DB::table('teacher_class_assignments')->insert([
            'teacher_id' => $teacher->id,
            'class_name' => 'VII A',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $chapterIds = [];
        $attemptIdsByChapter = [];
        foreach ([12, 13] as $number) {
            $chapter = Chapter::create([
                'user_id' => $teacher->id,
                'nomor_bab' => $number,
                'judul' => 'Bab Evaluasi',
                'is_published' => true,
            ]);
            $bankId = DB::table('evaluation_banks')->insertGetId([
                'chapter_id' => $chapter->id,
                'teacher_id' => $teacher->id,
                'class_name' => 'VII A',
                'title' => 'Evaluasi Akhir',
                'is_published' => true,
                'active_slot' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $chapterIds[$number] = (int) $chapter->id;
            $scores = $number === 12 ? [80, 7] : [60];
            foreach ($scores as $index => $score) {
                $attemptId = $this->createCompletedAttempt(
                    $student,
                    $teacher,
                    false,
                    $chapter->id,
                    $bankId
                );
                $attemptIdsByChapter[$number][] = $attemptId;
                DB::table('evaluation_attempts')->where('id', $attemptId)->update([
                    'score' => $score,
                    'correct_count' => (int) round($score * 15 / 100),
                    'submitted_at' => now()->subMinutes(count($scores) - $index),
                    'updated_at' => now()->subMinutes(count($scores) - $index),
                ]);
            }
        }

        $results = $this->actingAs($teacher)
            ->getJson("/guru/student-grades/{$student->id}")
            ->assertOk()
            ->json('results');
        $this->assertCount(2, $results);
        $this->assertEqualsCanonicalizing(
            [
                $attemptIdsByChapter[12][0],
                $attemptIdsByChapter[13][0],
            ],
            collect($results)->pluck('id')->all()
        );
        $this->assertCount(2, collect($results)
            ->pluck('evaluation_identity')
            ->unique());
        $sameEvaluation = collect($results)->firstWhere(
            'chapter_id',
            $chapterIds[12]
        );
        $this->assertSame(80.0, (float) $sameEvaluation['score']);
        $this->assertSame(2, $sameEvaluation['attempt_count']);
        $otherEvaluation = collect($results)->firstWhere(
            'chapter_id',
            $chapterIds[13]
        );
        $this->assertSame(60.0, (float) $otherEvaluation['score']);
        $this->assertSame(1, $otherEvaluation['attempt_count']);
    }

    public function test_legacy_evaluation_ownership_is_inferred_from_complete_snapshot_without_mutating_history(): void
    {
        $teacher = $this->createUser('guru', 'guru-legacy-attribution');
        $otherTeacher = $this->createUser('guru', 'guru-legacy-attribution-other');
        $student = $this->createUser('siswa', 'siswa-legacy-attribution');
        $parent = $this->createUser('orang_tua', 'parent-legacy-attribution');
        $unrelatedParent = $this->createUser('orang_tua', 'parent-legacy-attribution-other');
        $chapter = Chapter::create([
            'user_id' => $teacher->id,
            'nomor_bab' => 6,
            'judul' => 'Bab VI Integrasi',
            'is_published' => true,
        ]);
        $subchapter = Subchapter::create([
            'chapter_id' => $chapter->id,
            'nomor_subbab' => 1,
            'judul' => 'Subbab Integrasi',
            'is_published' => true,
        ]);
        DB::table('quiz_questions')->insert([
            'subchapter_id' => $subchapter->id,
            'nomor_soal' => 1,
            'activity_type' => 'multiple_choice',
            'activity_payload' => null,
            'pertanyaan' => 'Pertanyaan Kuis',
            'pilihan_a' => 'A',
            'pilihan_b' => 'B',
            'pilihan_c' => 'C',
            'pilihan_d' => 'D',
            'kunci_jawaban' => 'A',
            'pembahasan' => null,
            'is_published' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('student_assessment_results')->insert([
            'user_id' => $student->id,
            'assessment_type' => 'quiz',
            'chapter_id' => $chapter->id,
            'subchapter_id' => $subchapter->id,
            'total_questions' => 10,
            'correct_answers' => 8,
            'score' => 80,
            'completed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $verifiedLegacyAttemptId = $this->createCompletedAttempt(
            $student,
            $teacher,
            true,
            $chapter->id
        );
        DB::table('evaluation_attempts')
            ->where('id', $verifiedLegacyAttemptId)
            ->update([
                'teacher_id' => null,
                'score' => 90,
                'correct_count' => 13,
            ]);

        $unverifiedAttemptId = $this->createCompletedAttempt(
            $student,
            $teacher,
            false,
            $chapter->id
        );
        $unverifiedSnapshot = json_decode(
            DB::table('evaluation_attempts')
                ->where('id', $unverifiedAttemptId)
                ->value('question_snapshot'),
            true
        );
        foreach ($unverifiedSnapshot as &$question) {
            unset($question['user_id']);
        }
        unset($question);
        DB::table('evaluation_attempts')
            ->where('id', $unverifiedAttemptId)
            ->update([
                'teacher_id' => null,
                'question_snapshot' => json_encode($unverifiedSnapshot),
            ]);
        $this->link($student, $parent, 'approved');

        $teacherRows = $this->actingAs($teacher)
            ->getJson('/guru/student-grades')
            ->assertOk()
            ->json('data');
        $teacherGrade = collect($teacherRows)->firstWhere('id', $student->id);
        $this->assertSame(80.0, (float) $teacherGrade['quiz_score']);
        $this->assertSame(90.0, (float) $teacherGrade['evaluation_score']);
        $this->assertSame(85.0, (float) $teacherGrade['final_score']);
        $this->assertSame('tuntas', $teacherGrade['completion_status']);

        $teacherDetail = $this->getJson("/guru/student-grades/{$student->id}")
            ->assertOk()
            ->assertJsonCount(2, 'results');
        $this->assertSame(
            [90.0],
            collect($teacherDetail->json('results'))
                ->where('assessment_type', 'evaluation')
                ->pluck('score')
                ->map(fn($score) => (float) $score)
                ->values()
                ->all()
        );
        // Guru dari sekolah yang sama boleh melihat siswa, tetapi tidak
        // memiliki hasil evaluasi milik guru lain sebagai hasilnya sendiri.
        $sameSchoolDetail = $this->actingAs($otherTeacher)
            ->getJson("/guru/student-grades/{$student->id}")
            ->assertOk();
        $this->assertSame([], collect($sameSchoolDetail->json('results'))
            ->where('assessment_type', 'evaluation')->values()->all());

        $otherTeacher->update(['sekolah' => 'Sekolah Berbeda']);
        $this->actingAs($otherTeacher)
            ->getJson("/guru/student-grades/{$student->id}")
            ->assertNotFound();

        $studentProgress = $this->actingAs($student)
            ->getJson('/siswa/progress')
            ->assertOk()
            ->assertJsonPath('final_grades.0.evaluation_score', 90)
            ->assertJsonPath('final_grades.0.final_score', 85)
            ->assertJsonPath('completed_evaluations', 1);

        $parentDashboard = app(ParentDashboardService::class)->dashboard($parent);
        $this->assertSame(85.0, (float) $parentDashboard['finalGrades'][0]['final_score']);
        $parentEvaluations = collect($parentDashboard['learningResults'])
            ->where('type', 'evaluasi');
        $this->assertCount(1, $parentEvaluations);
        $this->assertSame(
            ['verified'],
            $parentEvaluations->pluck('attribution_status')->values()->all()
        );
        $this->assertNull(
            app(ParentDashboardService::class)->dashboard($unrelatedParent)['child']
        );

        $excel = $this->actingAs($teacher)
            ->get('/guru/student-grades/export/excel')
            ->assertOk();
        $workbook = $this->downloadedWorkbook($excel);
        $this->assertSame(
            85.0,
            (float) $workbook->getActiveSheet()->getCell('D4')->getValue()
        );
        $this->assertSame(
            'Tuntas',
            $workbook->getActiveSheet()->getCell('E4')->getValue()
        );
        $workbook->disconnectWorksheets();
        $this->assertSame(2, DB::table('evaluation_attempts')
            ->where('user_id', $student->id)
            ->whereNull('teacher_id')
            ->count());
    }

    public function test_grade_list_and_details_require_current_school_not_class_assignment(): void
    {
        $teacher = $this->createUser('guru', 'guru-global-grade-owner');
        $otherTeacher = $this->createUser('guru', 'guru-global-grade-other');
        $firstStudent = $this->createUser('siswa', 'siswa-global-grade-one');
        $secondStudent = $this->createUser('siswa', 'siswa-global-grade-luna');
        $thirdStudent = $this->createUser('siswa', 'siswa-global-grade-three');
        $parent = $this->createUser('orang_tua', 'parent-global-grade');
        $unrelatedParent = $this->createUser('orang_tua', 'parent-global-grade-unrelated');

        $firstStudent->update(['kelas' => 'VII A']);
        $secondStudent->update(['kelas' => 'IX C', 'sekolah' => 'Sekolah Berbeda']);
        $thirdStudent->update(['kelas' => 'VI B']);
        DB::table('teacher_class_assignments')->insert([
            'teacher_id' => $teacher->id,
            'class_name' => 'VII A',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $chapter = Chapter::create([
            'user_id' => $teacher->id,
            'nomor_bab' => 6,
            'judul' => 'Bab VI Kuis',
            'is_published' => true,
        ]);
        $subchapter = Subchapter::create([
            'chapter_id' => $chapter->id,
            'nomor_subbab' => 1,
            'judul' => 'Subbab Kuis',
            'is_published' => true,
        ]);
        DB::table('quiz_questions')->insert([
            'subchapter_id' => $subchapter->id,
            'nomor_soal' => 1,
            'activity_type' => 'multiple_choice',
            'activity_payload' => null,
            'pertanyaan' => 'Pertanyaan Kuis',
            'pilihan_a' => 'A',
            'pilihan_b' => 'B',
            'pilihan_c' => 'C',
            'pilihan_d' => 'D',
            'kunci_jawaban' => 'A',
            'pembahasan' => null,
            'is_published' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('student_assessment_results')->insert([
            'user_id' => $secondStudent->id,
            'assessment_type' => 'quiz',
            'chapter_id' => $chapter->id,
            'subchapter_id' => $subchapter->id,
            'total_questions' => 1,
            'correct_answers' => 1,
            'score' => 100,
            'completed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->link($secondStudent, $parent, 'approved');

        $teacherGrades = $this->actingAs($teacher)
            ->getJson('/guru/student-grades')
            ->assertOk()
            ->assertJsonPath('total', 2);
        $gradeRows = collect($teacherGrades->json('data'))->keyBy('id');
        $this->assertEqualsCanonicalizing(
            [$firstStudent->id, $thirdStudent->id],
            $gradeRows->keys()->all()
        );
        $this->assertSame('belum_dinilai', $gradeRows[$firstStudent->id]['completion_status']);

        $this->getJson("/guru/student-grades/{$secondStudent->id}")
            ->assertNotFound();
        $this->actingAs($otherTeacher)
            ->getJson("/guru/student-grades/{$secondStudent->id}")
            ->assertNotFound();

        $parentDashboard = app(ParentDashboardService::class)->dashboard($parent);
        $this->assertSame($secondStudent->id, $parentDashboard['child']->id);
        $this->assertSame([], $parentDashboard['finalGrades']);
        $this->assertSame(100.0, (float) $parentDashboard['learningResults'][0]['score']);
        $this->assertSame($teacher->id, $parentDashboard['learningResults'][0]['teacher_id']);
        $this->assertNull(app(ParentDashboardService::class)->dashboard($unrelatedParent)['child']);
    }

    public function test_completed_attempts_are_shared_with_the_authorized_teacher_and_approved_parent_without_duplicate_results(): void
    {
        $teacher = $this->createUser('guru', 'guru-evaluation-owner');
        $otherTeacher = $this->createUser('guru', 'guru-evaluation-other');
        $student = $this->createUser('siswa', 'siswa-evaluation');
        $parent = $this->createUser('orang_tua', 'parent-evaluation');
        $unrelatedParent = $this->createUser('orang_tua', 'parent-unrelated-evaluation');
        $pendingParent = $this->createUser('orang_tua', 'parent-pending-evaluation');
        $student->update(['kelas' => 'VII A']);

        $chapter = Chapter::create([
            'user_id' => $teacher->id,
            'nomor_bab' => 6,
            'judul' => 'Bab VI',
            'is_published' => true,
        ]);
        Subchapter::create([
            'chapter_id' => $chapter->id,
            'nomor_subbab' => 1,
            'judul' => 'Subbab Evaluasi',
            'is_published' => true,
        ]);
        $historicalBankId = DB::table('evaluation_banks')->insertGetId([
            'chapter_id' => $chapter->id,
            'teacher_id' => $teacher->id,
            'class_name' => 'VII A',
            'title' => 'Arsip Evaluasi Bab VI',
            'is_published' => false,
            'active_slot' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('teacher_class_assignments')->insert([
            'teacher_id' => $teacher->id,
            'class_name' => 'VII A',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->link($student, $parent, 'approved');
        $this->link($student, $pendingParent, 'pending');

        $firstAttemptId = $this->createCompletedAttempt($student, $teacher, false);
        $secondAttemptId = $this->createCompletedAttempt(
            $student,
            $teacher,
            true,
            $chapter->id,
            $historicalBankId
        );

        $this->assertNotSame($firstAttemptId, $secondAttemptId);
        $this->assertDatabaseCount('evaluation_attempts', 2);
        $this->assertDatabaseCount('student_assessment_results', 0);

        $studentState = $this->actingAs($student)
            ->getJson("/siswa/evaluations/teachers/{$teacher->id}/state")
            ->assertOk()
            ->assertJsonPath('status', 'completed')
            ->assertJsonPath('passed', false);
        $this->assertSame(0.0, (float) $studentState->json('attempt.score'));

        DB::table('student_assessment_results')->insert([
            'user_id' => $student->id,
            'assessment_type' => 'evaluation',
            'chapter_id' => $chapter->id,
            'subchapter_id' => null,
            'total_questions' => 15,
            'correct_answers' => 15,
            'score' => 100,
            'completed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $teacherIndex = $this->actingAs($teacher)
            ->getJson('/guru/student-grades')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.id', $student->id)
            ->assertJsonPath('data.0.evaluation_score', 0);
        $this->assertSame($student->id, $teacherIndex->json('data.0.id'));

        $teacherDetail = $this->getJson("/guru/student-grades/{$student->id}")->assertOk();
        $teacherScores = collect($teacherDetail->json('results'))
            ->where('assessment_type', 'evaluation')
            ->pluck('score')
            ->map(fn($score) => (float) $score)
            ->values()
            ->all();
        $this->assertSame([0.0], $teacherScores);
        $this->assertSame([null], collect($teacherDetail->json('results'))
            ->where('assessment_type', 'evaluation')
            ->pluck('chapter_id')
            ->values()
            ->all());

        $excel = $this->get('/guru/student-grades/export/excel');
        $excel->assertOk();
        $workbook = $this->downloadedWorkbook($excel);
        $this->assertGreaterThanOrEqual(4, $workbook->getActiveSheet()->getHighestRow());
        $workbook->disconnectWorksheets();
        $pdf = $this->get('/guru/student-grades/export/pdf');
        $pdf->assertOk();
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());

        $otherDetail = $this->actingAs($otherTeacher)
            ->getJson("/guru/student-grades/{$student->id}")
            ->assertOk();
        $this->assertSame([], collect($otherDetail->json('results'))
            ->where('assessment_type', 'evaluation')->values()->all());
        $this->actingAs($otherTeacher)
            ->getJson('/guru/student-grades')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.id', $student->id);

        $otherTeacher->update(['sekolah' => 'Sekolah Berbeda']);
        $this->actingAs($otherTeacher)
            ->getJson("/guru/student-grades/{$student->id}")
            ->assertNotFound();
        $this->actingAs($otherTeacher)
            ->getJson('/guru/student-grades')
            ->assertOk()
            ->assertJsonPath('total', 0)
            ->assertJsonCount(0, 'data');

        $parentDashboard = app(ParentDashboardService::class)->dashboard($parent);
        $this->assertSame($student->id, $parentDashboard['child']->id);
        $this->assertCount(1, $parentDashboard['learningResults']);
        $this->assertSame(0.0, (float) $parentDashboard['stats']['average']);
        $parentScores = collect($parentDashboard['learningResults'])
            ->pluck('score')
            ->map(fn($score) => (float) $score)
            ->sort()
            ->values()
            ->all();
        $this->assertSame([0.0], $parentScores);

        $this->assertNull(app(ParentDashboardService::class)->dashboard($unrelatedParent)['child']);
        $pendingDashboard = app(ParentDashboardService::class)->dashboard($pendingParent);
        $this->assertNull($pendingDashboard['child']);
        $this->assertSame([], $pendingDashboard['learningResults']);

        $this->assertSame(1, DB::table('evaluation_attempts')
            ->where('id', $secondAttemptId)
            ->where('user_id', $student->id)
            ->where('score', 100)
            ->count());
    }

    private function downloadedWorkbook($response): \PhpOffice\PhpSpreadsheet\Spreadsheet
    {
        $binaryResponse = $response->baseResponse;
        $this->assertInstanceOf(
            \Symfony\Component\HttpFoundation\BinaryFileResponse::class,
            $binaryResponse
        );
        $filePath = $binaryResponse->getFile()->getPathname();
        $bytes = file_get_contents($filePath);
        $this->assertIsString($bytes);
        $this->assertStringStartsWith('PK', $bytes);
        $this->assertSame(
            (string) strlen($bytes),
            $response->headers->get('Content-Length')
        );
        $temporaryFile = tmpfile();
        $this->assertIsResource($temporaryFile);
        fwrite($temporaryFile, $bytes);
        rewind($temporaryFile);
        $workbook = \PhpOffice\PhpSpreadsheet\IOFactory::load(
            stream_get_meta_data($temporaryFile)['uri']
        );
        fclose($temporaryFile);
        if (is_file($filePath)) {
            unlink($filePath);
        }

        return $workbook;
    }

    private function createCompletedAttempt(
        User $student,
        User $teacher,
        bool $correct,
        ?int $chapterId = null,
        ?int $bankId = null
    ): int {
        $activeQuestionIds = [];
        foreach (range(1, 15) as $number) {
            $question = DB::table('evaluation_questions')
                ->where('user_id', $teacher->id)
                ->where('nomor_soal', $number)
                ->first(['id']);
            if ($question) {
                $activeQuestionIds[] = (int) $question->id;
                continue;
            }

            $activeQuestionIds[] = DB::table('evaluation_questions')->insertGetId([
                'user_id' => $teacher->id,
                'nomor_soal' => $number,
                'tipe_soal' => 'pilihan_ganda',
                'pertanyaan' => "Pertanyaan aktif {$number}",
                'konten_soal' => json_encode([
                    'pilihan_a' => 'A',
                    'pilihan_b' => 'B',
                    'pilihan_c' => 'C',
                    'pilihan_d' => 'D',
                ]),
                'kunci_jawaban' => json_encode(['jawaban' => 'A']),
                'pembahasan' => null,
                'is_published' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // Attempt berbasis bank wajib memakai ID dan isi soal dari bank itu,
        // bukan ID soal legacy evaluation_questions.
        if ($bankId !== null) {
            $activeQuestionIds = [];
            foreach (range(1, 15) as $number) {
                $existingQuestionId = DB::table('evaluation_bank_questions')
                    ->where('evaluation_bank_id', $bankId)
                    ->where('nomor_soal', $number)
                    ->value('id');
                if ($existingQuestionId !== null) {
                    $activeQuestionIds[] = (int) $existingQuestionId;
                    continue;
                }

                $activeQuestionIds[] = DB::table('evaluation_bank_questions')->insertGetId([
                    'evaluation_bank_id' => $bankId,
                    'nomor_soal' => $number,
                    'pertanyaan' => "Pertanyaan aktif {$number}",
                    'konten_soal' => json_encode([
                        'pilihan_a' => 'A',
                        'pilihan_b' => 'B',
                        'pilihan_c' => 'C',
                        'pilihan_d' => 'D',
                    ]),
                    'kunci_jawaban' => json_encode(['jawaban' => 'A']),
                    'pembahasan' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        $snapshot = [];
        foreach (range(1, 15) as $number) {
            $snapshot[] = [
                'id' => $activeQuestionIds[$number - 1],
                'user_id' => $teacher->id,
                'nomor_soal' => $number,
                'tipe_soal' => 'pilihan_ganda',
                'pertanyaan' => "Pertanyaan aktif {$number}",
                'konten_soal' => [
                    'pilihan_a' => 'A',
                    'pilihan_b' => 'B',
                    'pilihan_c' => 'C',
                    'pilihan_d' => 'D',
                ],
                'kunci_jawaban' => ['jawaban' => 'A'],
                'pembahasan' => null,
            ];
        }

        $now = now();

        return DB::table('evaluation_attempts')->insertGetId([
            'user_id' => $student->id,
            'teacher_id' => $teacher->id,
            'chapter_id' => $chapterId,
            'evaluation_bank_id' => $bankId,
            'question_snapshot' => json_encode($snapshot),
            'answers' => json_encode($this->answers($correct)),
            'ends_at' => $now->copy()->subMinute(),
            'submitted_at' => $now,
            'score' => $correct ? 100 : 0,
            'correct_count' => $correct ? 15 : 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function answers(bool $correct): array
    {
        $answers = [];
        foreach (range(1, 15) as $number) {
            $answers[(string) $number] = $correct ? 'A' : 'B';
        }
        return $answers;
    }

    private function link(User $student, User $parent, string $status): void
    {
        DB::table('student_guardians')->insert([
            'student_id' => $student->id,
            'guardian_id' => $parent->id,
            'relationship' => 'orang_tua',
            'status' => $status,
            'created_at' => now(),
            'updated_at' => now(),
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
            'sekolah' => in_array($role, ['guru', 'siswa'], true)
                ? 'Sekolah Uji'
                : null,
        ]);
    }
}
