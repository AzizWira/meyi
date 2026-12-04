<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Socialite\Facades\Socialite;

class AuthController extends Controller
{
    public function register(Request $r): mixed
    {
        $r->merge(['email' => strtolower((string) $r->input('email'))]);
        $data = $r->validate(['name' => 'required|string|max:100', 'email' => 'required|email|max:200|unique:users', 'password' => 'required|string|min:10|confirmed']);
        $data['email'] = strtolower($data['email']);
        $user = User::create($data);
        Auth::login($user);
        $r->session()->regenerate();
        try {
            $this->issueOtp($user->email, 'verify');
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['message' => 'Akun tersimpan. Email OTP belum terkirim; silakan kirim ulang dari halaman verifikasi.', 'next' => '/app'], 201);
        }

        return response()->json(['next' => '/app'], 201);
    }

    public function login(Request $r): mixed
    {
        $data = $r->validate(['email' => 'required|email', 'password' => 'required|string']);
        $data['email'] = strtolower($data['email']);
        if (! Auth::attempt($data, $r->boolean('remember'))) {
            throw ValidationException::withMessages(['email' => 'Email atau kata sandi belum cocok.']);
        }
        $r->session()->regenerate();

        return response()->json(['next' => $r->session()->pull('url.intended', '/app')]);
    }

    public function logout(Request $r): mixed
    {
        Auth::logout();
        $r->session()->invalidate();
        $r->session()->regenerateToken();

        return response()->json(['next' => '/']);
    }

    private function issueOtp(string $email, string $purpose): void
    {
        $code = (string) random_int(100000, 999999);
        DB::table('portal_otps')->updateOrInsert(['email' => $email, 'purpose' => $purpose], ['code' => Hash::make($code), 'attempts' => 0, 'expires_at' => now()->addMinutes(10), 'created_at' => now(), 'updated_at' => now()]);
        Mail::send('emails.portal', ['title' => $purpose === 'verify' ? 'Verifikasi email kamu' : 'Atur ulang kata sandi', 'body' => 'Masukkan kode berikut di Store Meyi. Berlaku 10 menit. Jangan bagikan kode ini kepada siapa pun.', 'code' => $code, 'actionUrl' => null], fn ($m) => $m->to($email)->subject('Kode OTP Store Meyi'));
    }

    public function requestOtp(Request $r): mixed
    {
        $r->validate(['email' => 'required|email', 'purpose' => 'required|in:verify,reset']);
        $email = strtolower($r->input('email'));
        if ($r->purpose === 'verify') {
            abort_unless($r->user() && $r->user()->email === $email, 403);
        }
        if (User::where('email', $email)->exists()) {
            try {
                $this->issueOtp($email, $r->purpose);
            } catch (\Throwable $e) {
                report($e);

                return response()->json(['message' => 'Email belum dapat dikirim. Silakan coba lagi sebentar.'], 503);
            }
        }

        return response()->json(['message' => 'Jika email terdaftar, kode OTP sudah dikirim. Periksa juga folder spam.']);
    }

    public function confirmOtp(Request $r): mixed
    {
        $r->validate(['email' => 'required|email', 'purpose' => 'required|in:verify,reset', 'code' => 'required|digits:6', 'password' => 'required_if:purpose,reset|nullable|string|min:10|confirmed']);
        $email = strtolower($r->email);
        if ($r->purpose === 'verify') {
            abort_unless($r->user() && $r->user()->email === $email, 403);
        }
        $ok = DB::transaction(function () use ($r, $email): bool {
            $otp = DB::table('portal_otps')->where('email', $email)->where('purpose', $r->purpose)->lockForUpdate()->first();
            if (! $otp || now()->greaterThan($otp->expires_at) || $otp->attempts >= 5) {
                return false;
            }
            DB::table('portal_otps')->where('id', $otp->id)->increment('attempts');
            if (! Hash::check($r->code, $otp->code)) {
                return false;
            }
            $user = User::where('email', $email)->firstOrFail();
            if ($r->purpose === 'verify') {
                $user->update(['email_verified_at' => now()]);
            } else {
                $user->update(['password' => $r->password, 'remember_token' => Str::random(60)]);
                DB::table('sessions')->where('user_id', $user->id)->delete();
            }
            DB::table('portal_otps')->where('id', $otp->id)->delete();

            return true;
        });
        if (! $ok) {
            throw ValidationException::withMessages(['code' => 'Kode salah, kedaluwarsa, atau sudah dicoba lima kali. Minta kode baru.']);
        }

        return response()->json(['message' => 'Berhasil. Silakan lanjutkan.', 'next' => $r->purpose === 'verify' ? '/app' : '/login']);
    }

    public function google(): mixed
    {
        return Socialite::driver('google')->redirect();
    }

    public function googleCallback(Request $r): mixed
    {
        try {
            $google = Socialite::driver('google')->user();
        } catch (\Throwable $e) {
            report($e);

            return redirect('/login')->with('error', 'Login Google belum berhasil. Silakan coba lagi.');
        }
        if (! ($google->user['email_verified'] ?? false)) {
            return redirect('/login')->with('error', 'Email Google belum terverifikasi.');
        }
        $email = strtolower($google->getEmail());
        $user = User::firstOrCreate(['email' => $email], ['name' => $google->getName() ?? 'Reseller', 'password' => Str::random(64), 'email_verified_at' => now()]);
        $user->update(['google_id' => $google->getId(), 'email_verified_at' => $user->email_verified_at ?? now()]);
        Auth::login($user, true);
        $r->session()->regenerate();

        return redirect()->intended('/app');
    }
}
