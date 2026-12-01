<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class EvaluationBankSelectionService
{
    private const SETTINGS_TABLE = 'school_evaluation_settings';

    public function __construct(
        private SchoolAccessService $schoolAccess
    ) {}

    public function requireSettingsSchema(): void
    {
        abort_unless(
            $this->settingsAvailable(),
            503,
            'Penetapan bank Evaluasi Akhir belum tersedia. Terapkan migrasi konfigurasi sekolah terlebih dahulu.'
        );
    }

    public function settingsAvailable(): bool
    {
        return Schema::hasTable(self::SETTINGS_TABLE);
    }

    public function questions(int $teacherId): Collection
    {
        return DB::table('evaluation_questions')
            ->where('user_id', $teacherId)
            ->where('is_published', true)
            ->orderBy('nomor_soal')
            ->get();
    }

    public function isReady(Collection $questions): bool
    {
        if (
            $questions->count() !== 15
            || $questions->pluck('nomor_soal')->map(fn($number) => (int) $number)->all()
            !== range(1, 15)
        ) {
            return false;
        }

        foreach ($questions as $question) {
            // Live database rows are objects; saved attempt snapshots are arrays.
            $row = (array) $question;
            $rawContent = $row['konten_soal'] ?? null;
            $rawKey = $row['kunci_jawaban'] ?? null;
            $content = is_array($rawContent)
                ? $rawContent
                : (json_decode((string) $rawContent, true) ?: []);
            $key = is_array($rawKey)
                ? $rawKey
                : (json_decode((string) $rawKey, true) ?: []);

            if (
                !is_array($content) || !is_array($key)
                || ($row['tipe_soal'] ?? null) !== 'pilihan_ganda'
                || !is_string($row['pertanyaan'] ?? null)
                || trim($row['pertanyaan']) === ''
            ) {
                return false;
            }

            foreach (['a', 'b', 'c', 'd'] as $letter) {
                if (
                    !is_string($content['pilihan_' . $letter] ?? null)
                    || trim($content['pilihan_' . $letter]) === ''
                ) {
                    return false;
                }
            }

            if (!in_array($key['jawaban'] ?? null, ['A', 'B', 'C', 'D'], true)) {
                return false;
            }
        }

        return true;
    }

    public function candidatesFor(User $schoolMember): Collection
    {
        $questionTeacherIds = DB::table('evaluation_questions')
            ->distinct()
            ->select('user_id');

        $teachers = User::query()
            ->where('role', 'guru')
            ->whereIn('id', $questionTeacherIds);
        $this->schoolAccess->constrainIpaTeachersToSchool(
            $teachers,
            $schoolMember,
            false
        );

        return $teachers->orderBy('id')
            ->get(['id', 'name'])
            ->map(function (User $teacher): array {
                $questions = $this->questions((int) $teacher->id);

                return [
                    'teacher_id' => (int) $teacher->id,
                    'teacher_name' => $teacher->name,
                    'published_count' => $questions->count(),
                    'ready' => $this->isReady($questions),
                ];
            })
            ->values();
    }

    public function resolveActiveTeacher(User $schoolMember): array
    {
        $schoolIdentity = $this->schoolAccess->identityKey($schoolMember->sekolah);
        if ($schoolIdentity === '') {
            return [
                'teacher_id' => null,
                'message' => 'Sekolah pengguna belum terverifikasi untuk Evaluasi Akhir.',
                'source' => 'none',
            ];
        }

        $banks = $this->candidatesFor($schoolMember);
        $readyBanks = $banks->where('ready', true)->values();
        $setting = $this->settingsAvailable()
            ? DB::table(self::SETTINGS_TABLE)
            ->where('school_identity', $schoolIdentity)
            ->first()
            : null;

        if ($setting) {
            $selectedId = (int) $setting->active_teacher_id;
            if ($readyBanks->contains('teacher_id', $selectedId)) {
                return [
                    'teacher_id' => $selectedId,
                    'message' => null,
                    'source' => 'school_setting',
                ];
            }

            return [
                'teacher_id' => null,
                'message' => 'Bank aktif sekolah belum valid. Guru penanggung jawab perlu menetapkan bank yang lengkap dan terpublikasi.',
                'source' => 'invalid_school_setting',
            ];
        }

        $legacyTeacherId = config('app.evaluation_default_teacher_id');
        if ($legacyTeacherId !== null && $legacyTeacherId !== '') {
            $legacyTeacherId = (int) $legacyTeacherId;
            if ($readyBanks->contains('teacher_id', $legacyTeacherId)) {
                return [
                    'teacher_id' => $legacyTeacherId,
                    'message' => null,
                    'source' => 'legacy_configuration',
                ];
            }

            return [
                'teacher_id' => null,
                'message' => 'Konfigurasi bank Evaluasi Akhir lama tidak menunjuk ke bank valid di sekolah ini.',
                'source' => 'invalid_legacy_configuration',
            ];
        }

        if ($readyBanks->count() === 1) {
            return [
                'teacher_id' => (int) $readyBanks->first()['teacher_id'],
                'message' => null,
                'source' => 'automatic',
            ];
        }

        if ($readyBanks->count() > 1) {
            return [
                'teacher_id' => null,
                'message' => $this->settingsAvailable()
                    ? 'Ada beberapa bank Evaluasi Akhir yang valid. Guru penanggung jawab perlu menetapkan satu bank.'
                    : 'Ada beberapa bank Evaluasi Akhir yang valid. Terapkan migrasi penetapan sekolah agar Guru penanggung jawab dapat memilih satu bank.',
                'source' => 'selection_required',
            ];
        }

        return [
            'teacher_id' => null,
            'message' => $banks->isNotEmpty()
                ? 'Belum ada bank Evaluasi Akhir valid. Bank harus memiliki tepat 15 soal pilihan ganda A–D lengkap dan terpublikasi.'
                : 'Belum ada soal Evaluasi Akhir yang diterbitkan Guru di sekolah ini.',
            'source' => 'none',
        ];
    }

    public function resolveManagementTeacherId(User $teacher): ?int
    {
        if (!$this->schoolAccess->isAuthorizedIpaTeacher($teacher)) {
            return null;
        }

        $schoolIdentity = $this->schoolAccess->identityKey($teacher->sekolah);
        if ($schoolIdentity === '') {
            return null;
        }

        $setting = $this->settingsAvailable()
            ? DB::table(self::SETTINGS_TABLE)
            ->where('school_identity', $schoolIdentity)
            ->first()
            : null;
        if ($setting) {
            return $this->schoolIpaTeacherId(
                $teacher,
                (int) $setting->active_teacher_id
            );
        }

        $legacyTeacherId = config('app.evaluation_default_teacher_id');
        if ($legacyTeacherId !== null && $legacyTeacherId !== '') {
            return $this->schoolIpaTeacherId($teacher, (int) $legacyTeacherId);
        }

        $banks = $this->candidatesFor($teacher);
        $readyBanks = $banks->where('ready', true)->values();
        if ($readyBanks->count() === 1) {
            return (int) $readyBanks->first()['teacher_id'];
        }

        if ($banks->count() === 1) {
            return (int) $banks->first()['teacher_id'];
        }

        if ($banks->contains('teacher_id', (int) $teacher->id)) {
            return (int) $teacher->id;
        }

        if ($banks->isNotEmpty()) {
            return null;
        }

        $managerTeacherId = config('app.evaluation_manager_teacher_id');
        if ($managerTeacherId !== null && $managerTeacherId !== '') {
            return $this->schoolIpaTeacherId($teacher, (int) $managerTeacherId);
        }

        return (int) $teacher->id;
    }

    private function schoolIpaTeacherId(User $reference, int $teacherId): ?int
    {
        $selectedTeacher = User::query()
            ->where('role', 'guru')
            ->find($teacherId);

        if (
            !$selectedTeacher
            || !$this->schoolAccess->isIpaTeacher($selectedTeacher)
            || !$this->schoolAccess->sameSchool($reference, $selectedTeacher)
        ) {
            return null;
        }

        return (int) $selectedTeacher->id;
    }

    public function isDesignatedTeacher(User $teacher): bool
    {
        $designatedId = config('app.evaluation_manager_teacher_id');

        return $this->schoolAccess->isAuthorizedIpaTeacher($teacher)
            && $designatedId !== null
            && $designatedId !== ''
            && (int) $designatedId === (int) $teacher->id
            && $this->schoolAccess->identityKey($teacher->sekolah) !== '';
    }

    public function canManageOwnBank(User $teacher): bool
    {
        if (
            !$this->schoolAccess->isAuthorizedIpaTeacher($teacher)
            || $this->schoolAccess->identityKey($teacher->sekolah) === ''
        ) {
            return false;
        }

        if ($this->isDesignatedTeacher($teacher)) {
            return true;
        }

        if (DB::table('evaluation_questions')
            ->where('user_id', $teacher->id)
            ->exists()
        ) {
            return true;
        }

        if ($this->settingsAvailable()) {
            $schoolIdentity = $this->schoolAccess->identityKey($teacher->sekolah);
            if (DB::table(self::SETTINGS_TABLE)
                ->where('school_identity', $schoolIdentity)
                ->where('active_teacher_id', $teacher->id)
                ->exists()
            ) {
                return true;
            }
        }

        $legacyTeacherId = config('app.evaluation_default_teacher_id');

        return $legacyTeacherId !== null
            && $legacyTeacherId !== ''
            && (int) $legacyTeacherId === (int) $teacher->id;
    }

    public function activateForSchool(User $manager, int $teacherId): void
    {
        $this->requireSettingsSchema();
        abort_unless(
            $this->isDesignatedTeacher($manager),
            403,
            'Hanya Guru penanggung jawab yang ditunjuk yang dapat menetapkan bank aktif.'
        );

        $schoolIdentity = $this->schoolAccess->identityKey($manager->sekolah);
        abort_if(
            $schoolIdentity === '',
            422,
            'Sekolah Guru penanggung jawab belum terverifikasi.'
        );

        $selectedTeacher = User::query()
            ->where('role', 'guru')
            ->findOrFail($teacherId);
        abort_unless(
            $this->schoolAccess->isIpaTeacher($selectedTeacher)
                && $this->schoolAccess->sameSchool($manager, $selectedTeacher),
            404
        );

        if (!$this->isReady($this->questions($teacherId))) {
            throw ValidationException::withMessages([
                'teacher_id' => 'Bank Guru yang dipilih belum memuat tepat 15 soal pilihan ganda A–D yang lengkap dan terpublikasi.',
            ]);
        }

        $now = now();
        DB::table(self::SETTINGS_TABLE)->upsert(
            [[
                'school_identity' => $schoolIdentity,
                'active_teacher_id' => $teacherId,
                'updated_by' => $manager->id,
                'created_at' => $now,
                'updated_at' => $now,
            ]],
            ['school_identity'],
            ['active_teacher_id', 'updated_by', 'updated_at']
        );
    }
}
