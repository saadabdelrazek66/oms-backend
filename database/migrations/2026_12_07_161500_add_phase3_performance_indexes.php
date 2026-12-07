<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Composite indexes targeting hot dashboard, workload, log, and attendance queries.
     */
    public function up(): void
    {
        $indexes = [
            'plan_posts' => [
                'pp_arch_designer_deadline_idx' => ['archived_at', 'designer_id', 'deadline'],
                'pp_arch_mgr_review_idx' => ['archived_at', 'manager_review_status', 'review_status'],
                'pp_arch_plan_target_idx' => ['archived_at', 'content_plan_id', 'target_date'],
            ],
            'tasks' => [
                'tasks_assigned_status_idx' => ['assigned_to', 'status'],
                'tasks_status_due_date_idx' => ['status', 'due_date'],
                'tasks_project_status_idx' => ['project_id', 'status'],
            ],
            'projects' => [
                'projects_arch_status_idx' => ['archived_at', 'status'],
            ],
            'activity_log' => [
                'activity_log_created_at_idx' => ['created_at'],
                'activity_log_name_event_created_idx' => ['log_name', 'event', 'created_at'],
            ],
            'attendance_fraud_flags' => [
                'att_flags_record_resolved_idx' => ['attendance_record_id', 'is_resolved'],
            ],
            'attendance_records' => [
                'att_rec_work_date_late_idx' => ['work_date', 'late_minutes'],
            ],
        ];

        foreach ($indexes as $table => $tableIndexes) {
            if (!Schema::hasTable($table)) {
                continue;
            }

            $existingNames = collect(Schema::getIndexes($table))
                ->pluck('name')
                ->all();

            Schema::table($table, function (Blueprint $blueprint) use ($table, $tableIndexes, $existingNames): void {
                foreach ($tableIndexes as $indexName => $columns) {
                    if (!in_array($indexName, $existingNames, true) && Schema::hasColumns($table, $columns)) {
                        $blueprint->index($columns, $indexName);
                    }
                }
            });
        }
    }

    public function down(): void
    {
        $indexes = [
            'plan_posts' => ['pp_arch_designer_deadline_idx', 'pp_arch_mgr_review_idx', 'pp_arch_plan_target_idx'],
            'tasks' => ['tasks_assigned_status_idx', 'tasks_status_due_date_idx', 'tasks_project_status_idx'],
            'projects' => ['projects_arch_status_idx'],
            'activity_log' => ['activity_log_created_at_idx', 'activity_log_name_event_created_idx'],
            'attendance_fraud_flags' => ['att_flags_record_resolved_idx'],
            'attendance_records' => ['att_rec_work_date_late_idx'],
        ];

        foreach ($indexes as $table => $indexNames) {
            if (!Schema::hasTable($table)) {
                continue;
            }

            $existingNames = collect(Schema::getIndexes($table))
                ->pluck('name')
                ->all();

            Schema::table($table, function (Blueprint $blueprint) use ($indexNames, $existingNames): void {
                foreach ($indexNames as $indexName) {
                    if (in_array($indexName, $existingNames, true)) {
                        $blueprint->dropIndex($indexName);
                    }
                }
            });
        }
    }
};
