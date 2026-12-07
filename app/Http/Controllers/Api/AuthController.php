<?php
namespace App\Http\Controllers\Api;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Illuminate\Validation\ValidationException;

class AuthController extends ApiController
{
    public function register(Request $request)
    {
        $data = $request->validate([
            'full_name' => ['required', 'string', 'min:2', 'max:160'],
            'nim' => ['required', 'string', 'min:4', 'max:32'],
            'email' => ['required', 'email', 'max:255', 'unique:getdone_users,email'],
            'password' => ['required', 'string', 'min:8', 'max:255'],
            'university' => ['nullable', 'string', 'max:200'],
        ]);
        $data['full_name'] = trim($data['full_name']);
        $data['nim'] = trim($data['nim']);
        $data['email'] = mb_strtolower(trim($data['email']));
        $user = User::create($data);
        $token = $user->createToken('getdone-web')->plainTextToken;
        return $this->ok(['access_token' => $token, 'token_type' => 'Bearer', 'user' => $user], 'Akun berhasil dibuat.', 201);
    }
    public function login(Request $request)
    {
        $data = $request->validate(['email' => ['required', 'email'], 'password' => ['required', 'string']]);
        $user = User::where('email', mb_strtolower(trim($data['email'])))->first();
        if (! $user || ! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages(['email' => ['Email atau kata sandi tidak sesuai.']]);
        }
        $token = $user->createToken('getdone-web')->plainTextToken;
        return $this->ok(['access_token' => $token, 'token_type' => 'Bearer', 'user' => $user], 'Login berhasil.');
    }
    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()?->delete();
        return $this->ok(null, 'Logout berhasil.');
    }

    public function forgotPassword(Request $request)
    {
        $data = $request->validate(['email' => ['required', 'email']]);
        $email = mb_strtolower(trim($data['email']));

        // Mailer "log"/"array" hanya menyimpan email di server, tidak benar-benar mengirimkannya.
        if (in_array(config('mail.default'), ['log', 'array'], true)) {
            return $this->mailUnavailable(
                'mail_not_configured',
                'Pengiriman email belum dikonfigurasi di server (MAIL_MAILER). Hubungi pengelola GetDone.'
            );
        }

        try {
            Password::broker()->sendResetLink(['email' => $email]);
        } catch (TransportExceptionInterface $e) {
            Log::error('Gagal mengirim email reset kata sandi.', ['error' => $e->getMessage()]);

            return $this->mailUnavailable(
                'mail_send_failed',
                'Email reset kata sandi gagal dikirim. Coba lagi beberapa saat lagi atau hubungi pengelola GetDone.'
            );
        }

        return $this->ok(null, 'Jika email terdaftar, tautan reset kata sandi telah dikirim ke email Anda.');
    }

    public function resetPassword(Request $request)
    {
        $data = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => ['required', 'string', 'min:8', 'max:255', 'confirmed'],
        ]);
        $data['email'] = mb_strtolower(trim($data['email']));

        $status = Password::broker()->reset(
            $data,
            function (User $user, string $password) {
                $user->forceFill(['password' => $password])->save();
                $user->tokens()->delete();
            }
        );

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages([
                'token' => ['Token reset kata sandi tidak valid atau sudah kedaluwarsa.'],
            ]);
        }

        return $this->ok(null, 'Kata sandi berhasil diperbarui. Silakan masuk dengan kata sandi baru.');
    }

    private function mailUnavailable(string $code, string $message)
    {
        return response()->json(['success' => false, 'code' => $code, 'message' => $message], 503);
    }
}
