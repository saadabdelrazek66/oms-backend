<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\NotificationTemplateRequest;
use App\Models\NotificationTemplate;
use App\Services\NotificationTemplateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationTemplateController extends Controller
{
    protected NotificationTemplateService $templateService;

    public function __construct(NotificationTemplateService $templateService)
    {
        $this->templateService = $templateService;
    }

    /**
     * استعراض كافة قوالب الإشعارات مجمعة حسب التصنيف
     */
    public function index(): JsonResponse
    {
        $groups = $this->templateService->getAllGrouped();
        $allTemplates = $this->templateService->getAll();

        return response()->json([
            'groups' => $groups,
            'summary' => [
                'total_templates' => $allTemplates->count(),
                'enabled_templates' => $allTemplates->where('is_enabled', true)->count(),
                'groups_count' => count($groups),
            ],
        ]);
    }

    /**
     * تفاصيل قالب محدد مع معاينته التلقائية
     */
    public function show(string $key): JsonResponse
    {
        $template = NotificationTemplate::where('key', $key)->firstOrFail();
        $preview = $this->templateService->preview($key);

        return response()->json([
            'template' => $template,
            'preview' => $preview,
        ]);
    }

    /**
     * تحديث نص القالب وحالته مع التحقق البرمجي المحكم
     */
    public function update(NotificationTemplateRequest $request, string $key): JsonResponse
    {
        $template = $this->templateService->update($key, $request->validated());

        if (function_exists('activity')) {
            activity('NotificationTemplates')
                ->causedBy($request->user())
                ->performedOn($template)
                ->log("قام المدير بتحديث قالب إشعار [{$template->name_ar}] ({$template->key})");
        }

        return response()->json([
            'message' => "تم حفظ قالب [{$template->name_ar}] بنجاح 🚀",
            'template' => $template,
            'preview' => $this->templateService->preview($key),
        ]);
    }

    /**
     * استعادة القالب المصنعي الافتراضي
     */
    public function reset(Request $request, string $key): JsonResponse
    {
        $template = $this->templateService->reset($key);

        if (function_exists('activity')) {
            activity('NotificationTemplates')
                ->causedBy($request->user())
                ->performedOn($template)
                ->log("قام المدير باستعادة النص الافتراضي لقالب [{$template->name_ar}] ({$template->key})");
        }

        return response()->json([
            'message' => "تمت استعادة النص الافتراضي لقالب [{$template->name_ar}] بنجاح 🔄",
            'template' => $template,
            'preview' => $this->templateService->preview($key),
        ]);
    }

    /**
     * فحص ومعاينة حية للقالب في المتصفح قبل الحفظ
     */
    public function preview(Request $request): JsonResponse
    {
        $request->validate([
            'key' => 'required|string',
            'template_body' => 'nullable|string|max:3000',
            'title_template' => 'nullable|string|max:255',
            'custom_data' => 'nullable|array',
        ]);

        $preview = $this->templateService->preview(
            $request->key,
            $request->template_body,
            $request->title_template,
            $request->input('custom_data', [])
        );

        return response()->json($preview);
    }

    /**
     * جلب خريطة القوالب النشطة للاستخدام الفوري السريع في واجهات النظام
     */
    public function active(): JsonResponse
    {
        $templates = $this->templateService->getAll();
        $map = [];

        foreach ($templates as $t) {
            $map[$t->key] = [
                'key' => $t->key,
                'group' => $t->group,
                'name_ar' => $t->name_ar,
                'channel' => $t->channel,
                'effective_body' => $t->effective_body,
                'effective_title' => $t->effective_title,
                'is_enabled' => (bool)$t->is_enabled,
                'available_placeholders' => $t->available_placeholders,
            ];
        }

        return response()->json([
            'templates' => $map,
        ]);
    }

    /**
     * معالجة نص القالب ديناميكياً من السيرفر لأي واجهة مستخدم
     */
    public function renderTemplate(Request $request): JsonResponse
    {
        $request->validate([
            'key' => 'required|string',
            'data' => 'nullable|array',
            'with_footer' => 'nullable|boolean',
        ]);

        $rendered = $this->templateService->render(
            $request->key,
            $request->input('data', []),
            $request->boolean('with_footer', true)
        );

        $title = $this->templateService->renderTitle(
            $request->key,
            $request->input('data', [])
        );

        return response()->json([
            'rendered' => $rendered,
            'title' => $title,
        ]);
    }
}
