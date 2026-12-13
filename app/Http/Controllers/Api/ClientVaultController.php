<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ChangeVaultPinRequest;
use App\Http\Requests\ClientCredentialRequest;
use App\Http\Requests\ExportClientVaultRequest;
use App\Http\Requests\RegenerateRecoveryCodesRequest;
use App\Http\Requests\ResetVaultPinRequest;
use App\Models\Client;
use App\Models\ClientCredential;
use App\Models\User;
use App\Models\VaultPlatform;
use App\Services\ClientVaultExcelExportService;
use App\Services\VaultSecurityService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class ClientVaultController extends Controller
{
    public function __construct(
        protected VaultSecurityService $vaultSecurity
    ) {}

    // 1. جلب حالة الخزنة
    public function status(Request $request)
    {
        if (!$request->user()->isManager() && !$request->user()->hasPermission('vault.view') && !$request->user()->hasPermission('vault.manage')) {
            return response()->json(['message' => 'غير مصرح لك بالوصول لخزنة العملاء.'], 403);
        }

        $owner = $this->vaultSecurity->resolvePinOwner($request->user());
        $hasPin = $owner !== null && !is_null($owner->vault_pin);
        $remaining = $this->vaultSecurity->remainingRecoveryCodesCount($owner);

        return response()->json([
            'has_pin' => $hasPin,
            'has_recovery_codes' => $remaining > 0,
            'recovery_codes_remaining' => $remaining,
            'vault_pin_updated_at' => $owner?->vault_pin_updated_at?->toIso8601String(),
            'recovery_codes_generated_at' => $owner?->vault_recovery_codes_generated_at?->toIso8601String(),
        ]);
    }

    // 2. إعداد الرقم السري لأول مرة وتوليد أكواد الاسترداد
    public function setupPin(Request $request)
    {
        $user = $request->user();
        if (!$user->isManager() && !$user->hasPermission('vault.manage')) {
            return response()->json(['message' => 'غير مصرح لك بإعداد الرقم السري للخزنة.'], 403);
        }

        if ($this->vaultSecurity->resolvePinOwner($user) !== null) {
            return response()->json([
                'message' => 'تم تعيين رمز سري للخزنة مسبقاً. يرجى استخدام خيار تغيير الرمز أو إعادة التعيين.',
            ], 422);
        }

        $request->validate(['pin' => 'required|digits:4']);

        $user->vault_pin = Hash::make($request->pin);
        $user->vault_pin_updated_at = now();
        $user->save();

        $recoveryCodes = $this->vaultSecurity->generateRecoveryCodes($user);

        activity('ClientVaultSecurity')
            ->causedBy($user)
            ->withProperties(['ip' => $request->ip()])
            ->log('قام المدير بتعيين رمز الخزنة لأول مرة وتوليد أكواد الاسترداد');

        return response()->json([
            'message' => 'تم تعيين الرقم السري للخزنة وتوليد أكواد الاسترداد بنجاح',
            'recovery_codes' => $recoveryCodes,
            'recovery_codes_remaining' => count($recoveryCodes),
        ]);
    }

    // 3. التحقق من الرقم السري مع الحماية من التخمين
    public function verifyPin(Request $request)
    {
        if (!$request->user()->isManager() && !$request->user()->hasPermission('vault.view')) {
            return response()->json(['message' => 'غير مصرح لك بالوصول لخزنة العملاء.'], 403);
        }

        $this->vaultSecurity->ensureNotRateLimited('verify', $request);

        $request->validate(['pin' => 'required|digits:4']);

        $owner = $this->vaultSecurity->resolvePinOwner($request->user());
        $targetPinHash = $owner?->vault_pin;

        if (!$targetPinHash || !Hash::check($request->pin, $targetPinHash)) {
            $this->vaultSecurity->recordFailedAttempt('verify', $request);
            return response()->json(['message' => 'الرقم السري غير صحيح'], 403);
        }

        $this->vaultSecurity->clearFailedAttempts('verify', $request);
        $remaining = $this->vaultSecurity->remainingRecoveryCodesCount($owner);

        return response()->json([
            'message' => 'تم التحقق بنجاح',
            'success' => true,
            'has_recovery_codes' => $remaining > 0,
            'recovery_codes_remaining' => $remaining,
        ]);
    }

    // 3b. تغيير رمز الـ PIN (يتطلب كلمة مرور الحساب + الرمز الحالي)
    public function changePin(ChangeVaultPinRequest $request)
    {
        $this->vaultSecurity->ensureNotRateLimited('change_pin', $request);

        $actingUser = $request->user();
        $owner = $this->vaultSecurity->resolvePinOwner($actingUser);

        if (!$owner || is_null($owner->vault_pin)) {
            return response()->json(['message' => 'لم يتم تعيين رمز سري للخزنة بعد.'], 422);
        }

        $validated = $request->validated();

        if (!Hash::check($validated['current_password'], $actingUser->password)) {
            $this->vaultSecurity->recordFailedAttempt('change_pin', $request);
            return response()->json([
                'message' => 'كلمة مرور الحساب الحالية غير صحيحة.',
                'errors' => ['current_password' => ['كلمة مرور الحساب الحالية غير صحيحة.']],
            ], 422);
        }

        if (!Hash::check($validated['current_pin'], $owner->vault_pin)) {
            $this->vaultSecurity->recordFailedAttempt('change_pin', $request);
            return response()->json([
                'message' => 'رمز الـ PIN الحالي للخزنة غير صحيح.',
                'errors' => ['current_pin' => ['رمز الـ PIN الحالي للخزنة غير صحيح.']],
            ], 422);
        }

        $this->vaultSecurity->clearFailedAttempts('change_pin', $request);
        $this->vaultSecurity->clearFailedAttempts('verify', $request);

        $owner->vault_pin = Hash::make($validated['new_pin']);
        $owner->vault_pin_updated_at = now();
        $owner->save();

        activity('ClientVaultSecurity')
            ->causedBy($actingUser)
            ->withProperties(['ip' => $request->ip(), 'owner_id' => $owner->id])
            ->log('قام المدير بتغيير رمز الخزنة بنجاح');

        return response()->json([
            'message' => 'تم تغيير رمز الخزنة بنجاح.',
            'vault_pin_updated_at' => $owner->vault_pin_updated_at?->toIso8601String(),
        ]);
    }

    // 3c. إعادة تعيين رمز الـ PIN عند النسيان باستخدام كلمة المرور وكود الاسترداد لمرة واحدة
    public function resetPin(ResetVaultPinRequest $request)
    {
        $this->vaultSecurity->ensureNotRateLimited('reset_pin', $request);

        $actingUser = $request->user();
        $owner = $this->vaultSecurity->resolvePinOwner($actingUser);

        if (!$owner || is_null($owner->vault_pin)) {
            return response()->json(['message' => 'لا يوجد رمز سري مُعيَّن حالياً لإعادة تعيينه.'], 422);
        }

        $validated = $request->validated();

        if (!Hash::check($validated['current_password'], $actingUser->password)) {
            $this->vaultSecurity->recordFailedAttempt('reset_pin', $request);
            return response()->json([
                'message' => 'كلمة مرور الحساب الحالية غير صحيحة.',
                'errors' => ['current_password' => ['كلمة مرور الحساب الحالية غير صحيحة.']],
            ], 422);
        }

        if ($this->vaultSecurity->remainingRecoveryCodesCount($owner) === 0) {
            return response()->json([
                'message' => 'لا توجد أكواد استرداد مفعلة حالياً لهذه الخزنة.',
                'errors' => ['recovery_code' => ['لا توجد أكواد استرداد مفعلة حالياً لهذه الخزنة.']],
            ], 422);
        }

        if (!$this->vaultSecurity->consumeRecoveryCode($owner, $validated['recovery_code'])) {
            $this->vaultSecurity->recordFailedAttempt('reset_pin', $request);
            activity('ClientVaultSecurity')
                ->causedBy($actingUser)
                ->withProperties(['ip' => $request->ip()])
                ->log('محاولة فاشلة لإعادة تعيين رمز الخزنة بكود استرداد غير صالح');

            return response()->json([
                'message' => 'كود الاسترداد غير صحيح أو تم استخدامه مسبقاً.',
                'errors' => ['recovery_code' => ['كود الاسترداد غير صحيح أو تم استخدامه مسبقاً.']],
            ], 422);
        }

        $this->vaultSecurity->clearFailedAttempts('reset_pin', $request);
        $this->vaultSecurity->clearFailedAttempts('verify', $request);

        $owner->vault_pin = Hash::make($validated['new_pin']);
        $owner->vault_pin_updated_at = now();
        $owner->save();

        $remaining = $this->vaultSecurity->remainingRecoveryCodesCount($owner);

        activity('ClientVaultSecurity')
            ->causedBy($actingUser)
            ->withProperties([
                'ip' => $request->ip(),
                'owner_id' => $owner->id,
                'recovery_codes_remaining' => $remaining,
            ])
            ->log('تمت إعادة تعيين رمز الخزنة بنجاح باستخدام كود استرداد');

        return response()->json([
            'message' => 'تمت إعادة تعيين رمز الخزنة بنجاح. تم إبطال كود الاسترداد المستخدم.',
            'recovery_codes_remaining' => $remaining,
            'vault_pin_updated_at' => $owner->vault_pin_updated_at?->toIso8601String(),
        ]);
    }

    // 3d. توليد أو تجديد أكواد الاسترداد (يلغي الأكواد السابقة فوراً)
    public function regenerateRecoveryCodes(RegenerateRecoveryCodesRequest $request)
    {
        $this->vaultSecurity->ensureNotRateLimited('regen_codes', $request);

        $actingUser = $request->user();
        $owner = $this->vaultSecurity->resolvePinOwner($actingUser);

        if (!$owner || is_null($owner->vault_pin)) {
            return response()->json([
                'message' => 'يرجى تعيين رمز الـ PIN للخزنة أولاً قبل توليد أكواد الاسترداد.',
            ], 422);
        }

        if (!Hash::check($request->validated('current_password'), $actingUser->password)) {
            $this->vaultSecurity->recordFailedAttempt('regen_codes', $request);
            return response()->json([
                'message' => 'كلمة مرور الحساب الحالية غير صحيحة.',
                'errors' => ['current_password' => ['كلمة مرور الحساب الحالية غير صحيحة.']],
            ], 422);
        }

        $this->vaultSecurity->clearFailedAttempts('regen_codes', $request);

        $recoveryCodes = $this->vaultSecurity->generateRecoveryCodes($owner);

        activity('ClientVaultSecurity')
            ->causedBy($actingUser)
            ->withProperties(['ip' => $request->ip(), 'owner_id' => $owner->id])
            ->log('قام المدير بتوليد مجموعة جديدة من أكواد استرداد الخزنة');

        return response()->json([
            'message' => 'تم توليد 6 أكواد استرداد جديدة. يرجى حفظها في مكان آمن لأنها لن تظهر مجدداً.',
            'recovery_codes' => $recoveryCodes,
            'recovery_codes_remaining' => count($recoveryCodes),
            'recovery_codes_generated_at' => $owner->vault_recovery_codes_generated_at?->toIso8601String(),
        ]);
    }

    // --- دالة مساعدة لحماية بيانات الخزنة ---
    public static function assertVaultUnlocked(Request $request): void
    {
        $user = $request->user();
        if (
            !$user
            || (
                !$user->isManager()
                && !$user->hasPermission('vault.view')
                && !$user->hasPermission('vault.manage')
                && !$user->hasPermission('vault.export')
            )
        ) {
            abort(403, 'غير مصرح لك بالوصول لبيانات الخزنة.');
        }

        $manager = User::where('role', 'manager')->whereNotNull('vault_pin')->first();
        $targetPinHash = $user->vault_pin ?? ($manager ? $manager->vault_pin : null);

        $pin = $request->header('X-Vault-Pin');
        if (!$pin || !$targetPinHash || !Hash::check($pin, $targetPinHash)) {
            abort(403, 'الرقم السري للخزنة مفقود أو غير صحيح');
        }
    }

    private function ensureVaultUnlocked(Request $request): void
    {
        self::assertVaultUnlocked($request);
    }

    public function index(Request $request)
    {
        $this->ensureVaultUnlocked($request);
        $clients = Client::active()
            ->select(['id', 'name', 'logo', 'phones', 'emails'])
            ->with(['credentials' => function ($q) {
                $q->active()->select(['id', 'client_id', 'platform', 'login_url', 'email', 'username', 'backup_email', 'phone', 'password', 'two_factor_notes']);
            }])
            ->get();
        $jsonData = json_encode($clients);

        $key = env('VAULT_SECRET_KEY', 'OctoSpaceSecureVaultKey2026!@#$*');
        $method = 'aes-256-cbc';

        $ivLength = openssl_cipher_iv_length($method);
        $iv = openssl_random_pseudo_bytes($ivLength);

        $encrypted = openssl_encrypt($jsonData, $method, $key, OPENSSL_RAW_DATA, $iv);

        return response()->json([
            'encrypted' => true,
            'payload' => base64_encode($encrypted),
            'iv' => base64_encode($iv)
        ]);
    }

    // 4b. جلب قائمة المنصات المتاحة مع ضمان تهيئة القائمة الافتراضية
    public function platforms(Request $request)
    {
        if (!$request->user()->isManager() && !$request->user()->hasPermission('vault.view') && !$request->user()->hasPermission('vault.manage')) {
            return response()->json(['message' => 'غير مصرح لك بالوصول لخزنة العملاء.'], 403);
        }

        if (VaultPlatform::count() === 0) {
            VaultPlatform::syncDefaultsAndExisting();
        }

        $platforms = VaultPlatform::where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'name', 'category']);

        return response()->json([
            'data' => $platforms,
        ]);
    }

    // 4c. إضافة منصة جديدة مخصصة إلى القائمة
    public function storePlatform(Request $request)
    {
        if (!$request->user()->isManager() && !$request->user()->hasPermission('vault.manage')) {
            return response()->json(['message' => 'غير مصرح لك بإضافة منصات للخزنة.'], 403);
        }

        $this->ensureVaultUnlocked($request);

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'min:2',
                'max:50',
                'regex:/^[\p{L}\p{N}][\p{L}\p{N}\s\.\-_\/&()+]+$/u',
            ],
            'category' => ['nullable', 'string', 'max:60'],
        ], [
            'name.required' => 'يرجى إدخال اسم المنصة.',
            'name.min' => 'اسم المنصة قصير جداً (الحد الأدنى حرفان).',
            'name.max' => 'اسم المنصة يتجاوز الحد الأقصى المسموح به (50 حرف).',
            'name.regex' => 'اسم المنصة يجب أن يبدأ بحرف أو رقم ولا يحتوي على رموز غير صالحة.',
        ]);

        $normalizedName = trim(preg_replace('/\s+/', ' ', $validated['name']) ?? '');
        if (mb_strlen($normalizedName) < 2) {
            return response()->json(['message' => 'اسم المنصة قصير جداً.'], 422);
        }

        $existing = VaultPlatform::whereRaw('LOWER(name) = ?', [mb_strtolower($normalizedName)])->first();
        if ($existing) {
            if (!$existing->is_active) {
                $existing->update(['is_active' => true]);
            }

            return response()->json([
                'message' => 'المنصة موجودة بالفعل في القائمة',
                'data' => $existing->only(['id', 'name', 'category']),
                'already_exists' => true,
            ], 200);
        }

        $category = trim((string) ($validated['category'] ?? '')) ?: 'مخصصة';
        $platform = VaultPlatform::ensureExists($normalizedName, $category);

        return response()->json([
            'message' => 'تمت إضافة المنصة إلى القائمة بنجاح',
            'data' => $platform->only(['id', 'name', 'category']),
            'already_exists' => false,
        ], 201);
    }

    // 5. إضافة حساب جديد لعميل
    public function store(ClientCredentialRequest $request, Client $client)
    {
        if (!$request->user()->isManager() && !$request->user()->hasPermission('vault.manage')) {
            return response()->json(['message' => 'غير مصرح لك بإضافة حسابات للخزنة.'], 403);
        }

        $this->ensureVaultUnlocked($request);
        $validated = $request->validated();
        $platform = VaultPlatform::ensureExists($validated['platform'], 'مخصصة');
        $validated['platform'] = $platform->name;

        $credential = $client->credentials()->create($validated);

        return response()->json([
            'message' => 'تم حفظ البيانات المشفرة في الخزنة بنجاح',
            'data' => $credential
        ], 201);
    }

    // 6. تعديل حساب موجود
    public function update(ClientCredentialRequest $request, ClientCredential $credential)
    {
        if (!$request->user()->isManager() && !$request->user()->hasPermission('vault.manage')) {
            return response()->json(['message' => 'غير مصرح لك بتعديل حسابات الخزنة.'], 403);
        }

        $this->ensureVaultUnlocked($request);
        $validated = $request->validated();
        $platform = VaultPlatform::ensureExists($validated['platform'], 'مخصصة');
        $validated['platform'] = $platform->name;

        $credential->update($validated);

        return response()->json([
            'message' => 'تم التحديث بنجاح',
            'data' => $credential
        ]);
    }

    // 7. حذف حساب
    public function destroy(Request $request, ClientCredential $credential)
    {
        if (!$request->user()->isManager() && !$request->user()->hasPermission('vault.manage')) {
            return response()->json(['message' => 'غير مصرح لك بحذف حسابات من الخزنة.'], 403);
        }

        $this->ensureVaultUnlocked($request);
        $credential->delete();
        return response()->json(['message' => 'تم الحذف من الخزنة بنجاح']);
    }

    // 8. تصدير بيانات الخزنة إلى ملف Excel منظم
    public function exportExcel(ExportClientVaultRequest $request, ClientVaultExcelExportService $exportService)
    {
        $user = $request->user();
        if (!$user->isManager() && !$user->hasPermission('vault.export') && !$user->hasPermission('vault.view')) {
            return response()->json(['message' => 'غير مصرح لك بتصدير بيانات خزنة العملاء.'], 403);
        }

        $this->ensureVaultUnlocked($request);
        $built = $exportService->buildWorkbook($request->validated(), $user);

        activity('ClientVaultExport')
            ->causedBy($user)
            ->withProperties([
                'scope' => $built['meta']['scope'],
                'clients_count' => $built['meta']['clients_count'],
                'credentials_count' => $built['meta']['credentials_count'],
            ])
            ->log("قام المستخدم بتصدير بيانات خزنة العملاء ({$built['meta']['scope_label']})");

        return $exportService->streamWorkbook($built);
    }
}
