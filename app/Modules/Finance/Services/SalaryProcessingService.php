<?php

namespace App\Modules\Finance\Services;

use App\Models\User;
use App\Modules\Finance\Enums\TransactionStatus;
use App\Modules\Finance\Enums\TransactionType;
use App\Modules\Finance\Models\FinancialCategory;
use App\Modules\Finance\Models\FinancialTransaction;
use Illuminate\Support\Collection;

class SalaryProcessingService
{
    /**
     * فحص هل تم صرف راتب شهر محدد لموظف معين مسبقاً (لمنع التكرار والازدواجية المالية نهائياً)
     */
    public function checkSalaryStatus(int $userId, string $salaryMonth, ?int $ignoreTransactionId = null): array
    {
        $existing = FinancialTransaction::where('entity_type', User::class)
            ->where('entity_id', $userId)
            ->where('salary_month', $salaryMonth)
            ->where('type', TransactionType::EXPENSE)
            ->where('status', '!=', TransactionStatus::VOIDED)
            ->when($ignoreTransactionId, fn($q) => $q->where('id', '!=', $ignoreTransactionId))
            ->first();

        if ($existing) {
            $user = User::find($userId);
            $existingDate = $existing->transaction_date ? (is_string($existing->transaction_date) ? substr($existing->transaction_date, 0, 10) : $existing->transaction_date->format('Y-m-d')) : null;
            return [
                'is_paid' => true,
                'transaction_id' => $existing->id,
                'transaction_number' => $existing->transaction_number,
                'amount' => (string) $existing->amount,
                'transaction_date' => $existingDate,
                'payment_method' => $existing->payment_method->labelAr(),
                'account_name' => $existing->account?->name,
                'user_name' => $user?->name ?? $existing->beneficiary_name,
                'existing_transaction' => [
                    'id' => $existing->id,
                    'transaction_number' => $existing->transaction_number,
                    'amount' => (string) $existing->amount,
                    'transaction_date' => $existingDate,
                    'payment_method' => $existing->payment_method->labelAr(),
                    'account_name' => $existing->account?->name,
                ],
            ];
        }

        return [
            'is_paid' => false,
            'existing_transaction' => null,
        ];
    }

    /**
     * إعداد كشف المرتبات الشهري الشامل (Monthly Payroll Sheet) لشهر محدد
     */
    public function getMonthlyPayrollSheet(string $salaryMonth): array
    {
        // 1. استخراج التصنيف الخاص بالرواتب
        $salaryCategory = FinancialCategory::where('slug', 'salaries')->first();
        $salaryCategoryId = $salaryCategory ? $salaryCategory->id : null;

        // 2. موظفو النظام المشمولون بنظام الراتب الشهري (من الشركة أو عن بعد)
        $users = User::where(function ($q) {
            $q->whereIn('work_type', [\App\Enums\WorkType::ONSITE, \App\Enums\WorkType::REMOTE])
              ->orWhere(function ($sub) {
                  $sub->where('work_type', '!=', \App\Enums\WorkType::PER_TASK)
                      ->whereNotNull('salary');
              });
        })
        ->orderBy('name', 'asc')
        ->get();

        // 3. كل المعاملات المصروفة لهذا الشهر في بند الرواتب
        $paidTransactionsQuery = FinancialTransaction::with(['account', 'creator'])
            ->where('type', TransactionType::EXPENSE)
            ->where('status', TransactionStatus::COMPLETED)
            ->where('salary_month', $salaryMonth);

        if ($salaryCategoryId) {
            $paidTransactionsQuery->where('category_id', $salaryCategoryId);
        }

        $paidTransactions = $paidTransactionsQuery->get();
        $paidByUser = $paidTransactions->where('entity_type', User::class)->keyBy('entity_id');

        $payrollItems = [];
        $totalPaid = '0.00';
        $paidCount = 0;
        $unpaidCount = 0;
        $managersCount = 0;
        $employeesCount = 0;
        $paidManagersCount = 0;
        $paidEmployeesCount = 0;
        $unpaidManagersCount = 0;
        $unpaidEmployeesCount = 0;

        // 4. معالجة الإجازات بدون أجر المعتمدة لهذا الشهر لكل موظف (للاستدلال عند صرف الراتب)
        $unpaidLeaveDaysByUser = $this->resolveUnpaidLeaveDaysByUser($salaryMonth);
        $attendanceData = $this->resolveAttendanceSummaryWithLock($salaryMonth);
        $attendanceByUser = $attendanceData['by_user'];
        $isMonthLocked = $attendanceData['is_month_locked'];
        $totalIncompleteAttendanceDays = 0;
        $employeesWithIncompleteCount = 0;
        $totalAttendanceDeductionEstimate = 0.0;

        // 5. معالجة موظفي النظام
        foreach ($users as $u) {
            $isManager = $u->isManager();
            if ($isManager) {
                $managersCount++;
            } else {
                $employeesCount++;
            }

            $unpaidDays = (float) ($unpaidLeaveDaysByUser[$u->id] ?? 0);
            $dailySalaryRate = $u->salary && (float) $u->salary > 0
                ? bcdiv((string) $u->salary, '30', 4)
                : '0.0000';
            $unpaidDeductionEstimate = $unpaidDays > 0 && bccomp($dailySalaryRate, '0.0000', 4) === 1
                ? bcmul($dailySalaryRate, number_format($unpaidDays, 2, '.', ''), 2)
                : '0.00';

            $empAttendance = $attendanceByUser[$u->id] ?? null;
            $empIncompleteDays = (int) ($empAttendance['incomplete_days'] ?? 0);
            if ($empIncompleteDays > 0) {
                $totalIncompleteAttendanceDays += $empIncompleteDays;
                $employeesWithIncompleteCount++;
            }

            $attendanceDeductionFloat = (float) ($empAttendance['total_attendance_deduction_estimate'] ?? 0.0);
            $attendanceDeductionEstimate = number_format($attendanceDeductionFloat, 2, '.', '');
            $totalAttendanceDeductionEstimate = round($totalAttendanceDeductionEstimate + $attendanceDeductionFloat, 2);
            $totalPayrollDeductionEstimate = bcadd($unpaidDeductionEstimate, $attendanceDeductionEstimate, 2);
            $estimatedNetSalary = $u->salary && (float) $u->salary > 0
                ? (bccomp((string) $u->salary, $totalPayrollDeductionEstimate, 2) >= 0
                    ? bcsub((string) $u->salary, $totalPayrollDeductionEstimate, 2)
                    : '0.00')
                : null;

            $trx = $paidByUser->get($u->id);

            if ($trx) {
                $totalPaid = bcadd($totalPaid, (string) $trx->amount, 2);
                $paidCount++;
                if ($isManager) {
                    $paidManagersCount++;
                } else {
                    $paidEmployeesCount++;
                }

                $trxDateFormatted = $trx->transaction_date ? (is_string($trx->transaction_date) ? substr($trx->transaction_date, 0, 10) : $trx->transaction_date->format('Y-m-d')) : null;

                $payrollItems[] = [
                    'user_id' => $u->id,
                    'user_name' => $u->name,
                    'name' => $u->name,
                    'email' => $u->email,
                    'job_title' => $u->job_title,
                    'role' => $isManager ? 'manager' : 'employee',
                    'role_label' => $isManager ? 'مدير' : 'موظف',
                    'work_type' => $u->work_type?->value ?? 'onsite',
                    'work_type_label' => $u->work_type?->label() ?? 'من مقر العمل',
                    'base_salary' => $u->salary ? (string) $u->salary : null,
                    'unpaid_leave_days' => $unpaidDays,
                    'unpaid_leave_deduction_estimate' => $unpaidDeductionEstimate,
                    'attendance_deduction_estimate' => $attendanceDeductionEstimate,
                    'total_payroll_deduction_estimate' => $totalPayrollDeductionEstimate,
                    'estimated_net_salary' => $estimatedNetSalary,
                    'attendance_summary' => $empAttendance,
                    'incomplete_attendance_days' => $empIncompleteDays,
                    'is_system_user' => true,
                    'status' => 'paid',
                    'is_paid' => true,
                    'transaction_id' => $trx->id,
                    'transaction_number' => $trx->transaction_number,
                    'amount_paid' => (string) $trx->amount,
                    'payment_date' => $trxDateFormatted,
                    'payment_method' => $trx->payment_method->labelAr(),
                    'account_name' => $trx->account ? $trx->account->name : null,
                    'payment_details' => [
                        'transaction_id' => $trx->id,
                        'transaction_number' => $trx->transaction_number,
                        'amount' => (string) $trx->amount,
                        'transaction_date' => $trxDateFormatted,
                        'account_name' => $trx->account ? $trx->account->name : null,
                        'payment_method' => $trx->payment_method->labelAr(),
                    ],
                ];
            } else {
                $unpaidCount++;
                if ($isManager) {
                    $unpaidManagersCount++;
                } else {
                    $unpaidEmployeesCount++;
                }

                $payrollItems[] = [
                    'user_id' => $u->id,
                    'user_name' => $u->name,
                    'name' => $u->name,
                    'email' => $u->email,
                    'job_title' => $u->job_title,
                    'role' => $isManager ? 'manager' : 'employee',
                    'role_label' => $isManager ? 'مدير' : 'موظف',
                    'work_type' => $u->work_type?->value ?? 'onsite',
                    'work_type_label' => $u->work_type?->label() ?? 'من مقر العمل',
                    'base_salary' => $u->salary ? (string) $u->salary : null,
                    'unpaid_leave_days' => $unpaidDays,
                    'unpaid_leave_deduction_estimate' => $unpaidDeductionEstimate,
                    'attendance_deduction_estimate' => $attendanceDeductionEstimate,
                    'total_payroll_deduction_estimate' => $totalPayrollDeductionEstimate,
                    'estimated_net_salary' => $estimatedNetSalary,
                    'attendance_summary' => $empAttendance,
                    'incomplete_attendance_days' => $empIncompleteDays,
                    'is_system_user' => true,
                    'status' => 'unpaid',
                    'is_paid' => false,
                    'transaction_id' => null,
                    'transaction_number' => null,
                    'amount_paid' => null,
                    'payment_date' => null,
                    'payment_method' => null,
                    'account_name' => null,
                    'payment_details' => null,
                ];
            }
        }

        // 5. إضافة المستفيدين الخارجيين الذين صُرف لهم راتب في نفس الشهر
        $externalTrx = $paidTransactions->whereNull('entity_type');
        foreach ($externalTrx as $ext) {
            $totalPaid = bcadd($totalPaid, (string) $ext->amount, 2);
            $paidCount++;

            $extDateFormatted = $ext->transaction_date ? (is_string($ext->transaction_date) ? substr($ext->transaction_date, 0, 10) : $ext->transaction_date->format('Y-m-d')) : null;

            $payrollItems[] = [
                'user_id' => null,
                'user_name' => $ext->beneficiary_name,
                'name' => $ext->beneficiary_name,
                'email' => null,
                'job_title' => 'متعاون / جهة خارجية',
                'role' => 'external',
                'role_label' => 'مستفيد خارجي',
                'is_system_user' => false,
                'status' => 'paid',
                'is_paid' => true,
                'transaction_id' => $ext->id,
                'transaction_number' => $ext->transaction_number,
                'amount_paid' => (string) $ext->amount,
                'payment_date' => $extDateFormatted,
                'payment_method' => $ext->payment_method->labelAr(),
                'account_name' => $ext->account ? $ext->account->name : null,
                'payment_details' => [
                    'transaction_id' => $ext->id,
                    'transaction_number' => $ext->transaction_number,
                    'amount' => (string) $ext->amount,
                    'transaction_date' => $extDateFormatted,
                    'account_name' => $ext->account ? $ext->account->name : null,
                    'payment_method' => $ext->payment_method->labelAr(),
                ],
            ];
        }

        return [
            'salary_month' => $salaryMonth,
            'summary' => [
                'total_paid' => $totalPaid,
                'total_paid_amount' => $totalPaid,
                'total_employees_count' => count($users),
                'managers_count' => $managersCount,
                'employees_count' => $employeesCount,
                'paid_count' => $paidCount,
                'paid_managers_count' => $paidManagersCount,
                'paid_employees_count' => $paidEmployeesCount,
                'unpaid_count' => $unpaidCount,
                'unpaid_managers_count' => $unpaidManagersCount,
                'unpaid_employees_count' => $unpaidEmployeesCount,
                'total_incomplete_attendance_days' => $totalIncompleteAttendanceDays,
                'employees_with_incomplete_attendance_count' => $employeesWithIncompleteCount,
                'total_attendance_deduction_estimate' => number_format($totalAttendanceDeductionEstimate, 2, '.', ''),
                'is_month_locked' => $isMonthLocked,
            ],
            'payroll_items' => $payrollItems,
            'employees' => $payrollItems,
        ];
    }

    /**
     * إعداد واستخراج بيانات سند / فاتورة صرف الراتب الرسمي برقم المعاملة
     */
    public function getPayslipByTransactionId(int $transactionId): array
    {
        $transaction = FinancialTransaction::with(['account', 'category', 'creator'])
            ->findOrFail($transactionId);

        $user = null;
        if ($transaction->entity_type === User::class || $transaction->entity_type === 'App\Models\User') {
            $user = User::find($transaction->entity_id);
        }

        return $this->formatPayslip($transaction, $user);
    }

    /**
     * إعداد واستخراج بيانات سند / فاتورة صرف الراتب الرسمي برقم الموظف وشهر الاستحقاق
     */
    public function getPayslipByUserAndMonth(int $userId, string $month): array
    {
        $transaction = FinancialTransaction::with(['account', 'category', 'creator'])
            ->where('entity_type', User::class)
            ->where('entity_id', $userId)
            ->where('salary_month', $month)
            ->where('type', TransactionType::EXPENSE)
            ->where('status', '!=', TransactionStatus::VOIDED)
            ->firstOrFail();

        $user = User::findOrFail($userId);

        return $this->formatPayslip($transaction, $user);
    }

    /**
     * تشكيل وتنسيق بيانات سند الصرف الرسمي والفاتورة المعتمدة
     */
    public function formatPayslip(FinancialTransaction $transaction, ?User $user = null): array
    {
        $monthStr = $transaction->salary_month ?: date('Y-m', strtotime($transaction->transaction_date));
        $monthLabel = $this->formatMonthLabel($monthStr);

        $amount = (string) $transaction->amount;
        $currency = $transaction->currency ?: 'EGP';
        $amountInWords = \App\Modules\Finance\Helpers\TafqeetHelper::inWords($amount, $currency);

        $employeeName = $user ? $user->name : ($transaction->beneficiary_name ?: 'الموظف المستفيد');
        $employeePhone = $user ? $user->phone : null;
        $cleanPhone = $this->formatWhatsAppPhone($employeePhone);

        $paymentMethodLabel = $transaction->payment_method ? $transaction->payment_method->labelAr() : 'تحويل مالي';
        $accountName = $transaction->account ? $transaction->account->name : 'الخزينة المعتمدة';

        // إعداد نص رسالة الواتساب الرسمية الاحترافية
        $whatsAppMessage = $this->buildWhatsAppMessage([
            'employee_name' => $employeeName,
            'salary_month' => $monthLabel,
            'salary_month_label' => $monthLabel,
            'transaction_number' => $transaction->transaction_number,
            'amount' => number_format((float) $amount, 2),
            'currency' => $currency === 'EGP' ? 'ج.م' : $currency,
            'amount_in_words' => $amountInWords,
            'payment_method' => $paymentMethodLabel,
            'account_name' => $accountName,
            'reference_number' => $transaction->reference_number,
            'transaction_date' => date('Y-m-d', strtotime($transaction->transaction_date)),
        ]);

        $whatsAppUrl = (!empty($whatsAppMessage) && $cleanPhone)
            ? "https://wa.me/{$cleanPhone}?text=" . rawurlencode($whatsAppMessage)
            : null;

        return [
            'voucher_number' => $transaction->transaction_number,
            'transaction_id' => $transaction->id,
            'issue_date' => date('Y-m-d H:i'),
            'transaction_date' => date('Y-m-d', strtotime($transaction->transaction_date)),
            'status' => $transaction->status->value,
            'status_label' => $transaction->status->labelAr(),
            'is_valid' => $transaction->status !== TransactionStatus::VOIDED,
            'company' => [
                'name' => 'شركة أكتوميديا للحلول الرقمية والتسويق',
                'name_en' => 'OctoMedia Digital Agency',
                'tax_number' => '724-819-350',
                'commercial_reg' => '194820',
                'address' => 'مصر، الدقي، الجيزة',
                'contact_email' => 'finance@octomedia.digital',
                'phone' => '+20 101 189 1766',
            ],
            'employee' => [
                'id' => $user?->id,
                'name' => $employeeName,
                'email' => $user?->email,
                'phone' => $employeePhone,
                'clean_phone' => $cleanPhone,
                'job_title' => $user?->job_title ?: 'موظف بالمنظومة',
                'role' => $user?->role ?: 'employee',
                'role_label' => ($user && $user->isManager()) ? 'إدارة عليا' : 'فريق العمل',
                'work_type' => $user?->work_type,
                'base_salary' => $user?->salary ? (string) $user->salary : null,
            ],
            'financials' => [
                'salary_month' => $monthStr,
                'salary_month_label' => $monthLabel,
                'amount' => $amount,
                'amount_formatted' => number_format((float) $amount, 2),
                'currency' => $currency,
                'currency_symbol' => $currency === 'EGP' ? 'ج.م' : $currency,
                'amount_in_words' => $amountInWords,
                'payment_method' => $paymentMethodLabel,
                'payment_method_code' => $transaction->payment_method?->value,
                'account_name' => $accountName,
                'account_currency' => $transaction->account?->currency ?? 'EGP',
                'reference_number' => $transaction->reference_number,
                'notes' => $transaction->description ?: $transaction->notes,
            ],
            'audit' => [
                'created_by' => $transaction->creator ? $transaction->creator->name : 'النظام الآلي',
                'created_at' => $transaction->created_at?->format('Y-m-d H:i'),
                'security_hash' => strtoupper(substr(hash('sha256', "PAYSLIP-{$transaction->id}-{$transaction->transaction_number}-{$amount}"), 0, 16)),
            ],
            'whatsapp' => [
                'phone' => $cleanPhone,
                'message' => $whatsAppMessage,
                'url' => $whatsAppUrl,
            ],
        ];
    }

    private function formatMonthLabel(string $month): string
    {
        $parts = explode('-', $month);
        if (count($parts) !== 2) return $month;
        $y = $parts[0];
        $m = (int) $parts[1];
        $arMonths = [
            1 => 'يناير', 2 => 'فبراير', 3 => 'مارس', 4 => 'أبريل',
            5 => 'مايو', 6 => 'يونيو', 7 => 'يوليو', 8 => 'أغسطس',
            9 => 'سبتمبر', 10 => 'أكتوبر', 11 => 'نوفمبر', 12 => 'ديسمبر'
        ];
        $enMonths = [
            1 => 'January', 2 => 'February', 3 => 'March', 4 => 'April',
            5 => 'May', 6 => 'June', 7 => 'July', 8 => 'August',
            9 => 'September', 10 => 'October', 11 => 'November', 12 => 'December'
        ];
        $arName = $arMonths[$m] ?? $month;
        $enName = $enMonths[$m] ?? '';
        return "{$arName} {$y}" . ($enName ? " ({$enName} {$y})" : '');
    }

    private function formatWhatsAppPhone(?string $phone): ?string
    {
        if (empty($phone)) return null;
        $clean = preg_replace('/[^\d]/', '', $phone);
        if (empty($clean)) return null;

        if (str_starts_with($clean, '00')) {
            $clean = substr($clean, 2);
        }
        if (str_starts_with($clean, '01') && strlen($clean) === 11) {
            $clean = '2' . $clean;
        } elseif (str_starts_with($clean, '1') && strlen($clean) === 10) {
            $clean = '20' . $clean;
        } elseif (str_starts_with($clean, '05') && strlen($clean) === 10) {
            $clean = '966' . substr($clean, 1);
        } elseif (str_starts_with($clean, '0')) {
            $clean = ltrim($clean, '0');
        }

        return $clean;
    }

    private function buildWhatsAppMessage(array $data): string
    {
        $tplService = app(\App\Services\NotificationTemplateService::class);
        $tplKey = 'salary_payslip';

        if (!$tplService->isEnabled($tplKey)) {
            return '';
        }

        $templateData = [
            'employee_name' => $data['employee_name'] ?? 'الموظف',
            'user_name' => $data['employee_name'] ?? 'الموظف',
            'assignee_name' => $data['employee_name'] ?? 'الموظف',
            'salary_month' => $data['salary_month_label'] ?? ($data['salary_month'] ?? ''),
            'salary_month_label' => $data['salary_month_label'] ?? '',
            'month' => $data['salary_month_label'] ?? '',
            'amount' => $data['amount'] ?? '0.00',
            'currency' => $data['currency'] ?? 'EGP',
            'amount_in_words' => $data['amount_in_words'] ?? '',
            'transaction_number' => $data['transaction_number'] ?? '',
            'voucher_number' => $data['transaction_number'] ?? '',
            'payment_method' => $data['payment_method'] ?? 'تحويل مالي',
            'account_name' => $data['account_name'] ?? 'الخزينة',
            'transaction_date' => $data['transaction_date'] ?? date('Y-m-d'),
            'reference_number' => $data['reference_number'] ?? '',
            'company_name' => 'شركة أكتوميديا للحلول الرقمية والتسويق',
        ];

        $rendered = $tplService->render($tplKey, $templateData, true);

        if (!empty($rendered)) {
            return $rendered;
        }

        $msg = "السلام عليكم ورحمة الله وبركاته، أستاذ {$data['employee_name']} 🌸\n\n";
        $msg .= "نحيطكم علماً بأنه تم بنجاح صرف راتب شهر ({$data['salary_month_label']}) الخاص بكم في شركة أكتوميديا.\n\n";
        $msg .= "📄 تفاصيل سند الصرف المعتمد:\n";
        $msg .= "━━━━━━━━━━━━━━━━━━━━━\n";
        $msg .= "• رقم السند: {$data['transaction_number']}\n";
        $msg .= "• شهر الاستحقاق: {$data['salary_month_label']}\n";
        $msg .= "• صافي المبلغ: {$data['amount']} {$data['currency']}\n";
        $msg .= "• تفقيط المبلغ: {$data['amount_in_words']}\n";
        $msg .= "• وسيلة الصرف: {$data['payment_method']} ({$data['account_name']})\n";
        if (!empty($data['reference_number'])) {
            $msg .= "• الرقم المرجعي للتحويل: {$data['reference_number']}\n";
        }
        $msg .= "• تاريخ الصرف: {$data['transaction_date']}\n";
        $msg .= "• حالة السند: معتمد ومقيد بالدفاتر المالية الرسمية ✅\n";
        $msg .= "━━━━━━━━━━━━━━━━━━━━━\n\n";
        $msg .= "مع تمنياتنا لكم بدوام التوفيق والنجاح 🌟\n";
        $msg .= "— الإدارة المالية | OctoMedia Digital Agency";

        return $msg;
    }

    protected function resolveAttendanceSummaryWithLock(string $salaryMonth): array
    {
        try {
            if (!\Illuminate\Support\Facades\Schema::hasTable('attendance_records')) {
                return ['by_user' => [], 'is_month_locked' => false];
            }

            $summary = app(\App\Modules\Attendance\Services\AttendanceReportingService::class)
                ->getMonthlySummary($salaryMonth);

            $map = [];
            foreach ($summary['employees'] ?? [] as $row) {
                $uid = (int) ($row['user']['id'] ?? 0);
                if ($uid > 0) {
                    $map[$uid] = [
                        'scheduled_working_days' => $row['scheduled_working_days'],
                        'present_days' => $row['present_days'],
                        'late_days' => $row['late_days'],
                        'total_late_minutes' => $row['total_late_minutes'],
                        'total_early_leave_minutes' => $row['total_early_leave_minutes'] ?? 0,
                        'total_approved_overtime_minutes' => $row['total_approved_overtime_minutes'] ?? 0,
                        'absent_days' => $row['absent_days'],
                        'chargeable_absent_days' => $row['chargeable_absent_days'] ?? $row['absent_days'],
                        'absence_deduction_estimate' => $row['absence_deduction_estimate'] ?? 0.0,
                        'lateness_deduction_estimate' => $row['lateness_deduction_estimate'] ?? 0.0,
                        'total_attendance_deduction_estimate' => $row['total_attendance_deduction_estimate'] ?? 0.0,
                        'paid_leave_days' => $row['paid_leave_days'],
                        'unpaid_leave_days' => $row['unpaid_leave_days'],
                        'incomplete_days' => $row['incomplete_days'],
                        'total_worked_hours' => $row['total_worked_hours'],
                        'avg_verification_score' => $row['avg_verification_score'],
                        'unresolved_flags_count' => $row['unresolved_flags_count'],
                    ];
                }
            }

            return [
                'by_user' => $map,
                'is_month_locked' => (bool) ($summary['month_lock']['is_locked'] ?? false),
            ];
        } catch (\Throwable $e) {
            return ['by_user' => [], 'is_month_locked' => false];
        }
    }

    protected function resolveAttendanceSummaryByUser(string $salaryMonth): array
    {
        return $this->resolveAttendanceSummaryWithLock($salaryMonth)['by_user'];
    }

    /**
     * احتساب أيام الإجازة بدون أجر المعتمدة لكل موظف داخل شهر الراتب المحدد
     *
     * @return array<int, float>
     */
    protected function resolveUnpaidLeaveDaysByUser(string $salaryMonth): array
    {
        try {
            if (!\Illuminate\Support\Facades\Schema::hasTable('leave_requests')) {
                return [];
            }

            $monthStart = \Carbon\Carbon::createFromFormat('Y-m', $salaryMonth)->startOfMonth();
            $monthEnd = $monthStart->copy()->endOfMonth();

            $requests = \App\Modules\Leaves\Models\LeaveRequest::query()
                ->where('status', \App\Modules\Leaves\Enums\LeaveRequestStatus::APPROVED->value)
                ->whereDate('start_date', '<=', $monthEnd->toDateString())
                ->whereDate('end_date', '>=', $monthStart->toDateString())
                ->whereHas('leaveType', function ($q) {
                    $q->where('deduction_source', \App\Modules\Leaves\Enums\LeaveDeductionSource::UNPAID->value)
                        ->orWhere('is_paid', false);
                })
                ->get(['user_id', 'start_date', 'end_date', 'is_half_day', 'working_days_count', 'excluded_days_snapshot']);

            $totals = [];
            foreach ($requests as $req) {
                $uid = (int) $req->user_id;
                $reqStart = \Carbon\Carbon::parse($req->start_date)->startOfDay();
                $reqEnd = \Carbon\Carbon::parse($req->end_date)->startOfDay();

                // إذا كانت الإجازة بالكامل داخل هذا الشهر، نستخدم القيمة المحفوظة مباشرة (بما فيها نصف اليوم)
                if ($reqStart->gte($monthStart) && $reqEnd->lte($monthEnd)) {
                    $daysInMonth = (float) $req->working_days_count;
                } else {
                    $winStart = $reqStart->gt($monthStart) ? $reqStart : $monthStart;
                    $winEnd = $reqEnd->lt($monthEnd) ? $reqEnd : $monthEnd;
                    $excludedSet = collect($req->excluded_days_snapshot ?? [])->pluck('date')->flip();
                    $daysInMonth = 0.0;
                    for ($d = $winStart->copy(); $d->lte($winEnd); $d->addDay()) {
                        if (!$excludedSet->has($d->format('Y-m-d'))) {
                            $daysInMonth += 1.0;
                        }
                    }
                    if ($req->is_half_day && $daysInMonth > 0) {
                        $daysInMonth = 0.5;
                    }
                }

                $totals[$uid] = ($totals[$uid] ?? 0.0) + $daysInMonth;
            }

            return $totals;
        } catch (\Throwable $e) {
            return [];
        }
    }
}
