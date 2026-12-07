<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Contracts\Auth\PasswordBroker;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Mockery;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

class AuthPasswordResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_forgot_and_reset_password_flow(): void
    {
        config(['mail.default' => 'smtp']);
        Notification::fake();

        $user = User::create([
            'full_name' => 'Mahasiswa Uji',
            'nim' => '2505551009',
            'email' => 'uji@student.unud.ac.id',
            'password' => 'PasswordLama123!',
        ]);

        $this->postJson('/api/auth/forgot-password', ['email' => 'uji@student.unud.ac.id'])
            ->assertOk()
            ->assertJsonPath('success', true);

        $capturedToken = null;
        Notification::assertSentTo($user, ResetPasswordNotification::class, function ($notification) use (&$capturedToken) {
            $capturedToken = $notification->token;
            return true;
        });

        $this->assertNotNull($capturedToken);

        // Token salah harus ditolak
        $this->postJson('/api/auth/reset-password', [
            'token' => 'token-tidak-valid',
            'email' => 'uji@student.unud.ac.id',
            'password' => 'PasswordBaru123!',
            'password_confirmation' => 'PasswordBaru123!',
        ])->assertStatus(422);

        // Token valid berhasil mengganti password
        $this->postJson('/api/auth/reset-password', [
            'token' => $capturedToken,
            'email' => 'uji@student.unud.ac.id',
            'password' => 'PasswordBaru123!',
            'password_confirmation' => 'PasswordBaru123!',
        ])->assertOk()->assertJsonPath('success', true);

        $user->refresh();
        $this->assertTrue(Hash::check('PasswordBaru123!', $user->password));
        $this->assertDatabaseMissing('getdone_password_reset_tokens', ['email' => 'uji@student.unud.ac.id']);
    }

    public function test_forgot_password_explains_when_email_delivery_is_not_configured(): void
    {
        // Tanpa MAIL_MAILER di .env, Laravel hanya menulis email ke log; pengguna tidak boleh diberi tahu "email terkirim".
        config(['mail.default' => 'log']);
        Notification::fake();
        $user = User::create(['full_name' => 'Mahasiswa Uji', 'email' => 'uji@student.unud.ac.id', 'password' => 'PasswordLama123!']);

        $this->postJson('/api/auth/forgot-password', ['email' => 'uji@student.unud.ac.id'])
            ->assertStatus(503)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'mail_not_configured');

        Notification::assertNothingSentTo($user);
    }

    public function test_forgot_password_reports_smtp_failure_instead_of_success(): void
    {
        config(['mail.default' => 'smtp']);
        $broker = Mockery::mock(PasswordBroker::class);
        $broker->shouldReceive('sendResetLink')->once()->andThrow(new TransportException('Failed to authenticate on SMTP server'));
        Password::shouldReceive('broker')->andReturn($broker);

        $this->postJson('/api/auth/forgot-password', ['email' => 'uji@student.unud.ac.id'])
            ->assertStatus(503)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'mail_send_failed');
    }
}
