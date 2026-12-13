<?php

namespace App\Services;

use App\Models\Client;
use App\Models\ContentPlan;
use App\Models\PlanPost;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;

class SystemLogPresenter
{
    /**
     * Human-readable Arabic field labels for non-technical users.
     *
     * @var array<string, string>
     */
    private const FIELD_LABELS = [
        'name' => 'الاسم',
        'title' => 'العنوان',
        'description' => 'الوصف',
        'status' => 'الحالة',
        'client_id' => 'العميل',
        'content_plan_id' => 'خطة المحتوى',
        'plan_type' => 'نوع الخطة',
        'start_date' => 'تاريخ بداية الخطة',
        'end_date' => 'تاريخ نهاية الخطة',
        'requires_review' => 'يتطلب مراجعة',
        'total_estimated_hours' => 'إجمالي الساعات التقديرية',
        'planned_delivery_date' => 'موعد التسليم المخطط',
        'actual_delivery_date' => 'موعد التسليم الفعلي',
        'planned_review_date' => 'موعد المراجعة المخطط',
        'actual_review_date' => 'موعد المراجعة الفعلي',
        'planned_initial_delivery_date' => 'موعد التسليم المبدئي المخطط',
        'actual_initial_delivery_date' => 'موعد التسليم المبدئي الفعلي',
        'required_brief_fields' => 'الحقول الإلزامية في الـ Brief',
        'reference_links' => 'روابط المراجع',
        'final_link' => 'رابط التسليم النهائي',
        'notes' => 'الملاحظات',
        'note' => 'ملاحظة',
        'is_recurring' => 'خطة متكررة',
        'allow_client_notify_by_employee' => 'السماح بإشعار العميل من الموظف',
        'client_approved_at' => 'تاريخ اعتماد العميل',
        'post_type' => 'نوع المنشور',
        'target_date' => 'تاريخ النشر المخطط',
        'actual_publish_status' => 'حالة النشر الفعلي',
        'actual_publish_date' => 'تاريخ النشر الفعلي',
        'publish_time' => 'توقيت النشر',
        'publishing_platform' => 'منصة النشر',
        'published_links' => 'روابط النشر',
        'designer_id' => 'المنفذ / المصمم',
        'reviewer_id' => 'المراجع',
        'reviewer_ids' => 'المراجعون',
        'reviewers_statuses' => 'حالات المراجعين',
        'execution_started_at' => 'بدء التنفيذ',
        'deadline' => 'الديدلاين',
        'original_deadline' => 'الديدلاين الأصلي',
        'estimated_hours' => 'الساعات التقديرية',
        'department_review_status' => 'مراجعة القسم',
        'department_approval_status' => 'مراجعة القسم',
        'department_approved_at' => 'وقت اعتماد القسم',
        'manager_approval_status' => 'اعتماد المدير',
        'manager_approved_at' => 'وقت اعتماد المدير',
        'ad_platform' => 'منصة الإعلان',
        'finance_status' => 'حالة التمويل',
        'finance_cost' => 'تكلفة التمويل',
        'finance_days' => 'أيام التمويل',
        'objective' => 'الهدف',
        'detailed_idea' => 'شرح الفكرة تفصيلياً',
        'caption' => 'النص (Caption)',
        'tov' => 'نبرة الصوت (TOV)',
        'call_to_action' => 'الدعوة لاتخاذ إجراء (CTA)',
        'hashtags' => 'الهاشتاجات',
        'reference_link' => 'رابط المرجع',
        'delivery_links' => 'روابط التسليم',
        'delivered_at' => 'وقت التسليم',
        'final_delivered_at' => 'وقت التسليم النهائي',
        'is_urgent' => 'منشور عاجل',
        'is_displaced' => 'تم ترحيله',
        'locked_fields' => 'الحقول المقفلة',
        'rejection_history' => 'سجل رفض القسم',
        'manager_rejection_history' => 'سجل رفض المدير',
        'assigned_to' => 'المنفذ المكلف',
        'due_date' => 'موعد التسليم',
        'priority' => 'الأولوية',
        'archived_at' => 'تاريخ الأرشفة',
        'deleted_at' => 'تاريخ الحذف',
    ];

    private const USER_ID_FIELDS = ['designer_id', 'reviewer_id', 'assigned_to', 'user_id', 'sales_rep_id', 'archived_by'];
    private const BOOLEAN_FIELDS = ['requires_review', 'is_recurring', 'allow_client_notify_by_employee', 'is_urgent', 'is_displaced'];

    /**
     * Format a paginated/collection batch of Activity logs using batched relation lookups (no N+1).
     *
     * @param  Collection<int, Activity>  $logs
     * @return Collection<int, array<string, mixed>>
     */
    public function presentCollection(Collection $logs): Collection
    {
        $lookups = $this->hydrateLookups($logs, false);

        return $logs->map(fn (Activity $log) => $this->presentOne($log, $lookups, false));
    }

    /**
     * Format a single Activity log with full human diff and technical trace for the details modal.
     *
     * @return array<string, mixed>
     */
    public function presentDetail(Activity $log): array
    {
        $lookups = $this->hydrateLookups(collect([$log]), true);

        return $this->presentOne($log, $lookups, true);
    }

    /**
     * @param  Collection<int, Activity>  $logs
     * @return array{plans: Collection, posts: Collection, users: Collection, clients: Collection}
     */
    private function hydrateLookups(Collection $logs, bool $includeFieldLookups): array
    {
        $postIds = [];
        $planIds = [];
        $userIds = [];
        $clientIds = [];

        foreach ($logs as $log) {
            $props = $this->extractPropertiesArray($log);
            $context = is_array($props['context'] ?? null) ? $props['context'] : [];
            $attrs = is_array($props['attributes'] ?? null) ? $props['attributes'] : [];
            $old = is_array($props['old'] ?? null) ? $props['old'] : [];

            if ($log->subject_type === PlanPost::class && $log->subject_id) {
                $postIds[] = (int) $log->subject_id;
            } elseif ($log->subject_type === ContentPlan::class && $log->subject_id) {
                $planIds[] = (int) $log->subject_id;
            }

            if (!empty($context['post_id'])) {
                $postIds[] = (int) $context['post_id'];
            }
            foreach ([$context['plan_id'] ?? null, $attrs['content_plan_id'] ?? null, $old['content_plan_id'] ?? null] as $pid) {
                if (is_numeric($pid)) {
                    $planIds[] = (int) $pid;
                }
            }

            if ($includeFieldLookups) {
                foreach ([$attrs, $old] as $bag) {
                    foreach (self::USER_ID_FIELDS as $key) {
                        if (!empty($bag[$key]) && is_numeric($bag[$key])) {
                            $userIds[] = (int) $bag[$key];
                        }
                    }
                    if (!empty($bag['reviewer_ids']) && is_array($bag['reviewer_ids'])) {
                        foreach ($bag['reviewer_ids'] as $rid) {
                            if (is_numeric($rid)) {
                                $userIds[] = (int) $rid;
                            }
                        }
                    }
                    if (!empty($bag['client_id']) && is_numeric($bag['client_id'])) {
                        $clientIds[] = (int) $bag['client_id'];
                    }
                }
            }
        }

        $posts = !empty($postIds)
            ? PlanPost::whereIn('id', array_values(array_unique($postIds)))
                ->get(['id', 'content_plan_id', 'post_type', 'target_date', 'objective'])
                ->keyBy('id')
            : collect();

        foreach ($posts as $post) {
            if ($post->content_plan_id) {
                $planIds[] = (int) $post->content_plan_id;
            }
        }

        $plans = !empty($planIds)
            ? ContentPlan::withTrashed()
                ->with('client:id,name')
                ->whereIn('id', array_values(array_unique($planIds)))
                ->get(['id', 'name', 'plan_type', 'client_id'])
                ->keyBy('id')
            : collect();

        $users = !empty($userIds)
            ? User::withTrashed()
                ->whereIn('id', array_values(array_unique($userIds)))
                ->get(['id', 'name'])
                ->keyBy('id')
            : collect();

        $clients = !empty($clientIds)
            ? Client::withTrashed()
                ->whereIn('id', array_values(array_unique($clientIds)))
                ->get(['id', 'name'])
                ->keyBy('id')
            : collect();

        return [
            'posts' => $posts,
            'plans' => $plans,
            'users' => $users,
            'clients' => $clients,
        ];
    }

    /**
     * @param  array{plans: Collection, posts: Collection, users: Collection, clients: Collection}  $lookups
     * @return array<string, mixed>
     */
    private function presentOne(Activity $log, array $lookups, bool $withDetails): array
    {
        $props = $this->extractPropertiesArray($log);
        $context = $this->resolveContext($log, $props, $lookups);
        $description = $this->humanizeDescription($log, $context);
        $causerRole = $log->causer?->role;
        if ($causerRole instanceof \BackedEnum) {
            $causerRole = $causerRole->value;
        }

        $hasDetails = !empty($props) || !is_null($log->subject_id) || !empty($context);

        $item = [
            'id' => $log->id,
            'description' => $description,
            'raw_description' => $log->description,
            'module' => $log->log_name,
            'event' => $log->event ?? 'custom',
            'causer' => $log->causer ? $log->causer->name : 'النظام',
            'causer_role' => $causerRole ?: 'system',
            'causer_id' => $log->causer_id,
            'subject_type' => $log->subject_type,
            'subject_short' => $log->subject_type ? class_basename($log->subject_type) : null,
            'subject_id' => $log->subject_id,
            'context' => $context,
            'has_details' => $hasDetails,
            'created_at' => $log->created_at?->format('Y-m-d h:i:s A'),
            'time_human' => $log->created_at?->diffForHumans(),
        ];

        if ($withDetails) {
            $item['changes'] = $this->buildHumanChanges($props, $lookups);
            $item['technical'] = $this->buildTechnicalPayload($log, $props);
            $item['properties'] = $log->properties;
        } else {
            $item['technical'] = [
                'subject_short' => $item['subject_short'],
                'subject_id' => $log->subject_id,
                'endpoint' => $props['technical']['endpoint'] ?? null,
                'method' => $props['technical']['method'] ?? null,
            ];
        }

        return $item;
    }

    /**
     * Resolve plan_id, plan_name, post_id, post_type, client_name across both new and legacy logs.
     *
     * @param  array<string, mixed>  $props
     * @param  array{plans: Collection, posts: Collection, users: Collection, clients: Collection}  $lookups
     * @return array<string, mixed>
     */
    private function resolveContext(Activity $log, array $props, array $lookups): array
    {
        $stored = is_array($props['context'] ?? null) ? $props['context'] : [];
        $attrs = is_array($props['attributes'] ?? null) ? $props['attributes'] : [];
        $old = is_array($props['old'] ?? null) ? $props['old'] : [];

        $postId = $stored['post_id']
            ?? ($log->subject_type === PlanPost::class ? $log->subject_id : null);
        $post = $postId ? ($lookups['posts']->get((int) $postId) ?? null) : null;

        $planId = $stored['plan_id']
            ?? ($log->subject_type === ContentPlan::class ? $log->subject_id : null)
            ?? $post?->content_plan_id
            ?? ($attrs['content_plan_id'] ?? $old['content_plan_id'] ?? null);
        $plan = $planId ? ($lookups['plans']->get((int) $planId) ?? null) : null;

        $planName = $stored['plan_name']
            ?? $plan?->name
            ?? ($log->subject_type === ContentPlan::class ? ($attrs['name'] ?? $old['name'] ?? null) : null);

        $postType = $stored['post_type']
            ?? $post?->post_type
            ?? ($attrs['post_type'] ?? $old['post_type'] ?? null);

        $targetDate = $stored['target_date']
            ?? ($post?->target_date instanceof \DateTimeInterface ? $post->target_date->format('Y-m-d') : ($post?->target_date ? substr((string) $post->target_date, 0, 10) : null));

        $objectiveExcerpt = $stored['objective_excerpt']
            ?? ($post?->objective ? Str::limit(strip_tags((string) $post->objective), 80) : null);

        $clientName = $stored['client_name'] ?? $plan?->client?->name;

        return array_filter([
            'entity_type' => $stored['entity_type']
                ?? ($log->subject_type === PlanPost::class ? 'plan_post' : ($log->subject_type === ContentPlan::class ? 'content_plan' : null)),
            'plan_id' => is_numeric($planId) ? (int) $planId : $planId,
            'plan_name' => $planName,
            'plan_type' => $stored['plan_type'] ?? $plan?->plan_type,
            'client_name' => $clientName,
            'post_id' => is_numeric($postId) ? (int) $postId : $postId,
            'post_type' => $postType,
            'target_date' => $targetDate,
            'objective_excerpt' => $objectiveExcerpt,
        ], static fn ($value) => $value !== null && $value !== '');
    }

    /**
     * Rewrite mixed English/vague historical log descriptions into clear Arabic for managers.
     *
     * @param  array<string, mixed>  $context
     */
    private function humanizeDescription(Activity $log, array $context): string
    {
        $raw = (string) ($log->description ?? '');
        $event = (string) ($log->event ?? '');
        $actionAr = ActivityLogHelper::eventActionArabic($event);

        if ($log->subject_type === PlanPost::class || $log->log_name === 'PlanPost') {
            $postId = $context['post_id'] ?? $log->subject_id;
            $planName = $context['plan_name'] ?? null;
            $planId = $context['plan_id'] ?? null;
            $isGenericLegacy = Str::contains($raw, ['created', 'updated', 'deleted', 'restored'])
                || $raw === ''
                || (!empty($planName) && !Str::contains($raw, (string) $planName));

            if ($isGenericLegacy) {
                $postPart = $postId ? "#{$postId}" : '';
                $typePart = !empty($context['post_type']) ? " ({$context['post_type']})" : '';
                $planPart = $planName
                    ? " في خطة «{$planName}»" . ($planId ? " (#{$planId})" : '')
                    : ($planId ? " في الخطة (#{$planId})" : '');

                return trim("تم {$actionAr} المنشور {$postPart}{$typePart}{$planPart}");
            }
        }

        if ($log->subject_type === ContentPlan::class || $log->log_name === 'ContentPlan') {
            $planId = $context['plan_id'] ?? $log->subject_id;
            $planName = $context['plan_name'] ?? null;
            $isGenericLegacy = Str::contains($raw, ['created', 'updated', 'deleted', 'restored'])
                || $raw === ''
                || (!empty($planName) && !Str::contains($raw, (string) $planName));

            if ($isGenericLegacy) {
                $namePart = $planName ? "«{$planName}»" : 'غير مسماة';
                $idPart = $planId ? " (#{$planId})" : '';

                return "تم {$actionAr} خطة المحتوى: {$namePart}{$idPart}";
            }
        }

        // General clean-up of mixed English verbs in legacy model descriptions across other modules
        $translated = preg_replace_callback(
            '/\b(created|updated|deleted|restored)\b/i',
            static fn (array $matches) => ActivityLogHelper::eventActionArabic($matches[1]),
            $raw
        );

        return $translated ?: $raw;
    }

    /**
     * Build clean human-readable + raw field changes array for details modal.
     *
     * @param  array<string, mixed>  $props
     * @param  array{plans: Collection, posts: Collection, users: Collection, clients: Collection}  $lookups
     * @return array<int, array<string, mixed>>
     */
    private function buildHumanChanges(array $props, array $lookups): array
    {
        $attrs = is_array($props['attributes'] ?? null) ? $props['attributes'] : [];
        $old = is_array($props['old'] ?? null) ? $props['old'] : [];

        $keys = array_values(array_unique(array_merge(array_keys($old), array_keys($attrs))));
        if (empty($keys)) {
            return [];
        }

        $changes = [];
        foreach ($keys as $key) {
            $oldVal = $old[$key] ?? null;
            $newVal = $attrs[$key] ?? null;
            $hasOld = array_key_exists($key, $old);

            $changes[] = [
                'field' => $key,
                'label' => self::FIELD_LABELS[$key] ?? $key,
                'has_old' => $hasOld,
                'old_display' => $hasOld ? $this->formatDisplayValue($key, $oldVal, $lookups) : null,
                'new_display' => $this->formatDisplayValue($key, $newVal, $lookups),
                'old_raw' => $oldVal,
                'new_raw' => $newVal,
            ];
        }

        return $changes;
    }

    /**
     * @param  array{plans: Collection, posts: Collection, users: Collection, clients: Collection}  $lookups
     */
    private function formatDisplayValue(string $key, mixed $value, array $lookups): string
    {
        if (is_null($value) || $value === '') {
            return 'غير محدد';
        }

        if (is_bool($value) || (in_array($key, self::BOOLEAN_FIELDS, true) && ($value === 0 || $value === 1 || $value === '0' || $value === '1'))) {
            return filter_var($value, FILTER_VALIDATE_BOOLEAN) ? 'نعم' : 'لا';
        }

        if (in_array($key, self::USER_ID_FIELDS, true) && is_numeric($value)) {
            $user = $lookups['users']->get((int) $value);
            return $user ? "{$user->name} (#{$value})" : "#{$value}";
        }

        if ($key === 'reviewer_ids' && is_array($value)) {
            if (empty($value)) {
                return 'لا يوجد';
            }
            return collect($value)->map(function ($id) use ($lookups) {
                $user = is_numeric($id) ? $lookups['users']->get((int) $id) : null;
                return $user ? "{$user->name} (#{$id})" : (string) $id;
            })->implode('، ');
        }

        if ($key === 'client_id' && is_numeric($value)) {
            $client = $lookups['clients']->get((int) $value);
            return $client ? "{$client->name} (#{$value})" : "#{$value}";
        }

        if ($key === 'content_plan_id' && is_numeric($value)) {
            $plan = $lookups['plans']->get((int) $value);
            return $plan ? "{$plan->name} (#{$value})" : "#{$value}";
        }

        if (is_array($value)) {
            if (empty($value)) {
                return 'فارغ';
            }
            if (array_is_list($value)) {
                return collect($value)->map(fn ($v) => is_scalar($v) ? (string) $v : json_encode($v, JSON_UNESCAPED_UNICODE))->implode('، ');
            }

            return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return (string) $value;
    }

    /**
     * @param  array<string, mixed>  $props
     * @return array<string, mixed>
     */
    private function buildTechnicalPayload(Activity $log, array $props): array
    {
        $tech = is_array($props['technical'] ?? null) ? $props['technical'] : [];

        return array_filter([
            'log_id' => $log->id,
            'event' => $log->event ?? 'custom',
            'module' => $log->log_name,
            'subject_type' => $log->subject_type,
            'subject_short' => $log->subject_type ? class_basename($log->subject_type) : null,
            'subject_id' => $log->subject_id,
            'batch_uuid' => $log->batch_uuid,
            'causer_type' => $log->causer_type,
            'causer_id' => $log->causer_id,
            'source' => $tech['source'] ?? 'legacy',
            'method' => $tech['method'] ?? null,
            'endpoint' => $tech['endpoint'] ?? null,
            'route_name' => $tech['route_name'] ?? null,
            'ip' => $tech['ip'] ?? null,
            'user_agent' => $tech['user_agent'] ?? null,
        ], static fn ($value) => $value !== null && $value !== '');
    }

    /**
     * @return array<string, mixed>
     */
    private function extractPropertiesArray(Activity $log): array
    {
        $props = $log->properties;
        if ($props instanceof Collection) {
            return $props->toArray();
        }

        return is_array($props) ? $props : [];
    }
}
