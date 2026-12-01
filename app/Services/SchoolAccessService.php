<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class SchoolAccessService
{
    // Existing evaluation settings persist this legacy school identity.
    private const SMPN21_SCHOOL_IDENTITY = 'smpn21_banjarmasin';
    private const IPA_SUBJECT_IDENTITIES = ['ipa', 'ilmupengetahuanalam'];

    public function sameSchool(User $first, User $second): bool
    {
        return $this->sameSchoolNames($first->sekolah, $second->sekolah);
    }

    public function sameSchoolNames(?string $first, ?string $second): bool
    {
        $firstKey = $this->schoolAccessIdentity($first);
        $secondKey = $this->schoolAccessIdentity($second);

        return $firstKey !== '' && $secondKey !== '' && $firstKey === $secondKey;
    }

    public function constrainUsersToSchool(Builder $users, User $reference): Builder
    {
        $schoolIdentity = $this->schoolAccessIdentity($reference->sekolah);

        if ($schoolIdentity === '') {
            return $users->whereRaw('1 = 0');
        }

        return $users->whereNotNull('sekolah')
            ->whereRaw(
                $this->normalizedSchoolSqlExpression() . ' = ?',
                [$schoolIdentity]
            );
    }

    public function isIpaTeacher(User $teacher): bool
    {
        if ($teacher->role !== 'guru') {
            return false;
        }

        $subject = mb_strtolower(trim((string) $teacher->mata_pelajaran));
        $subjectIdentity = preg_replace('/[^a-z0-9]/u', '', $subject);

        return is_string($subjectIdentity)
            && in_array($subjectIdentity, self::IPA_SUBJECT_IDENTITIES, true);
    }

    public function isAuthorizedIpaTeacher(User $teacher): bool
    {
        return $this->isIpaTeacher($teacher)
            && (bool) $teacher->is_approved
            && $this->schoolAccessIdentity($teacher->sekolah) !== '';
    }

    public function constrainIpaTeachersToSchool(
        Builder $users,
        User $reference,
        bool $requireApproval = true
    ): Builder {
        if (
            $requireApproval
            && $reference->role === 'guru'
            && !$this->isAuthorizedIpaTeacher($reference)
        ) {
            return $users->whereRaw('1 = 0');
        }

        $this->constrainUsersToSchool($users, $reference);

        $users
            ->where('role', 'guru')
            ->whereRaw(
                $this->compactSqlExpression('mata_pelajaran') . ' IN (?, ?)',
                self::IPA_SUBJECT_IDENTITIES
            );

        if ($requireApproval) {
            $users->where('is_approved', true);
        }

        return $users;
    }

    public function ipaTeacherIdsInSameSchool(User $reference): array
    {
        return $this->constrainIpaTeachersToSchool(
            User::query(),
            $reference
        )
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn($id) => (int) $id)
            ->all();
    }

    // Preserve legacy own-result access; share results only for authorized IPA teachers.
    public function gradeTeacherIds(User $teacher): array
    {
        if ($teacher->role !== 'guru') {
            return [];
        }

        return $this->isAuthorizedIpaTeacher($teacher)
            ? $this->ipaTeacherIdsInSameSchool($teacher)
            : [(int) $teacher->id];
    }

    public function identityKey(?string $school): string
    {
        $normalized = mb_strtolower(trim((string) $school));
        $compact = preg_replace('/[^a-z0-9]/u', '', $normalized);

        if (in_array($compact, [
            'smpnegeri21banjarmasin',
            'smpn21banjarmasin',
            'smpn21',
        ], true)) {
            return self::SMPN21_SCHOOL_IDENTITY;
        }

        return preg_replace('/\s+/u', ' ', $normalized) ?? $normalized;
    }

    private function schoolAccessIdentity(?string $school): string
    {
        $normalized = mb_strtolower(trim((string) $school));
        $normalized = preg_replace('/[^\pL\pN]+/u', ' ', $normalized) ?? $normalized;
        $normalized = preg_replace(
            '/(?<![\pL\pN])sekolah\s+menengah\s+pertama(?![\pL\pN])/u',
            'smp',
            $normalized
        ) ?? $normalized;
        $normalized = preg_replace(
            '/(?<![\pL\pN])smp\s+negeri(?![\pL\pN])/u',
            'smpn',
            $normalized
        ) ?? $normalized;

        return preg_replace('/[^a-z0-9]/u', '', $normalized) ?? '';
    }

    private function normalizedSchoolSqlExpression(): string
    {
        $expression = $this->compactSqlExpression('sekolah');

        return "REPLACE(REPLACE({$expression}, 'sekolahmenengahpertama', 'smp'), 'smpnegeri', 'smpn')";
    }

    private function compactSqlExpression(string $column): string
    {
        $expression = "LOWER(TRIM(COALESCE({$column}, '')))";

        foreach ([' ', '.', '-', ',', '_', '/', '(', ')'] as $separator) {
            $expression = "REPLACE({$expression}, '{$separator}', '')";
        }

        return $expression;
    }
}
