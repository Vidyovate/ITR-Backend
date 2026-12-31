<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\LoginEvent;
use App\Models\User;
use App\Services\Auth\OtpService;
use App\Tax\Corporate\CorporateDefaults;
use App\Services\FilingService;
use App\Support\Bi;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function __construct(private FilingService $filings, private OtpService $otp)
    {
    }

    private static function passwordRule(): Password
    {
        return Password::min(8)->letters()->numbers();
    }

    private static function verificationOn(): bool
    {
        return (bool) config('taxsaathi.security.require_email_verification', true);
    }

    private function tokenPayload(Request $request, User $user, ?string $device = null): array
    {
        $user->forceFill(['last_login_at' => now()])->save();
        LoginEvent::record($request, 'login', $user);

        return [
            'user' => new UserResource($user),
            'token' => $user->createToken($device ?: 'api')->plainTextToken,
            'token_type' => 'Bearer',
            'expires_in_minutes' => config('sanctum.expiration'),
        ];
    }

    /** Send a code; returns null when sent, or a response (cool-down / mail error). */
    private function sendCode(User $user, string $purpose): ?\Illuminate\Http\JsonResponse
    {
        try {
            $r = $this->otp->send($user->email, $purpose, $user->name);
        } catch (\RuntimeException) {
            return $this->fail(Bi::t('The code email could not be sent. Please try again in a minute.', 'कोड वाला ईमेल नहीं भेजा जा सका। कृपया एक मिनट बाद फिर कोशिश करें।'), 503, ['code' => 'mail_failed']);
        }

        return null;
    }

    private static function otpError(string $status): array
    {
        return match ($status) {
            'expired' => Bi::t('This code has expired. Please ask for a new one.', 'यह कोड पुराना हो गया है। कृपया नया कोड मँगाएँ।'),
            'too_many' => Bi::t('Too many wrong codes. Please ask for a new one.', 'बहुत बार गलत कोड डाला गया। कृपया नया कोड मँगाएँ।'),
            default => Bi::t('The code is incorrect.', 'कोड गलत है।'),
        };
    }

    private static function lockKey(User $user): string
    {
        return 'login-lock:' . $user->id;
    }

    /** Step 0: register with name, PAN, DOB, mobile, email. A 6-digit code is emailed; the account works after it is confirmed. */
    public function register(Request $request)
    {
        $request->merge(['pan' => strtoupper(trim((string) $request->input('pan'))), 'email' => strtolower(trim((string) $request->input('email'))), 'name' => trim((string) $request->input('name'))]);
        // 4th letter of the PAN decides the taxpayer type (see App\Tax\EntityKinds)
        $kind = CorporateDefaults::kindFromPan((string) $request->input('pan')) ?? 'individual';
        $request->merge(['registration_no' => strtoupper(trim((string) $request->input('registration_no')))]);
        $v = $request->validate([
            'name' => $kind === 'individual'
                ? ['required', 'string', 'min:2', 'max:125', 'regex:/^[\pL .\'-]+$/u']
                : ['required', 'string', 'min:2', 'max:125', 'regex:/^[\pL0-9 .,&()\'\/-]+$/u'],
            'email' => ['required', 'email:rfc', 'max:190', 'unique:users,email'],
            'mobile' => ['required', 'regex:/^[6-9][0-9]{9}$/', 'unique:users,mobile'],
            'pan' => ['required', 'regex:/^[A-Z]{3}[PHCFABJLT][A-Z][0-9]{4}[A-Z]$/', 'unique:users,pan'],
            'registration_no' => match ($kind) {
                'company' => ['nullable', 'regex:/^[LU][0-9]{5}[A-Z]{2}[0-9]{4}[A-Z]{3}[0-9]{6}$/'],
                'firm' => ['nullable', 'regex:/^[A-Z]{3}-[0-9]{4}$/'],
                default => ['nullable', 'regex:/^[A-Z0-9\/\-. ]{2,30}$/'],
            },
            'dob' => ['required', 'date', 'before:today', 'after:1900-01-01'],
            'password' => ['required', 'confirmed', 'max:128', self::passwordRule()],
            'preferred_language' => ['nullable', Rule::in(['en', 'hi'])],
            'device_name' => ['nullable', 'string', 'max:60'],
        ], [
            'name.regex' => $kind === 'individual' ? 'Name can contain only letters, spaces, dots and hyphens.' : 'Name can contain letters, numbers, spaces and . , & ( ) \' / -',
            'pan.regex' => 'PAN must look like ABCPE1234F. The 4th letter must be P (individual), H (HUF), C (company), F (firm / LLP), A (AOP / society), B (BOI), J (artificial juridical person), L (local authority) or T (trust) — government (G) PANs are not supported yet.',
            'registration_no.regex' => match ($kind) { 'company' => 'CIN must be 21 characters, e.g. U72200KA2019PTC123456.', 'firm' => 'LLPIN must look like AAB-1234.', default => 'Registration number can have letters, digits, / - . and spaces (up to 30).' },
            'pan.unique' => 'An account with this PAN already exists. Please log in.',
            'email.unique' => 'An account with this email already exists. Please log in.',
            'mobile.unique' => 'An account with this mobile number already exists. Please log in.',
            'mobile.regex' => 'Mobile must be a 10-digit Indian number.',
        ]);
        $user = User::create([
            'name' => $v['name'], 'email' => $v['email'], 'mobile' => $v['mobile'], 'pan' => $v['pan'], 'dob' => $v['dob'],
            'entity_type' => $kind, 'registration_no' => ($v['registration_no'] ?? '') ?: null,
            'password' => $v['password'], 'preferred_language' => $v['preferred_language'] ?? 'en',
        ]);
        $filing = $this->filings->create($user);

        if (!self::verificationOn()) {
            $user->forceFill(['email_verified_at' => now()])->save();

            return $this->ok(['filing_id' => $filing->id] + $this->tokenPayload($request, $user, $v['device_name'] ?? null),
                Bi::t('Account created. Your return for the current filing year is ready to start.', 'खाता बन गया। इस साल का रिटर्न शुरू करने के लिए तैयार है।'), 201);
        }

        $mailError = $this->sendCode($user, 'verify');

        return $this->ok([
            'needs_verification' => true,
            'email' => $user->email,
            'mail_failed' => $mailError !== null,
        ], $mailError
            ? Bi::t('Account created, but the code email could not be sent. Tap "Resend code".', 'खाता बन गया, पर कोड वाला ईमेल नहीं जा सका। "कोड फिर भेजें" दबाएँ।')
            : Bi::t('Account created. We have emailed a 6-digit code to ' . $user->email . ' — enter it to continue.', 'खाता बन गया। ' . $user->email . ' पर 6 अंकों का कोड भेजा गया है — आगे बढ़ने के लिए उसे डालें।'), 201);
    }

    /** Confirm the emailed code → account verified and logged in. */
    public function verifyEmail(Request $request)
    {
        $v = $request->validate([
            'email' => ['required', 'email', 'max:190'],
            'otp' => ['required', 'digits:6'],
            'device_name' => ['nullable', 'string', 'max:60'],
        ]);
        $user = User::where('email', strtolower(trim($v['email'])))->first();
        $status = $user ? $this->otp->verify($user->email, 'verify', $v['otp']) : 'invalid';
        if ($status !== 'ok') {
            LoginEvent::record($request, 'otp_failed', $user, $v['email']);
            throw ValidationException::withMessages(['otp' => [self::otpError($status)['en']]]);
        }
        $user->forceFill(['email_verified_at' => $user->email_verified_at ?? now()])->save();
        RateLimiter::clear(self::lockKey($user));
        LoginEvent::record($request, 'otp_verified', $user);

        return $this->ok(['filing_id' => $user->filings()->latest('id')->value('id')] + $this->tokenPayload($request, $user, $v['device_name'] ?? null), Bi::t('Email verified. Welcome!', 'ईमेल वेरिफ़ाई हो गया। स्वागत है!'));
    }

    /** Send the code again. Same answer whether or not the email exists (no account discovery). */
    public function resendCode(Request $request)
    {
        $v = $request->validate([
            'email' => ['required', 'email', 'max:190'],
            'purpose' => ['nullable', Rule::in(['verify', 'reset'])],
        ]);
        $purpose = $v['purpose'] ?? 'verify';
        $user = User::where('email', strtolower(trim($v['email'])))->first();
        if ($user && ($purpose === 'reset' || !$user->email_verified_at)) {
            if ($err = $this->sendCode($user, $purpose)) {
                return $err;
            }
        }

        return $this->ok(['resend_after' => (int) config('taxsaathi.security.otp_resend_seconds')],
            Bi::t('If this email is registered, a new code has been sent. Please check your inbox (and spam folder).', 'अगर यह ईमेल रजिस्टर्ड है, तो नया कोड भेज दिया गया है। कृपया इनबॉक्स (और स्पैम फ़ोल्डर) देखें।'));
    }

    /** Forgot password → a reset code is emailed. */
    public function forgotPassword(Request $request)
    {
        $request->merge(['purpose' => 'reset']);

        return $this->resendCode($request);
    }

    /** Reset the password with the emailed code. Logs out every device. */
    public function resetPassword(Request $request)
    {
        $v = $request->validate([
            'email' => ['required', 'email', 'max:190'],
            'otp' => ['required', 'digits:6'],
            'password' => ['required', 'confirmed', 'max:128', self::passwordRule()],
        ]);
        $user = User::where('email', strtolower(trim($v['email'])))->first();
        $status = $user ? $this->otp->verify($user->email, 'reset', $v['otp']) : 'invalid';
        if ($status !== 'ok') {
            LoginEvent::record($request, 'otp_failed', $user, $v['email']);
            throw ValidationException::withMessages(['otp' => [self::otpError($status)['en']]]);
        }
        $user->forceFill(['password' => $v['password'], 'email_verified_at' => $user->email_verified_at ?? now()])->save();
        $user->tokens()->delete();
        RateLimiter::clear(self::lockKey($user));
        LoginEvent::record($request, 'password_reset', $user);

        return $this->ok(null, Bi::t('Password changed. Please log in with your new password.', 'पासवर्ड बदल गया। कृपया नए पासवर्ड से लॉग-इन करें।'));
    }

    /** Login with email OR mobile OR PAN + password. 5 wrong passwords lock the account for 15 minutes. */
    public function login(Request $request)
    {
        $v = $request->validate([
            'login' => ['required_without:email', 'string', 'max:190'],
            'email' => ['nullable', 'string', 'max:190'],
            'password' => ['required', 'string', 'max:128'],
            'device_name' => ['nullable', 'string', 'max:60'],
        ]);
        $login = trim((string) ($v['login'] ?? $v['email']));
        $user = User::query()
            ->where('email', strtolower($login))
            ->orWhere('mobile', preg_replace('/\D/', '', $login) ?: '-')
            ->orWhere('pan', strtoupper($login))
            ->first();

        $cfg = config('taxsaathi.security');
        if ($user && RateLimiter::tooManyAttempts(self::lockKey($user), $cfg['login_max_attempts'])) {
            $min = max(1, (int) ceil(RateLimiter::availableIn(self::lockKey($user)) / 60));
            LoginEvent::record($request, 'locked', $user, $login);

            return $this->fail(Bi::t("Too many wrong passwords. This account is locked for $min more minute(s). You can also reset your password.", "बहुत बार गलत पासवर्ड। यह खाता अभी $min मिनट के लिए लॉक है। आप पासवर्ड रीसेट भी कर सकते हैं।"), 429, ['code' => 'locked', 'retry_after_minutes' => $min]);
        }

        if (!$user || !Hash::check($v['password'], $user->password)) {
            $left = null;
            if ($user) {
                RateLimiter::hit(self::lockKey($user), $cfg['login_lock_minutes'] * 60);
                $left = max(0, $cfg['login_max_attempts'] - RateLimiter::attempts(self::lockKey($user)));
            } else {
                static $dummy;
                $dummy ??= Hash::make('timing-equaliser');
                Hash::check($v['password'], $dummy);   // same response time whether or not the account exists
            }
            LoginEvent::record($request, 'failed', $user, $login);
            $msg = 'Email / mobile / PAN or password is incorrect.';
            if ($left !== null && $left <= 2) {
                $msg .= $left > 0 ? " $left attempt(s) left before the account is locked for {$cfg['login_lock_minutes']} minutes." : " The account is now locked for {$cfg['login_lock_minutes']} minutes.";
            }
            throw ValidationException::withMessages(['login' => [$msg]]);
        }
        RateLimiter::clear(self::lockKey($user));

        if (self::verificationOn() && !$user->email_verified_at) {
            LoginEvent::record($request, 'unverified', $user, $login);
            $mailError = $this->sendCode($user, 'verify');

            return $this->fail(Bi::t('Please verify your email first. We have sent a 6-digit code to ' . $user->email . '.', 'पहले अपना ईमेल वेरिफ़ाई करें। ' . $user->email . ' पर 6 अंकों का कोड भेजा गया है।'), 403, ['code' => 'email_unverified', 'email' => $user->email, 'mail_failed' => $mailError !== null]);
        }

        return $this->ok($this->tokenPayload($request, $user, $v['device_name'] ?? null), Bi::t('Welcome back!', 'फिर से स्वागत है!'));
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()?->delete();

        return $this->ok(null, Bi::t('Logged out.', 'लॉग-आउट हो गए।'));
    }

    public function logoutAll(Request $request)
    {
        $request->user()->tokens()->delete();
        LoginEvent::record($request, 'logout_all', $request->user());

        return $this->ok(null, Bi::t('Logged out from all devices.', 'सभी डिवाइस से लॉग-आउट हो गए।'));
    }

    public function me(Request $request)
    {
        return $this->ok(new UserResource($request->user()));
    }

    /** Recent sign-ins of this account (last 20), so the user can spot anything unusual. */
    public function logins(Request $request)
    {
        return $this->ok(LoginEvent::where('user_id', $request->user()->id)->latest('id')->limit(20)
            ->get(['event', 'ip', 'user_agent', 'created_at']));
    }

    public function update(Request $request)
    {
        $user = $request->user();
        if ($request->has('pan')) {
            $request->merge(['pan' => strtoupper(trim((string) $request->input('pan')))]);
        }
        if ($request->has('email')) {
            $request->merge(['email' => strtolower(trim((string) $request->input('email')))]);
        }
        $v = $request->validate([
            'name' => ['sometimes', 'string', 'min:2', 'max:125', $user->kind() === 'individual' ? 'regex:/^[\pL .\'-]+$/u' : 'regex:/^[\pL0-9 .,&()\'\/-]+$/u'],
            'email' => ['sometimes', 'email:rfc', 'max:190', Rule::unique('users', 'email')->ignore($user->id)],
            'mobile' => ['sometimes', 'regex:/^[6-9][0-9]{9}$/', Rule::unique('users', 'mobile')->ignore($user->id)],
            // the PAN may be corrected, but not to another kind of taxpayer (company ↔ individual)
            'pan' => ['sometimes', 'regex:/^[A-Z]{3}' . (\App\Tax\EntityKinds::letter($user->kind()) ?? 'P') . '[A-Z][0-9]{4}[A-Z]$/', Rule::unique('users', 'pan')->ignore($user->id)],
            'dob' => ['sometimes', 'date', 'before:today', 'after:1900-01-01'],
            'preferred_language' => ['sometimes', Rule::in(['en', 'hi'])],
        ]);
        if (isset($v['pan']) && $v['pan'] !== $user->pan && $user->documents()->exists()) {
            throw ValidationException::withMessages(['pan' => ['PAN cannot be changed after documents have been uploaded. Remove the documents first, or contact support.']]);
        }
        $emailChanged = isset($v['email']) && $v['email'] !== $user->email;
        $user->update($v);
        if (isset($v['pan'])) {
            foreach ($user->filings as $f) {            // keep every return on the account PAN
                $f->personal = array_merge($f->personal ?? [], ['pan' => $v['pan']]);
                $f->save();
            }
        }
        if ($emailChanged && self::verificationOn()) {
            $user->forceFill(['email_verified_at' => null])->save();
            $this->sendCode($user, 'verify');

            return $this->ok(new UserResource($user->fresh()), Bi::t('Profile updated. Please verify your new email with the code we sent — you will need it at your next login.', 'प्रोफ़ाइल अपडेट हो गई। भेजे गए कोड से अपना नया ईमेल वेरिफ़ाई करें — अगले लॉग-इन पर इसकी ज़रूरत होगी।'));
        }

        return $this->ok(new UserResource($user->fresh()), Bi::t('Profile updated.', 'प्रोफ़ाइल अपडेट हो गई।'));
    }

    /** Change password; every other device is logged out. */
    public function password(Request $request)
    {
        $v = $request->validate([
            'current_password' => ['required', 'current_password:sanctum'],
            'password' => ['required', 'confirmed', 'max:128', 'different:current_password', self::passwordRule()],
        ]);
        $user = $request->user();
        $user->update(['password' => $v['password']]);
        $current = $user->currentAccessToken()?->id;
        $user->tokens()->when($current, fn ($q) => $q->where('id', '!=', $current))->delete();
        LoginEvent::record($request, 'password_changed', $user);

        return $this->ok(null, Bi::t('Password changed. You have been logged out on all other devices.', 'पासवर्ड बदल गया। बाकी सभी डिवाइस से लॉग-आउट कर दिया गया है।'));
    }
}
