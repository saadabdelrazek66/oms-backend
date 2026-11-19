<?php

use App\Modules\Finance\Enums\TransactionType;
use App\Modules\Finance\Models\FinancialCategory;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $categories = [
            [
                'name' => 'أتعاب ومستحقات المهام (فريلانسرز)',
                'slug' => 'freelancer_tasks',
                'type' => TransactionType::EXPENSE,
                'icon' => '⚡',
                'color' => '#f59e0b',
                'is_system' => true,
                'is_active' => true,
                'description' => 'مستحقات وأتعاب المهام المنجزة للموظفين الفريلانسرز بنظام التاسك',
            ],
            [
                'name' => 'عمولات المبيعات والتعاقدات',
                'slug' => 'sales_commissions',
                'type' => TransactionType::EXPENSE,
                'icon' => '🎯',
                'color' => '#10b981',
                'is_system' => true,
                'is_active' => true,
                'description' => 'عمولات مسؤولي المبيعات المحسوبة من إيرادات وعقود العملاء',
            ],
        ];

        foreach ($categories as $cat) {
            FinancialCategory::updateOrCreate(
                ['slug' => $cat['slug']],
                $cat
            );
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        FinancialCategory::whereIn('slug', ['freelancer_tasks', 'sales_commissions'])->delete();
    }
};

