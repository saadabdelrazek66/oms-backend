<?php

namespace App\Http\Requests;

use App\Http\Controllers\Api\ClientVaultController;
use App\Models\ClientCredential;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class ExportClientVaultRequest extends FormRequest
{
    public const SCOPE_ALL = 'all';
    public const SCOPE_CLIENTS = 'clients';
    public const SCOPE_CREDENTIALS = 'credentials';

    public function authorize(): bool
    {
        // Enforce Vault permission + X-Vault-Pin BEFORE rules/withValidator query database state
        ClientVaultController::assertVaultUnlocked($this);

        return true;
    }

    protected function prepareForValidation(): void
    {
        $updates = [];

        if ($this->has('scope') && is_string($this->scope)) {
            $updates['scope'] = strtolower(trim($this->scope));
        }

        if ($this->has('client_ids') && is_array($this->client_ids)) {
            $updates['client_ids'] = array_values(array_unique(array_filter(
                array_map(static fn ($id) => is_numeric($id) ? (int) $id : null, $this->client_ids),
                static fn ($id) => $id !== null && $id > 0
            )));
        }

        if ($this->has('credential_ids') && is_array($this->credential_ids)) {
            $updates['credential_ids'] = array_values(array_unique(array_filter(
                array_map(static fn ($id) => is_numeric($id) ? (int) $id : null, $this->credential_ids),
                static fn ($id) => $id !== null && $id > 0
            )));
        }

        if ($this->has('client_id') && ($this->client_id === '' || $this->client_id === null)) {
            $updates['client_id'] = null;
        }

        if (!empty($updates)) {
            $this->merge($updates);
        }
    }

    public function rules(): array
    {
        return [
            'scope' => [
                'required',
                'string',
                Rule::in([self::SCOPE_ALL, self::SCOPE_CLIENTS, self::SCOPE_CREDENTIALS]),
            ],
            'client_ids' => [
                'nullable',
                'required_if:scope,' . self::SCOPE_CLIENTS,
                'array',
                'min:1',
                'max:500',
            ],
            'client_ids.*' => ['required', 'integer', 'distinct', 'exists:clients,id'],
            'client_id' => ['nullable', 'integer', 'exists:clients,id'],
            'credential_ids' => [
                'nullable',
                'required_if:scope,' . self::SCOPE_CREDENTIALS,
                'array',
                'min:1',
                'max:500',
            ],
            'credential_ids.*' => ['required', 'integer', 'distinct', 'exists:client_credentials,id'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $scope = (string) $this->input('scope');

            if ($scope === self::SCOPE_ALL) {
                if (!ClientCredential::query()->exists()) {
                    $validator->errors()->add('scope', 'لا توجد أي حسابات مسجلة في خزنة العملاء للتصدير حالياً.');
                }
                return;
            }

            if ($scope === self::SCOPE_CLIENTS) {
                $clientIds = $this->input('client_ids', []);
                if (!ClientCredential::whereIn('client_id', $clientIds)->exists()) {
                    $validator->errors()->add('client_ids', 'العملاء المحددون لا يحتوي أي منهم على حسابات مسجلة للتصدير.');
                }
                return;
            }

            if ($scope === self::SCOPE_CREDENTIALS) {
                $credentialIds = $this->input('credential_ids', []);
                $clientId = $this->input('client_id');

                if ($clientId !== null) {
                    $belongsToOther = ClientCredential::whereIn('id', $credentialIds)
                        ->where('client_id', '!=', (int) $clientId)
                        ->exists();

                    if ($belongsToOther) {
                        $validator->errors()->add('credential_ids', 'بعض الحسابات المختارة لا تتبع العميل المحدد.');
                    }
                }
            }
        });
    }

    public function messages(): array
    {
        return [
            'scope.required' => 'يرجى تحديد نطاق التصدير المطلوب.',
            'scope.in' => 'نطاق التصدير غير صالح (المتاح: الكل، عملاء محددون، أو حسابات محددة).',
            'client_ids.required_if' => 'يرجى اختيار عميل واحد على الأقل للتصدير.',
            'client_ids.min' => 'يرجى اختيار عميل واحد على الأقل للتصدير.',
            'client_ids.max' => 'الحد الأقصى للعملاء في التصدير الواحد هو 500 عميل.',
            'client_ids.*.exists' => 'أحد العملاء المختارين غير موجود في النظام.',
            'client_id.exists' => 'العميل المحدد غير موجود في النظام.',
            'credential_ids.required_if' => 'يرجى تحديد حساب واحد على الأقل للتصدير.',
            'credential_ids.min' => 'يرجى تحديد حساب واحد على الأقل للتصدير.',
            'credential_ids.max' => 'الحد الأقصى للحسابات في التصدير الواحد هو 500 حساب.',
            'credential_ids.*.exists' => 'أحد الحسابات المختارة غير موجود أو تم حذفه.',
        ];
    }
}
