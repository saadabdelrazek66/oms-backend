<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class NotificationTemplateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'template_body' => 'nullable|string|max:3000',
            'title_template' => 'nullable|string|max:255',
            'is_enabled' => 'sometimes|boolean',
        ];
    }

    public function messages(): array
    {
        return [
            'template_body.max' => 'نص القالب يتجاوز الحد الأقصى المسموح به (3000 حرف).',
            'title_template.max' => 'عنوان الإشعار يتجاوز الحد الأقصى المسموح به (255 حرف).',
            'is_enabled.boolean' => 'حالة التفعيل يجب أن تكون قيمة منطقية (نعم/لا).',
        ];
    }
}
