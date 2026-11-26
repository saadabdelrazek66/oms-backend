<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Http\Requests\StoreProjectRequest;
use App\Http\Requests\UpdateProjectRequest;
use Illuminate\Http\Request;

class ProjectController extends Controller
{
    // جلب المشاريع بناءً على الصلاحية
    public function index()
    {
        $user = auth()->user();

        // المدير يرى كل المشاريع النشطة، والموظف يرى فقط المشاريع النشطة المصرح له بها
        $query = $user->role->value === 'manager'
            ? Project::active()
            : $user->projects()->whereNull('projects.archived_at');

        $projects = $query
            ->with(['departments:id,name', 'users:id,name,job_title'])
            ->withCount($this->progressCountDefinitions())
            ->orderBy('created_at', 'desc')
            ->get()
            ->each->makeHidden(['tasks_count', 'completed_tasks_count']);

        return response()->json(['data' => $projects]);
    }

    // إنشاء مشروع جديد (الصلاحيات والـ Validation تتم تلقائياً في StoreProjectRequest)
    public function store(StoreProjectRequest $request)
    {
        $validated = $request->validated();

        // إنشاء المشروع الأساسي
        $project = Project::create([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'status' => $validated['status'] ?? 'قيد التخطيط',
            'start_date' => $validated['start_date'],
            'end_date' => $validated['end_date'] ?? null,
        ]);

        // ربط العلاقات بطريقة ذكية (Sync)
        $project->departments()->sync($validated['department_ids']);
        $project->users()->sync($validated['user_ids']);

        return response()->json([
            'message' => 'تم إنشاء المشروع بنجاح.',
            'data' => $this->loadProjectDetails($project),
        ], 201);
    }

    // عرض مشروع واحد
    public function show(Project $project)
    {
        $user = auth()->user();

        // حماية: إذا كان موظفاً ولم يكن ضمن أعضاء المشروع، يُمنع من الدخول
        if ($user->role->value !== 'manager' && !$project->users()->where('users.id', $user->id)->exists()) {
            return response()->json(['message' => 'غير مصرح لك بالوصول لهذا المشروع.'], 403);
        }

        return response()->json([
            'data' => $this->loadProjectDetails($project),
        ]);
    }

    private function progressCountDefinitions(): array
    {
        return [
            'tasks',
            'tasks as completed_tasks_count' => fn ($query) => $query->where('status', 'completed'),
        ];
    }

    private function loadProjectDetails(Project $project): Project
    {
        $project->load(['departments:id,name', 'users:id,name,job_title,work_type,default_task_rate']);
        $project->loadCount($this->progressCountDefinitions());

        return $project->makeHidden(['tasks_count', 'completed_tasks_count']);
    }

    // تحديث المشروع (الصلاحيات والـ Validation في UpdateProjectRequest)
    public function update(UpdateProjectRequest $request, Project $project)
    {
        $validated = $request->validated();

        $project->update($validated);

        if (isset($validated['department_ids'])) {
            $project->departments()->sync($validated['department_ids']);
        }
        if (isset($validated['user_ids'])) {
            $project->users()->sync($validated['user_ids']);
        }

        return response()->json([
            'message' => 'تم تحديث المشروع بنجاح.',
            'data' => $this->loadProjectDetails($project),
        ]);
    }

    // حذف المشروع (للمدير فقط)
    public function destroy(Project $project)
    {
        if (auth()->user()->role->value !== 'manager') {
            return response()->json(['message' => 'غير مصرح لك.'], 403);
        }

        $project->delete();

        return response()->json(['message' => 'تم حذف المشروع بنجاح.']);
    }
}
