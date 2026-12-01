<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class StudentGradeService
{
    public function __construct(
        private EvaluationResultService $evaluationResults,
        private TeacherStudentAccessService $teacherStudentAccess
    ) {}

    public function overview(int $teacherId, array $filters = []): array
    {
        $teacher = User::query()->where('role', 'guru')->findOrFail($teacherId);
        $query = $this->teacherStudentAccess->studentsForTeacher($teacher);
        $classes = (clone $query)
            ->whereNotNull('kelas')
            ->where('kelas', '!=', '')
            ->distinct()
            ->orderBy('kelas')
            ->pluck('kelas')
            ->all();

        $this->applyStudentFilters($query, $filters);

        $students = $query->orderBy('name')->get();
        $summaries = $this->summariesForStudents(
            $teacherId,
            $students->modelKeys()
        );

        $data = $students->map(function (User $student) use ($summaries) {
            return array_merge([
                'id' => $student->id,
                'name' => $student->name,
                'nisn' => $student->nisn,
                'class' => $student->kelas,
            ], $summaries[$student->id] ?? $this->emptySummary());
        });

        if (!empty($filters['completion'])) {
            $data = $data->where(
                'completion_status',
                $filters['completion']
            )->values();
        }

        return [
            'data' => $data,
            'total' => $data->count(),
            'classes' => $classes,
            'grading_configured' => true,
        ];
    }

    public function summaryForStudent(int $teacherId, int $studentId): array
    {
        $teacher = User::query()->where('role', 'guru')->findOrFail($teacherId);
        $student = User::query()->where('role', 'siswa')->findOrFail($studentId);
        abort_unless(
            $this->teacherStudentAccess->isAssignedToTeacher($student, $teacher),
            404,
            'Siswa tidak ditemukan pada kelas yang ditugaskan kepada Guru ini.'
        );

        return $this->summariesForStudents($teacherId, [$studentId])[$studentId]
            ?? $this->emptySummary();
    }

    public function summariesForAssignedTeachers(User $student): array
    {
        if ($student->role !== 'siswa') {
            return [];
        }

        $teacherIds = $this->teacherStudentAccess->teacherIdsForStudent($student);

        return User::query()
            ->where('role', 'guru')
            ->whereIn('id', $teacherIds)
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn(object $teacher) => [
                'teacher_id' => (int) $teacher->id,
                'teacher_name' => $teacher->name,
                ...$this->summaryForStudent((int) $teacher->id, (int) $student->id),
            ])
            ->all();
    }

    public function studentIsAssignedToTeacher(int $teacherId, User $student): bool
    {
        $teacher = User::query()->where('role', 'guru')->find($teacherId);

        return $teacher !== null
            && $this->teacherStudentAccess->isAssignedToTeacher($student, $teacher);
    }

    private function applyStudentFilters(
        Builder $query,
        array $filters
    ): void {
        if (!empty($filters['search'])) {
            $keyword = $filters['search'];
            $hasNisn = Schema::hasColumn('users', 'nisn');

            $query->where(function (Builder $builder) use ($keyword, $hasNisn) {
                $builder->where('name', 'like', "%{$keyword}%");
                if ($hasNisn) {
                    $builder->orWhere('nisn', 'like', "%{$keyword}%");
                }
            });
        }

        if (!empty($filters['class'])) {
            $normalizedFilter = mb_strtolower(trim($filters['class']));
            $query->whereRaw('LOWER(TRIM(kelas)) = ?', [$normalizedFilter]);
        }
    }

    private function summariesForStudents(
        int $teacherId,
        array $studentIds
    ): array {
        if ($studentIds === []) {
            return [];
        }

        $requiredSubchapterIds = $this->requiredQuizSubchapterIds($teacherId);
        $requiredSet = array_fill_keys($requiredSubchapterIds, true);
        $quizResults = [];

        foreach ($this->evaluationResults->quizResultsForTeacher($teacherId, $studentIds) as $result) {
            $subchapterId = $result['subchapter_id'];
            if ($subchapterId === null || !isset($requiredSet[$subchapterId])) {
                continue;
            }

            $studentId = $result['user_id'];
            $existing = $quizResults[$studentId][$subchapterId] ?? null;
            if (
                $existing === null
                || (float) $result['score'] > (float) $existing['score']
                || (
                    (float) $result['score'] === (float) $existing['score']
                    && [
                        (string) $result['completed_at'],
                        (int) $result['id'],
                    ] > [
                        (string) $existing['completed_at'],
                        (int) $existing['id'],
                    ]
                )
            ) {
                $quizResults[$studentId][$subchapterId] = $result;
            }
        }

        $evaluationResults = $this->evaluationResults->bestByStudentForTeacher(
            $teacherId,
            $studentIds
        );
        $summaries = [];

        foreach ($studentIds as $studentId) {
            $completedQuizzes = $quizResults[$studentId] ?? [];
            $quizAverage = $completedQuizzes
                ? round(
                    array_sum(array_column($completedQuizzes, 'score'))
                        / count($completedQuizzes),
                    2
                )
                : null;
            $evaluation = $evaluationResults[$studentId] ?? null;
            $requiredQuizzesCount = count($requiredSubchapterIds);
            $allRequiredQuizzesComplete = $requiredQuizzesCount === 0
                || count($completedQuizzes) === $requiredQuizzesCount;
            $complete = $allRequiredQuizzesComplete
                && $quizAverage !== null
                && $evaluation !== null;
            $pendingReason = $complete
                ? null
                : (!$allRequiredQuizzesComplete
                    ? 'Kuis wajib belum lengkap'
                    : ($quizAverage === null
                        ? 'Belum ada nilai Kuis untuk bobot 50%'
                        : 'Evaluasi Akhir belum selesai atau belum terverifikasi'));
            $finalScore = null;
            if ($complete) {
                $evaluationScore = (float) $evaluation['score'];
                $finalScore = round(($quizAverage + $evaluationScore) / 2, 2);
            }

            $summaries[$studentId] = [
                'quiz_score' => $quizAverage,
                'evaluation_score' => $evaluation === null
                    ? null
                    : (float) $evaluation['score'],
                'final_score' => $finalScore,
                'completion_status' => !$complete
                    ? 'belum_dinilai'
                    : ($finalScore >= 70 ? 'tuntas' : 'belum_tuntas'),
                'pending_reason' => $pendingReason,
                'quiz_completed_count' => count($completedQuizzes),
                'quiz_required_count' => $requiredQuizzesCount,
                'evaluation_completed' => $evaluation !== null,
            ];
        }

        return $summaries;
    }

    private function requiredQuizSubchapterIds(int $teacherId): array
    {
        if (
            !Schema::hasTable('chapters')
            || !Schema::hasTable('subchapters')
            || !Schema::hasTable('quiz_questions')
        ) {
            return [];
        }

        $teacher = User::query()->where('role', 'guru')->findOrFail($teacherId);
        $teacherIds = app(SchoolAccessService::class)->gradeTeacherIds($teacher);

        $query = DB::table('subchapters as subchapter')
            ->join('chapters as chapter', 'chapter.id', '=', 'subchapter.chapter_id')
            ->whereIn('chapter.user_id', $teacherIds)
            ->where('chapter.is_published', true)
            ->where('subchapter.is_published', true)
            ->whereExists(function ($questions) {
                $questions->selectRaw('1')
                    ->from('quiz_questions')
                    ->whereColumn('quiz_questions.subchapter_id', 'subchapter.id')
                    ->where('quiz_questions.is_published', true);

                if (Schema::hasColumn('quiz_questions', 'activity_type')) {
                    $questions->where('quiz_questions.activity_type', 'multiple_choice');
                }
            });

        return $query->orderBy('subchapter.id')
            ->pluck('subchapter.id')
            ->map(fn($id) => (int) $id)
            ->all();
    }

    private function emptySummary(): array
    {
        return [
            'quiz_score' => null,
            'evaluation_score' => null,
            'final_score' => null,
            'completion_status' => 'belum_dinilai',
            'pending_reason' => 'Nilai belum dapat dihitung',
            'quiz_completed_count' => 0,
            'quiz_required_count' => 0,
            'evaluation_completed' => false,
        ];
    }
}
