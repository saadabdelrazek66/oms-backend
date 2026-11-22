<?php

namespace App\Modules\Finance\Services;

use App\Modules\Finance\Enums\RevenueNature;
use App\Modules\Finance\Enums\TransactionStatus;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ClientStatementExcelExportService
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
        protected ClientLedgerService $clientLedgerService
    ) {}

    /**
     * تصدير كشف الحساب المالي الرسمي للعميل إلى ملف Excel فاخر ومعتمد
     */
    public function export(int $clientId, array $filters = []): StreamedResponse
    {
        // 1. جلب بيانات كشف الحساب من الخدمة المحاسبية
        // قصر الكشف دائماً على العمليات النهائية المحتسبة والمعتمدة (COMPLETED) واستبعاد أي عمليات ملغاة
        $filters['status'] = TransactionStatus::COMPLETED;
        $ledger = $this->clientLedgerService->getClientLedger($clientId, $filters);

        $clientName = $ledger['client']['name'] ?? 'العميل';
        $statementNumber = $ledger['statement_number'] ?? ('STM-' . date('Ym') . "-{$clientId}");

        // 2. إنشاء مصنف الإكسل
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getDefaultStyle()->getFont()->setName('Segoe UI')->setSize(10.5);

        // ورقة 1: كشف الحساب وسجل المعاملات التفصيلي
        $sheet1 = $spreadsheet->getActiveSheet();
        $sheet1->setTitle('كشف الحساب المالي');
        $this->buildStatementSheet($sheet1, $ledger);

        // ورقة 2: تفصيل المشاريع إن وجدت
        if (!empty($ledger['projects_breakdown'])) {
            $sheet2 = $spreadsheet->createSheet();
            $sheet2->setTitle('تفصيل المشاريع');
            $this->buildProjectsBreakdownSheet($sheet2, $ledger);
        }

        // الورقة الأولى هي النشطة افتراضياً
        $spreadsheet->setActiveSheetIndex(0);

        // 3. التصدير المباشر
        $cleanClientName = preg_replace('/[\\\\\/:\*\?"<>\|\s]+/', '_', trim($clientName));
        $dateStamp = date('Y_m_d');
        $fileName = "كشف_حساب_{$cleanClientName}_{$dateStamp}.xlsx";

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
     * بناء ورقة كشف الحساب التفصيلية
     */
    protected function buildStatementSheet(Worksheet $sheet, array $ledger): void
    {
        $sheet->setRightToLeft(true);
        $sheet->setShowGridLines(true);

        $client = $ledger['client'] ?? [];
        $company = $ledger['company'] ?? [];
        $metrics = $ledger['metrics'] ?? [];
        $statementNumber = $ledger['statement_number'] ?? '';
        $issueDate = $ledger['issue_date'] ?? date('Y-m-d H:i');
        $totalPaidInWords = $ledger['total_paid_in_words'] ?? '';

        // تصفية صارمة للمعاملات لتقتصر فقط على العمليات النهائية المحتسبة (COMPLETED)
        // واستبعاد أي عمليات ملغاة أو مسحوبة (VOIDED) لضمان أن جدول العمليات يُطابق بدقة القيمة المالية LTV
        $rawTransactions = $ledger['transactions'] ?? [];
        $transactions = collect($rawTransactions)->filter(function ($trx) {
            $status = is_object($trx) ? ($trx->status?->value ?? $trx->status) : ($trx['status'] ?? null);
            return $status === TransactionStatus::COMPLETED || $status === 'completed';
        })->values();

        // 1. الترويسة الرئيسية
        $sheet->mergeCells('A1:I2');
        $sheet->setCellValue('A1', "كشف حساب مالي معتمد  |  OFFICIAL CLIENT STATEMENT");
        $sheet->getStyle('A1')->applyFromArray([
            'font' => ['bold' => true, 'size' => 16, 'color' => ['rgb' => 'FFFFFF']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::COLOR_NAVY_DARK]],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(22);
        $sheet->getRowDimension(2)->setRowHeight(22);

        // 2. شريط بيانات المستند والشركة المصدرة
        $sheet->mergeCells('A3:I3');
        $companyName = $company['name'] ?? 'شركة أكتوميديا للحلول الرقمية والتسويق';
        $companyCr = $company['commercial_reg'] ?? '';
        $companyTax = $company['tax_number'] ?? '';
        $headerSubtitle = "رقم الوثيقة: {$statementNumber}    •    تاريخ الإصدار: {$issueDate}    •    الجهة المصدرة: {$companyName} (س.ت: {$companyCr} - ب.ض: {$companyTax})";
        $sheet->setCellValue('A3', $headerSubtitle);
        $sheet->getStyle('A3')->applyFromArray([
            'font' => ['bold' => true, 'size' => 9.5, 'color' => ['rgb' => '475569']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F1F5F9']],
            'borders' => ['bottom' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::COLOR_BORDER_MED]]],
        ]);
        $sheet->getRowDimension(3)->setRowHeight(24);

        // 3. صندوق بيانات العميل المستفيد (الصفوف 5-7)
        $sheet->mergeCells('A5:D5');
        $sheet->setCellValue('A5', 'بيانات العميل المستفيد');
        $sheet->getStyle('A5')->applyFromArray([
            'font' => ['bold' => true, 'size' => 11, 'color' => ['rgb' => 'FFFFFF']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::COLOR_BLUE_DARK]],
        ]);
        $sheet->getRowDimension(5)->setRowHeight(22);

        // صف اسم العميل
        $sheet->setCellValue('A6', 'اسم العميل / المؤسسة:');
        $sheet->getStyle('A6')->getFont()->setBold(true)->getColor()->setRGB('475569');
        $sheet->mergeCells('B6:D6');
        $sheet->setCellValue('B6', $client['name'] ?? '—');
        $sheet->getStyle('B6')->getFont()->setBold(true)->setSize(11.5)->getColor()->setRGB(self::COLOR_BLUE_DARK);

        // صف بيانات الاتصال والحساب
        $phones = is_array($client['phones'] ?? null) ? implode(' ، ', $client['phones']) : ($client['phones'] ?? '—');
        $emails = is_array($client['emails'] ?? null) ? implode(' ، ', $client['emails']) : ($client['emails'] ?? '—');
        $sheet->setCellValue('A7', 'وسائل الاتصال:');
        $sheet->getStyle('A7')->getFont()->setBold(true)->getColor()->setRGB('475569');
        $sheet->mergeCells('B7:D7');
        $sheet->setCellValue('B7', "الهاتف: {$phones}  |  البريد: {$emails}");
        $sheet->getStyle('B7')->getFont()->setSize(9.5);

        // صف الحساب البنكي أو طريقة السداد المفضلة
        $bankDetails = '—';
        if (!empty($client['bank_account'])) {
            $bankDetails = "بنك: " . ($client['bank_name'] ?? '') . " - حساب: " . $client['bank_account'];
        } elseif (!empty($client['instapay'])) {
            $bankDetails = "إنستاباي: " . $client['instapay'];
        } elseif (!empty($client['wallet'])) {
            $bankDetails = "محفظة: " . $client['wallet'];
        }
        $sheet->setCellValue('A8', 'بيانات السداد:');
        $sheet->getStyle('A8')->getFont()->setBold(true)->getColor()->setRGB('475569');
        $sheet->mergeCells('B8:D8');
        $sheet->setCellValue('B8', $bankDetails);
        $sheet->getStyle('B8')->getFont()->setSize(9.5);

        // إطار صندوق العميل
        $sheet->getStyle('A5:D8')->applyFromArray([
            'borders' => ['outline' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => self::COLOR_BLUE_BORDER]]],
        ]);
        $sheet->getStyle('A6:D8')->applyFromArray([
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'FAFAFA']],
            'borders' => ['inside' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::COLOR_BORDER_LIGHT]]],
        ]);

        // 4. كروت المؤشرات المالية العلوية (صفوف 5-8 في الأعمدة E:I)
        $totalLifetime = (float) ($metrics['total_paid_lifetime'] ?? 0);
        $totalYear = (float) ($metrics['total_paid_current_year'] ?? 0);
        $totalRetainers = (float) ($metrics['total_retainers'] ?? 0);
        $totalMilestones = (float) ($metrics['total_project_milestones'] ?? 0);
        $completedCount = (int) ($metrics['completed_transactions_count'] ?? count($transactions));
        $lastPaymentDate = $metrics['last_payment_date'] ? (string) $metrics['last_payment_date'] : '—';

        // كارت 1: القيمة التراكمية LTV (E5:F6)
        $sheet->mergeCells('E5:F5');
        $sheet->setCellValue('E5', 'إجمالي المسدد التراكمي (LTV)');
        $sheet->mergeCells('E6:F6');
        $sheet->setCellValue('E6', $totalLifetime);
        $sheet->getStyle('E6')->getNumberFormat()->setFormatCode('#,##0.00 "ج.م"');
        $this->styleKpiCard($sheet, 'E5', 'F6', self::COLOR_GREEN_DARK, self::COLOR_GREEN_BG, self::COLOR_GREEN_MED, self::COLOR_GREEN_BORDER);

        // كارت 2: مدفوعات العام الحالي (G5:G6)
        $sheet->setCellValue('G5', 'مدفوعات العام الحالي');
        $sheet->setCellValue('G6', $totalYear);
        $sheet->getStyle('G6')->getNumberFormat()->setFormatCode('#,##0.00 "ج.م"');
        $this->styleKpiCard($sheet, 'G5', 'G6', self::COLOR_BLUE_DARK, self::COLOR_BLUE_BG, self::COLOR_BLUE_MED, self::COLOR_BLUE_BORDER);

        // كارت 3: دفعات العقود الشهرية (H5:H6)
        $sheet->setCellValue('H5', 'العقود الشهرية (Retainers)');
        $sheet->setCellValue('H6', $totalRetainers);
        $sheet->getStyle('H6')->getNumberFormat()->setFormatCode('#,##0.00 "ج.م"');
        $this->styleKpiCard($sheet, 'H5', 'H6', self::COLOR_AMBER_DARK, self::COLOR_AMBER_BG, self::COLOR_AMBER_MED, self::COLOR_AMBER_BORDER);

        // كارت 4: دفعات المشاريع (I5:I6)
        $sheet->setCellValue('I5', 'دفعات المشاريع');
        $sheet->setCellValue('I6', $totalMilestones);
        $sheet->getStyle('I6')->getNumberFormat()->setFormatCode('#,##0.00 "ج.م"');
        $this->styleKpiCard($sheet, 'I5', 'I6', self::COLOR_PURPLE_DARK, self::COLOR_PURPLE_BG, self::COLOR_PURPLE_MED, self::COLOR_PURPLE_BORDER);

        // شريط ملخص إحصائي سريع في الصف 7-8
        $sheet->mergeCells('E7:I8');
        $sheet->setCellValue('E7', "عدد الدفعات المعتمدة: {$completedCount} دفعة مسددة    •    تاريخ آخر دفعة مسددة: {$lastPaymentDate}    •    العملة المعتمدة: الجنيه المصري (EGP)");
        $sheet->getStyle('E7')->applyFromArray([
            'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => self::COLOR_NAVY_LIGHT]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F8FAFC']],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::COLOR_BORDER_MED]]],
        ]);

        // 5. شريط التفقيط المالي باللغة العربية (الصف 10)
        $sheet->mergeCells('A10:I10');
        $sheet->setCellValue('A10', "المبلغ الإجمالي المحصل كتابةً وتفقيطاً: {$totalPaidInWords}");
        $sheet->getStyle('A10')->applyFromArray([
            'font' => ['bold' => true, 'size' => 10.5, 'color' => ['rgb' => self::COLOR_GREEN_DARK]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::COLOR_GREEN_BG]],
            'borders' => [
                'top' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::COLOR_GREEN_BORDER]],
                'bottom' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::COLOR_GREEN_BORDER]],
            ],
        ]);
        $sheet->getRowDimension(10)->setRowHeight(25);

        // 6. ترويسة جدول قيود وسجل المعاملات والدفعات التفصيلي (الصف 12)
        $sheet->mergeCells('A12:I12');
        $sheet->setCellValue('A12', "سجل العمليات والدفعات المالية المعتمدة والمحتسبة في الرصيد (Credited Transactions Ledger)");
        $sheet->getStyle('A12')->applyFromArray([
            'font' => ['bold' => true, 'size' => 12, 'color' => ['rgb' => 'FFFFFF']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::COLOR_NAVY_MEDIUM]],
        ]);
        $sheet->getRowDimension(12)->setRowHeight(26);

        $headers = [
            'A13' => 'م',
            'B13' => 'رقم المعاملة المالية',
            'C13' => 'تاريخ التحصيل',
            'D13' => 'طبيعة الإيراد / البند',
            'E13' => 'المشروع المرتبط',
            'F13' => 'المبلغ المحصل (ج.م)',
            'G13' => 'طريقة السداد والخزينة',
            'H13' => 'الرقم المرجعي للإيصال',
            'I13' => 'البيان والملاحظات',
        ];

        foreach ($headers as $cell => $text) {
            $sheet->setCellValue($cell, $text);
        }
        $this->styleTableHeader($sheet, 'A13:I13', self::COLOR_NAVY_DARK);
        $sheet->getRowDimension(13)->setRowHeight(26);

        // 7. صفوف المعاملات المالية
        $row = 14;
        $idx = 1;

        if (empty($transactions) || count($transactions) === 0) {
            $sheet->mergeCells("A14:I14");
            $sheet->setCellValue("A14", "لا توجد معاملات مالية مسجلة لهذا العميل حتى الآن");
            $sheet->getStyle("A14")->applyFromArray([
                'font' => ['bold' => true, 'color' => ['rgb' => '64748B']],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F8FAFC']],
            ]);
            $sheet->getRowDimension(14)->setRowHeight(35);
            $lastDataRow = 14;
            $row = 15;
        } else {
            foreach ($transactions as $trx) {
                // طبيعة الإيراد بالعربية
                $revenueNatureLabel = 'إيراد خدمات';
                if ($trx->revenue_nature === RevenueNature::RETAINER) {
                    $revenueNatureLabel = 'عقد شهري مستمر (Retainer)';
                } elseif ($trx->revenue_nature === RevenueNature::PROJECT_MILESTONE) {
                    $revenueNatureLabel = 'دفعة مشروع منجز';
                } elseif ($trx->category?->name) {
                    $revenueNatureLabel = $trx->category->name;
                }

                // المشروع
                $projectName = $trx->project?->name ?: '—';

                // الخزينة وطريقة الدفع
                $accountName = $trx->account?->name ?: ($trx->payment_method ?: 'خزينة رئيسية');

                $sheet->setCellValue("A{$row}", $idx++);
                $sheet->setCellValue("B{$row}", $trx->transaction_number);
                $sheet->setCellValue("C{$row}", (string) $trx->transaction_date);
                $sheet->setCellValue("D{$row}", $revenueNatureLabel);
                $sheet->setCellValue("E{$row}", $projectName);

                // المبلغ المحصل
                $sheet->setCellValue("F{$row}", (float) $trx->amount);
                $sheet->getStyle("F{$row}")->getNumberFormat()->setFormatCode('#,##0.00');
                $sheet->getStyle("F{$row}")->getFont()->setBold(true)->getColor()->setRGB(self::COLOR_GREEN_DARK);

                $sheet->setCellValue("G{$row}", $accountName);
                $sheet->setCellValue("H{$row}", $trx->reference_number ?: '—');
                $sheet->setCellValue("I{$row}", $trx->description ?: ($trx->notes ?: "سداد دفعة مالية للعميل {$client['name']}"));

                // تنسيق الصف
                $this->styleDataRow($sheet, "A{$row}:I{$row}", $idx % 2 === 0);
                $sheet->getStyle("A{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $sheet->getStyle("B{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $sheet->getStyle("C{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $sheet->getStyle("D{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $sheet->getStyle("G{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $sheet->getStyle("H{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $sheet->getRowDimension($row)->setRowHeight(23);
                $row++;
            }
            $lastDataRow = max($row - 1, 14);
        }

        // 8. صف الإجمالي الختامي
        $sheet->setCellValue("A{$row}", 'إجمالي المقبوضات المحتسبة في الرصيد (Total Credited Lifetime Value)');
        $sheet->mergeCells("A{$row}:E{$row}");

        // معادلة إجمالي المبالغ
        $hasData = !empty($transactions) && count($transactions) > 0;
        $sheet->setCellValue("F{$row}", $hasData ? "=SUM(F14:F{$lastDataRow})" : 0);
        $sheet->getStyle("F{$row}")->getNumberFormat()->setFormatCode('#,##0.00');
        $sheet->getStyle("F{$row}")->getFont()->setBold(true)->setSize(11)->getColor()->setRGB(self::COLOR_GREEN_DARK);

        $sheet->setCellValue("G{$row}", "عدد القيود المعتمدة: {$completedCount} دفعة مسددة ومطابقة 100%");
        $sheet->mergeCells("G{$row}:I{$row}");

        $this->styleTotalRow($sheet, "A{$row}:I{$row}", self::COLOR_NAVY_DARK, 'F1F5F9');
        $sheet->getRowDimension($row)->setRowHeight(26);

        // 9. خاتمة الاعتماد المالي الرسمي
        $row += 2;
        $sheet->mergeCells("A{$row}:I{$row}");
        $sheet->setCellValue("A{$row}", "شهادة اعتماد مالي: يعتبر هذا الكشف مستنداً رسمياً معتمداً ومطابقاً لدفاتر وسجلات الإدارة المالية بمنظومة OMS.");
        $sheet->getStyle("A{$row}")->applyFromArray([
            'font' => ['italic' => true, 'size' => 9.5, 'color' => ['rgb' => '64748B']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'borders' => ['top' => ['borderStyle' => Border::BORDER_HAIR, 'color' => ['rgb' => self::COLOR_BORDER_MED]]],
        ]);
        $sheet->getRowDimension($row)->setRowHeight(22);

        // ضبط عرض الأعمدة بدقة لمنع أي اقتطاع
        $sheet->getColumnDimension('A')->setWidth(7);
        $sheet->getColumnDimension('B')->setWidth(22);
        $sheet->getColumnDimension('C')->setWidth(15);
        $sheet->getColumnDimension('D')->setWidth(26);
        $sheet->getColumnDimension('E')->setWidth(24);
        $sheet->getColumnDimension('F')->setWidth(22);
        $sheet->getColumnDimension('G')->setWidth(22);
        $sheet->getColumnDimension('H')->setWidth(20);
        $sheet->getColumnDimension('I')->setWidth(35);
    }

    /**
     * بناء ورقة تفصيل المشاريع المرتبطة بالعميل
     */
    protected function buildProjectsBreakdownSheet(Worksheet $sheet, array $ledger): void
    {
        $sheet->setRightToLeft(true);
        $sheet->setShowGridLines(true);

        $clientName = $ledger['client']['name'] ?? 'العميل';
        $projects = $ledger['projects_breakdown'] ?? [];

        // 1. العنوان
        $sheet->mergeCells('A1:F2');
        $sheet->setCellValue('A1', "سجل المشاريع ومتحصلاتها المالية للعميل: {$clientName}");
        $sheet->getStyle('A1')->applyFromArray([
            'font' => ['bold' => true, 'size' => 15, 'color' => ['rgb' => 'FFFFFF']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::COLOR_BLUE_DARK]],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(22);
        $sheet->getRowDimension(2)->setRowHeight(22);

        $headers = [
            'A3' => 'م',
            'B3' => 'رقم المشروع',
            'C3' => 'اسم المشروع',
            'D3' => 'حالة المشروع',
            'E3' => 'عدد الدفعات المسددة',
            'F3' => 'إجمالي المبالغ المحصلة (ج.م)',
        ];

        foreach ($headers as $cell => $text) {
            $sheet->setCellValue($cell, $text);
        }
        $this->styleTableHeader($sheet, 'A3:F3', self::COLOR_BLUE_MED);
        $sheet->getRowDimension(3)->setRowHeight(26);

        $row = 4;
        $idx = 1;

        foreach ($projects as $proj) {
            $sheet->setCellValue("A{$row}", $idx++);
            $sheet->setCellValue("B{$row}", "PRJ-" . str_pad((string)($proj['project_id'] ?? 0), 4, '0', STR_PAD_LEFT));
            $sheet->setCellValue("C{$row}", $proj['project_name'] ?? '—');
            $sheet->setCellValue("D{$row}", $proj['project_status'] ?? 'ساري');
            $sheet->setCellValue("E{$row}", (int) ($proj['payments_count'] ?? 0));
            $sheet->setCellValue("F{$row}", (float) ($proj['total_collected'] ?? 0));
            $sheet->getStyle("F{$row}")->getNumberFormat()->setFormatCode('#,##0.00');
            $sheet->getStyle("F{$row}")->getFont()->setBold(true)->getColor()->setRGB(self::COLOR_GREEN_DARK);

            $this->styleDataRow($sheet, "A{$row}:F{$row}", $idx % 2 === 0);
            $sheet->getStyle("A{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("B{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("D{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("E{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getRowDimension($row)->setRowHeight(23);
            $row++;
        }

        $lastDataRow = max($row - 1, 4);

        // صف الإجمالي
        $sheet->setCellValue("A{$row}", 'إجمالي متحصلات كافة المشاريع');
        $sheet->mergeCells("A{$row}:E{$row}");
        $sheet->setCellValue("F{$row}", "=SUM(F4:F{$lastDataRow})");
        $sheet->getStyle("F{$row}")->getNumberFormat()->setFormatCode('#,##0.00');

        $this->styleTotalRow($sheet, "A{$row}:F{$row}", self::COLOR_BLUE_DARK, self::COLOR_BLUE_BG);
        $sheet->getRowDimension($row)->setRowHeight(26);

        // ضبط الأعمدة
        $sheet->getColumnDimension('A')->setWidth(7);
        $sheet->getColumnDimension('B')->setWidth(18);
        $sheet->getColumnDimension('C')->setWidth(30);
        $sheet->getColumnDimension('D')->setWidth(18);
        $sheet->getColumnDimension('E')->setWidth(20);
        $sheet->getColumnDimension('F')->setWidth(25);
    }

    /**
     * تنسيق كارت مؤشر أداء (KPI)
     */
    private function styleKpiCard(
        Worksheet $sheet,
        string $titleTopLeft,
        string $valBottomRight,
        string $titleColor,
        string $bgColor,
        string $valColor,
        string $borderColor
    ): void {
        $sheet->getStyle($titleTopLeft)->applyFromArray([
            'font' => ['bold' => true, 'size' => 9.5, 'color' => ['rgb' => $titleColor]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $bgColor]],
        ]);

        $sheet->getStyle($valBottomRight)->applyFromArray([
            'font' => ['bold' => true, 'size' => 12.5, 'color' => ['rgb' => $valColor]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $bgColor]],
        ]);

        $firstCol = preg_replace('/\d+/', '', $titleTopLeft);
        $lastRow = preg_replace('/[A-Z]+/', '', $valBottomRight);
        $firstRow = preg_replace('/[A-Z]+/', '', $titleTopLeft);
        $lastCol = preg_replace('/\d+/', '', $valBottomRight);

        $sheet->getStyle("{$firstCol}{$firstRow}:{$lastCol}{$lastRow}")->applyFromArray([
            'borders' => [
                'outline' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => $borderColor]],
            ],
        ]);
    }

    /**
     * تنسيق ترويسة الجدول
     */
    private function styleTableHeader(Worksheet $sheet, string $range, string $bgColor): void
    {
        $sheet->getStyle($range)->applyFromArray([
            'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => 'FFFFFF']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $bgColor]],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::COLOR_NAVY_LIGHT]]],
        ]);
    }

    /**
     * تنسيق صف بيانات
     */
    private function styleDataRow(Worksheet $sheet, string $range, bool $isEven): void
    {
        $bgColor = $isEven ? 'F8FAFC' : 'FFFFFF';
        $sheet->getStyle($range)->applyFromArray([
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $bgColor]],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
            'borders' => [
                'bottom' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::COLOR_BORDER_LIGHT]],
                'inside' => ['borderStyle' => Border::BORDER_HAIR, 'color' => ['rgb' => self::COLOR_BORDER_LIGHT]],
            ],
        ]);
    }

    /**
     * تنسيق صف الإجمالي
     */
    private function styleTotalRow(Worksheet $sheet, string $range, string $textColor, string $bgColor): void
    {
        $sheet->getStyle($range)->applyFromArray([
            'font' => ['bold' => true, 'size' => 11, 'color' => ['rgb' => $textColor]],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $bgColor]],
            'borders' => [
                'top' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => $textColor]],
                'bottom' => ['borderStyle' => Border::BORDER_DOUBLE, 'color' => ['rgb' => $textColor]],
            ],
        ]);
    }
}
