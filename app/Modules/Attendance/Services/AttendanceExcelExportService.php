<?php

namespace App\Modules\Attendance\Services;

use App\Modules\Attendance\Models\AttendanceRecord;
use Carbon\Carbon;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Generates executive monthly & individual Attendance Excel reports via PhpSpreadsheet.
 */
class AttendanceExcelExportService
{
    private const NAVY_BG = '0F172A';
    private const SLATE_BG = '1E293B';
    private const SECTION_BG = 'E2E8F0';
    private const ALT_ROW_BG = 'F8FAFC';
    private const BORDER_HEX = 'CBD5E1';
    private const POSITIVE_HEX = '15803D';
    private const NEGATIVE_HEX = 'B91C1C';
    private const WARN_HEX = 'B45309';

    public function __construct(
        protected AttendanceReportingService $reportingService
    ) {}

    public function streamMonthlyReport(
        string $month,
        ?int $departmentId = null,
        ?int $userId = null
    ): StreamedResponse {
        $summary = $this->reportingService->getMonthlySummary($month, $departmentId, $userId);
        $spreadsheet = $this->buildWorkbook($summary, $userId);

        $scopeSuffix = $userId ? "employee-{$userId}" : ($departmentId ? "dept-{$departmentId}" : 'company');
        $filename = "attendance-report-{$month}-{$scopeSuffix}.xlsx";

        return response()->streamDownload(function () use ($spreadsheet): void {
            $writer = new Xlsx($spreadsheet);
            $writer->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'max-age=0',
        ]);
    }

    /**
     * Build the full multi-sheet PhpSpreadsheet workbook.
     *
     * @param  array<string, mixed>  $summary
     */
    public function buildWorkbook(array $summary, ?int $userId = null): Spreadsheet
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getDefaultStyle()->getFont()->setName('Segoe UI')->setSize(10);

        $summarySheet = $spreadsheet->getActiveSheet();
        $summarySheet->setTitle('ملخص الحضور الشهري');
        $summarySheet->setRightToLeft(true);

        $this->populateSummarySheet($summarySheet, $summary);

        if ($userId !== null) {
            $detailSheet = $spreadsheet->createSheet();
            $detailSheet->setTitle('السجل اليومي للموظف');
            $detailSheet->setRightToLeft(true);
            $this->populateEmployeeDailySheet(
                $detailSheet,
                (string) ($summary['month'] ?? now()->format('Y-m')),
                $userId,
                $summary['employees'][0]['user'] ?? null
            );
        }

        $spreadsheet->setActiveSheetIndex(0);

        return $spreadsheet;
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private function populateSummarySheet($sheet, array $summary): void
    {
        $month = (string) ($summary['month'] ?? now()->format('Y-m'));
        $totals = $summary['totals'] ?? [];
        $employees = $summary['employees'] ?? [];
        $lock = $summary['month_lock'] ?? null;

        $lastCol = 'Q';

        // Banner
        $sheet->mergeCells("A1:{$lastCol}1");
        $sheet->setCellValue('A1', "تقرير الحضور والالتزام والخصومات — {$month}");
        $sheet->getStyle("A1:{$lastCol}1")->applyFromArray([
            'font' => ['bold' => true, 'size' => 14, 'color' => ['argb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::NAVY_BG]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_RIGHT, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(30);

        // Subtitle / Lock State
        $lockStatus = !empty($lock['is_locked'])
            ? ('مغلق (' . ($lock['locked_by']['name'] ?? 'الإدارة') . ')')
            : 'مفتوح للمراجعة';
        $sheet->mergeCells("A2:{$lastCol}2");
        $sheet->setCellValue(
            'A2',
            "الفترة: {$summary['period_start']} إلى {$summary['period_end']}  |  الإجازات الرسمية: "
            . ($summary['holidays_count'] ?? 0)
            . " يوم  |  حالة الشهر: {$lockStatus}"
        );
        $sheet->getStyle("A2:{$lastCol}2")->applyFromArray([
            'font' => ['size' => 9.5, 'color' => ['rgb' => '334155']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::SECTION_BG]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_RIGHT, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension(2)->setRowHeight(22);

        // KPI Row (Row 4-5)
        $presentSum = array_sum(array_column($employees, 'present_days'));
        $kpis = [
            ['A4:B4', 'A5:B5', 'إجمالي الموظفين', (int) ($totals['employees_count'] ?? 0)],
            ['C4:E4', 'C5:E5', 'أيام الحضور الفعلية', (int) $presentSum],
            ['F4:G4', 'F5:G5', 'أيام الغياب', (float) ($totals['total_absent_days'] ?? 0)],
            ['H4:J4', 'H5:J5', 'إجمالي التأخير (دقيقة)', (int) ($totals['total_late_minutes'] ?? 0)],
            ['K4:M4', 'K5:M5', 'إجمالي ساعات العمل', (float) ($totals['total_worked_hours'] ?? 0)],
            ['N4:O4', 'N5:O5', 'سجلات ناقصة / تنبيهات', ((int) ($totals['total_incomplete_days'] ?? 0)) + ((int) ($totals['total_unresolved_flags'] ?? 0))],
            ['P4:Q4', 'P5:Q5', 'قيمة الخصم المقترحة (EGP)', (float) ($totals['total_attendance_deduction_estimate'] ?? 0)],
        ];

        foreach ($kpis as [$labelRange, $valRange, $label, $val]) {
            $labelCell = explode(':', $labelRange)[0];
            $valCell = explode(':', $valRange)[0];
            $sheet->mergeCells($labelRange);
            $sheet->mergeCells($valRange);
            $sheet->setCellValue($labelCell, $label);
            $sheet->setCellValue($valCell, $val);

            $sheet->getStyle($labelRange)->applyFromArray([
                'font' => ['bold' => true, 'size' => 9, 'color' => ['rgb' => '475569']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::ALT_ROW_BG]],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
                'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::BORDER_HEX]]],
            ]);
            $sheet->getStyle($valRange)->applyFromArray([
                'font' => ['bold' => true, 'size' => 11.5, 'color' => ['rgb' => self::NAVY_BG]],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
                'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::BORDER_HEX]]],
            ]);
        }
        $sheet->getRowDimension(4)->setRowHeight(20);
        $sheet->getRowDimension(5)->setRowHeight(24);

        // Table headers (Row 7)
        $headers = [
            'الموظف',
            'المسمى الوظيفي',
            'نوع العمل',
            'أيام مجدولة',
            'الحضور',
            'الغياب',
            'إجازة مدفوعة / بدون أجر',
            'دقائق التأخير',
            'انصراف مبكر (د)',
            'الإضافي المعتمد (د)',
            'ساعات العمل',
            'سجلات ناقصة',
            'تنبيهات مفتوحة',
            'متوسط الثقة %',
            'خصم الغياب (EGP)',
            'خصم التأخير (EGP)',
            'إجمالي الخصم (EGP)',
        ];

        $headerRow = 7;
        foreach ($headers as $idx => $title) {
            $col = Coordinate::stringFromColumnIndex($idx + 1);
            $sheet->setCellValue("{$col}{$headerRow}", $title);
        }
        $sheet->getStyle("A{$headerRow}:{$lastCol}{$headerRow}")->applyFromArray([
            'font' => ['bold' => true, 'size' => 9.5, 'color' => ['argb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::SLATE_BG]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::BORDER_HEX]]],
        ]);
        $sheet->getRowDimension($headerRow)->setRowHeight(28);

        // Employee rows
        $rowIdx = $headerRow + 1;
        foreach ($employees as $i => $emp) {
            $user = $emp['user'] ?? [];
            $workTypeMap = ['onsite' => 'مكتبي', 'remote' => 'عن بُعد', 'hybrid' => 'هجين'];
            $workTypeLabel = $workTypeMap[$user['work_type'] ?? ''] ?? ($user['work_type'] ?? '—');
            $leaveSummary = ((float) ($emp['paid_leave_days'] ?? 0)) . ' / ' . ((float) ($emp['unpaid_leave_days'] ?? 0));

            $values = [
                $user['name'] ?? '—',
                $user['job_title'] ?? ('#' . ($user['id'] ?? '')),
                $workTypeLabel,
                (int) ($emp['scheduled_working_days'] ?? 0),
                (int) ($emp['present_days'] ?? 0),
                (float) ($emp['absent_days'] ?? 0),
                $leaveSummary,
                (int) ($emp['total_late_minutes'] ?? 0),
                (int) ($emp['total_early_leave_minutes'] ?? 0),
                (int) ($emp['total_approved_overtime_minutes'] ?? 0),
                (float) ($emp['total_worked_hours'] ?? 0),
                (int) ($emp['incomplete_days'] ?? 0),
                (int) ($emp['unresolved_flags_count'] ?? 0),
                (int) ($emp['avg_verification_score'] ?? 100),
                (float) ($emp['absence_deduction_estimate'] ?? 0),
                (float) ($emp['lateness_deduction_estimate'] ?? 0),
                (float) ($emp['total_attendance_deduction_estimate'] ?? 0),
            ];

            foreach ($values as $cIdx => $v) {
                $col = Coordinate::stringFromColumnIndex($cIdx + 1);
                if (is_string($v)) {
                    $sheet->setCellValueExplicit("{$col}{$rowIdx}", $v, DataType::TYPE_STRING);
                } else {
                    $sheet->setCellValue("{$col}{$rowIdx}", $v);
                }
            }

            $bg = ($i % 2 === 1) ? self::ALT_ROW_BG : 'FFFFFF';
            $sheet->getStyle("A{$rowIdx}:{$lastCol}{$rowIdx}")->applyFromArray([
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $bg]],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
                'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::BORDER_HEX]]],
            ]);
            $sheet->getStyle("A{$rowIdx}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            $sheet->getStyle("K{$rowIdx}")->getNumberFormat()->setFormatCode('#,##0.00');
            $sheet->getStyle("O{$rowIdx}:Q{$rowIdx}")->getNumberFormat()->setFormatCode('#,##0.00');

            if ((int) ($emp['unresolved_flags_count'] ?? 0) > 0 || (float) ($emp['total_attendance_deduction_estimate'] ?? 0) > 0) {
                $sheet->getStyle("Q{$rowIdx}")->getFont()->getColor()->setRGB(self::NEGATIVE_HEX);
                $sheet->getStyle("Q{$rowIdx}")->getFont()->setBold(true);
            }
            if ((int) ($emp['avg_verification_score'] ?? 100) < 70) {
                $sheet->getStyle("N{$rowIdx}")->getFont()->getColor()->setRGB(self::WARN_HEX);
            } else {
                $sheet->getStyle("N{$rowIdx}")->getFont()->getColor()->setRGB(self::POSITIVE_HEX);
            }

            $sheet->getRowDimension($rowIdx)->setRowHeight(21);
            $rowIdx++;
        }

        // Summary Footer
        if (count($employees) > 0) {
            $firstData = $headerRow + 1;
            $lastData = $rowIdx - 1;
            $sheet->setCellValue("A{$rowIdx}", 'الإجمالي');
            $sheet->mergeCells("A{$rowIdx}:C{$rowIdx}");
            $sumCols = ['D', 'E', 'F', 'H', 'I', 'J', 'K', 'L', 'M', 'O', 'P', 'Q'];
            foreach ($sumCols as $col) {
                $sheet->setCellValue("{$col}{$rowIdx}", "=SUM({$col}{$firstData}:{$col}{$lastData})");
            }
            $sheet->setCellValue("N{$rowIdx}", "=AVERAGE(N{$firstData}:N{$lastData})");
            $sheet->getStyle("A{$rowIdx}:{$lastCol}{$rowIdx}")->applyFromArray([
                'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => self::NAVY_BG]],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::SECTION_BG]],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
                'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::BORDER_HEX]]],
            ]);
            $sheet->getStyle("K{$rowIdx}")->getNumberFormat()->setFormatCode('#,##0.00');
            $sheet->getStyle("N{$rowIdx}")->getNumberFormat()->setFormatCode('0');
            $sheet->getStyle("O{$rowIdx}:Q{$rowIdx}")->getNumberFormat()->setFormatCode('#,##0.00');
            $sheet->getRowDimension($rowIdx)->setRowHeight(24);
        }

        $widths = [
            'A' => 12, 'B' => 24, 'C' => 12, 'D' => 11, 'E' => 10,
            'F' => 10, 'G' => 10, 'H' => 14, 'I' => 15, 'J' => 16,
            'K' => 13, 'L' => 13, 'M' => 14, 'N' => 14, 'O' => 15,
            'P' => 15, 'Q' => 18,
        ];
        foreach ($widths as $col => $w) {
            $sheet->getColumnDimension($col)->setWidth($w);
        }
        $sheet->freezePane('A8');
    }

    /**
     * Populate single-employee daily audit records worksheet.
     *
     * @param  array<string, mixed>|null  $userMeta
     */
    private function populateEmployeeDailySheet($sheet, string $month, int $userId, ?array $userMeta): void
    {
        $monthStart = Carbon::createFromFormat('Y-m', $month)->startOfMonth();
        $monthEnd = $monthStart->copy()->endOfMonth();

        $records = AttendanceRecord::query()
            ->where('user_id', $userId)
            ->whereBetween('work_date', [$monthStart->toDateString(), $monthEnd->toDateString()])
            ->with(['checkInLocation:id,name', 'checkOutLocation:id,name'])
            ->withCount(['fraudFlags as open_flags_count' => fn ($q) => $q->where('is_resolved', false)])
            ->orderBy('work_date')
            ->get();

        $empName = $userMeta['name'] ?? "موظف #{$userId}";
        $lastCol = 'M';

        $sheet->mergeCells("A1:{$lastCol}1");
        $sheet->setCellValue('A1', "السجل اليومي المفصل — {$empName} ({$month})");
        $sheet->getStyle("A1:{$lastCol}1")->applyFromArray([
            'font' => ['bold' => true, 'size' => 13, 'color' => ['argb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::NAVY_BG]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_RIGHT, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(28);

        $headers = [
            'التاريخ',
            'الحالة',
            'وقت الحضور',
            'موقع الحضور',
            'وقت الانصراف',
            'موقع الانصراف',
            'ساعات العمل',
            'الاستراحة (د)',
            'التأخير (د)',
            'انصراف مبكر (د)',
            'الإضافي المعتمد (د)',
            'مؤشر الثقة %',
            'ملاحظات / إعفاء',
        ];

        foreach ($headers as $idx => $title) {
            $col = Coordinate::stringFromColumnIndex($idx + 1);
            $sheet->setCellValue("{$col}3", $title);
        }
        $sheet->getStyle("A3:{$lastCol}3")->applyFromArray([
            'font' => ['bold' => true, 'size' => 9.5, 'color' => ['argb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::SLATE_BG]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::BORDER_HEX]]],
        ]);
        $sheet->getRowDimension(3)->setRowHeight(25);

        $statusLabels = [
            'present' => 'حاضر',
            'late' => 'متأخر',
            'absent' => 'غائب',
            'leave' => 'إجازة',
            'half_day_leave' => 'نصف يوم',
            'holiday' => 'عطلة رسمية',
            'incomplete' => 'ناقص',
        ];

        $rowIdx = 4;
        foreach ($records as $i => $rec) {
            $st = $rec->status instanceof \BackedEnum ? $rec->status->value : (string) $rec->status;
            $noteParts = array_filter([
                $rec->penalty_exempted ? 'معفى من الخصم' : null,
                $rec->penalty_exemption_reason ?: $rec->resolution_notes,
                $rec->open_flags_count > 0 ? "مخالفات مفتوحة: {$rec->open_flags_count}" : null,
            ]);

            $vals = [
                $rec->work_date?->toDateString() ?? '—',
                $statusLabels[$st] ?? $st,
                $rec->check_in_at?->format('H:i') ?? '—',
                $rec->checkInLocation?->name ?? '—',
                $rec->check_out_at?->format('H:i') ?? '—',
                $rec->checkOutLocation?->name ?? '—',
                round(((int) ($rec->worked_minutes ?? 0)) / 60, 2),
                (int) ($rec->break_minutes ?? 0),
                (int) ($rec->late_minutes ?? 0),
                (int) ($rec->early_leave_minutes ?? 0),
                $rec->overtime_approved ? (int) ($rec->overtime_minutes ?? 0) : 0,
                (int) ($rec->verification_score ?? 100),
                implode(' • ', $noteParts) ?: '—',
            ];

            foreach ($vals as $cIdx => $val) {
                $col = Coordinate::stringFromColumnIndex($cIdx + 1);
                if (is_string($val)) {
                    $sheet->setCellValueExplicit("{$col}{$rowIdx}", $val, DataType::TYPE_STRING);
                } else {
                    $sheet->setCellValue("{$col}{$rowIdx}", $val);
                }
            }

            $bg = ($i % 2 === 1) ? self::ALT_ROW_BG : 'FFFFFF';
            $sheet->getStyle("A{$rowIdx}:{$lastCol}{$rowIdx}")->applyFromArray([
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $bg]],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
                'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::BORDER_HEX]]],
            ]);
            $sheet->getStyle("G{$rowIdx}")->getNumberFormat()->setFormatCode('#,##0.00');
            $sheet->getRowDimension($rowIdx)->setRowHeight(20);
            $rowIdx++;
        }

        $widths = [
            'A' => 13, 'B' => 13, 'C' => 12, 'D' => 18, 'E' => 12, 'F' => 18,
            'G' => 13, 'H' => 13, 'I' => 12, 'J' => 15, 'K' => 16, 'L' => 13, 'M' => 28,
        ];
        foreach ($widths as $col => $w) {
            $sheet->getColumnDimension($col)->setWidth($w);
        }
        $sheet->freezePane('A4');
    }
}
