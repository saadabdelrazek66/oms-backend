<?php

namespace App\Http\Requests;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class ContentPlanRequest extends FormRequest
{
    public const DELIVERY_GRACE_DAYS = 5;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('requires_review')) {
            $this->merge([
                'requires_review' => filter_var($this->requires_review, FILTER_VALIDATE_BOOLEAN),
            ]);
        }
    }

    public function rules(): array
    {
        return [
            'client_id' => 'required|exists:clients,id',
            'plan_type' => 'required|string|min:2|max:100',
            'requires_review' => 'boolean',

            // --- تواريخ بناء الخطة ---
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',

            // --- تواريخ التسليم والمراجعة (التحقق المترابط بفترة سماح 5 أيام في withValidator) ---
            'planned_delivery_date' => 'required|date',
            'planned_review_date' => 'required_if:requires_review,true|nullable|date',
            'planned_initial_delivery_date' => 'nullable|date',

            'responsible_ids' => 'nullable|array',
            'responsible_ids.*' => 'exists:users,id',

            'reviewer_ids' => 'required_if:requires_review,true|array',
            'reviewer_ids.*' => 'exists:users,id',

            'executor_ids' => 'nullable|array',
            'executor_ids.*' => 'exists:users,id',

            'final_link' => 'nullable|url|max:500',
            'notes' => 'nullable|string|max:1000',

            // السماح بمصفوفة روابط بحد أقصى 15 رابط
            'reference_links' => 'nullable|array|max:15',
            'reference_links.*' => 'required|url|max:1000',

            'required_brief_fields' => 'nullable|array',
            'required_brief_fields.*' => 'string',
            'items' => 'nullable|array',
            'items.*.item_name' => 'nullable|string|max:255',
            'items.*.name' => 'nullable|string|max:255',
            'items.*.quantity' => 'nullable|integer|min:1',
            'items.*.hours_per_unit' => 'nullable|numeric|min:0',
            'items.*.total_hours' => 'nullable|numeric|min:0',
            'items.*.unit' => 'nullable|string|max:50',
            'items.*.plan_item_estimate_id' => 'nullable',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v) {
            if ($v->errors()->isNotEmpty()) {
                return;
            }

            $existingPlan = $this->route('content_plan');
            $referenceDate = ($existingPlan && $existingPlan->created_at)
                ? $existingPlan->created_at
                : now();

            self::validateScheduleDeadlines(
                $v,
                $this->all(),
                (bool) $this->boolean('requires_review'),
                $referenceDate
            );
        });
    }

    /**
     * Validate delivery/review sequence.
     * Grace period (DELIVERY_GRACE_DAYS) starts from the plan creation date:
     * - Created early (>= grace+1 days before start): zero grace, delivery must precede start_date.
     * - Created shortly before or after start_date: allowed up to max(dayBeforeStart, createdAt + 5 days).
     */
    public static function validateScheduleDeadlines(
        Validator $validator,
        array $input,
        bool $requiresReview,
        ?CarbonInterface $referenceDate = null
    ): void {
        if (empty($input['start_date']) || empty($input['planned_delivery_date'])) {
            return;
        }

        $start = Carbon::parse((string) $input['start_date'])->startOfDay();
        $refDay = ($referenceDate ? Carbon::parse($referenceDate) : now())->startOfDay();

        $dayBeforeStart = $start->copy()->subDay()->endOfDay();
        $graceFromCreation = $refDay->copy()->addDays(self::DELIVERY_GRACE_DAYS)->endOfDay();
        $hasGrace = $graceFromCreation->gt($dayBeforeStart);
        $maxDeadline = $hasGrace ? $graceFromCreation : $dayBeforeStart;

        $delivery = Carbon::parse((string) $input['planned_delivery_date']);

        if ($delivery->gt($maxDeadline)) {
            $maxDateLabel = $maxDeadline->format('Y-m-d');
            $message = $hasGrace
                ? 'موعد التسليم النهائي يتجاوز فترة السماح (' . self::DELIVERY_GRACE_DAYS . " أيام من تاريخ إنشاء الخطة، حتى {$maxDateLabel})."
                : "بما أن الخطة أُنشئت قبل موعد بدايتها بفترة كافية، يجب أن يكون التسليم النهائي قبل بداية الخطة (حتى {$maxDateLabel} بحد أقصى).";

            $validator->errors()->add('planned_delivery_date', $message);
        }

        $review = !empty($input['planned_review_date'])
            ? Carbon::parse((string) $input['planned_review_date'])
            : null;

        if ($requiresReview && $review && $review->gte($delivery)) {
            $validator->errors()->add(
                'planned_review_date',
                'موعد المراجعة الداخلية يجب أن يكون قبل موعد التسليم النهائي.'
            );
        } elseif (!$requiresReview && $review && $review->gte($delivery)) {
            $validator->errors()->add(
                'planned_review_date',
                'موعد المراجعة الداخلية يجب أن يكون قبل موعد التسليم النهائي.'
            );
        }

        if (!empty($input['planned_initial_delivery_date'])) {
            $initial = Carbon::parse((string) $input['planned_initial_delivery_date']);
            if ($requiresReview && $review) {
                if ($initial->gte($review)) {
                    $validator->errors()->add(
                        'planned_initial_delivery_date',
                        'موعد التسليم الابتدائي يجب أن يكون قبل موعد المراجعة الداخلية.'
                    );
                }
            } elseif ($initial->gte($delivery)) {
                $validator->errors()->add(
                    'planned_initial_delivery_date',
                    'موعد التسليم الابتدائي يجب أن يكون قبل موعد التسليم النهائي.'
                );
            }
        }
    }

    public function messages(): array
    {
        return [
            'client_id.required' => 'يرجى اختيار العميل المستهدف للخطة.',
            'client_id.exists' => 'العميل المحدد غير موجود في النظام.',

            'plan_type.required' => 'نوع الخطة مطلوب.',
            'plan_type.max' => 'نوع الخطة طويل جداً.',

            // --- رسائل تواريخ الخطة ---
            'start_date.required' => 'تاريخ بداية الخطة مطلوب لبناء الجدول.',
            'start_date.date' => 'صيغة تاريخ البداية غير صحيحة.',
            'end_date.required' => 'تاريخ نهاية الخطة مطلوب لبناء الجدول.',
            'end_date.date' => 'صيغة تاريخ النهاية غير صحيحة.',
            'end_date.after_or_equal' => 'تاريخ النهاية لا يمكن أن يكون قبل تاريخ البداية.',

            // --- رسائل التسليم والمراجعة ---
            'planned_delivery_date.required' => 'موعد التسليم النهائي مطلوب.',
            'planned_delivery_date.date' => 'صيغة تاريخ التسليم غير صحيحة.',

            'planned_review_date.required_if' => 'موعد إنهاء المراجعة مطلوب طالما تم تفعيل خيار المراجعة الداخلية.',
            'planned_review_date.date' => 'صيغة تاريخ المراجعة غير صحيحة.',
            'planned_initial_delivery_date.date' => 'صيغة تاريخ التسليم الابتدائي غير صحيحة.',

            'reviewer_ids.required_if' => 'يرجى تحديد مراجع واحد على الأقل طالما تم تفعيل خيار المراجعة الداخلية.',

            'responsible_ids.*.exists' => 'أحد المسؤولين المحددين غير موجود في النظام.',
            'reviewer_ids.*.exists' => 'أحد المراجعين المحددين غير موجود في النظام.',
            'executor_ids.*.exists' => 'أحد المنفذين المحددين غير موجود في النظام.',

            'final_link.url' => 'رابط البلان غير صالح (تأكد أنه يبدأ بـ http:// أو https://).',
            'notes.max' => 'الملاحظات طويلة جداً (الحد الأقصى 1000 حرف).',

            'reference_links.array' => 'الروابط المرجعية يجب أن تكون قائمة.',
            'reference_links.max' => 'لا يمكنك إضافة أكثر من 15 رابط مرجعي للخطة الواحدة.',
            'reference_links.*.required' => 'رابط المرجع لا يمكن أن يكون فارغاً.',
            'reference_links.*.url' => 'أحد الروابط المرجعية غير صالح (تأكد أنه يبدأ بـ http:// أو https://).',
            'reference_links.*.max' => 'أحد الروابط المرجعية المدخلة طويل جداً.',
        ];
    }
}
