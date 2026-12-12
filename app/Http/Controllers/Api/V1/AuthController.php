<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\FilingService;
use App\Support\Bi;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function __construct(private FilingService $filings)
    {
    }

    /** Step 0: register with name, PAN, DOB, mobile, email. A filing for the default tax year is created. */
    public function register(Request $request)
    {
        $request->merge(['pan' => strtoupper((string) $request->input('pan')), 'email' => strtolower((string) $request->input('email'))]);
        $v = $request->validate([
            'name' => ['required', 'string', 'max:125'],
            'email' => ['required', 'email', 'max:190', 'unique:users,email'],
            'mobile' => ['required', 'regex:/^[6-9][0-9]{9}$/', 'unique:users,mobile'],
            'pan' => ['required', 'regex:/^[A-Z]{3}P[A-Z][0-9]{4}[A-Z]$/', 'unique:users,pan'],
            'dob' => ['required', 'date', 'before:today', 'after:1900-01-01'],
            'password' => ['required', 'confirmed', Password::min(8)->letters()->numbers()],
            'preferred_language' => ['nullable', Rule::in(['en', 'hi'])],
            'device_name' => ['nullable', 'string', 'max:60'],
        ], [
            'pan.regex' => 'PAN must look like ABCPE1234F (4th letter "P" for individuals).',
            'mobile.regex' => 'Mobile must be a 10-digit Indian number.',
        ]);
        $user = User::create([
            'name' => $v['name'], 'email' => $v['email'], 'mobile' => $v['mobile'], 'pan' => $v['pan'], 'dob' => $v['dob'],
            'password' => $v['password'], 'preferred_language' => $v['preferred_language'] ?? 'en', 'last_login_at' => now(),
        ]);
        $filing = $this->filings->create($user);
        $token = $user->createToken($v['device_name'] ?? 'api')->plainTextToken;

        return $this->ok([
            'user' => new UserResource($user),
            'token' => $token,
            'token_type' => 'Bearer',
            'filing_id' => $filing->id,
        ], Bi::t('Account created. Your return for the current filing year is ready to start.', 'खाता बन गया। इस साल का रिटर्न शुरू करने के लिए तैयार है।'), 201);
    }

    /** Login with email OR mobile OR PAN + password. */
    public function login(Request $request)
    {
        $v = $request->validate([
            'login' => ['required_without:email', 'string'],
            'email' => ['nullable', 'string'],
            'password' => ['required', 'string'],
            'device_name' => ['nullable', 'string', 'max:60'],
        ]);
        $login = trim((string) ($v['login'] ?? $v['email']));
        $user = User::query()
            ->where('email', strtolower($login))
            ->orWhere('mobile', preg_replace('/\D/', '', $login) ?: '-')
            ->orWhere('pan', strtoupper($login))
            ->first();
        if (!$user || !Hash::check($v['password'], $user->password)) {
            throw ValidationException::withMessages(['login' => ['Email / mobile / PAN or password is incorrect.']]);
        }
        $user->forceFill(['last_login_at' => now()])->save();

        return $this->ok([
            'user' => new UserResource($user),
            'token' => $user->createToken($v['device_name'] ?? 'api')->plainTextToken,
            'token_type' => 'Bearer',
        ], Bi::t('Welcome back!', 'फिर से स्वागत है!'));
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()?->delete();

        return $this->ok(null, Bi::t('Logged out.', 'लॉग-आउट हो गए।'));
    }

    public function logoutAll(Request $request)
    {
        $request->user()->tokens()->delete();

        return $this->ok(null, Bi::t('Logged out from all devices.', 'सभी डिवाइस से लॉग-आउट हो गए।'));
    }

    public function me(Request $request)
    {
        return $this->ok(new UserResource($request->user()));
    }

    public function update(Request $request)
    {
        $user = $request->user();
        if ($request->has('pan')) {
            $request->merge(['pan' => strtoupper((string) $request->input('pan'))]);
        }
        $v = $request->validate([
            'name' => ['sometimes', 'string', 'max:125'],
            'email' => ['sometimes', 'email', 'max:190', Rule::unique('users', 'email')->ignore($user->id)],
            'mobile' => ['sometimes', 'regex:/^[6-9][0-9]{9}$/', Rule::unique('users', 'mobile')->ignore($user->id)],
            'pan' => ['sometimes', 'regex:/^[A-Z]{3}P[A-Z][0-9]{4}[A-Z]$/', Rule::unique('users', 'pan')->ignore($user->id)],
            'dob' => ['sometimes', 'date', 'before:today'],
            'preferred_language' => ['sometimes', Rule::in(['en', 'hi'])],
        ]);
        $user->update($v);

        return $this->ok(new UserResource($user->fresh()), Bi::t('Profile updated.', 'प्रोफ़ाइल अपडेट हो गई।'));
    }

    public function password(Request $request)
    {
        $v = $request->validate([
            'current_password' => ['required', 'current_password:sanctum'],
            'password' => ['required', 'confirmed', Password::min(8)->letters()->numbers()],
        ]);
        $request->user()->update(['password' => $v['password']]);

        return $this->ok(null, Bi::t('Password changed.', 'पासवर्ड बदल गया।'));
    }
}
