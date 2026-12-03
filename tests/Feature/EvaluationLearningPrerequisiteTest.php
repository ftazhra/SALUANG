<?php

namespace Tests\Feature;

use App\Models\Chapter;
use App\Models\QuizQuestion;
use App\Models\Subchapter;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class EvaluationLearningPrerequisiteTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role, string $username, string $school = 'Sekolah Uji'): User
    {
        return User::create([
            'name' => $username,
            'username' => $username,
            'password' => 'secret123',
            'role' => $role,
            'sekolah' => $school,
            'email' => null,
            'kelas' => $role === 'siswa' ? 'VII A' : null,
            'mata_pelajaran' => $role === 'guru' ? 'IPA' : null,
            'is_approved' => $role === 'guru',
        ]);
    }

    private function chapter(User $teacher, int $number = 6): Chapter
    {
        return Chapter::create([
            'user_id' => $teacher->id,
            'nomor_bab' => $number,
            'judul' => 'Bab uji',
            'is_published' => true
        ]);
    }

    private function subchapter(Chapter $chapter, int $number): Subchapter
    {
        return Subchapter::create([
            'chapter_id' => $chapter->id,
            'nomor_subbab' => $number,
            'judul' => "Materi {$number}",
            'konten' => 'Materi uji',
            'is_published' => true
        ]);
    }

    private function quiz(Subchapter $subchapter, int $number, string $type, array $payload = []): QuizQuestion
    {
        return QuizQuestion::create([
            'subchapter_id' => $subchapter->id,
            'nomor_soal' => $number,
            'activity_type' => $type,
            'activity_payload' => $payload ?: null,
            'pertanyaan' => 'Soal uji',
            'pilihan_a' => 'A',
            'pilihan_b' => 'B',
            'pilihan_c' => 'C',
            'pilihan_d' => 'D',
            'kunci_jawaban' => 'A',
            'is_published' => true,
        ]);
    }

    public function test_quiz_total_includes_shared_ipa_chapters_but_excludes_other_schools(): void
    {
        $teacher = $this->user('guru', 'teacher-count');
        $shared = $this->user('guru', 'teacher-shared');
        $outside = $this->user('guru', 'teacher-outside', 'Sekolah Lain');
        $ownChapter = $this->chapter($teacher);
        foreach (range(1, 4) as $n) {
            $sub = $this->subchapter($ownChapter, $n);
            foreach (range(1, 5) as $q) $this->quiz($sub, $q, 'multiple_choice');
        }
        $sub = $this->subchapter($this->chapter($shared, 5), 1);
        $outsideSub = $this->subchapter($this->chapter($outside), 1);
        foreach (range(1, 5) as $q) {
            $this->quiz($sub, $q, 'multiple_choice');
            $this->quiz($outsideSub, $q, 'multiple_choice');
        }
        $this->actingAs($teacher)->getJson('/guru/quiz/chapters')
            ->assertOk()->assertJsonPath('total_questions', 25);
        $this->quiz($sub, 6, 'multiple_choice')->delete();
        $this->getJson('/guru/quiz/chapters')->assertOk()->assertJsonPath('total_questions', 25);
    }

    public function test_evaluation_requires_every_subchapter_and_every_quiz_activity_per_student(): void
    {
        config(['app.evaluation_default_teacher_id' => null]);
        $teacher = $this->user('guru', 'teacher-gate');
        $student = $this->user('siswa', 'student-gate');
        $other = $this->user('siswa', 'student-other');
        DB::table('teacher_class_assignments')->insert([
            'teacher_id' => $teacher->id,
            'class_name' => 'VII A',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        foreach (range(1, 15) as $n) {
            $this->actingAs($teacher)->postJson('/guru/evaluations/questions', [
                'nomor_soal' => $n,
                'tipe_soal' => 'pilihan_ganda',
                'pertanyaan' => "Soal {$n}",
                'konten_soal' => ['pilihan_a' => 'A', 'pilihan_b' => 'B', 'pilihan_c' => 'C', 'pilihan_d' => 'D'],
                'kunci_jawaban' => ['jawaban' => 'A'],
                'is_published' => true,
            ])->assertCreated();
        }
        $chapter = $this->chapter($teacher, 2);
        $sharedTeacher = $this->user('guru', 'teacher-gate-shared');
        $sharedChapter = $this->chapter($sharedTeacher, 8);
        $sets = [];
        foreach ([2, 7] as $n) {
            $sub = $this->subchapter($n === 2 ? $chapter : $sharedChapter, $n);
            $mcqs = [];
            foreach (range(1, $n === 2 ? 1 : 3) as $q) $mcqs[] = $this->quiz($sub, $q, 'multiple_choice');
            $drag = $this->quiz($sub, 4, 'drag_drop', [
                'items' => [['id' => 'i1', 'label' => 'Ikan'], ['id' => 'i2', 'label' => 'Burung']],
                'categories' => [['id' => 'c1', 'label' => 'Air'], ['id' => 'c2', 'label' => 'Udara']],
                'assignments' => ['i1' => 'c1', 'i2' => 'c2'],
            ]);
            $matching = $this->quiz($sub, 5, 'matching', [
                'left_items' => [['id' => 'l1', 'label' => 'Ikan'], ['id' => 'l2', 'label' => 'Burung']],
                'right_items' => [['id' => 'r1', 'label' => 'Air'], ['id' => 'r2', 'label' => 'Udara']],
                'pairs' => [['left_id' => 'l1', 'right_id' => 'r1'], ['left_id' => 'l2', 'right_id' => 'r2']],
            ]);
            $sets[] = [$sub, $mcqs, $drag, $matching];
        }
        $base = "/siswa/evaluations/teachers/{$teacher->id}";
        $this->actingAs($student)->getJson("{$base}/state")->assertOk()
            ->assertJsonPath('ready', false)->assertJsonPath('learning_ready', false);
        $this->postJson("{$base}/start")->assertUnprocessable()->assertJsonValidationErrors('evaluasi');
        $this->assertDatabaseCount('evaluation_attempts', 0);
        foreach ($sets as $index => [$sub, $mcqs, $drag, $matching]) {
            $this->postJson("/siswa/subchapters/{$sub->id}/open")->assertOk();
            $attempt = $this->postJson("/siswa/quiz/subchapters/{$sub->id}/attempts")
                ->assertCreated()->json('attempt.id');
            foreach ($mcqs as $q) {
                // Incorrect answers still count as completed formative work.
                $this->postJson("/siswa/quiz/questions/{$q->id}/check", ['attempt_id' => $attempt, 'jawaban' => 'B'])->assertOk();
            }
            $this->postJson("/siswa/quiz/activities/{$drag->id}/answers", [
                'attempt_id' => $attempt,
                'answers' => ['i1' => 'c1', 'i2' => 'c2'],
            ])->assertOk()->assertJsonPath('completed', false);
            $this->getJson("{$base}/state")->assertOk()->assertJsonPath('ready', false);
            if ($index === count($sets) - 1) $this->postJson("{$base}/start")->assertUnprocessable();
            $this->postJson("/siswa/quiz/activities/{$matching->id}/answers", [
                'attempt_id' => $attempt,
                'answers' => [['left_id' => 'l1', 'right_id' => 'r1'], ['left_id' => 'l2', 'right_id' => 'r2']],
            ])->assertOk()->assertJsonPath('completed', true);
        }
        $this->getJson("{$base}/state")->assertOk()->assertJsonPath('ready', true);
        $this->postJson("{$base}/start")->assertOk()->assertJsonCount(15, 'questions');
        $this->actingAs($other)->getJson("{$base}/state")->assertOk()->assertJsonPath('ready', false);
        $this->postJson("{$base}/start")->assertUnprocessable();
        $this->assertDatabaseCount('evaluation_attempts', 1);
    }
}
