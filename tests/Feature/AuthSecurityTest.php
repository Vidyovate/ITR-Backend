<?php

namespace Tests\Feature;

use App\Mail\OtpMail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class AuthSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        $u = User::create([
            'name' => 'Ravi Kumar', 'email' => 'ravi@example.com', 'mobile' => '9876501234', 'pan' => 'ABCPK1234L',
            'dob' => '1990-01-01', 'password' => 'secret123',
        ]);
        $u->forceFill(['email_verified_at' => now()])->save();

        return $u;
    }

    public function test_account_locks_after_five_wrong_passwords(): void
    {
        $this->user();
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/login', ['login' => 'ravi@example.com', 'password' => 'wrong-pass1'])->assertStatus(422);
        }
        // even the right password is refused while locked
        $this->postJson('/api/v1/auth/login', ['login' => 'ABCPK1234L', 'password' => 'secret123'])
            ->assertStatus(429)->assertJsonPath('code', 'locked');
    }

    public function test_forgot_password_resets_and_logs_out_everywhere(): void
    {
        Mail::fake();
        $u = $this->user();
        $old = $u->createToken('phone')->plainTextToken;

        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'ravi@example.com'])->assertOk();
        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'nobody@example.com'])->assertOk();   // same answer, no account discovery
        $code = null;
        Mail::assertSent(OtpMail::class, function (OtpMail $m) use (&$code) {
            $code = $m->code;

            return $m->purpose === 'reset';
        });
        Mail::assertSentCount(1);

        $this->postJson('/api/v1/auth/reset-password', ['email' => 'ravi@example.com', 'otp' => $code, 'password' => 'newpass456', 'password_confirmation' => 'newpass456'])->assertOk();
        $this->getJson('/api/v1/auth/me', ['Authorization' => "Bearer $old"])->assertStatus(401);
        $this->postJson('/api/v1/auth/login', ['login' => 'ravi@example.com', 'password' => 'newpass456'])->assertOk();
    }

    public function test_password_change_logs_out_other_devices(): void
    {
        $u = $this->user();
        $other = $u->createToken('laptop')->plainTextToken;
        $mine = $u->createToken('phone')->plainTextToken;
        $this->putJson('/api/v1/auth/password', ['current_password' => 'secret123', 'password' => 'newpass456', 'password_confirmation' => 'newpass456'], ['Authorization' => "Bearer $mine"])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/auth/me', ['Authorization' => "Bearer $other"])->assertStatus(401);
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/auth/me', ['Authorization' => "Bearer $mine"])->assertOk();
    }

    public function test_security_headers_are_sent(): void
    {
        $this->getJson('/api/v1/meta')->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY');
    }
}
