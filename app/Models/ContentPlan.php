<?php

namespace App\Models;

use App\Services\ActivityLogHelper;
use App\Services\CatalogCache;
use App\Traits\Archivable;
use Carbon\CarbonPeriod;
use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\Contracts\Activity;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;
use Illuminate\Database\Eloquent\SoftDeletes;

class ContentPlan extends Model
{
    protected $appends = ['is_client_approved'];

    public function getIsClientApprovedAttribute(): bool
    {
        return !is_null($this->client_approved_at);
    }

    use LogsActivity, SoftDeletes, Archivable;
    protected $fillable = [
        'name', // إضافة الاسم هنا
        'client_id',
        'plan_type',
        'total_estimated_hours',
        'requires_review',
        'status',
        'planned_delivery_date',
        'actual_delivery_date',
        'planned_review_date',
        'actual_review_date',
        'required_brief_fields',
        'planned_initial_delivery_date',
        'actual_initial_delivery_date',
        'start_date',
        'end_date',
        'reference_links',
        'final_link',
        'notes',
        'is_recurring',
        'last_recurrence_handled_at',
        'allow_client_notify_by_employee',
        'client_approved_at',
    ];

    protected $casts = [
        'planned_delivery_date' => 'datetime',
        'actual_delivery_date' => 'datetime',
        'planned_review_date' => 'datetime',
        'actual_review_date' => 'datetime',
        'reference_links' => 'array',
        'required_brief_fields' => 'array',
        'planned_initial_delivery_date' => 'datetime',
        'actual_initial_delivery_date' => 'datetime',
        'total_estimated_hours' => 'float',
        'is_recurring' => 'boolean',
        'last_recurrence_handled_at' => 'datetime',
        'allow_client_notify_by_employee' => 'boolean',
        'client_approved_at' => 'datetime',
    ];

    protected function serializeDate(\DateTimeInterface $date)
    {
        return $date->format('Y-m-d H:i:s');
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()->logOnlyDirty()->dontSubmitEmptyLogs()
            ->useLogName('ContentPlan')
            ->setDescriptionForEvent(function (string $eventName) {
                $action = ActivityLogHelper::eventActionArabic($eventName);
                $planName = $this->name ?: 'غير مسماة';
                $planId = $this->id ? " (#{$this->id})" : '';

                return "تم {$action} خطة المحتوى: «{$planName}»{$planId}";
            });
    }

    public function tapActivity(Activity $activity, string $eventName): void
    {
        $this->loadMissing('client:id,name');

        $action = ActivityLogHelper::eventActionArabic($eventName);
        $planName = $this->name ?: 'غير مسماة';
        $planId = $this->id ? " (#{$this->id})" : '';
        $activity->description = "تم {$action} خطة المحتوى: «{$planName}»{$planId}";

        ActivityLogHelper::mergeActivityProperties($activity, [
            'entity_type' => 'content_plan',
            'plan_id' => $this->id,
            'plan_name' => $this->name,
            'plan_type' => $this->plan_type,
            'client_id' => $this->client_id,
            'client_name' => $this->client?->name,
        ], [
            'subject_model' => self::class,
            'subject_id' => $this->id,
        ]);
    }

    protected static function booted()
    {
        // 1. توليد الاسم تلقائياً قبل الإنشاء
        static::creating(function ($plan) {
            $plan->name = self::generatePlanName($plan);
        });

        // 2. تحديث الاسم تلقائياً في حال تعديل (العميل، النوع، أو التواريخ)
        static::updating(function ($plan) {
            $plan->name = self::generatePlanName($plan);
        });

        // 3. إنشاء المنشورات التلقائية المبدئية (بحد أقصى 3 أيام لتجنب الزحام)
        static::created(function ($plan) {
            if ($plan->start_date && $plan->end_date) {
                $period = CarbonPeriod::create($plan->start_date, $plan->end_date);
                $posts = [];
                $limit = 3; // الحد الأقصى للأيام المبدئية التي سيتم إنشاؤها
                $count = 0;

                foreach ($period as $date) {
                    if ($count >= $limit) {
                        break; // التوقف عند الوصول للحد الأقصى
                    }

                    $posts[] = [
                        'content_plan_id' => $plan->id,
                        'target_date' => $date->format('Y-m-d'),
                        'actual_publish_status' => 'لم يتم',
                        'finance_status' => 'غير ممول',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];

                    $count++;
                }

                if (!empty($posts)) {
                    PlanPost::insert($posts);
                }
            }
        });

        $invalidate = static function (): void {
            CatalogCache::bump(CatalogCache::DOMAIN_CONTENT_PLANS_OPTIONS);
            CatalogCache::bump(CatalogCache::DOMAIN_MANAGER_DASHBOARD);
        };
        static::saved($invalidate);
        static::deleted($invalidate);
        static::restored($invalidate);
    }

    // --- دالة مساعدة لتوليد اسم الخطة بذكاء ---
    private static function generatePlanName($plan)
    {
        // جلب اسم العميل (لتجنب الأخطاء إذا لم يكن العميل موجوداً بعد)
        $clientName = 'عميل غير محدد';
        if ($plan->client_id) {
            $client = Client::find($plan->client_id);
            $clientName = $client ? $client->name : 'عميل غير محدد';
        }

        $type = $plan->plan_type ?? 'خطة';
        $start = $plan->start_date ? \Carbon\Carbon::parse($plan->start_date)->format('Y-m-d') : '';
        $end = $plan->end_date ? \Carbon\Carbon::parse($plan->end_date)->format('Y-m-d') : '';

        // النتيجة: اسم العميل - نوع الخطة (من 2026-09-01 إلى 2026-09-30)
        return "{$clientName} - {$type} (من {$start} إلى {$end})";
    }

    // علاقة الخطة بالموظفين
    public function users()
    {
        return $this->belongsToMany(User::class, 'content_plan_user')
            ->withPivot('task_role')
            ->withTimestamps();
    }

    // علاقة الخطة بعميل
    public function client()
    {
        return $this->belongsTo(Client::class);
    }

    public function reviewHistories()
    {
        return $this->hasMany(PlanReviewHistory::class)->orderBy('created_at', 'desc');
    }

    public function clientFollowUps()
    {
        return $this->hasMany(ClientFollowUp::class)->orderBy('created_at', 'desc');
    }

    public function posts()
    {
        return $this->hasMany(PlanPost::class)->orderBy('target_date', 'asc');
    }

    public function items()
    {
        return $this->hasMany(ContentPlanItem::class, 'content_plan_id')->orderBy('id');
    }
}
