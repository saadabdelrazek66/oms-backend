<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthService
{
    public function login(array $credentials, bool $remember = false)
    {
        if (!auth('web')->attempt($credentials)) {
            abort(401, 'البريد الإلكتروني أو كلمة المرور غير صحيحة.');
        }

        $user = auth('web')->user();
        if ($user && method_exists($user, 'isArchived') && $user->isArchived()) {
            auth('web')->logout();
            abort(403, 'هذا الحساب مؤرشف ولا يمكنه تسجيل الدخول. يرجى مراجعة الإدارة.');
        }

        $user->append('permission_codes');

        activity('Auth')
            ->causedBy($user)
            ->log('تسجيل دخول للنظام');

        $expiration = $remember ? now()->addYears(1) : now()->addHours(12);

        $token = $user->createToken('auth_token', ['*'], $expiration)->plainTextToken;

        return [
            'user' => $user,
            'token' => $token,
        ];
    }

    public function logout($user)
    {
        activity('Auth')
            ->causedBy($user)
            ->log('تسجيل خروج من النظام');

        $user->currentAccessToken()->delete();
    }
}
