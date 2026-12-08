<?php

namespace App\Modules\QuickTasks\Models;

use App\Traits\Archivable;
use Illuminate\Database\Eloquent\Model;
use App\Models\User;
use App\Services\CatalogCache;

class QuickTask extends Model
{
    use Archivable;

    protected $table = 'quick_tasks';

    protected $fillable = [
        'created_by', 'assigned_to', 'title', 'description',
        'voice_record_path', 'attachment_path', 'deadline', 'completed_at', 'status',
        'estimated_hours', 'is_urgent', 'is_displaced', 'original_deadline', 'displaced_reason',
        'task_cost', 'settlement_status', 'settled_at', 'financial_transaction_id',
    ];

    protected $casts = [
        'deadline' => 'datetime',
        'completed_at' => 'datetime',
        'original_deadline' => 'datetime',
        'estimated_hours' => 'float',
        'is_urgent' => 'boolean',
        'is_displaced' => 'boolean',
        'task_cost' => 'decimal:2',
        'settled_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        $invalidate = static fn () => CatalogCache::bump(CatalogCache::DOMAIN_MANAGER_DASHBOARD);
        static::saved($invalidate);
        static::deleted($invalidate);
    }

    // علاقة صانع المهمة (المدير)
    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    // علاقة المنفذ (الموظف)
    public function assignee()
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    // علاقة سجل المراجعات والرفض (الـ Timeline)
    public function feedbackLogs()
    {
        return $this->hasMany(QuickTaskFeedbackLog::class)->latest();
    }

    public function settlementTransaction()
    {
        return $this->belongsTo(\App\Modules\Finance\Models\FinancialTransaction::class, 'financial_transaction_id');
    }
}