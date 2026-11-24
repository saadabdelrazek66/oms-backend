<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('notification_templates', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique()->comment('المعرف البرمجي الفريد للقالب');
            $table->string('group')->index()->comment('تصنيف المجموعة: content_plans, posts, quick_tasks, projects, finance, manager_alerts');
            $table->string('name_ar')->comment('اسم الرسالة/الحدث بالعربية');
            $table->text('description_ar')->nullable()->comment('وصف متى وأين يتم إرسال هذا التنبيه');
            $table->string('channel')->default('whatsapp')->comment('قناة الإرسال: whatsapp, system, both');
            $table->string('title_template')->nullable()->comment('عنوان التنبيه في حال إشعارات النظام');
            $table->string('default_title')->nullable()->comment('العنوان الافتراضي لإشعارات النظام');
            $table->longText('template_body')->comment('نص القالب النشط القابل للتعديل مع المتغيرات');
            $table->longText('default_body')->comment('النص الافتراضي المصنعي للقالب لاستعادته عند الحاجة');
            $table->json('available_placeholders')->comment('المتغيرات المتاحة والمسموحة للقالب وشرحها');
            $table->json('required_placeholders')->nullable()->comment('المتغيرات الإلزامية التي يمنع حذفها');
            $table->boolean('is_enabled')->default(true)->index()->comment('حالة تفعيل القالب أو تعطيله برغبة المدير');
            $table->integer('sort_order')->default(0)->comment('ترتيب ظهور القالب داخل مجموعته');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('notification_templates');
    }
};
