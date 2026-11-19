<?php

namespace App\Modules\Finance\Contracts;

use App\Models\User;
use App\Modules\Finance\Models\FinancialTransaction;
use Illuminate\Support\Collection;

interface CompensationStrategyInterface
{
    /**
     * حساب إجمالي المبالغ المستحقة للصرف للموظف
     */
    public function calculateDueAmount(User $user, array $params = []): array;

    /**
     * جلب العناصر والمستحقات غير المسددة (مهام، عمولات، رواتب)
     */
    public function getUnsettledItems(User $user, array $params = []): Collection|array;

    /**
     * تنفيذ وتسجيل عملية الصرف المالي في الخزينة ومنع الازدواجية
     */
    public function processPayout(User $user, array $payoutData, int $creatorId): FinancialTransaction;
}

