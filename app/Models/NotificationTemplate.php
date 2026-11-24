<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class NotificationTemplate extends Model
{
    use HasFactory;

    protected $fillable = [
        'key',
        'group',
        'name_ar',
        'description_ar',
        'channel',
        'title_template',
        'default_title',
        'template_body',
        'default_body',
        'available_placeholders',
        'required_placeholders',
        'is_enabled',
        'sort_order',
    ];

    protected $casts = [
        'available_placeholders' => 'array',
        'required_placeholders' => 'array',
        'is_enabled' => 'boolean',
        'sort_order' => 'integer',
    ];

    protected $appends = [
        'effective_body',
        'effective_title',
    ];

    /**
     * إبطال الكاش التلقائي عند التعديل أو الحفظ
     */
    protected static function booted(): void
    {
        static::saved(function (NotificationTemplate $template) {
            Cache::forget("notification_template_{$template->key}");
            Cache::forget('notification_templates_all');
            Cache::forget("notification_templates_group_{$template->group}");
        });

        static::deleted(function (NotificationTemplate $template) {
            Cache::forget("notification_template_{$template->key}");
            Cache::forget('notification_templates_all');
            Cache::forget("notification_templates_group_{$template->group}");
        });
    }

    /**
     * استرجاع النص الفعال للقالب (مع حماية الرجوع للافتراضي إذا كان النص فارغاً)
     */
    public function getEffectiveBodyAttribute(): string
    {
        return !empty($this->template_body) ? $this->template_body : ($this->default_body ?? '');
    }

    /**
     * استرجاع العنوان الفعال لإشعارات النظام
     */
    public function getEffectiveTitleAttribute(): ?string
    {
        return !empty($this->title_template) ? $this->title_template : $this->default_title;
    }

    /**
     * استعادة النص الأصلي المصنعي للقالب
     */
    public function resetToDefault(): bool
    {
        $this->template_body = $this->default_body;
        $this->title_template = $this->default_title;
        return $this->save();
    }

    /**
     * فلترة حسب المجموعة
     */
    public function scopeByGroup($query, string $group)
    {
        return $query->where('group', $group);
    }

    /**
     * فلترة القوالب المفعلة فقط
     */
    public function scopeEnabled($query)
    {
        return $query->where('is_enabled', true);
    }

    /**
     * الترتيب المنظم
     */
    public function scopeOrdered($query)
    {
        return $query->orderBy('sort_order')->orderBy('id');
    }
}
