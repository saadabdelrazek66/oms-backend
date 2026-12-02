<?php

namespace App\Modules\Finance\Services;

use App\Modules\Finance\Enums\PaymentMethod;
use App\Modules\Finance\Enums\RevenueNature;
use App\Modules\Finance\Enums\TransactionStatus;
use App\Modules\Finance\Enums\TransactionType;
use App\Modules\Finance\Models\FinancialTransaction;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class FinancialExcelExportService
{
    // ألوان فاخرة للتقارير التنفيذية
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

    private const COLOR_PURPLE_DARK  = '581C87'; // Purple 900
    private const COLOR_PURPLE_BG    = 'FAF5FF'; // Purple 50
    private const COLOR_PURPLE_BORDER= 'A855F7'; // Purple 500

    /**
     * إنشاء وتصدير شيت إكسل مالي مفصل وفائق الاحترافية للأرباح وتوزيع الشركاء
     */
    public function export(string $startDate, string $endDate, array $customPartners = []): StreamedResponse
    {
        // 1. جلب الإيرادات المكتملة والمصروفات التشغيلية المعترف بها (بما فيها الأقساط الموزعة على الفترة)
        $incomes = FinancialTransaction::with(['category', 'account', 'entity', 'project'])
            ->where('type', TransactionType::INCOME)
            ->where('status', TransactionStatus::COMPLETED)
            ->whereBetween('transaction_date', [$startDate, $endDate])
            ->orderBy('transaction_date', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        $expenses = app(ExpenseAmortizationService::class)
            ->getRecognizedPeriodExpenses($startDate, $endDate, ['category', 'account', 'entity', 'project']);

        $totalIncome = (float) $incomes->sum('amount_in_base_currency');
        $totalExpense = (float) $expenses->sum('amount_in_base_currency');
        $netProfit = $totalIncome - $totalExpense;
        $profitMargin = $totalIncome > 0 ? ($netProfit / $totalIncome) : 0.0;

        // تحليل الإيرادات حسب مصادر العملاء (من أين جاءت الأموال)
        $incomesByClient = [];
        foreach ($incomes as $trx) {
            $clientName = $trx->beneficiary_name ?: ($trx->entity?->name ?: ($trx->payer_name ?: 'عميل نقدي مباشر'));
            if (!isset($incomesByClient[$clientName])) {
                $incomesByClient[$clientName] = ['name' => $clientName, 'count' => 0, 'total' => 0.0];
            }
            $incomesByClient[$clientName]['count']++;
            $incomesByClient[$clientName]['total'] += (float) $trx->amount_in_base_currency;
        }
        usort($incomesByClient, fn($a, $b) => $b['total'] <=> $a['total']);

        // تحليل الإيرادات حسب البند
        $incomesByCategory = [];
        foreach ($incomes as $trx) {
            $catName = $trx->category?->name ?: 'إيرادات عامة غير مصنفة';
            if (!isset($incomesByCategory[$catName])) {
                $incomesByCategory[$catName] = ['name' => $catName, 'count' => 0, 'total' => 0.0];
            }
            $incomesByCategory[$catName]['count']++;
            $incomesByCategory[$catName]['total'] += (float) $trx->amount_in_base_currency;
        }
        usort($incomesByCategory, fn($a, $b) => $b['total'] <=> $a['total']);

        // تحليل المصروفات حسب التصنيف (أين تم الصرف)
        $expensesByCategory = [];
        foreach ($expenses as $trx) {
            $catName = $trx->category?->name ?: 'مصروفات تشغيلية عامة';
            if (!isset($expensesByCategory[$catName])) {
                $expensesByCategory[$catName] = ['name' => $catName, 'count' => 0, 'total' => 0.0];
            }
            $expensesByCategory[$catName]['count']++;
            $expensesByCategory[$catName]['total'] += (float) $trx->amount_in_base_currency;
        }
        usort($expensesByCategory, fn($a, $b) => $b['total'] <=> $a['total']);

        // قائمة الشركاء الافتراضية إذا لم تُمرر
        $partners = !empty($customPartners) ? $customPartners : [
            ['name' => 'الشريك الأول', 'percentage' => 50.0, 'notes' => 'حصة الأرباح المعتمدة'],
            ['name' => 'الشريك الثاني', 'percentage' => 50.0, 'notes' => 'حصة الأرباح المعتمدة'],
        ];

        // 2. بناء ملف الإكسل
        $spreadsheet = new Spreadsheet();
        
        // ضبط الخط المعتمد الفاخر لعموم الملف
        $spreadsheet->getDefaultStyle()->getFont()->setName('Segoe UI')->setSize(10.5);

        // ورقة 1: الملخص التنفيذي وتوزيع الأرباح
        $sheet1 = $spreadsheet->getActiveSheet();
        $sheet1->setTitle('الملخص التنفيذي والأرباح');
        $this->buildSummarySheet(
            $sheet1,
            $startDate,
            $endDate,
            $totalIncome,
            $totalExpense,
            $netProfit,
            $profitMargin,
            $incomesByClient,
            $incomesByCategory,
            $expensesByCategory,
            $partners
        );

        // ورقة 2: سجل الإيرادات المفصل
        $sheet2 = $spreadsheet->createSheet();
        $sheet2->setTitle('سجل الإيرادات التفصيلي');
        $this->buildRevenuesSheet($sheet2, $startDate, $endDate, $incomes);

        // ورقة 3: سجل المصروفات المفصل
        $sheet3 = $spreadsheet->createSheet();
        $sheet3->setTitle('سجل المصروفات التفصيلي');
        $this->buildExpensesSheet($sheet3, $startDate, $endDate, $expenses);

        // تفعيل الورقة الأولى
        $spreadsheet->setActiveSheetIndex(0);

        // 3. اسم الملف والتصدير
        $cleanStart = str_replace('-', '', $startDate);
        $cleanEnd = str_replace('-', '', $endDate);
        $fileName = "تقرير_الأداء_المالي_والأرباح_{$cleanStart}_{$cleanEnd}.xlsx";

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
     * بناء ورقة الملخص التنفيذي والتحليل المالي وتوزيع الأرباح
     */
    protected function buildSummarySheet(
        Worksheet $sheet,
        string $startDate,
        string $endDate,
        float $totalIncome,
        float $totalExpense,
        float $netProfit,
        float $profitMargin,
        array $incomesByClient,
        array $incomesByCategory,
        array $expensesByCategory,
        array $partners
    ): void {
        $sheet->setRightToLeft(true);
        $sheet->setShowGridLines(true);

        // 1. شريط العنوان الرئيسي الملوكي
        $sheet->mergeCells('A1:G2');
        $sheet->setCellValue('A1', "تقرير الأداء المالي وصافي الأرباح القابلة للتوزيع");
        $sheet->getStyle('A1')->applyFromArray([
            'font' => ['bold' => true, 'size' => 16, 'color' => ['rgb' => 'FFFFFF']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::COLOR_NAVY_DARK]],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(22);
        $sheet->getRowDimension(2)->setRowHeight(22);

        // 2. شريط بيانات التقرير والفترة الزمنية
        $sheet->mergeCells('A3:G3');
        $today = date('Y-m-d');
        $sheet->setCellValue('A3', "الفترة المحاسبية: من {$startDate} إلى {$endDate}    •    تاريخ إصدار التقرير: {$today}    •    نظام الإدارة المالية OMS");
        $sheet->getStyle('A3')->applyFromArray([
            'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => '475569']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F1F5F9']],
            'borders' => ['bottom' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::COLOR_BORDER_MED]]],
        ]);
        $sheet->getRowDimension(3)->setRowHeight(25);

        // 3. كروت المؤشرات المالية الـ 4 (KPI Cards) في الصفوف 5-6
        // بطاقة 1: إجمالي الإيرادات (A5:B6)
        $sheet->mergeCells('A5:B5');
        $sheet->setCellValue('A5', 'إجمالي الإيرادات المحصلة');
        $sheet->mergeCells('A6:B6');
        $sheet->setCellValue('A6', $totalIncome);
        $sheet->getStyle('A6')->getNumberFormat()->setFormatCode('#,##0.00 "ج.م"');
        $this->styleKpiCard($sheet, 'A5', 'B6', self::COLOR_GREEN_DARK, self::COLOR_GREEN_BG, self::COLOR_GREEN_MED, self::COLOR_GREEN_BORDER);

        // بطاقة 2: إجمالي المصروفات (C5:D6)
        $sheet->mergeCells('C5:D5');
        $sheet->setCellValue('C5', 'إجمالي المصروفات التشغيلية');
        $sheet->mergeCells('C6:D6');
        $sheet->setCellValue('C6', $totalExpense);
        $sheet->getStyle('C6')->getNumberFormat()->setFormatCode('#,##0.00 "ج.م"');
        $this->styleKpiCard($sheet, 'C5', 'D6', self::COLOR_ROSE_DARK, self::COLOR_ROSE_BG, self::COLOR_ROSE_MED, self::COLOR_ROSE_BORDER);

        // بطاقة 3: صافي الأرباح (E5:F6) - بمعادلة إكسل حية
        $sheet->mergeCells('E5:F5');
        $sheet->setCellValue('E5', 'صافي الأرباح القابلة للتوزيع');
        $sheet->mergeCells('E6:F6');
        $sheet->setCellValue('E6', '=A6-C6');
        $sheet->getStyle('E6')->getNumberFormat()->setFormatCode('#,##0.00 "ج.م"');
        $profitColor = $netProfit >= 0 ? self::COLOR_BLUE_DARK : self::COLOR_ROSE_DARK;
        $profitBg = $netProfit >= 0 ? self::COLOR_BLUE_BG : self::COLOR_ROSE_BG;
        $profitBorder = $netProfit >= 0 ? self::COLOR_BLUE_BORDER : self::COLOR_ROSE_BORDER;
        $this->styleKpiCard($sheet, 'E5', 'F6', $profitColor, $profitBg, $profitColor, $profitBorder);

        // بطاقة 4: هامش الربحية (G5:G6)
        $sheet->setCellValue('G5', 'هامش الربحية');
        $sheet->setCellValue('G6', '=IF(A6>0, E6/A6, 0)');
        $sheet->getStyle('G6')->getNumberFormat()->setFormatCode('0.0%');
        $this->styleKpiCard($sheet, 'G5', 'G6', self::COLOR_PURPLE_DARK, self::COLOR_PURPLE_BG, self::COLOR_PURPLE_DARK, self::COLOR_PURPLE_BORDER);

        // 4. قسم التحليل المالي التفصيلي (من أين جاءت الأموال وأين صُرفت)
        $currentRow = 9;

        // عنوان القسم
        $sheet->mergeCells("A{$currentRow}:G{$currentRow}");
        $sheet->setCellValue("A{$currentRow}", "أولاً: ملخص مصادر الإيرادات وتوزيع المصروفات التشغيلية");
        $sheet->getStyle("A{$currentRow}")->applyFromArray([
            'font' => ['bold' => true, 'size' => 12.5, 'color' => ['rgb' => self::COLOR_NAVY_DARK]],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension($currentRow)->setRowHeight(25);
        $currentRow++;

        // جدول 1: مصادر الإيرادات حسب العملاء والمشاريع (الأعمدة A إلى C)
        $table1Start = $currentRow;
        $sheet->setCellValue("A{$table1Start}", 'م');
        $sheet->setCellValue("B{$table1Start}", 'العميل / جهة الإيراد');
        $sheet->setCellValue("C{$table1Start}", 'المبلغ المحصل (ج.م)');
        $this->styleTableHeader($sheet, "A{$table1Start}:C{$table1Start}", self::COLOR_GREEN_DARK);
        $sheet->getRowDimension($table1Start)->setRowHeight(24);

        $r = $table1Start + 1;
        $idx = 1;
        foreach (array_slice($incomesByClient, 0, 10) as $client) {
            $sheet->setCellValue("A{$r}", $idx++);
            $sheet->setCellValue("B{$r}", $client['name']);
            $sheet->setCellValue("C{$r}", $client['total']);
            $sheet->getStyle("C{$r}")->getNumberFormat()->setFormatCode('#,##0.00');

            $this->styleDataRow($sheet, "A{$r}:C{$r}", $idx % 2 === 0);
            $sheet->getStyle("A{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getRowDimension($r)->setRowHeight(22);
            $r++;
        }

        // إجمالي الإيرادات
        $sheet->setCellValue("A{$r}", 'إجمالي الإيرادات');
        $sheet->mergeCells("A{$r}:B{$r}");
        $sheet->setCellValue("C{$r}", "=SUM(C" . ($table1Start + 1) . ":C" . ($r - 1) . ")");
        $sheet->getStyle("C{$r}")->getNumberFormat()->setFormatCode('#,##0.00');
        $this->styleTotalRow($sheet, "A{$r}:C{$r}", self::COLOR_GREEN_DARK, self::COLOR_GREEN_BG);
        $sheet->getRowDimension($r)->setRowHeight(24);
        $maxT1 = $r;

        // جدول 2: توزيع المصروفات حسب الأبواب التشغيلية (الأعمدة E إلى G)
        $table2Start = $table1Start;
        $sheet->setCellValue("E{$table2Start}", 'م');
        $sheet->setCellValue("F{$table2Start}", 'باب وبند المصروف');
        $sheet->setCellValue("G{$table2Start}", 'المبلغ المنصرف (ج.م)');
        $this->styleTableHeader($sheet, "E{$table2Start}:G{$table2Start}", self::COLOR_ROSE_DARK);
        $sheet->getRowDimension($table2Start)->setRowHeight(24);

        $r2 = $table2Start + 1;
        $idx2 = 1;
        foreach ($expensesByCategory as $cat) {
            $sheet->setCellValue("E{$r2}", $idx2++);
            $sheet->setCellValue("F{$r2}", $cat['name']);
            $sheet->setCellValue("G{$r2}", $cat['total']);
            $sheet->getStyle("G{$r2}")->getNumberFormat()->setFormatCode('#,##0.00');

            $this->styleDataRow($sheet, "E{$r2}:G{$r2}", $idx2 % 2 === 0);
            $sheet->getStyle("E{$r2}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getRowDimension($r2)->setRowHeight(22);
            $r2++;
        }

        // إجمالي المصروفات
        $sheet->setCellValue("E{$r2}", 'إجمالي المصروفات');
        $sheet->mergeCells("E{$r2}:F{$r2}");
        $sheet->setCellValue("G{$r2}", "=SUM(G" . ($table2Start + 1) . ":G" . ($r2 - 1) . ")");
        $sheet->getStyle("G{$r2}")->getNumberFormat()->setFormatCode('#,##0.00');
        $this->styleTotalRow($sheet, "E{$r2}:G{$r2}", self::COLOR_ROSE_DARK, self::COLOR_ROSE_BG);
        $sheet->getRowDimension($r2)->setRowHeight(24);
        $maxT2 = $r2;

        $currentRow = max($maxT1, $maxT2) + 3;

        // 5. قسم جدول توزيع الأرباح على الشركاء والمساهمين
        $sheet->mergeCells("A{$currentRow}:G{$currentRow}");
        $sheet->setCellValue("A{$currentRow}", "ثانياً: جدول احتساب وتوزيع صافي الأرباح على الشركاء والمساهمين");
        $sheet->getStyle("A{$currentRow}")->applyFromArray([
            'font' => ['bold' => true, 'size' => 13, 'color' => ['rgb' => self::COLOR_NAVY_DARK]],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension($currentRow)->setRowHeight(26);
        $currentRow++;

        $sheet->mergeCells("A{$currentRow}:G{$currentRow}");
        $sheet->setCellValue("A{$currentRow}", "بيان رسمي: يتم احتساب نصيب كل شريك من واقع صافي الأرباح التشغيلية المحققة للفترة وفق نسب المساهمة المعتمدة، مع ربط المبالغ بصيغ حية.");
        $sheet->getStyle("A{$currentRow}")->applyFromArray([
            'font' => ['italic' => true, 'size' => 9.5, 'color' => ['rgb' => '64748B']],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension($currentRow)->setRowHeight(20);
        $currentRow++;

        $pHeadersRow = $currentRow;
        $sheet->setCellValue("A{$pHeadersRow}", 'م');
        $sheet->setCellValue("B{$pHeadersRow}", 'اسم الشريك / المساهم');
        $sheet->setCellValue("C{$pHeadersRow}", 'نسبة الحصة (%)');
        $sheet->setCellValue("D{$pHeadersRow}", 'صافي أرباح الفترة (ج.م)');
        $sheet->mergeCells("D{$pHeadersRow}:E{$pHeadersRow}");
        $sheet->setCellValue("F{$pHeadersRow}", 'نصيب الشريك المستحق (ج.م)');
        $sheet->setCellValue("G{$pHeadersRow}", 'حالة الاعتماد والملاحظات');

        $this->styleTableHeader($sheet, "A{$pHeadersRow}:G{$pHeadersRow}", self::COLOR_BLUE_DARK);
        $sheet->getRowDimension($pHeadersRow)->setRowHeight(26);

        $pRow = $pHeadersRow + 1;
        $pIdx = 1;
        foreach ($partners as $partner) {
            $sheet->setCellValue("A{$pRow}", $pIdx++);
            $sheet->setCellValue("B{$pRow}", $partner['name'] ?? "شريك {$pIdx}");

            // النسبة المئوية
            $pct = isset($partner['percentage']) ? ((float) $partner['percentage']) / 100.0 : 0.5;
            $sheet->setCellValue("C{$pRow}", $pct);
            $sheet->getStyle("C{$pRow}")->getNumberFormat()->setFormatCode('0.00%');

            // صافي الأرباح (مرتبط بخلية صافي الأرباح E6)
            $sheet->mergeCells("D{$pRow}:E{$pRow}");
            $sheet->setCellValue("D{$pRow}", '=E6');
            $sheet->getStyle("D{$pRow}")->getNumberFormat()->setFormatCode('#,##0.00');

            // نصيب الشريك المستحق بمعادلة إكسل حية
            $sheet->setCellValue("F{$pRow}", "=ROUND(C{$pRow}*D{$pRow}, 2)");
            $sheet->getStyle("F{$pRow}")->getNumberFormat()->setFormatCode('#,##0.00');
            $sheet->getStyle("F{$pRow}")->getFont()->setBold(true);

            $sheet->setCellValue("G{$pRow}", $partner['notes'] ?? 'معتمد للتوزيع');

            $this->styleDataRow($sheet, "A{$pRow}:G{$pRow}", $pIdx % 2 === 0);
            $sheet->getStyle("A{$pRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("C{$pRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getRowDimension($pRow)->setRowHeight(24);
            $pRow++;
        }

        // صف الإجمالي للشركاء
        $sheet->setCellValue("A{$pRow}", 'الإجمالي');
        $sheet->mergeCells("A{$pRow}:B{$pRow}");

        $sheet->setCellValue("C{$pRow}", "=SUM(C" . ($pHeadersRow + 1) . ":C" . ($pRow - 1) . ")");
        $sheet->getStyle("C{$pRow}")->getNumberFormat()->setFormatCode('0.00%');

        $sheet->mergeCells("D{$pRow}:E{$pRow}");
        $sheet->setCellValue("D{$pRow}", '=E6');
        $sheet->getStyle("D{$pRow}")->getNumberFormat()->setFormatCode('#,##0.00');

        $sheet->setCellValue("F{$pRow}", "=SUM(F" . ($pHeadersRow + 1) . ":F" . ($pRow - 1) . ")");
        $sheet->getStyle("F{$pRow}")->getNumberFormat()->setFormatCode('#,##0.00');

        $sheet->setCellValue("G{$pRow}", 'مطابق لصافي الأرباح');

        $this->styleTotalRow($sheet, "A{$pRow}:G{$pRow}", self::COLOR_BLUE_DARK, self::COLOR_BLUE_BG);
        $sheet->getRowDimension($pRow)->setRowHeight(26);

        // ضبط عرض الأعمدة بدقة
        $sheet->getColumnDimension('A')->setWidth(7);
        $sheet->getColumnDimension('B')->setWidth(28);
        $sheet->getColumnDimension('C')->setWidth(20);
        $sheet->getColumnDimension('D')->setWidth(18);
        $sheet->getColumnDimension('E')->setWidth(18);
        $sheet->getColumnDimension('F')->setWidth(26);
        $sheet->getColumnDimension('G')->setWidth(25);
    }

    /**
     * بناء ورقة سجل الإيرادات المفصل (واضح كل جنيه جه منين بالتحديد)
     */
    protected function buildRevenuesSheet(Worksheet $sheet, string $startDate, string $endDate, $incomes): void
    {
        $sheet->setRightToLeft(true);
        $sheet->setShowGridLines(true);

        // شريط العنوان
        $sheet->mergeCells('A1:L2');
        $sheet->setCellValue('A1', "سجل الإيرادات والمقبوضات المفصل للفترة من {$startDate} إلى {$endDate}");
        $sheet->getStyle('A1')->applyFromArray([
            'font' => ['bold' => true, 'size' => 15, 'color' => ['rgb' => 'FFFFFF']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::COLOR_GREEN_DARK]],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(22);
        $sheet->getRowDimension(2)->setRowHeight(22);

        $headers = [
            'A3' => 'م',
            'B3' => 'رقم القيد / المعاملة',
            'C3' => 'تاريخ التحصيل',
            'D3' => 'العميل / جهة الإيراد',
            'E3' => 'طبيعة الإيراد',
            'F3' => 'المشروع / العقد التابع',
            'G3' => 'التصنيف المحاسبي',
            'H3' => 'الخزينة / الحساب المستلم',
            'I3' => 'طريقة التحصيل',
            'J3' => 'الرقم المرجعي',
            'K3' => 'المبلغ المحصل (ج.م)',
            'L3' => 'البيان وتفاصيل المعاملة',
        ];

        foreach ($headers as $cell => $text) {
            $sheet->setCellValue($cell, $text);
        }
        $this->styleTableHeader($sheet, 'A3:L3', self::COLOR_GREEN_DARK);
        $sheet->getRowDimension(3)->setRowHeight(26);

        $row = 4;
        $idx = 1;
        foreach ($incomes as $trx) {
            $clientName = $trx->beneficiary_name ?: ($trx->entity?->name ?: ($trx->payer_name ?: 'عميل مباشر'));
            $catName = $trx->category?->name ?: 'إيراد عام';
            $accName = $trx->account?->name ?: 'خزينة رئيسية';
            $projectName = $trx->project?->name ?: '—';
            
            // طبيعة الإيراد (عقد شهري مستمر / مشروع محدد / استشارة)
            $revenueNatureLabel = 'إيراد خدمات';
            if ($trx->revenue_nature) {
                $enum = $trx->revenue_nature instanceof RevenueNature ? $trx->revenue_nature : RevenueNature::tryFrom($trx->revenue_nature);
                $revenueNatureLabel = $enum ? $enum->label() : $trx->revenue_nature;
            }

            // طريقة الدفع
            $payMethodLabel = 'غير محدد';
            if ($trx->payment_method) {
                $pEnum = $trx->payment_method instanceof PaymentMethod ? $trx->payment_method : PaymentMethod::tryFrom($trx->payment_method);
                $payMethodLabel = $pEnum ? $pEnum->label() : $trx->payment_method;
            }

            $sheet->setCellValue("A{$row}", $idx++);
            $sheet->setCellValue("B{$row}", $trx->transaction_number);
            $sheet->setCellValue("C{$row}", $trx->transaction_date ? $trx->transaction_date->format('Y-m-d') : '—');
            $sheet->setCellValue("D{$row}", $clientName);
            $sheet->setCellValue("E{$row}", $revenueNatureLabel);
            $sheet->setCellValue("F{$row}", $projectName);
            $sheet->setCellValue("G{$row}", $catName);
            $sheet->setCellValue("H{$row}", $accName);
            $sheet->setCellValue("I{$row}", $payMethodLabel);
            $sheet->setCellValue("J{$row}", $trx->reference_number ?: '—');
            $sheet->setCellValue("K{$row}", (float) $trx->amount_in_base_currency);
            $sheet->getStyle("K{$row}")->getNumberFormat()->setFormatCode('#,##0.00');
            $sheet->setCellValue("L{$row}", $trx->notes ?: ($trx->description ?: '—'));

            $this->styleDataRow($sheet, "A{$row}:L{$row}", $idx % 2 === 0);
            $sheet->getStyle("A{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("B{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("C{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("J{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getRowDimension($row)->setRowHeight(23);
            $row++;
        }

        $lastDataRow = max($row - 1, 4);

        // صف الإجمالي الكلي للإيرادات
        $sheet->setCellValue("A{$row}", 'الإجمالي الكلي للإيرادات المحصلة للفترة');
        $sheet->mergeCells("A{$row}:J{$row}");
        $sheet->setCellValue("K{$row}", "=SUM(K4:K{$lastDataRow})");
        $sheet->getStyle("K{$row}")->getNumberFormat()->setFormatCode('#,##0.00');
        $sheet->setCellValue("L{$row}", 'مطابق لبيان الإيرادات');

        $this->styleTotalRow($sheet, "A{$row}:L{$row}", self::COLOR_GREEN_DARK, self::COLOR_GREEN_BG);
        $sheet->getRowDimension($row)->setRowHeight(26);

        // ضبط عرض الأعمدة
        $sheet->getColumnDimension('A')->setWidth(7);
        $sheet->getColumnDimension('B')->setWidth(21);
        $sheet->getColumnDimension('C')->setWidth(14);
        $sheet->getColumnDimension('D')->setWidth(28);
        $sheet->getColumnDimension('E')->setWidth(24);
        $sheet->getColumnDimension('F')->setWidth(22);
        $sheet->getColumnDimension('G')->setWidth(24);
        $sheet->getColumnDimension('H')->setWidth(25);
        $sheet->getColumnDimension('I')->setWidth(22);
        $sheet->getColumnDimension('J')->setWidth(18);
        $sheet->getColumnDimension('K')->setWidth(20);
        $sheet->getColumnDimension('L')->setWidth(35);
    }

    /**
     * بناء ورقة سجل المصروفات المفصل (واضح كل جنيه اتصرف فين ولأي بند)
     */
    protected function buildExpensesSheet(Worksheet $sheet, string $startDate, string $endDate, $expenses): void
    {
        $sheet->setRightToLeft(true);
        $sheet->setShowGridLines(true);

        // شريط العنوان
        $sheet->mergeCells('A1:L2');
        $sheet->setCellValue('A1', "سجل المصروفات والنفقات التشغيلية المفصل للفترة من {$startDate} إلى {$endDate}");
        $sheet->getStyle('A1')->applyFromArray([
            'font' => ['bold' => true, 'size' => 15, 'color' => ['rgb' => 'FFFFFF']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::COLOR_ROSE_DARK]],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(22);
        $sheet->getRowDimension(2)->setRowHeight(22);

        $headers = [
            'A3' => 'م',
            'B3' => 'رقم القيد / المعاملة',
            'C3' => 'تاريخ الصرف',
            'D3' => 'المستفيد / جهة الصرف',
            'E3' => 'التوصيف / المسمى الوظيفي',
            'F3' => 'بيان الاستحقاق والفترة',
            'G3' => 'الباب والتصنيف المحاسبي',
            'H3' => 'الخزينة / الحساب المنصرف منه',
            'I3' => 'طريقة السداد',
            'J3' => 'الرقم المرجعي',
            'K3' => 'المبلغ المنصرف (ج.م)',
            'L3' => 'تفاصيل وبيان الصرف',
        ];

        foreach ($headers as $cell => $text) {
            $sheet->setCellValue($cell, $text);
        }
        $this->styleTableHeader($sheet, 'A3:L3', self::COLOR_ROSE_DARK);
        $sheet->getRowDimension(3)->setRowHeight(26);

        $row = 4;
        $idx = 1;
        foreach ($expenses as $trx) {
            $payeeName = $trx->beneficiary_name ?: ($trx->entity?->name ?: 'جهة خارجية');
            
            // المسمى الوظيفي إن وجد
            $jobTitle = '—';
            if ($trx->entity && isset($trx->entity->job_title)) {
                $jobTitle = $trx->entity->job_title;
            } elseif ($trx->entity_type && str_contains($trx->entity_type, 'User')) {
                $jobTitle = 'موظف بالمنظومة';
            }

            // بيان الاستحقاق (مثال: راتب شهر 11-2026 أو قسط اشتراك موزع)
            $periodNote = 'مصروف تشغيلي';
            if (!empty($trx->is_amortized_installment)) {
                $periodNote = "قسط موزع {$trx->installment_number}/{$trx->total_installments} ({$trx->allocation_month})";
            } elseif ($trx->salary_month) {
                $periodNote = "راتب شهر {$trx->salary_month}";
            }

            $catName = $trx->category?->name ?: 'مصروفات تشغيل';
            $accName = $trx->account?->name ?: 'خزينة رئيسية';

            // طريقة الدفع
            $payMethodLabel = 'غير محدد';
            if ($trx->payment_method) {
                $pEnum = $trx->payment_method instanceof PaymentMethod ? $trx->payment_method : PaymentMethod::tryFrom($trx->payment_method);
                $payMethodLabel = $pEnum ? $pEnum->label() : $trx->payment_method;
            }

            $sheet->setCellValue("A{$row}", $idx++);
            $sheet->setCellValue("B{$row}", $trx->transaction_number);
            $sheet->setCellValue("C{$row}", $trx->transaction_date ? $trx->transaction_date->format('Y-m-d') : '—');
            $sheet->setCellValue("D{$row}", $payeeName);
            $sheet->setCellValue("E{$row}", $jobTitle);
            $sheet->setCellValue("F{$row}", $periodNote);
            $sheet->setCellValue("G{$row}", $catName);
            $sheet->setCellValue("H{$row}", $accName);
            $sheet->setCellValue("I{$row}", $payMethodLabel);
            $sheet->setCellValue("J{$row}", $trx->reference_number ?: '—');
            $sheet->setCellValue("K{$row}", (float) $trx->amount_in_base_currency);
            $sheet->getStyle("K{$row}")->getNumberFormat()->setFormatCode('#,##0.00');
            $sheet->setCellValue("L{$row}", $trx->notes ?: ($trx->description ?: '—'));

            $this->styleDataRow($sheet, "A{$row}:L{$row}", $idx % 2 === 0);
            $sheet->getStyle("A{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("B{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("C{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("J{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getRowDimension($row)->setRowHeight(23);
            $row++;
        }

        $lastDataRow = max($row - 1, 4);

        // صف الإجمالي الكلي للمصروفات
        $sheet->setCellValue("A{$row}", 'الإجمالي الكلي للمصروفات التشغيلية للفترة');
        $sheet->mergeCells("A{$row}:J{$row}");
        $sheet->setCellValue("K{$row}", "=SUM(K4:K{$lastDataRow})");
        $sheet->getStyle("K{$row}")->getNumberFormat()->setFormatCode('#,##0.00');
        $sheet->setCellValue("L{$row}", 'مطابق لبيان المصروفات');

        $this->styleTotalRow($sheet, "A{$row}:L{$row}", self::COLOR_ROSE_DARK, self::COLOR_ROSE_BG);
        $sheet->getRowDimension($row)->setRowHeight(26);

        // ضبط عرض الأعمدة
        $sheet->getColumnDimension('A')->setWidth(7);
        $sheet->getColumnDimension('B')->setWidth(21);
        $sheet->getColumnDimension('C')->setWidth(14);
        $sheet->getColumnDimension('D')->setWidth(28);
        $sheet->getColumnDimension('E')->setWidth(22);
        $sheet->getColumnDimension('F')->setWidth(22);
        $sheet->getColumnDimension('G')->setWidth(24);
        $sheet->getColumnDimension('H')->setWidth(25);
        $sheet->getColumnDimension('I')->setWidth(22);
        $sheet->getColumnDimension('J')->setWidth(18);
        $sheet->getColumnDimension('K')->setWidth(20);
        $sheet->getColumnDimension('L')->setWidth(35);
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
            'font' => ['bold' => true, 'size' => 10.5, 'color' => ['rgb' => $titleColor]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $bgColor]],
        ]);

        $sheet->getStyle($bottomCell)->applyFromArray([
            'font' => ['bold' => true, 'size' => 14, 'color' => ['rgb' => $valueColor]],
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
     * تنسيق رأس الجدول المالي
     */
    protected function styleTableHeader(Worksheet $sheet, string $range, string $headerBg): void
    {
        $sheet->getStyle($range)->applyFromArray([
            'font' => ['bold' => true, 'size' => 11, 'color' => ['rgb' => 'FFFFFF']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $headerBg]],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::COLOR_BORDER_MED]]],
        ]);
    }

    /**
     * تنسيق صفوف البيانات مع خطوط هادئة وتظليل متبادل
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
            'font' => ['bold' => true, 'size' => 11.5, 'color' => ['rgb' => $textColor]],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $bgColor]],
            'borders' => [
                'top' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::COLOR_BORDER_MED]],
                'bottom' => ['borderStyle' => Border::BORDER_DOUBLE, 'color' => ['rgb' => $textColor]],
            ],
        ]);
    }
}
