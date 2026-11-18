<?php

namespace Database\Seeders;

use App\Modules\Finance\Enums\AccountType;
use App\Modules\Finance\Enums\TransactionType;
use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Finance\Models\FinancialCategory;
use Illuminate\Database\Seeder;

class FinanceSeeder extends Seeder
{
    public function run(): void
    {
        // 1. الخزائن والحسابات المالية الافتراضية
        $defaultAccounts = [
            [
                'name' => 'الخزينة النقدية الرئيسية (كاش)',
                'type' => AccountType::CASH,
                'currency' => 'EGP',
                'opening_balance' => 0.00,
                'current_balance' => 0.00,
                'description' => 'الخزينة النقدية المعتمدة للمصروفات والعهد اليومية',
            ],
            [
                'name' => 'حساب بنك CIB',
                'type' => AccountType::BANK,
                'bank_name' => 'Commercial International Bank (CIB)',
                'currency' => 'EGP',
                'opening_balance' => 0.00,
                'current_balance' => 0.00,
                'description' => 'الحساب البنكي الرسمي للتحويلات الصادرة والواردة',
            ],
            [
                'name' => 'محفظة فودافون كاش الرسمية',
                'type' => AccountType::WALLET,
                'account_number' => '01000000000',
                'currency' => 'EGP',
                'opening_balance' => 0.00,
                'current_balance' => 0.00,
                'description' => 'المحفظة الإلكترونية لدفع الفواتير والمصروفات السريعة',
            ],
            [
                'name' => 'حساب إنستاباي (InstaPay)',
                'type' => AccountType::POS,
                'currency' => 'EGP',
                'opening_balance' => 0.00,
                'current_balance' => 0.00,
                'description' => 'التحويلات اللحظية للعملاء والموظفين',
            ],
        ];

        foreach ($defaultAccounts as $acc) {
            FinancialAccount::updateOrCreate(
                ['name' => $acc['name']],
                $acc
            );
        }

        // 2. تصنيفات المصروفات الأساسية (Expense Categories)
        $expenseCategories = [
            [
                'name' => 'الرواتب والأجور',
                'slug' => 'salaries',
                'type' => TransactionType::EXPENSE,
                'is_system' => true,
                'color' => '#6366f1',
                'icon' => '👥',
                'description' => 'رواتب الموظفين الشهرية ومكافآت العمل ومستحقات المتعاونين الخارجيين',
            ],
            [
                'name' => 'اشتراكات برمجيات وأدوات وسيرفرات',
                'slug' => 'subscriptions_and_tools',
                'type' => TransactionType::EXPENSE,
                'is_system' => true,
                'color' => '#3b82f6',
                'icon' => '💻',
                'description' => 'اشتراكات السيرفرات، أدوات الذكاء الاصطناعي، Adobe، وأدوات التصميم والإنتاج',
            ],
            [
                'name' => 'فواتير ومرافق عامة',
                'slug' => 'utilities_and_bills',
                'type' => TransactionType::EXPENSE,
                'is_system' => true,
                'color' => '#f59e0b',
                'icon' => '🧾',
                'description' => 'فواتير الكهرباء، الإنترنت فائق السرعة، المياه، والتليفونات الأرضية',
            ],
            [
                'name' => 'إيجار ومصروفات المقر',
                'slug' => 'office_rent',
                'type' => TransactionType::EXPENSE,
                'is_system' => false,
                'color' => '#8b5cf6',
                'icon' => '🏢',
                'description' => 'إيجار مقر الوكالة، الصيانة الدورية، وأمن المقر',
            ],
            [
                'name' => 'مصروفات تسويق وإعلانات',
                'slug' => 'marketing_and_ads',
                'type' => TransactionType::EXPENSE,
                'is_system' => false,
                'color' => '#ec4899',
                'icon' => '📢',
                'description' => 'الحملات الإعلانية الممولة للوكالة ومواد الدعاية',
            ],
            [
                'name' => 'نثريات ومصروفات يومية سريعة',
                'slug' => 'petty_cash',
                'type' => TransactionType::EXPENSE,
                'is_system' => false,
                'color' => '#10b981',
                'icon' => '⚡',
                'description' => 'ضيافة، أدوات مكتبية، ومصروفات سريعة طارئة',
            ],
        ];

        foreach ($expenseCategories as $cat) {
            FinancialCategory::updateOrCreate(
                ['slug' => $cat['slug']],
                $cat
            );
        }

        // 3. تصنيفات المقبوضات والإيرادات (Income Categories)
        $incomeCategories = [
            [
                'name' => 'إيرادات عقود شهرية مستمرة (Retainers)',
                'slug' => 'client_monthly_retainers',
                'type' => TransactionType::INCOME,
                'is_system' => true,
                'color' => '#10b981',
                'icon' => '🔄',
                'description' => 'الدفعات والاشتراكات الشهرية لخطط المحتوى وإدارة الحسابات للعملاء',
            ],
            [
                'name' => 'إيرادات مشاريع محددة (Projects)',
                'slug' => 'project_milestones',
                'type' => TransactionType::INCOME,
                'is_system' => true,
                'color' => '#06b6d4',
                'icon' => '🚀',
                'description' => 'دفعات المشاريع الخاصة (تصميم هويات، مواقع إلكترونية، حملات خاصة)',
            ],
            [
                'name' => 'استشارات وخدمات إضافية',
                'slug' => 'consultations',
                'type' => TransactionType::INCOME,
                'is_system' => false,
                'color' => '#84cc16',
                'icon' => '💡',
                'description' => 'جلسات الاستشارة والتدريب والخدمات الإضافية المخصصة',
            ],
            [
                'name' => 'إيرادات ومصادر أخرى',
                'slug' => 'other_income',
                'type' => TransactionType::INCOME,
                'is_system' => false,
                'color' => '#eab308',
                'icon' => '💰',
                'description' => 'عوائد استثمارية، تسويات، أو إيرادات متنوعة',
            ],
        ];

        foreach ($incomeCategories as $cat) {
            FinancialCategory::updateOrCreate(
                ['slug' => $cat['slug']],
                $cat
            );
        }
    }
}
