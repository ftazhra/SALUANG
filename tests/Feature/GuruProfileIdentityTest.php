<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GuruProfileIdentityTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_identity_uses_the_logged_in_teachers_subject_or_falls_back_to_guru(): void
    {
        foreach (
            [
                ['ipa', 'IPA', 'Guru IPA'],
                ['penjas', 'Penjas', 'Guru Penjas'],
                ['no-subject', null, 'Guru'],
                ['blank-subject', '   ', 'Guru'],
            ] as [$username, $subject, $expectedLabel]
        ) {
            $teacher = $this->teacher($username, $subject);

            $response = $this->actingAs($teacher)
                ->get('/dashboard')
                ->assertOk();

            $this->assertMatchesRegularExpression(
                '~<small\s+id="gdTopbarRole"\s*>\s*' . preg_quote($expectedLabel, '~') . '\s*</small>~u',
                $response->getContent()
            );
        }
    }

    public function test_teacher_cannot_change_or_clear_school_and_subject_in_profile(): void
    {
        $teacher = $this->teacher('profile-subject-update', 'Ilmu Pengetahuan Alam');
        $teacher->forceFill([
            'sekolah' => 'SMP Negeri 21 Banjarmasin',
            'is_approved' => true,
        ])->save();
        $payload = [
            'name' => 'Guru Profil Baru',
            'username' => $teacher->username,
            'email' => $teacher->email,
        ];
        $this->actingAs($teacher);
        foreach (['Penjas', null] as $subject) {
            $this->patchJson('/guru/profile', $payload + ['mata_pelajaran' => $subject])
                ->assertUnprocessable()->assertJsonValidationErrors('mata_pelajaran');
        }
        foreach (['Sekolah Lain', null] as $school) {
            $this->patchJson('/guru/profile', $payload + ['sekolah' => $school])
                ->assertUnprocessable()->assertJsonValidationErrors('sekolah');
        }
        $this->patchJson('/guru/profile', $payload)
            ->assertOk()
            ->assertJsonPath('data.mata_pelajaran', 'Ilmu Pengetahuan Alam')
            ->assertJsonPath('data.sekolah', 'SMP Negeri 21 Banjarmasin');
        $this->patchJson('/guru/profile', $payload + [
            'mata_pelajaran' => $teacher->mata_pelajaran,
            'sekolah' => $teacher->sekolah,
            'is_approved' => false,
        ])->assertOk();
        $teacher->refresh();
        $this->assertSame('Guru Profil Baru', $teacher->name);
        $this->assertSame('Ilmu Pengetahuan Alam', $teacher->mata_pelajaran);
        $this->assertSame('SMP Negeri 21 Banjarmasin', $teacher->sekolah);
        $this->assertTrue((bool) $teacher->is_approved);
        $this->assertTrue(app(\App\Services\SchoolAccessService::class)->isAuthorizedIpaTeacher($teacher));
    }

    private function teacher(string $username, ?string $subject): User
    {
        return User::create([
            'name' => 'Guru ' . $username,
            'username' => $username,
            'email' => $username . '@example.test',
            'password' => 'secret123',
            'role' => 'guru',
            'mata_pelajaran' => $subject,
        ]);
    }
}
