<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('archive_folders')) {
            Schema::create('archive_folders', function (Blueprint $table) {
                $table->id();
                $table->foreignId('parent_id')->nullable()->constrained('archive_folders')->cascadeOnDelete();
                $table->string('name');
                $table->string('slug', 100)->nullable()->index();
                $table->string('module_key', 50)->nullable()->index();
                $table->boolean('is_system')->default(false);
                $table->string('color', 30)->nullable();
                $table->string('icon', 30)->nullable();
                $table->text('description')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['parent_id', 'is_system']);
            });

            $now = now();
            DB::table('archive_folders')->insert([
                [
                    'parent_id' => null,
                    'name' => 'المشاريع',
                    'slug' => 'projects',
                    'module_key' => 'projects',
                    'is_system' => true,
                    'color' => '#38bdf8',
                    'icon' => '📁',
                    'description' => 'الأرشيف التلقائي واليدوي للمشاريع المنتهية والمكتملة.',
                    'created_by' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'parent_id' => null,
                    'name' => 'خطط المحتوى',
                    'slug' => 'content_plans',
                    'module_key' => 'content_plans',
                    'is_system' => true,
                    'color' => '#34d399',
                    'icon' => '🗓️',
                    'description' => 'أرشيف خطط المحتوى المكتملة والمنتهية.',
                    'created_by' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'parent_id' => null,
                    'name' => 'جداول المنشورات',
                    'slug' => 'plan_posts',
                    'module_key' => 'plan_posts',
                    'is_system' => true,
                    'color' => '#a78bfa',
                    'icon' => '📊',
                    'description' => 'أرشيف المنشورات المنتهية والمؤرشفة من جداول الخطط.',
                    'created_by' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'parent_id' => null,
                    'name' => 'المهام السريعة',
                    'slug' => 'quick_tasks',
                    'module_key' => 'quick_tasks',
                    'is_system' => true,
                    'color' => '#fbbf24',
                    'icon' => '⚡',
                    'description' => 'أرشيف المهام السريعة المكتملة والمنتهية.',
                    'created_by' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            ]);
        }

        if (!Schema::hasTable('archive_external_items')) {
            Schema::create('archive_external_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('folder_id')->nullable()->constrained('archive_folders')->nullOnDelete();
                $table->string('item_type', 20)->default('file'); // file, link, note
                $table->string('title');
                $table->text('description')->nullable();
                $table->string('file_path', 500)->nullable();
                $table->string('file_name')->nullable();
                $table->string('mime_type', 150)->nullable();
                $table->unsignedBigInteger('file_size')->nullable();
                $table->string('external_url', 1000)->nullable();
                $table->json('tags')->nullable();
                $table->date('reference_date')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['folder_id', 'item_type']);
                $table->index('reference_date');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('archive_external_items');
        Schema::dropIfExists('archive_folders');
    }
};
