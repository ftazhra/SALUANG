<?php

namespace App\Http\Controllers\Siswa;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\EvaluationBankSelectionService;
use App\Services\SchoolAccessService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Carbon\Carbon;
use App\Services\WebsiteNotificationService;

class EvaluationController extends Controller
{
    public function __construct(
        private SchoolAccessService $schoolAccess,
        private EvaluationBankSelectionService $evaluationBanks
    ) {}

    private function ensureSiswa(Request $request): int
    {
        abort_unless($request->user() && $request->user()->role === 'siswa', 403);
        return (int) $request->user()->id;
    }

    private function requireAttemptSchema(): void
    {
        abort_unless(
            Schema::hasColumn('evaluation_attempts', 'teacher_id'),
            503,
            'Evaluasi Akhir per Guru belum tersedia saat ini.'
        );
    }

    private function evaluationTeacher(
        int $studentId,
        int $teacherId
    ): User {
        $student = User::query()->where('role', 'siswa')->findOrFail($studentId);
        $teacher = User::query()->where('role', 'guru')->findOrFail($teacherId);
        abort_unless($this->schoolAccess->sameSchool($student, $teacher), 404);
        $hasExistingAttempt = DB::table('evaluation_attempts')
            ->where('user_id', $studentId)
            ->where('teacher_id', $teacherId)
            ->exists();
        [$defaultTeacherId] = $this->defaultEvaluationTeacher($student);
        abort_unless(
            $teacherId === $defaultTeacherId || $hasExistingAttempt,
            404
        );

        return $teacher;
    }

    private function questions(int $teacherId)
    {
        return $this->evaluationBanks->questions($teacherId);
    }

    private function defaultEvaluationTeacher(User $student): array
    {
        $selection = $this->evaluationBanks->resolveActiveTeacher($student);

        return [$selection['teacher_id'], $selection['message']];
    }

    private function isReady($questions): bool
    {
        return $this->evaluationBanks->isReady($questions);
    }

    // Gunakan seluruh materi terpublikasi yang dapat diakses siswa.
    // Periksa setiap siswa secara mandiri, bukan nilai rata-rata kelas.
    private function learningPrerequisite(User $student): array
    {
        if (
            !Schema::hasTable('student_quiz_attempts')
            || !Schema::hasTable('student_subchapter_progress')
        ) {
            return [
                'ready' => false,
                'message' => 'Data progres belajar belum tersedia. Hubungi administrator.',
            ];
        }

        $chapters = \App\Models\Chapter::query()
            ->where('is_published', true)
            ->whereHas('guru', function ($query) use ($student) {
                $query->where('role', 'guru');
                $this->schoolAccess->constrainUsersToSchool($query, $student);
            })
            ->with([
                'subchapters' => fn($query) => $query->where('is_published', true),
            ])
            ->get();

        $subchapters = $chapters
            ->flatMap(fn($chapter) => $chapter->subchapters)
            ->unique('id')
            ->values();

        foreach ($subchapters as $subchapter) {
            $questions = $subchapter->quizQuestions()
                ->where('is_published', true)
                ->get();

            $materialDone = \App\Models\StudentSubchapterProgress::query()
                ->where('user_id', $student->id)
                ->where('subchapter_id', $subchapter->id)
                ->where('status', 'completed')
                ->whereNotNull('opened_at')
                ->whereNotNull('completed_at')
                ->exists();

            $quizDone = $questions->isEmpty()
                || \App\Models\StudentQuizAttempt::query()
                ->where('user_id', $student->id)
                ->where('subchapter_id', $subchapter->id)
                ->where('status', 'completed')
                ->whereNotNull('completed_at')
                ->get()
                ->contains(function ($attempt) use ($questions) {
                    $answers = $attempt->answers ?? [];
                    $review = collect($attempt->review ?? []);

                    return $questions->every(function ($question) use ($answers, $review) {
                        $answer = $answers[(string) $question->id] ?? null;

                        return is_array($answer)
                            && (
                                $question->activity_type === 'multiple_choice'
                                ? in_array($answer['answer'] ?? null, ['A', 'B', 'C', 'D'], true)
                                : !empty($answer['answers'])
                            )
                            && $review->contains(
                                fn($item) =>
                                is_array($item)
                                    && (int) ($item['number'] ?? 0) === (int) $question->nomor_soal
                                    && ($item['type'] ?? null) === $question->activity_type
                            );
                    });
                });

            if (!$materialDone || !$quizDone) {
                return [
                    'ready' => false,
                    'message' => 'Selesaikan seluruh materi dan kuis yang tersedia.',
                ];
            }
        }

        return [
            'ready' => true,
            'message' => null,
        ];
    }

    private function requireReady($questions): void
    {
        if (!$this->isReady($questions)) {
            throw ValidationException::withMessages([
                'evaluasi' => 'Evaluasi belum siap. Guru harus memublikasikan tepat 15 soal pilihan ganda A–D yang lengkap.',
            ]);
        }
    }

    /**
     * Normalize JSON columns into arrays for scoring and saved answers.
     * The database query builder returns these fields as JSON strings.
     */
    private function normalizeSnapshot($questions): array
    {
        return collect($questions)->map(function ($q) {
            $row = (array) $q;
            foreach (['konten_soal', 'kunci_jawaban'] as $field) {
                if (is_string($row[$field] ?? null)) {
                    $row[$field] = json_decode($row[$field], true) ?: [];
                }
            }
            return $row;
        })->all();
    }

    private function publicQuestions($questions): array
    {
        return $questions->map(function ($q) {
            $row = is_array($q) ? $q : (array) $q;
            $content = $row['konten_soal'] ?? [];

            return [
                'id' => $row['id'] ?? null,
                'nomor_soal' => (int) $row['nomor_soal'],
                'tipe_soal' => $row['tipe_soal'],
                'pertanyaan' => $row['pertanyaan'],
                'konten_soal' => is_array($content)
                    ? $content
                    : (json_decode((string) $content, true) ?: []),
            ];
        })->all();
    }

    private function current(int $id, int $teacherId)
    {
        $attempts = DB::table('evaluation_attempts')
            ->where('user_id', $id)
            ->where('teacher_id', $teacherId)
            ->orderByDesc('id')
            ->get()
            ->filter(fn(object $attempt) => $this->snapshotTeacherId($attempt) === $teacherId)
            ->values();

        $inProgress = $attempts->first(
            fn(object $attempt) => $attempt->submitted_at === null
        );
        if ($inProgress) {
            return $inProgress;
        }

        $validAttemptIds = collect(
            app(\App\Services\EvaluationResultService::class)
                ->validCompletedForStudent($id)
        )
            ->where('teacher_id', $teacherId)
            ->pluck('id')
            ->all();

        return $attempts->first(
            fn(object $attempt) => in_array((int) $attempt->id, $validAttemptIds, true)
        );
    }

    private function snapshotTeacherId(object $attempt): ?int
    {
        $snapshot = json_decode((string) $attempt->question_snapshot, true);
        if (!is_array($snapshot) || count($snapshot) !== 15) {
            return null;
        }

        $numbers = [];
        $teacherIds = [];
        foreach ($snapshot as $question) {
            if (
                !is_array($question)
                || !isset($question['nomor_soal'], $question['user_id'])
                || !is_numeric($question['nomor_soal'])
                || !is_numeric($question['user_id'])
            ) {
                return null;
            }

            $numbers[] = (int) $question['nomor_soal'];
            $teacherIds[] = (int) $question['user_id'];
        }

        sort($numbers);
        $teacherIds = array_values(array_unique($teacherIds));

        return $numbers === range(1, 15) && count($teacherIds) === 1
            ? $teacherIds[0]
            : null;
    }

    private function status($attempt): string
    {
        if (!$attempt) return 'none';
        if ($attempt->submitted_at) return 'completed';
        if ($this->attemptDeadline($attempt)->isPast()) return 'expired';
        return 'active';
    }

    private function attemptDeadline($attempt): Carbon
    {
        // TIMESTAMP MySQL mengikuti zona waktu sesi saat dibaca sebagai teks.
        // UNIX_TIMESTAMP menghasilkan waktu absolut yang sama untuk PHP dan browser.
        if (isset($attempt->id)) {
            if (DB::getDriverName() !== 'mysql') {
                $endsAt = DB::table('evaluation_attempts')
                    ->where('id', $attempt->id)
                    ->value('ends_at');

                if ($endsAt !== null) {
                    return Carbon::parse((string) $endsAt, 'UTC')->utc();
                }
            }

            $epoch = DB::table('evaluation_attempts')
                ->where('id', $attempt->id)
                ->value(DB::raw('UNIX_TIMESTAMP(ends_at)'));

            if ($epoch !== null) {
                return Carbon::createFromTimestampUTC((int) $epoch);
            }
        }

        return Carbon::parse((string) $attempt->ends_at, 'UTC')->utc();
    }

    /** Siswa yang memperoleh nilai >= 70 tidak perlu mengulang Evaluasi Guru tersebut. */
    private const KKM = 70;

    private function passingAttempt(int $userId, int $teacherId)
    {
        $attemptId = collect(
            app(\App\Services\EvaluationResultService::class)
                ->validCompletedForStudent($userId)
        )
            ->first(fn(array $attempt) => $attempt['teacher_id'] === $teacherId
                && $attempt['score'] >= self::KKM)['id'] ?? null;

        return $attemptId === null
            ? null
            : DB::table('evaluation_attempts')->where('id', $attemptId)->first();
    }

    public function teachers(Request $request): JsonResponse
    {
        $studentId = $this->ensureSiswa($request);
        $this->requireAttemptSchema();
        $student = User::query()->where('role', 'siswa')->findOrFail($studentId);
        [$teacherId, $message] = $this->defaultEvaluationTeacher($student);
        if ($teacherId !== null) {
            $teacher = User::query()->where('role', 'guru')->find($teacherId);
            if (!$teacher || !$this->schoolAccess->sameSchool($student, $teacher)) {
                $teacherId = null;
                $message = 'Evaluasi Akhir belum tersedia untuk sekolah ini.';
            }
        } elseif (trim((string) $student->sekolah) === '') {
            $message = 'Sekolah Siswa belum terverifikasi untuk Evaluasi Akhir.';
        }
        $attempt = $teacherId ? $this->current($studentId, $teacherId) : null;
        $questions = $teacherId ? $this->questions($teacherId) : collect();
        $learning = $this->learningPrerequisite($student);

        return response()->json([
            'default_teacher_id' => $teacherId,
            'status' => $attempt ? $this->status($attempt) : 'none',
            'passed' => $teacherId
                ? $this->passingAttempt($studentId, $teacherId) !== null
                : false,
            'ready' => $teacherId && $attempt && $this->status($attempt) === 'active'
                ? true
                : ($this->isReady($questions) && $learning['ready']),
            'message' => $message ?? $learning['message'],
            'learning_ready' => $learning['ready'],
        ]);
    }

    public function state(
        Request $request,
        int $teacher,
        WebsiteNotificationService $notifications
    ): JsonResponse {
        $id = $this->ensureSiswa($request);
        $this->requireAttemptSchema();
        $owner = $this->evaluationTeacher($id, $teacher);
        $attempt = $this->current($id, $teacher);
        $status = $this->status($attempt);
        if ($status === 'expired') {
            $this->finishAttempt($attempt, $notifications);
            $attempt = $this->current($id, $teacher);
            $status = $this->status($attempt);
        }
        $questions = $status === 'active'
            ? collect($this->normalizeSnapshot(
                collect(json_decode((string) $attempt->question_snapshot, true) ?: [])
            ))
            : $this->questions($teacher);
        $passing = $this->passingAttempt($id, $teacher);
        // Gunakan nilai kelulusan jika ditemukan pada percobaan sebelumnya.
        if ($passing && (!$attempt || $status !== 'active')) {
            $attempt = $passing;
            $status = 'completed';
        }
        $learning = $this->learningPrerequisite($request->user());
        return response()->json([
            'teacher' => ['id' => $owner->id, 'name' => $owner->name],
            'server_now' => Carbon::now('UTC')->toIso8601String(),
            'status' => $status,
            'passed' => (bool) $passing,
            'can_retry' => !$passing && $learning['ready'] && $this->isReady($questions),
            'kkm' => self::KKM,
            'ready' => $status === 'active' || ($this->isReady($questions) && $learning['ready']),
            'learning_ready' => $learning['ready'],
            'message' => $learning['message'] ?? ($this->isReady($questions) ? null : 'Bank Evaluasi Akhir belum memuat 15 soal pilihan ganda yang lengkap dan terpublikasi. Hubungi Guru.'),
            'questions' => $status === 'active' ? $this->publicQuestions($questions) : [],
            'attempt' => $attempt ? [
                'id' => $attempt->id,
                'ends_at' => $this->attemptDeadline($attempt)->toIso8601String(),
                'answers' => $status === 'active' ? (json_decode($attempt->answers, true) ?: []) : [],
                'score' => $status === 'completed' ? $attempt->score : null,
                'correct_count' => $status === 'completed' ? $attempt->correct_count : null,
                'details' => $status === 'completed' ? $this->buildAttemptDetails($attempt) : [],
            ] : null,
        ]);
    }

    public function start(
        Request $request,
        int $teacher,
        WebsiteNotificationService $notifications
    ): JsonResponse {
        $id = $this->ensureSiswa($request);
        $this->requireAttemptSchema();
        $student = User::query()->where('role', 'siswa')->findOrFail($id);
        $this->evaluationTeacher($id, $teacher);
        [$defaultTeacherId] = $this->defaultEvaluationTeacher($student);
        $existingAttempt = $this->current($id, $teacher);
        abort_unless(
            $teacher === $defaultTeacherId
                || ($existingAttempt && $this->status($existingAttempt) === 'active'),
            404
        );

        return DB::transaction(function () use ($id, $teacher, $notifications) {
            DB::table('users')->where('id', $id)->lockForUpdate()->first(['id']);
            $current = $this->current($id, $teacher);

            if ($current && $this->status($current) === 'expired') {
                $this->finishAttempt($current, $notifications);
                $current = null;
            }

            if ($current && $this->status($current) === 'active') {
                $serverNow = Carbon::now('UTC');
                $snapshot = collect(
                    json_decode((string) $current->question_snapshot, true) ?: []
                );

                return response()->json([
                    'message' => 'Evaluasi dilanjutkan.',
                    'attempt_id' => (int) $current->id,
                    'ends_at' => $this->attemptDeadline($current)->toIso8601String(),
                    'server_now' => $serverNow->toIso8601String(),
                    'questions' => $this->publicQuestions($snapshot),
                    'answers' => json_decode((string) $current->answers, true) ?: [],
                ]);
            }

            if ($this->passingAttempt($id, $teacher)) {
                return response()->json([
                    'message' => 'Evaluasi Guru ini sudah tuntas. Kamu tidak dapat mengerjakannya lagi.',
                    'passed' => true,
                    'kkm' => self::KKM,
                ], 409);
            }

            $questions = $this->questions($teacher);
            $this->requireReady($questions);
            $learning = $this->learningPrerequisite(User::query()->findOrFail($id));
            if (!$learning['ready']) {
                throw ValidationException::withMessages(['evaluasi' => $learning['message']]);
            }

            $now = Carbon::now('UTC');
            $attemptId = DB::table('evaluation_attempts')->insertGetId([
                'user_id' => $id,
                'teacher_id' => $teacher,
                'answers' => json_encode(new \stdClass()),
                'question_snapshot' => json_encode($this->normalizeSnapshot($questions)),
                // Hitung tenggat di sesi MySQL yang sama agar TIMESTAMP tidak bergeser zona waktu.
                'ends_at' => DB::getDriverName() === 'mysql'
                    ? DB::raw('DATE_ADD(CURRENT_TIMESTAMP(), INTERVAL 45 MINUTE)')
                    : $now->copy()->addMinutes(45),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $deadline = $this->attemptDeadline((object) ['id' => $attemptId]);
            return response()->json([
                'message' => 'Evaluasi dimulai.',
                'attempt_id' => $attemptId,
                'ends_at' => $deadline->toIso8601String(),
                'server_now' => Carbon::now('UTC')->toIso8601String(),
                'questions' => $this->publicQuestions($questions),
            ]);
        });
    }

    public function save(
        Request $request,
        int $teacher,
        WebsiteNotificationService $notifications
    ): JsonResponse {
        $id = $this->ensureSiswa($request);
        $this->requireAttemptSchema();
        $this->evaluationTeacher($id, $teacher);
        $data = $request->validate([
            'answers' => ['required', 'array'],
            'attempt_id' => ['sometimes', 'required', 'integer', 'min:1'],
        ]);
        return DB::transaction(function () use ($id, $teacher, $data, $notifications) {
            $attemptQuery = DB::table('evaluation_attempts')
                ->where('user_id', $id)
                ->where('teacher_id', $teacher)
                ->whereNull('submitted_at');
            if (isset($data['attempt_id'])) {
                $attemptQuery->where('id', $data['attempt_id']);
            }
            $attempt = $attemptQuery
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();
            if (!$attempt) {
                return response()->json([
                    'message' => 'Sesi evaluasi aktif tidak ditemukan. Muat ulang halaman untuk memeriksa status evaluasi.',
                ], 409);
            }
            if ($this->attemptDeadline($attempt)->isPast()) {
                $this->finishAttempt($attempt, $notifications);
                return response()->json([
                    'message' => 'Waktu evaluasi habis. Jawaban terakhir sebelum batas waktu sudah dinilai.',
                ], 409);
            }
            abort_unless(
                $this->snapshotTeacherId($attempt) === $teacher,
                409,
                'Sesi evaluasi tidak cocok dengan Guru yang dipilih.'
            );
            $questions = collect(json_decode($attempt->question_snapshot, true) ?: []);
            $valid = [];
            foreach ($questions as $q) {
                $n = (string) $q['nomor_soal'];
                $answer = $data['answers'][$n] ?? null;
                if ($q['tipe_soal'] === 'pilihan_ganda') {
                    if (in_array($answer, ['A', 'B', 'C', 'D'], true)) {
                        $valid[$n] = $answer;
                    }
                } elseif (is_array($answer)) {
                    $items = collect($q['konten_soal']['items'] ?? [])
                        ->pluck('id')
                        ->map(fn($value) => (string) $value)
                        ->all();
                    $targets = collect($q['konten_soal']['targets'] ?? [])
                        ->pluck('id')
                        ->map(fn($value) => (string) $value)
                        ->all();
                    $pairs = [];
                    foreach ($answer as $key => $value) {
                        if (
                            in_array((string) $key, $items, true)
                            && is_string($value)
                            && in_array($value, $targets, true)
                        ) {
                            $pairs[(string) $key] = $value;
                        }
                    }
                    $valid[$n] = $pairs;
                }
            }
            DB::table('evaluation_attempts')->where('id', $attempt->id)->update([
                'answers' => json_encode($valid),
                'updated_at' => now(),
            ]);
            return response()->json(['message' => 'Jawaban tersimpan.']);
        });
    }

    private function finishAttempt(
        $attempt,
        WebsiteNotificationService $notifications
    ): array {
        return DB::transaction(function () use ($attempt, $notifications) {
            $current = DB::table('evaluation_attempts')
                ->where('id', $attempt->id)
                ->lockForUpdate()
                ->first();

            if (!$current) {
                return ['score' => null, 'correct_count' => null];
            }
            if ($current->submitted_at) {
                return [
                    'score' => $current->score,
                    'correct_count' => $current->correct_count,
                ];
            }

            $snapshotTeacherId = $this->snapshotTeacherId($current);
            abort_unless(
                $snapshotTeacherId !== null
                    && $current->teacher_id !== null
                    && (int) $current->teacher_id === $snapshotTeacherId,
                409,
                'Identitas Guru pada snapshot Evaluasi tidak valid.'
            );

            $questions = json_decode($current->question_snapshot, true) ?: [];
            $answers = json_decode($current->answers, true) ?: [];
            $correct = 0;
            foreach ($questions as $question) {
                $number = (string) $question['nomor_soal'];
                $expected = $question['kunci_jawaban'] ?? null;
                if (is_string($expected)) {
                    $decoded = json_decode($expected, true);
                    $expected = is_array($decoded)
                        ? $decoded
                        : (in_array(strtoupper(trim($expected)), ['A', 'B', 'C', 'D'], true)
                            ? ['jawaban' => strtoupper(trim($expected))]
                            : null);
                }
                $response = $answers[$number] ?? null;
                if ($question['tipe_soal'] === 'pilihan_ganda') {
                    if (
                        $response !== null
                        && $response === ($expected['jawaban'] ?? null)
                    ) {
                        $correct++;
                    }
                } else {
                    $pairs = $expected['pairs'] ?? [];
                    if (
                        is_array($response)
                        && count($pairs) > 0
                        && count($response) === count($pairs)
                        && !array_diff_assoc($pairs, $response)
                    ) {
                        $correct++;
                    }
                }
            }

            $score = count($questions)
                ? round(100 * $correct / count($questions))
                : 0;
            $now = now();
            $updated = DB::table('evaluation_attempts')
                ->where('id', $current->id)
                ->whereNull('submitted_at')
                ->update([
                    'score' => $score,
                    'correct_count' => $correct,
                    'submitted_at' => $now,
                    'updated_at' => $now,
                ]);
            if ($updated === 1) {
                $notifications->completedAssessment(
                    (int) $current->user_id,
                    'evaluation',
                    (int) $current->id
                );
            }

            return ['score' => $score, 'correct_count' => $correct];
        });
    }

    /** Rincian hasil hanya dikirim setelah evaluasi dikumpulkan. */
    private function buildAttemptDetails($attempt): array
    {
        $questions = json_decode($attempt->question_snapshot, true) ?: [];
        $answers = json_decode($attempt->answers, true) ?: [];
        $details = [];

        foreach ($questions as $question) {
            $number = (int) ($question['nomor_soal'] ?? 0);
            $type = $question['tipe_soal'] ?? '';
            $content = $question['konten_soal'] ?? [];
            $key = $question['kunci_jawaban'] ?? [];
            if (is_string($content)) $content = json_decode($content, true) ?: [];
            if (is_string($key)) $key = json_decode($key, true) ?: [];
            $answer = $answers[(string) $number] ?? null;
            $entry = [
                'nomor_soal' => $number,
                'tipe_soal' => $type,
                'pertanyaan' => $question['pertanyaan'] ?? '',
                'pembahasan' => $question['pembahasan'] ?? '',
                'pairs' => [],
            ];

            if ($type === 'pilihan_ganda') {
                $correct = $key['jawaban'] ?? null;
                $choices = [
                    'A' => $content['pilihan_a'] ?? '',
                    'B' => $content['pilihan_b'] ?? '',
                    'C' => $content['pilihan_c'] ?? '',
                    'D' => $content['pilihan_d'] ?? '',
                ];
                $entry['benar'] = is_string($answer) && $answer === $correct;
                $entry['jawaban_siswa'] = $answer ? $answer . '. ' . ($choices[$answer] ?? '') : 'Belum dijawab';
                $entry['jawaban_benar'] = $correct ? $correct . '. ' . ($choices[$correct] ?? '') : '-';
            } else {
                $studentPairs = is_array($answer) ? $answer : [];
                $correctPairs = $key['pairs'] ?? [];
                $targetLabels = collect($content['targets'] ?? [])->mapWithKeys(fn($target) => [
                    (string) ($target['id'] ?? '') => $target['label'] ?? ''
                ])->all();
                foreach ($content['items'] ?? [] as $item) {
                    $itemId = (string) ($item['id'] ?? '');
                    $student = $studentPairs[$itemId] ?? null;
                    $expected = $correctPairs[$itemId] ?? null;
                    $entry['pairs'][] = [
                        'label' => $item['label'] ?? $itemId,
                        'jawaban_siswa' => $student !== null ? ($targetLabels[$student] ?? $student) : 'Belum dijawab',
                        'jawaban_benar' => $expected !== null ? ($targetLabels[$expected] ?? $expected) : '-',
                        'benar' => $student !== null && $student === $expected,
                    ];
                }
                $entry['benar'] = count($correctPairs) > 0
                    && count($studentPairs) === count($correctPairs)
                    && !array_diff_assoc($correctPairs, $studentPairs);
            }
            $details[] = $entry;
        }
        usort($details, fn($a, $b) => $a['nomor_soal'] <=> $b['nomor_soal']);
        return $details;
    }

    public function finish(
        Request $request,
        int $teacher,
        WebsiteNotificationService $notifications
    ): JsonResponse {
        $id = $this->ensureSiswa($request);
        $this->requireAttemptSchema();
        $this->evaluationTeacher($id, $teacher);

        $data = $request->validate([
            'attempt_id' => ['sometimes', 'required', 'integer', 'min:1'],
        ]);

        return DB::transaction(function () use ($id, $teacher, $notifications, $data) {
            $attemptQuery = DB::table('evaluation_attempts')->where('user_id', $id)
                ->where('teacher_id', $teacher)
                ->whereNull('submitted_at');
            if (isset($data['attempt_id'])) {
                $attemptQuery->where('id', $data['attempt_id']);
            }
            $attempt = $attemptQuery->orderByDesc('id')->lockForUpdate()->first();
            if (!$attempt) {
                return response()->json(['message' => 'Belum ada evaluasi aktif untuk dikirim.'], 409);
            }
            abort_unless(
                $this->snapshotTeacherId($attempt) === $teacher,
                409,
                'Sesi evaluasi tidak cocok dengan Guru yang dipilih.'
            );
            $result = $this->finishAttempt($attempt, $notifications);
            $saved = DB::table('evaluation_attempts')->where('id', $attempt->id)->first();
            return response()->json(['message' => 'Evaluasi selesai.'] + $result + [
                'details' => $this->buildAttemptDetails($saved),
            ]);
        });
    }
}
