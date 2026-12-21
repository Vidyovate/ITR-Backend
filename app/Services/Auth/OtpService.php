<?php

namespace App\Services\Auth;

use App\Mail\OtpMail;
use App\Models\EmailOtp;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * One-time codes sent by email (SMTP from .env). Codes are stored hashed, expire after
 * OTP_TTL_MINUTES, allow 5 wrong tries and can be re-sent once a minute.
 */
class OtpService
{
    /** @return array{sent:bool, wait:int} wait = seconds before a new code may be sent */
    public function send(string $email, string $purpose, string $name = ''): array
    {
        $cfg = config('taxsaathi.security');
        $email = strtolower(trim($email));
        $row = EmailOtp::where('email', $email)->where('purpose', $purpose)->first();
        if ($row && $row->last_sent_at && $row->last_sent_at->diffInSeconds(now()) < $cfg['otp_resend_seconds']) {
            return ['sent' => false, 'wait' => (int) ($cfg['otp_resend_seconds'] - $row->last_sent_at->diffInSeconds(now()))];
        }
        $code = str_pad((string) random_int(0, 10 ** $cfg['otp_length'] - 1), $cfg['otp_length'], '0', STR_PAD_LEFT);
        EmailOtp::updateOrCreate(['email' => $email, 'purpose' => $purpose], [
            'code_hash' => Hash::make($code),
            'attempts' => 0,
            'expires_at' => now()->addMinutes($cfg['otp_ttl_minutes']),
            'last_sent_at' => now(),
        ]);
        try {
            Mail::to($email)->send(new OtpMail($code, $purpose, $cfg['otp_ttl_minutes'], $name));
        } catch (\Throwable $e) {
            Log::error('OTP email could not be sent', ['email' => $email, 'error' => $e->getMessage()]);
            EmailOtp::where('email', $email)->where('purpose', $purpose)->delete();
            throw new \RuntimeException('mail_failed');
        }

        return ['sent' => true, 'wait' => (int) $cfg['otp_resend_seconds']];
    }

    /** @return string ok | invalid | expired | too_many */
    public function verify(string $email, string $purpose, string $code): string
    {
        $email = strtolower(trim($email));
        $row = EmailOtp::where('email', $email)->where('purpose', $purpose)->first();
        if (!$row) {
            return 'invalid';
        }
        if ($row->expires_at->isPast()) {
            $row->delete();

            return 'expired';
        }
        if ($row->attempts >= config('taxsaathi.security.otp_max_attempts')) {
            $row->delete();

            return 'too_many';
        }
        if (!Hash::check(trim($code), $row->code_hash)) {
            $row->increment('attempts');

            return 'invalid';
        }
        $row->delete();

        return 'ok';
    }
}
