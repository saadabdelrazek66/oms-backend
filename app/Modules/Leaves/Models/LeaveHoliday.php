<?php

namespace App\Modules\Leaves\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class LeaveHoliday extends Model
{
    use LogsActivity;

    protected $table = 'leave_holidays';

    protected $fillable = [
        'name',
        'holiday_date',
        'year',
        'is_recurring',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'holiday_date' => 'date:Y-m-d',
            'year' => 'integer',
            'is_recurring' => 'boolean',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('LeaveHoliday')
            ->setDescriptionForEvent(fn (string $eventName) => "تم {$eventName} عطلة رسمية ({$this->name})");
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
