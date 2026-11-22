<?php

namespace App\Modules\Finance\Services;

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PayrollExcelExportService
{
    private const COLOR_NAVY_DARK    = '0F172A'; // Slate 900
    private const COLOR_NAVY_MEDIUM  = '1E293B'; // Slate 800
    private const COLOR_NAVY_LIGHT   = '334155'; // Slate 700
    private const COLOR_BG_LIGHT     = 'F8FAFC'; // Slate 50
    private const COLOR_BORDER_LIGHT = 'E2E8F0'; // Slate 200
    private const COLOR_BORDER_MED   = 'CBD5E1'; // Slate 300

    private const COLOR_GREEN_DARK   = '064E3B'; // Emerald 900
    private const COLOR_GREEN_MED    = '059669'; // Emerald 600
    private const COLOR_GREEN_BG     = 'ECFDF5'; // Emerald 50
    private const COLOR_GREEN_BORDER = '10B981'; // Emerald 500

    private const COLOR_ROSE_DARK    = '881337'; // Rose 900
    private const COLOR_ROSE_MED     = 'E11D48'; // Rose 600
    private const COLOR_ROSE_BG      = 'FFF1F2'; // Rose 50
    private const COLOR_ROSE_BORDER  = 'F43F5E'; // Rose 500

    private const COLOR_BLUE_DARK    = '1E3A8A'; // Blue 900
    private const COLOR_BLUE_MED     = '2563EB'; // Blue 600
    private const COLOR_BLUE_BG      = 'EFF6FF'; // Blue 50
    private const COLOR_BLUE_BORDER  = '3B82F6'; // Blue 500

    private const COLOR_AMBER_DARK   = '78350F'; // Amber 900
    private const COLOR_AMBER_MED    = 'D97706'; // Amber 600
    private const COLOR_AMBER_BG     = 'FFFBEB'; // Amber 50
    private const COLOR_AMBER_BORDER = 'F59E0B'; // Amber 500

    private const COLOR_PURPLE_DARK  = '581C87'; // Purple 900
    private const COLOR_PURPLE_MED   = '7E22CE'; // Purple 600
    private const COLOR_PURPLE_BG    = 'FAF5FF'; // Purple 50
    private const COLOR_PURPLE_BORDER= 'A855F7'; // Purple 500

    public function __construct(
        protected SalaryProcessingService $salaryProcessingService,
        protected TaskCompensationService $taskCompensationService,
        protected CommissionService $commissionService
    ) {}

    /**
     * تصدير مسير الرواتب والمستحقات والعمولات لشهر محدد إلى إكسل
     * يدعم خياري: (الموظفين الذين تم الصرف لهم فقط) أو (كافة الموظفين التقرير الشامل)
     */
    public function export(string $month, array $options = []): StreamedResponse
    {
        $scope = $options['scope'] ?? 'all';
        $isPaidOnly = in_array($scope, ['paid', 'paid_only'], true);
        $includeFreelancers = $options['include_freelancers'] ?? true;
        $includeCommissions = $options['include_commissions'] ?? true;

        // 1. جلب بيانات مسير الرواتب الشهري
        $payrollData = $this->salaryProcessingService->getMonthlyPayrollSheet($month);
        $payrollItems = $payrollData['payroll_items'] ?? [];
        $payrollSummary = $payrollData['summary'] ?? [];

        // 2. تصفية البيانات في حال اختيار "الموظفين الذين استلموا رواتبهم فقط"
        if ($isPaidOnly) {
            $payrollItems = array_values(array_filter($payrollItems, function ($item) {
                return !empty($item['is_paid']);
            }));
        }

        // 3. إنشاء ملف الإكسل
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getDefaultStyle()->getFont()->setName('Segoe UI')->setSize(10.5);

        // ورقة 1: مسير الرواتب الشهرية
        $sheet1 = $spreadsheet->getActiveSheet();
        $sheet1Title = $isPaidOnly ? "رواتب المسددين {$month}" : "مسير رواتب {$month}";
        $sheet1->setTitle(mb_substr($sheet1Title, 0, 31));
        $this->buildSalariesSheet($sheet1, $month, $payrollItems, $payrollSummary, $isPaidOnly);

        // ورقة 2: مستحقات العمل بالتاسك (الفريلانسرز) إن طُلبت
        if ($includeFreelancers) {
            $freelancersData = $this->taskCompensationService->getFreelancersSheet();
            $freelancersList = $freelancersData['freelancers'] ?? [];
            if ($isPaidOnly) {
                // تصفية الفريلانسرز لمن تم سداد مستحقات لهم
                $freelancersList = array_values(array_filter($freelancersList, function ($f) {
                    return ((float)($f['total_paid_amount'] ?? 0)) > 0;
                }));
            }
            $sheet2 = $spreadsheet->createSheet();
            $sheet2->setTitle(mb_substr($isPaidOnly ? 'مسددات الفريلانسرز' : 'مستحقات التاسكات الفريلانسرز', 0, 31));
            $this->buildTasksSheet($sheet2, $month, $freelancersList);
        }

        // ورقة 3: عمولات المبيعات إن طُلبت
        if ($includeCommissions) {
            $commissionsData = $this->commissionService->getCommissionsSheet();
            $repsData = $commissionsData['sales_reps'] ?? [];
            $sheet3 = $spreadsheet->createSheet();
            $sheet3->setTitle(mb_substr('عمولات المبيعات والأرباح', 0, 31));
            $this->buildCommissionsSheet($sheet3, $month, $repsData);
        }

        // الورقة الأولى هي النشطة افتراضياً
        $spreadsheet->setActiveSheetIndex(0);

        // 5. التصدير المباشر
        $cleanMonth = str_replace('-', '_', $month);
        $fileName = $isPaidOnly
            ? "كشف_رواتب_المسددين_فقط_{$cleanMonth}.xlsx"
            : "كشف_مسير_الرواتب_الشامل_{$cleanMonth}.xlsx";

        return new StreamedResponse(
            function () use ($spreadsheet) {
                $writer = new Xlsx($spreadsheet);
                $writer->save('php://output');
            },
            200,
            [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => "attachment; filename=\"{$fileName}\"",
                'Cache-Control' => 'max-age=0, no-cache, no-store, must-revalidate',
                'Pragma' => 'public',
            ]
        );
    }

    /**
     * بناء ورقة مسير الرواتب الشهرية التفصيلية (كل واحد خد كام بالتحديد)
     */
    protected function buildSalariesSheet(Worksheet $sheet, string $month, array $items, array $summary, bool $isPaidOnly = false): void
    {
        $sheet->setRightToLeft(true);
        $sheet->setShowGridLines(true);

        // 1. العنوان الرئيسي
        $sheet->mergeCells('A1:N2');
        $mainTitle = $isPaidOnly
            ? "كشف مسير الرواتب والأجور الشهرية - الموظفين المسددين فقط"
            : "كشف مسير الرواتب والأجور الشهرية المعتمد - التقرير الشامل";
        $sheet->setCellValue('A1', $mainTitle);
        $sheet->getStyle('A1')->applyFromArray([
            'font' => ['bold' => true, 'size' => 16, 'color' => ['rgb' => 'FFFFFF']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $isPaidOnly ? self::COLOR_GREEN_DARK : self::COLOR_NAVY_DARK]],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(22);
        $sheet->getRowDimension(2)->setRowHeight(22);

        // 2. شريط بيانات الشهر والتاريخ والنطاق
        $sheet->mergeCells('A3:N3');
        $today = date('Y-m-d');
        $itemCount = count($items);
        $scopeLabel = $isPaidOnly
            ? "النطاق: الموظفين الذين تم الصرف لهم فقط ({$itemCount} موظف مسدد)"
            : "النطاق: التقرير الشامل (كافة الموظفين والمستحقين المسددين وبانتظار الصرف)";
        $sheet->setCellValue('A3', "شهر الاستحقاق: {$month}    •    {$scopeLabel}    •    تاريخ إصدار الكشف: {$today}    •    نظام الإدارة المالية OMS");
        $sheet->getStyle('A3')->applyFromArray([
            'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => '475569']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F1F5F9']],
            'borders' => ['bottom' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::COLOR_BORDER_MED]]],
        ]);
        $sheet->getRowDimension(3)->setRowHeight(25);

        // 3. كروت مؤشرات الرواتب (KPI Cards) في الصفوف 5-6
        $totalPaid = (float) ($summary['total_paid_amount'] ?? ($summary['total_paid'] ?? 0));
        $paidCount = (int) ($summary['paid_count'] ?? 0);
        $unpaidCount = $isPaidOnly ? 0 : (int) ($summary['unpaid_count'] ?? 0);
        $totalEmployees = $isPaidOnly ? $itemCount : (int) ($summary['total_employees_count'] ?? 0);

        // كارت 1: إجمالي المنصرف والمسدد (A5:C6)
        $sheet->mergeCells('A5:C5');
        $sheet->setCellValue('A5', 'إجمالي الرواتب المنصرفة');
        $sheet->mergeCells('A6:C6');
        $sheet->setCellValue('A6', $totalPaid);
        $sheet->getStyle('A6')->getNumberFormat()->setFormatCode('#,##0.00 "ج.م"');
        $this->styleKpiCard($sheet, 'A5', 'C6', self::COLOR_GREEN_DARK, self::COLOR_GREEN_BG, self::COLOR_GREEN_MED, self::COLOR_GREEN_BORDER);

        // كارت 2: عدد الموظفين المسدد لهم (D5:F6)
        $sheet->mergeCells('D5:F5');
        $sheet->setCellValue('D5', 'تم الصرف لهم بنجاح');
        $sheet->mergeCells('D6:F6');
        $sheet->setCellValue('D6', "{$paidCount} موظف");
        $this->styleKpiCard($sheet, 'D5', 'F6', self::COLOR_BLUE_DARK, self::COLOR_BLUE_BG, self::COLOR_BLUE_MED, self::COLOR_BLUE_BORDER);

        // كارت 3: المتبقي بانتظار الصرف (G5:I6)
        $sheet->mergeCells('G5:I5');
        $sheet->setCellValue('G5', $isPaidOnly ? 'حالة التصفية' : 'بانتظار الصرف');
        $sheet->mergeCells('G6:I6');
        $sheet->setCellValue('G6', $isPaidOnly ? 'المسددين فقط' : "{$unpaidCount} موظف");
        $this->styleKpiCard($sheet, 'G5', 'I6', $isPaidOnly ? self::COLOR_GREEN_DARK : self::COLOR_AMBER_DARK, $isPaidOnly ? self::COLOR_GREEN_BG : self::COLOR_AMBER_BG, $isPaidOnly ? self::COLOR_GREEN_MED : self::COLOR_AMBER_MED, $isPaidOnly ? self::COLOR_GREEN_BORDER : self::COLOR_AMBER_BORDER);

        // كارت 4: إجمالي قوة العمل المشمولة (J5:L6)
        $sheet->mergeCells('J5:L5');
        $sheet->setCellValue('J5', $isPaidOnly ? 'إجمالي المشمولين بالكشف' : 'إجمالي موظفي المنظومة');
        $sheet->mergeCells('J6:L6');
        $sheet->setCellValue('J6', "{$totalEmployees} موظف");
        $this->styleKpiCard($sheet, 'J5', 'L6', self::COLOR_NAVY_DARK, 'F8FAFC', self::COLOR_NAVY_DARK, self::COLOR_BORDER_MED);

        // كارت 5: نسبة إنجاز المسير (M5:N6)
        $completionRate = $isPaidOnly ? 1.0 : ($totalEmployees > 0 ? ($paidCount / $totalEmployees) : 0);
        $sheet->mergeCells('M5:N5');
        $sheet->setCellValue('M5', 'نسبة مسير الكشف');
        $sheet->mergeCells('M6:N6');
        $sheet->setCellValue('M6', $completionRate);
        $sheet->getStyle('M6')->getNumberFormat()->setFormatCode('0.0%');
        $this->styleKpiCard($sheet, 'M5', 'N6', self::COLOR_PURPLE_DARK, self::COLOR_PURPLE_BG, self::COLOR_PURPLE_MED, self::COLOR_PURPLE_BORDER);

        // 4. جدول مسير الرواتب التفصيلي
        $headers = [
            'A8' => 'م',
            'B8' => 'اسم الموظف / المستفيد',
            'C8' => 'المسمى الوظيفي',
            'D8' => 'الدور الوظيفي',
            'E8' => 'نظام العمل',
            'F8' => 'الراتب الأساسي (ج.م)',
            'G8' => 'المبلغ المنصرف (ج.م)',
            'H8' => 'حالة الصرف',
            'I8' => 'تاريخ الصرف',
            'J8' => 'طريقة السداد',
            'K8' => 'الخزينة / الحساب المنصرف منه',
            'L8' => 'رقم المعاملة المالية',
            'M8' => 'الرقم المرجعي',
            'N8' => 'ملاحظات وتفاصيل الاستحقاق',
        ];

        foreach ($headers as $cell => $text) {
            $sheet->setCellValue($cell, $text);
        }
        $this->styleTableHeader($sheet, 'A8:N8', self::COLOR_NAVY_DARK);
        $sheet->getRowDimension(8)->setRowHeight(27);

        $row = 9;
        $idx = 1;

        if (empty($items)) {
            $sheet->mergeCells("A9:N9");
            $sheet->setCellValue("A9", $isPaidOnly ? "لا توجد رواتب مسددة مسجلة في هذا الشهر حتى الآن" : "لا توجد سجلات رواتب مسجلة لهذا الشهر");
            $sheet->getStyle("A9")->applyFromArray([
                'font' => ['bold' => true, 'color' => ['rgb' => '64748B']],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F8FAFC']],
            ]);
            $sheet->getRowDimension(9)->setRowHeight(35);
            $lastDataRow = 9;
            $row = 10;
        } else {
            foreach ($items as $item) {
                $isPaid = !empty($item['is_paid']);
                $baseSalary = isset($item['base_salary']) && $item['base_salary'] !== null ? (float) $item['base_salary'] : null;
                $amountPaid = $isPaid ? (float) ($item['amount_paid'] ?? 0) : 0.0;

                $sheet->setCellValue("A{$row}", $idx++);
                $sheet->setCellValue("B{$row}", $item['name'] ?? $item['user_name']);
                $sheet->setCellValue("C{$row}", $item['job_title'] ?: '—');
                $sheet->setCellValue("D{$row}", $item['role_label'] ?: 'موظف');
                $sheet->setCellValue("E{$row}", $item['work_type_label'] ?: 'من مقر العمل');
                
                // الراتب الأساسي
                if ($baseSalary !== null) {
                    $sheet->setCellValue("F{$row}", $baseSalary);
                    $sheet->getStyle("F{$row}")->getNumberFormat()->setFormatCode('#,##0.00');
                } else {
                    $sheet->setCellValue("F{$row}", '—');
                }

                // المبلغ المنصرف
                if ($isPaid) {
                    $sheet->setCellValue("G{$row}", $amountPaid);
                    $sheet->getStyle("G{$row}")->getNumberFormat()->setFormatCode('#,##0.00');
                    $sheet->getStyle("G{$row}")->getFont()->setBold(true)->getColor()->setRGB(self::COLOR_GREEN_DARK);
                } else {
                    $sheet->setCellValue("G{$row}", 0.0);
                    $sheet->getStyle("G{$row}")->getNumberFormat()->setFormatCode('#,##0.00');
                    $sheet->getStyle("G{$row}")->getFont()->getColor()->setRGB('94A3B8');
                }

                // حالة الصرف
                $sheet->setCellValue("H{$row}", $isPaid ? 'تم الصرف بنجاح' : 'بانتظار الصرف');
                if ($isPaid) {
                    $sheet->getStyle("H{$row}")->applyFromArray([
                        'font' => ['bold' => true, 'color' => ['rgb' => self::COLOR_GREEN_DARK]],
                        'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::COLOR_GREEN_BG]],
                    ]);
                } else {
                    $sheet->getStyle("H{$row}")->applyFromArray([
                        'font' => ['bold' => true, 'color' => ['rgb' => self::COLOR_AMBER_DARK]],
                        'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::COLOR_AMBER_BG]],
                    ]);
                }

                // تفاصيل الدفع
                $sheet->setCellValue("I{$row}", $isPaid ? ($item['payment_date'] ?: '—') : '—');
                $sheet->setCellValue("J{$row}", $isPaid ? ($item['payment_method'] ?: '—') : '—');
                $sheet->setCellValue("K{$row}", $isPaid ? ($item['account_name'] ?: '—') : '—');
                $sheet->setCellValue("L{$row}", $isPaid ? ($item['transaction_number'] ?: '—') : '—');
                $sheet->setCellValue("M{$row}", $isPaid ? ($item['reference_number'] ?? '—') : '—');
                $sheet->setCellValue("N{$row}", $isPaid ? "تم سداد راتب شهر {$month}" : "مستحق للصرف عن شهر {$month}");

                // تنسيق الصف
                $this->styleDataRow($sheet, "A{$row}:N{$row}", $idx % 2 === 0);
                $sheet->getStyle("A{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $sheet->getStyle("D{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $sheet->getStyle("E{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $sheet->getStyle("H{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $sheet->getStyle("I{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $sheet->getStyle("L{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $sheet->getRowDimension($row)->setRowHeight(23);
                $row++;
            }
            $lastDataRow = max($row - 1, 9);
        }

        // صف الإجمالي الختامي
        $sheet->setCellValue("A{$row}", $isPaidOnly ? 'إجمالي رواتب المسددين' : 'الإجمالي الكلي لمسير الرواتب');
        $sheet->mergeCells("A{$row}:E{$row}");

        // إجمالي الرواتب الأساسية
        $sheet->setCellValue("F{$row}", !empty($items) ? "=SUM(F9:F{$lastDataRow})" : 0);
        $sheet->getStyle("F{$row}")->getNumberFormat()->setFormatCode('#,##0.00');

        // إجمالي ما تم صرفه فعلياً
        $sheet->setCellValue("G{$row}", !empty($items) ? "=SUM(G9:G{$lastDataRow})" : 0);
        $sheet->getStyle("G{$row}")->getNumberFormat()->setFormatCode('#,##0.00');

        $statusSummaryText = $isPaidOnly
            ? "إجمالي المسددين المشمولين بالكشف: {$paidCount} موظف"
            : "مسدد: {$paidCount} | متبقي: {$unpaidCount}";
        $sheet->setCellValue("H{$row}", $statusSummaryText);
        $sheet->mergeCells("H{$row}:N{$row}");

        $this->styleTotalRow($sheet, "A{$row}:N{$row}", self::COLOR_NAVY_DARK, 'F1F5F9');
        $sheet->getRowDimension($row)->setRowHeight(26);

        // ضبط عرض الأعمدة
        $sheet->getColumnDimension('A')->setWidth(7);
        $sheet->getColumnDimension('B')->setWidth(26);
        $sheet->getColumnDimension('C')->setWidth(22);
        $sheet->getColumnDimension('D')->setWidth(16);
        $sheet->getColumnDimension('E')->setWidth(18);
        $sheet->getColumnDimension('F')->setWidth(20);
        $sheet->getColumnDimension('G')->setWidth(20);
        $sheet->getColumnDimension('H')->setWidth(18);
        $sheet->getColumnDimension('I')->setWidth(14);
        $sheet->getColumnDimension('J')->setWidth(20);
        $sheet->getColumnDimension('K')->setWidth(24);
        $sheet->getColumnDimension('L')->setWidth(20);
        $sheet->getColumnDimension('M')->setWidth(18);
        $sheet->getColumnDimension('N')->setWidth(28);
    }

    /**
     * بناء ورقة مستحقات الفريلانسرز والعمل بالتاسك
     */
    protected function buildTasksSheet(Worksheet $sheet, string $month, array $freelancers): void
    {
        $sheet->setRightToLeft(true);
        $sheet->setShowGridLines(true);

        // العنوان
        $sheet->mergeCells('A1:I2');
        $sheet->setCellValue('A1', "كشف مستحقات العمل بنظام المهام (التاسكات) والفريلانسرز");
        $sheet->getStyle('A1')->applyFromArray([
            'font' => ['bold' => true, 'size' => 15, 'color' => ['rgb' => 'FFFFFF']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::COLOR_AMBER_DARK]],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(22);
        $sheet->getRowDimension(2)->setRowHeight(22);

        $headers = [
            'A3' => 'م',
            'B3' => 'اسم الفريلانسر / المتعاون',
            'C3' => 'المسمى الوظيفي / التخصص',
            'D3' => 'المهام المعلقة غير المسددة',
            'E3' => 'قيمة المستحقات المعلقة (ج.م)',
            'F3' => 'إجمالي المسدد سابقاً (ج.م)',
            'G3' => 'طريقة السداد المعتمدة',
            'H3' => 'بيانات الحساب / المحفظة',
            'I3' => 'حالة المستحقات',
        ];

        foreach ($headers as $cell => $text) {
            $sheet->setCellValue($cell, $text);
        }
        $this->styleTableHeader($sheet, 'A3:I3', self::COLOR_AMBER_MED);
        $sheet->getRowDimension(3)->setRowHeight(26);

        $row = 4;
        $idx = 1;

        foreach ($freelancers as $f) {
            $unpaidTasks = (int) ($f['unpaid_tasks_count'] ?? 0);
            $unpaidAmount = (float) ($f['unpaid_amount'] ?? 0);
            $paidAmount = (float) ($f['total_paid_amount'] ?? 0);

            $paymentMethodInfo = '—';
            if (!empty($f['instapay'])) {
                $paymentMethodInfo = 'إنستاباي: ' . $f['instapay'];
            } elseif (!empty($f['wallet'])) {
                $paymentMethodInfo = 'محفظة: ' . $f['wallet'];
            } elseif (!empty($f['bank_account'])) {
                $paymentMethodInfo = 'بنك: ' . ($f['bank_name'] ?? '') . ' - ' . $f['bank_account'];
            }

            $sheet->setCellValue("A{$row}", $idx++);
            $sheet->setCellValue("B{$row}", $f['name']);
            $sheet->setCellValue("C{$row}", $f['job_title'] ?: 'فريلانسر مستقل');
            $sheet->setCellValue("D{$row}", $unpaidTasks);
            $sheet->getStyle("D{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

            $sheet->setCellValue("E{$row}", $unpaidAmount);
            $sheet->getStyle("E{$row}")->getNumberFormat()->setFormatCode('#,##0.00');

            $sheet->setCellValue("F{$row}", $paidAmount);
            $sheet->getStyle("F{$row}")->getNumberFormat()->setFormatCode('#,##0.00');

            $sheet->setCellValue("G{$row}", !empty($f['wallet']) ? 'محفظة إلكترونية' : (!empty($f['instapay']) ? 'إنستاباي' : 'تحويل بنكي'));
            $sheet->setCellValue("H{$row}", $paymentMethodInfo);
            $sheet->setCellValue("I{$row}", $unpaidTasks > 0 ? "يوجد {$unpaidTasks} مهام مستحقة" : 'خالص ومسدد بالكامل');

            $this->styleDataRow($sheet, "A{$row}:I{$row}", $idx % 2 === 0);
            $sheet->getStyle("A{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getRowDimension($row)->setRowHeight(23);
            $row++;
        }

        $lastDataRow = max($row - 1, 4);

        // صف الإجمالي
        $sheet->setCellValue("A{$row}", 'إجمالي مستحقات الفريلانسرز');
        $sheet->mergeCells("A{$row}:D{$row}");
        $sheet->setCellValue("E{$row}", "=SUM(E4:E{$lastDataRow})");
        $sheet->getStyle("E{$row}")->getNumberFormat()->setFormatCode('#,##0.00');

        $sheet->setCellValue("F{$row}", "=SUM(F4:F{$lastDataRow})");
        $sheet->getStyle("F{$row}")->getNumberFormat()->setFormatCode('#,##0.00');

        $sheet->setCellValue("G{$row}", '');
        $sheet->mergeCells("G{$row}:I{$row}");

        $this->styleTotalRow($sheet, "A{$row}:I{$row}", self::COLOR_AMBER_DARK, self::COLOR_AMBER_BG);
        $sheet->getRowDimension($row)->setRowHeight(26);

        // عرض الأعمدة
        $sheet->getColumnDimension('A')->setWidth(7);
        $sheet->getColumnDimension('B')->setWidth(26);
        $sheet->getColumnDimension('C')->setWidth(22);
        $sheet->getColumnDimension('D')->setWidth(18);
        $sheet->getColumnDimension('E')->setWidth(22);
        $sheet->getColumnDimension('F')->setWidth(20);
        $sheet->getColumnDimension('G')->setWidth(20);
        $sheet->getColumnDimension('H')->setWidth(28);
        $sheet->getColumnDimension('I')->setWidth(24);
    }

    /**
     * بناء ورقة عمولات المبيعات
     */
    protected function buildCommissionsSheet(Worksheet $sheet, string $month, array $reps): void
    {
        $sheet->setRightToLeft(true);
        $sheet->setShowGridLines(true);

        // العنوان
        $sheet->mergeCells('A1:H2');
        $sheet->setCellValue('A1', "كشف عمولات المبيعات والأرباح المستحقة والمسددة");
        $sheet->getStyle('A1')->applyFromArray([
            'font' => ['bold' => true, 'size' => 15, 'color' => ['rgb' => 'FFFFFF']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::COLOR_PURPLE_DARK]],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(22);
        $sheet->getRowDimension(2)->setRowHeight(22);

        $headers = [
            'A3' => 'م',
            'B3' => 'مسؤول المبيعات / الشريك',
            'C3' => 'المسمى الوظيفي',
            'D3' => 'نظام احتساب العمولة',
            'E3' => 'العمولات المعلقة غير المصروفة (ج.م)',
            'F3' => 'إجمالي العمولات المسددة (ج.م)',
            'G3' => 'عدد العملاء التابعين',
            'H3' => 'حالة الحساب',
        ];

        foreach ($headers as $cell => $text) {
            $sheet->setCellValue($cell, $text);
        }
        $this->styleTableHeader($sheet, 'A3:H3', self::COLOR_PURPLE_MED);
        $sheet->getRowDimension(3)->setRowHeight(26);

        $row = 4;
        $idx = 1;

        foreach ($reps as $r) {
            $pendingAmt = (float) ($r['pending_amount'] ?? 0);
            $paidAmt = (float) ($r['total_paid_amount'] ?? 0);
            $clientsCount = (int) ($r['clients_count'] ?? 0);

            $sheet->setCellValue("A{$row}", $idx++);
            $sheet->setCellValue("B{$row}", $r['name']);
            $sheet->setCellValue("C{$row}", $r['job_title'] ?: 'مسؤول مبيعات');
            $sheet->setCellValue("D{$row}", $r['commission_type_label'] ?? 'نسبة مئوية');

            $sheet->setCellValue("E{$row}", $pendingAmt);
            $sheet->getStyle("E{$row}")->getNumberFormat()->setFormatCode('#,##0.00');

            $sheet->setCellValue("F{$row}", $paidAmt);
            $sheet->getStyle("F{$row}")->getNumberFormat()->setFormatCode('#,##0.00');

            $sheet->setCellValue("G{$row}", "{$clientsCount} عميل");
            $sheet->getStyle("G{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

            $sheet->setCellValue("H{$row}", $pendingAmt > 0 ? "يوجد عمولات معلقة" : 'مسدد بالكامل');

            $this->styleDataRow($sheet, "A{$row}:H{$row}", $idx % 2 === 0);
            $sheet->getStyle("A{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getRowDimension($row)->setRowHeight(23);
            $row++;
        }

        $lastDataRow = max($row - 1, 4);

        // صف الإجمالي
        $sheet->setCellValue("A{$row}", 'إجمالي العمولات المستحقة والمسددة');
        $sheet->mergeCells("A{$row}:D{$row}");
        $sheet->setCellValue("E{$row}", "=SUM(E4:E{$lastDataRow})");
        $sheet->getStyle("E{$row}")->getNumberFormat()->setFormatCode('#,##0.00');

        $sheet->setCellValue("F{$row}", "=SUM(F4:F{$lastDataRow})");
        $sheet->getStyle("F{$row}")->getNumberFormat()->setFormatCode('#,##0.00');

        $sheet->setCellValue("G{$row}", '');
        $sheet->mergeCells("G{$row}:H{$row}");

        $this->styleTotalRow($sheet, "A{$row}:H{$row}", self::COLOR_PURPLE_DARK, self::COLOR_PURPLE_BG);
        $sheet->getRowDimension($row)->setRowHeight(26);

        // عرض الأعمدة
        $sheet->getColumnDimension('A')->setWidth(7);
        $sheet->getColumnDimension('B')->setWidth(26);
        $sheet->getColumnDimension('C')->setWidth(22);
        $sheet->getColumnDimension('D')->setWidth(20);
        $sheet->getColumnDimension('E')->setWidth(24);
        $sheet->getColumnDimension('F')->setWidth(22);
        $sheet->getColumnDimension('G')->setWidth(18);
        $sheet->getColumnDimension('H')->setWidth(24);
    }

    /**
     * تنسيق كارت المؤشر المالي (KPI Card)
     */
    protected function styleKpiCard(
        Worksheet $sheet,
        string $topCell,
        string $bottomCell,
        string $titleColor,
        string $bgColor,
        string $valueColor,
        string $borderColor
    ): void {
        $sheet->getStyle($topCell)->applyFromArray([
            'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => $titleColor]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $bgColor]],
        ]);

        $sheet->getStyle($bottomCell)->applyFromArray([
            'font' => ['bold' => true, 'size' => 13.5, 'color' => ['rgb' => $valueColor]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $bgColor]],
        ]);

        $range = explode(':', $topCell)[0] . ':' . explode(':', $bottomCell)[array_key_last(explode(':', $bottomCell))];
        $sheet->getStyle($range)->applyFromArray([
            'borders' => [
                'outline' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => $borderColor]],
            ],
        ]);
        $sheet->getRowDimension(5)->setRowHeight(22);
        $sheet->getRowDimension(6)->setRowHeight(30);
    }

    /**
     * تنسيق رأس الجدول
     */
    protected function styleTableHeader(Worksheet $sheet, string $range, string $headerBg): void
    {
        $sheet->getStyle($range)->applyFromArray([
            'font' => ['bold' => true, 'size' => 10.5, 'color' => ['rgb' => 'FFFFFF']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $headerBg]],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::COLOR_BORDER_MED]]],
        ]);
    }

    /**
     * تنسيق صفوف البيانات
     */
    protected function styleDataRow(Worksheet $sheet, string $range, bool $isAlternate): void
    {
        $bg = $isAlternate ? self::COLOR_BG_LIGHT : 'FFFFFF';
        $sheet->getStyle($range)->applyFromArray([
            'font' => ['size' => 10],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::COLOR_BORDER_LIGHT]]],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $bg]],
        ]);
    }

    /**
     * تنسيق صف الإجمالي الختامي
     */
    protected function styleTotalRow(Worksheet $sheet, string $range, string $textColor, string $bgColor): void
    {
        $sheet->getStyle($range)->applyFromArray([
            'font' => ['bold' => true, 'size' => 11, 'color' => ['rgb' => $textColor]],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $bgColor]],
            'borders' => [
                'top' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::COLOR_BORDER_MED]],
                'bottom' => ['borderStyle' => Border::BORDER_DOUBLE, 'color' => ['rgb' => $textColor]],
            ],
        ]);
    }
}
