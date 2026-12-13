<?php

namespace App\Services;

use App\Http\Requests\ExportClientVaultRequest;
use App\Models\Client;
use App\Models\ClientCredential;
use App\Models\User;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ClientVaultExcelExportService
{
    private const COLOR_NAVY_DARK = '0F172A';
    private const COLOR_NAVY_MED = '1E293B';
    private const COLOR_BLUE_DARK = '1E3A8A';
    private const COLOR_BLUE_BG = 'EFF6FF';
    private const COLOR_BLUE_BORDER = '93C5FD';
    private const COLOR_AMBER_DARK = '78350F';
    private const COLOR_AMBER_BG = 'FFFBEB';
    private const COLOR_SLATE_TEXT = '334155';
    private const COLOR_MUTED_TEXT = '64748B';
    private const COLOR_ROW_ALT = 'F1F5F9';
    private const COLOR_BG_LIGHT = 'F8FAFC';
    private const COLOR_BORDER_LIGHT = 'CBD5E1';
    private const COLOR_BORDER_CLIENT = '64748B';

    /**
     * Build the PhpSpreadsheet workbook and metadata for the requested vault export scope.
     *
     * @return array{spreadsheet: Spreadsheet, filename: string, meta: array<string, mixed>}
     */
    public function buildWorkbook(array $validated, ?User $actor = null): array
    {
        $scope = (string) $validated['scope'];
        $dataset = $this->resolveDataset($validated);

        /** @var Collection<int, array<string, mixed>> $clientGroups */
        $clientGroups = $dataset['client_groups'];
        $totalClients = $clientGroups->count();
        $totalAccounts = (int) $clientGroups->sum(fn (array $g) => count($g['credentials']));
        $uniquePlatformsCount = $clientGroups
            ->flatMap(fn (array $g) => collect($g['credentials'])->pluck('platform'))
            ->map(fn ($p) => mb_strtolower(trim((string) $p)))
            ->filter()
            ->unique()
            ->count();

        $companyName = trim((string) SettingService::get('agency_name', 'Octo Media')) ?: 'Octo Media';
        $exportedAt = date('Y-m-d H:i');
        $actorName = $actor?->name ?: 'النظام';

        $meta = [
            'scope' => $scope,
            'scope_label' => $this->resolveScopeLabel($scope, $totalClients, $totalAccounts, $clientGroups),
            'clients_count' => $totalClients,
            'credentials_count' => $totalAccounts,
            'unique_platforms_count' => $uniquePlatformsCount,
            'company_name' => $companyName,
            'exported_at' => $exportedAt,
            'exported_by' => $actorName,
        ];

        $spreadsheet = new Spreadsheet();
        $spreadsheet->getProperties()
            ->setCreator($companyName)
            ->setTitle('خزنة بيانات دخول العملاء')
            ->setSubject($meta['scope_label']);
        $spreadsheet->getDefaultStyle()->getFont()->setName('Segoe UI')->setSize(10.5);

        $mainSheet = $spreadsheet->getActiveSheet();

        if ($totalClients === 1) {
            $singleGroup = $clientGroups->first();
            $mainSheet->setTitle('حسابات العميل');
            $this->buildSingleClientSheet($mainSheet, $singleGroup, $meta);
        } else {
            $mainSheet->setTitle('سجل الحسابات الموحد');
            $this->buildUnifiedMasterSheet($mainSheet, $clientGroups, $meta);

            $summarySheet = $spreadsheet->createSheet();
            $summarySheet->setTitle('ملخص العملاء والمنصات');
            $this->buildClientsSummarySheet($summarySheet, $clientGroups, $meta);
        }

        $spreadsheet->setActiveSheetIndex(0);

        $filename = $this->buildDownloadFilename($scope, $clientGroups);

        return [
            'spreadsheet' => $spreadsheet,
            'filename' => $filename,
            'meta' => $meta,
        ];
    }

    /**
     * Stream a pre-built workbook directly to the HTTP response.
     *
     * @param  array{spreadsheet: Spreadsheet, filename: string, meta: array<string, mixed>}  $built
     */
    public function streamWorkbook(array $built): StreamedResponse
    {
        /** @var Spreadsheet $spreadsheet */
        $spreadsheet = $built['spreadsheet'];
        $utf8FileName = $built['filename'];
        $encodedName = rawurlencode($utf8FileName);

        return new StreamedResponse(
            function () use ($spreadsheet) {
                $writer = new Xlsx($spreadsheet);
                $writer->save('php://output');
                $spreadsheet->disconnectWorksheets();
            },
            200,
            [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => "attachment; filename=\"client-vault-export.xlsx\"; filename*=UTF-8''{$encodedName}",
                'Cache-Control' => 'max-age=0, no-cache, no-store, must-revalidate',
                'Pragma' => 'public',
                'X-Vault-Export-Count' => (string) ($built['meta']['credentials_count'] ?? 0),
            ]
        );
    }

    /**
     * Stream the formatted .xlsx workbook directly to the HTTP response.
     */
    public function export(array $validated, ?User $actor = null): StreamedResponse
    {
        return $this->streamWorkbook($this->buildWorkbook($validated, $actor));
    }

    /**
     * @return array{client_groups: Collection<int, array<string, mixed>>}
     */
    protected function resolveDataset(array $validated): array
    {
        $scope = (string) $validated['scope'];

        if ($scope === ExportClientVaultRequest::SCOPE_CREDENTIALS) {
            $credIds = $validated['credential_ids'] ?? [];
            $credentials = ClientCredential::active()
                ->with('client:id,name,phones,emails')
                ->whereHas('client', fn ($q) => $q->active())
                ->whereIn('id', $credIds)
                ->orderBy('client_id')
                ->orderBy('platform')
                ->orderBy('id')
                ->get();

            $groups = $credentials
                ->groupBy('client_id')
                ->map(function (Collection $items) {
                    /** @var Client|null $client */
                    $client = $items->first()?->client;
                    return $this->formatClientGroup($client, $items);
                })
                ->sortBy(fn (array $g) => mb_strtolower($g['name']))
                ->values();

            return ['client_groups' => $groups];
        }

        $clientsQuery = Client::active()
            ->select(['id', 'name', 'phones', 'emails'])
            ->whereHas('credentials', fn ($q) => $q->active())
            ->with(['credentials' => function ($q) {
                $q->active()->select([
                    'id', 'client_id', 'platform', 'login_url',
                    'email', 'username', 'backup_email', 'phone',
                    'password', 'two_factor_notes', 'updated_at',
                ])->orderBy('platform')->orderBy('id');
            }])
            ->orderBy('name');

        if ($scope === ExportClientVaultRequest::SCOPE_CLIENTS) {
            $clientsQuery->whereIn('id', $validated['client_ids'] ?? []);
        }

        $groups = $clientsQuery->get()
            ->map(fn (Client $client) => $this->formatClientGroup($client, $client->credentials))
            ->values();

        return ['client_groups' => $groups];
    }

    protected function formatClientGroup(?Client $client, Collection $credentials): array
    {
        $phones = $this->extractContactStrings($client?->phones, ['number', 'phone', 'value']);
        $emails = $this->extractContactStrings($client?->emails, ['email', 'address', 'value']);

        return [
            'id' => $client?->id ?? 0,
            'name' => $client?->name ?: 'عميل غير محدد',
            'phones' => $phones,
            'emails' => $emails,
            'phones_text' => !empty($phones) ? implode(' | ', $phones) : '—',
            'emails_text' => !empty($emails) ? implode(' | ', $emails) : '—',
            'credentials' => $credentials->map(fn (ClientCredential $cred) => [
                'id' => $cred->id,
                'platform' => (string) $cred->platform,
                'login_url' => (string) ($cred->login_url ?? ''),
                'email' => (string) ($cred->email ?? ''),
                'username' => (string) ($cred->username ?? ''),
                'phone' => (string) ($cred->phone ?? ''),
                'backup_email' => (string) ($cred->backup_email ?? ''),
                'password' => (string) ($cred->password ?? ''),
                'two_factor_notes' => (string) ($cred->two_factor_notes ?? ''),
                'updated_at' => $cred->updated_at ? $cred->updated_at->format('Y-m-d') : '—',
            ])->values()->all(),
        ];
    }

    protected function extractContactStrings(mixed $raw, array $keys): array
    {
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [$raw];
        }
        if (!is_array($raw)) {
            return [];
        }

        $result = [];
        foreach ($raw as $entry) {
            if (is_string($entry) || is_numeric($entry)) {
                $val = trim((string) $entry);
                if ($val !== '') {
                    $result[] = $val;
                }
                continue;
            }
            if (is_array($entry)) {
                foreach ($keys as $k) {
                    if (!empty($entry[$k]) && (is_string($entry[$k]) || is_numeric($entry[$k]))) {
                        $val = trim((string) $entry[$k]);
                        if ($val !== '') {
                            $result[] = $val;
                            break;
                        }
                    }
                }
            }
        }

        return array_values(array_unique($result));
    }

    protected function buildUnifiedMasterSheet(Worksheet $sheet, Collection $clientGroups, array $meta): void
    {
        $this->configureSheetDefaults($sheet);
        $lastCol = 'L';

        // 1. Top confidential title banner
        $this->writeBanner($sheet, $lastCol, $meta);

        // 2. KPI summary cards (Rows 5-6)
        $this->writeKpiStrip($sheet, [
            ['range' => 'A5:C5', 'valRange' => 'A6:C6', 'label' => 'نطاق التصدير', 'value' => $meta['scope_label']],
            ['range' => 'D5:F5', 'valRange' => 'D6:F6', 'label' => 'عدد العملاء', 'value' => $meta['clients_count'] . ' عميل'],
            ['range' => 'G5:I5', 'valRange' => 'G6:I6', 'label' => 'إجمالي الحسابات المصدّرة', 'value' => $meta['credentials_count'] . ' حساب'],
            ['range' => 'J5:L5', 'valRange' => 'J6:L6', 'label' => 'عدد المنصات الفريدة', 'value' => $meta['unique_platforms_count'] . ' منصة'],
        ]);

        // 3. Master table headers (Row 8)
        $headerRow = 8;
        $headers = [
            'A' => 'م',
            'B' => 'اسم العميل',
            'C' => 'تواصل العميل',
            'D' => 'المنصة',
            'E' => 'رابط تسجيل الدخول',
            'F' => 'البريد الإلكتروني',
            'G' => 'اسم المستخدم',
            'H' => 'الهاتف المربوط بالحساب',
            'I' => 'الإيميل البديل',
            'J' => 'كلمة المرور',
            'K' => 'ملاحظات المصادقة (2FA)',
            'L' => 'آخر تحديث',
        ];
        $this->writeTableHeaders($sheet, $headerRow, $headers, $lastCol);

        // 4. Data rows grouped visually by client
        $rowIdx = $headerRow + 1;
        $seq = 1;
        $clientToggle = false;

        foreach ($clientGroups as $group) {
            $clientToggle = !$clientToggle;
            $rowBg = $clientToggle ? 'FFFFFF' : self::COLOR_ROW_ALT;
            $contactSummary = $this->formatClientContactPair($group);
            $isFirstForClient = true;

            foreach ($group['credentials'] as $cred) {
                $this->setStringCell($sheet, "A{$rowIdx}", (string) $seq);
                $this->setStringCell($sheet, "B{$rowIdx}", $group['name']);
                $this->setStringCell($sheet, "C{$rowIdx}", $contactSummary);
                $this->setStringCell($sheet, "D{$rowIdx}", $cred['platform']);
                $this->setStringCell($sheet, "E{$rowIdx}", $cred['login_url'] !== '' ? $cred['login_url'] : '—');
                $this->setStringCell($sheet, "F{$rowIdx}", $cred['email'] !== '' ? $cred['email'] : '—');
                $this->setStringCell($sheet, "G{$rowIdx}", $cred['username'] !== '' ? $cred['username'] : '—');
                $this->setStringCell($sheet, "H{$rowIdx}", $cred['phone'] !== '' ? $cred['phone'] : '—');
                $this->setStringCell($sheet, "I{$rowIdx}", $cred['backup_email'] !== '' ? $cred['backup_email'] : '—');
                $this->setStringCell($sheet, "J{$rowIdx}", $cred['password']);
                $this->setStringCell($sheet, "K{$rowIdx}", $cred['two_factor_notes'] !== '' ? $cred['two_factor_notes'] : '—');
                $this->setStringCell($sheet, "L{$rowIdx}", $cred['updated_at']);

                $this->styleCredentialRow(
                    $sheet,
                    $rowIdx,
                    $lastCol,
                    $rowBg,
                    passwordCol: 'J',
                    centerCols: ['A', 'L'],
                    boldCols: ['B', 'D'],
                    ltrCols: ['E', 'F', 'G', 'H', 'I', 'J', 'L'],
                    strongTopBorder: $isFirstForClient && $seq > 1,
                    notesText: $cred['two_factor_notes']
                );

                $isFirstForClient = false;
                $rowIdx++;
                $seq++;
            }
        }

        $lastDataRow = max($headerRow, $rowIdx - 1);
        $sheet->setAutoFilter("A{$headerRow}:{$lastCol}{$lastDataRow}");
        $sheet->freezePane('A9');

        $this->applyColumnWidths($sheet, [
            'A' => 7,
            'B' => 24,
            'C' => 26,
            'D' => 18,
            'E' => 28,
            'F' => 26,
            'G' => 21,
            'H' => 19,
            'I' => 26,
            'J' => 24,
            'K' => 32,
            'L' => 14,
        ]);
    }

    protected function buildClientsSummarySheet(Worksheet $sheet, Collection $clientGroups, array $meta): void
    {
        $this->configureSheetDefaults($sheet);
        $lastCol = 'F';

        $sheet->mergeCells("A1:{$lastCol}2");
        $this->setStringCell($sheet, 'A1', "{$meta['company_name']} — فهرس العملاء والمنصات المسجلة");
        $sheet->getStyle('A1')->applyFromArray([
            'font' => ['bold' => true, 'size' => 14, 'color' => ['rgb' => 'FFFFFF']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::COLOR_NAVY_DARK]],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(22);
        $sheet->getRowDimension(2)->setRowHeight(22);

        $headerRow = 4;
        $this->writeTableHeaders($sheet, $headerRow, [
            'A' => 'م',
            'B' => 'اسم العميل',
            'C' => 'هاتف العميل',
            'D' => 'البريد الإلكتروني للعميل',
            'E' => 'عدد الحسابات',
            'F' => 'المنصات المسجلة',
        ], $lastCol);

        $rowIdx = $headerRow + 1;
        $seq = 1;
        foreach ($clientGroups as $group) {
            $platforms = collect($group['credentials'])
                ->pluck('platform')
                ->filter()
                ->unique()
                ->implode(' ، ');

            $this->setStringCell($sheet, "A{$rowIdx}", (string) $seq);
            $this->setStringCell($sheet, "B{$rowIdx}", $group['name']);
            $this->setStringCell($sheet, "C{$rowIdx}", $group['phones_text']);
            $this->setStringCell($sheet, "D{$rowIdx}", $group['emails_text']);
            $this->setStringCell($sheet, "E{$rowIdx}", (string) count($group['credentials']));
            $this->setStringCell($sheet, "F{$rowIdx}", $platforms ?: '—');

            $bg = ($seq % 2 === 0) ? self::COLOR_ROW_ALT : 'FFFFFF';
            $sheet->getStyle("A{$rowIdx}:{$lastCol}{$rowIdx}")->applyFromArray([
                'font' => ['size' => 10, 'color' => ['rgb' => self::COLOR_NAVY_DARK]],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $bg]],
                'alignment' => ['vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
                'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::COLOR_BORDER_LIGHT]]],
            ]);
            $sheet->getStyle("A{$rowIdx}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("E{$rowIdx}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("B{$rowIdx}")->getFont()->setBold(true);
            $sheet->getStyle("E{$rowIdx}")->getFont()->setBold(true)->getColor()->setRGB(self::COLOR_BLUE_DARK);
            $sheet->getStyle("C{$rowIdx}:D{$rowIdx}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
            $sheet->getRowDimension($rowIdx)->setRowHeight(26);

            $rowIdx++;
            $seq++;
        }

        $lastDataRow = max($headerRow, $rowIdx - 1);
        $sheet->setAutoFilter("A{$headerRow}:{$lastCol}{$lastDataRow}");
        $sheet->freezePane('A5');

        $this->applyColumnWidths($sheet, [
            'A' => 8,
            'B' => 28,
            'C' => 24,
            'D' => 28,
            'E' => 16,
            'F' => 48,
        ]);
    }

    protected function buildSingleClientSheet(Worksheet $sheet, array $group, array $meta): void
    {
        $this->configureSheetDefaults($sheet);
        $lastCol = 'J';

        // 1. Confidential Banner
        $this->writeBanner($sheet, $lastCol, $meta);

        // 2. Dedicated Client Profile Card (Rows 5-6)
        $this->writeKpiStrip($sheet, [
            ['range' => 'A5:C5', 'valRange' => 'A6:C6', 'label' => 'اسم العميل / المؤسسة', 'value' => $group['name']],
            ['range' => 'D5:F5', 'valRange' => 'D6:F6', 'label' => 'بيانات التواصل الأساسية', 'value' => $this->formatClientContactPair($group)],
            ['range' => 'G5:H5', 'valRange' => 'G6:H6', 'label' => 'نطاق التصدير', 'value' => $meta['scope_label']],
            ['range' => 'I5:J5', 'valRange' => 'I6:J6', 'label' => 'إجمالي الحسابات المصدرة', 'value' => count($group['credentials']) . ' حساب'],
        ]);

        // 3. Accounts Table Headers (Row 8)
        $headerRow = 8;
        $this->writeTableHeaders($sheet, $headerRow, [
            'A' => 'م',
            'B' => 'المنصة',
            'C' => 'رابط تسجيل الدخول',
            'D' => 'البريد الإلكتروني',
            'E' => 'اسم المستخدم',
            'F' => 'الهاتف المربوط بالحساب',
            'G' => 'الإيميل البديل',
            'H' => 'كلمة المرور',
            'I' => 'ملاحظات المصادقة (2FA)',
            'J' => 'آخر تحديث',
        ], $lastCol);

        $rowIdx = $headerRow + 1;
        $seq = 1;
        foreach ($group['credentials'] as $cred) {
            $rowBg = ($seq % 2 === 0) ? self::COLOR_ROW_ALT : 'FFFFFF';

            $this->setStringCell($sheet, "A{$rowIdx}", (string) $seq);
            $this->setStringCell($sheet, "B{$rowIdx}", $cred['platform']);
            $this->setStringCell($sheet, "C{$rowIdx}", $cred['login_url'] !== '' ? $cred['login_url'] : '—');
            $this->setStringCell($sheet, "D{$rowIdx}", $cred['email'] !== '' ? $cred['email'] : '—');
            $this->setStringCell($sheet, "E{$rowIdx}", $cred['username'] !== '' ? $cred['username'] : '—');
            $this->setStringCell($sheet, "F{$rowIdx}", $cred['phone'] !== '' ? $cred['phone'] : '—');
            $this->setStringCell($sheet, "G{$rowIdx}", $cred['backup_email'] !== '' ? $cred['backup_email'] : '—');
            $this->setStringCell($sheet, "H{$rowIdx}", $cred['password']);
            $this->setStringCell($sheet, "I{$rowIdx}", $cred['two_factor_notes'] !== '' ? $cred['two_factor_notes'] : '—');
            $this->setStringCell($sheet, "J{$rowIdx}", $cred['updated_at']);

            $this->styleCredentialRow(
                $sheet,
                $rowIdx,
                $lastCol,
                $rowBg,
                passwordCol: 'H',
                centerCols: ['A', 'J'],
                boldCols: ['B'],
                ltrCols: ['C', 'D', 'E', 'F', 'G', 'H', 'J'],
                strongTopBorder: false,
                notesText: $cred['two_factor_notes']
            );

            $rowIdx++;
            $seq++;
        }

        $lastDataRow = max($headerRow, $rowIdx - 1);
        $sheet->setAutoFilter("A{$headerRow}:{$lastCol}{$lastDataRow}");
        $sheet->freezePane('A9');

        $this->applyColumnWidths($sheet, [
            'A' => 7,
            'B' => 20,
            'C' => 30,
            'D' => 27,
            'E' => 22,
            'F' => 20,
            'G' => 27,
            'H' => 25,
            'I' => 36,
            'J' => 14,
        ]);
    }

    protected function configureSheetDefaults(Worksheet $sheet): void
    {
        $sheet->setRightToLeft(true);
        $sheet->setShowGridLines(true);
        $sheet->getPageSetup()
            ->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)
            ->setPaperSize(PageSetup::PAPERSIZE_A4)
            ->setFitToWidth(1)
            ->setFitToHeight(0);
    }

    protected function writeBanner(Worksheet $sheet, string $lastCol, array $meta): void
    {
        $sheet->mergeCells("A1:{$lastCol}2");
        $this->setStringCell(
            $sheet,
            'A1',
            "{$meta['company_name']}  |  سجل بيانات دخول العملاء (وثيقة سرية) — CLIENT VAULT"
        );
        $sheet->getStyle('A1')->applyFromArray([
            'font' => ['bold' => true, 'size' => 14.5, 'color' => ['rgb' => 'FFFFFF']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::COLOR_NAVY_DARK]],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(22);
        $sheet->getRowDimension(2)->setRowHeight(22);

        $sheet->mergeCells("A3:{$lastCol}3");
        $this->setStringCell(
            $sheet,
            'A3',
            "تاريخ التصدير: {$meta['exported_at']}    •    المُصدِر: {$meta['exported_by']}    •    تنبيه أمني: يحتوي هذا الملف على بيانات دخول حساسة يجب حفظها بأمان"
        );
        $sheet->getStyle('A3')->applyFromArray([
            'font' => ['bold' => true, 'size' => 9.5, 'color' => ['rgb' => self::COLOR_SLATE_TEXT]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::COLOR_BG_LIGHT]],
            'borders' => ['bottom' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::COLOR_BORDER_LIGHT]]],
        ]);
        $sheet->getRowDimension(3)->setRowHeight(23);
        $sheet->getRowDimension(4)->setRowHeight(8);
    }

    protected function writeKpiStrip(Worksheet $sheet, array $cards): void
    {
        $sheet->getRowDimension(5)->setRowHeight(20);
        $sheet->getRowDimension(6)->setRowHeight(25);
        $sheet->getRowDimension(7)->setRowHeight(9);

        foreach ($cards as $card) {
            $sheet->mergeCells($card['range']);
            $sheet->mergeCells($card['valRange']);

            $topStart = explode(':', $card['range'])[0];
            $valStart = explode(':', $card['valRange'])[0];

            $this->setStringCell($sheet, $topStart, $card['label']);
            $this->setStringCell($sheet, $valStart, (string) $card['value']);

            $sheet->getStyle($card['range'])->applyFromArray([
                'font' => ['bold' => true, 'size' => 9.5, 'color' => ['rgb' => self::COLOR_BLUE_DARK]],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::COLOR_BLUE_BG]],
                'borders' => [
                    'top' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::COLOR_BLUE_BORDER]],
                    'left' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::COLOR_BLUE_BORDER]],
                    'right' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::COLOR_BLUE_BORDER]],
                ],
            ]);

            $sheet->getStyle($card['valRange'])->applyFromArray([
                'font' => ['bold' => true, 'size' => 11, 'color' => ['rgb' => self::COLOR_NAVY_DARK]],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'FFFFFF']],
                'borders' => [
                    'bottom' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::COLOR_BLUE_BORDER]],
                    'left' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::COLOR_BLUE_BORDER]],
                    'right' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::COLOR_BLUE_BORDER]],
                ],
            ]);
        }
    }

    protected function writeTableHeaders(Worksheet $sheet, int $row, array $columns, string $lastCol): void
    {
        foreach ($columns as $col => $title) {
            $this->setStringCell($sheet, "{$col}{$row}", $title);
        }

        $sheet->getStyle("A{$row}:{$lastCol}{$row}")->applyFromArray([
            'font' => ['bold' => true, 'size' => 10.5, 'color' => ['rgb' => 'FFFFFF']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::COLOR_NAVY_MED]],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::COLOR_SLATE_TEXT]]],
        ]);
        $sheet->getRowDimension($row)->setRowHeight(28);
    }

    protected function styleCredentialRow(
        Worksheet $sheet,
        int $rowIdx,
        string $lastCol,
        string $rowBg,
        string $passwordCol,
        array $centerCols,
        array $boldCols,
        array $ltrCols,
        bool $strongTopBorder,
        string $notesText
    ): void {
        $sheet->getStyle("A{$rowIdx}:{$lastCol}{$rowIdx}")->applyFromArray([
            'font' => ['size' => 10, 'color' => ['rgb' => self::COLOR_NAVY_DARK]],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $rowBg]],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::COLOR_BORDER_LIGHT]]],
        ]);

        if ($strongTopBorder) {
            $sheet->getStyle("A{$rowIdx}:{$lastCol}{$rowIdx}")->getBorders()->getTop()
                ->setBorderStyle(Border::BORDER_MEDIUM)
                ->getColor()->setRGB(self::COLOR_BORDER_CLIENT);
        }

        foreach ($boldCols as $col) {
            $sheet->getStyle("{$col}{$rowIdx}")->getFont()->setBold(true);
        }

        foreach ($ltrCols as $col) {
            $sheet->getStyle("{$col}{$rowIdx}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
        }

        foreach ($centerCols as $col) {
            $sheet->getStyle("{$col}{$rowIdx}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        }

        // Subtle distinct styling for Password cell so credentials are scannable at a glance
        $sheet->getStyle("{$passwordCol}{$rowIdx}")->applyFromArray([
            'font' => ['name' => 'Consolas', 'bold' => true, 'size' => 10, 'color' => ['rgb' => self::COLOR_AMBER_DARK]],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::COLOR_AMBER_BG]],
        ]);

        $lineBreaks = $notesText !== '' ? substr_count($notesText, "\n") + 1 : 1;
        $notesEstLines = max($lineBreaks, (int) ceil(mb_strlen($notesText) / 34));
        $sheet->getRowDimension($rowIdx)->setRowHeight(max(26, min(95, 16 + ($notesEstLines * 14))));
    }

    protected function applyColumnWidths(Worksheet $sheet, array $widths): void
    {
        foreach ($widths as $col => $width) {
            $sheet->getColumnDimension($col)->setWidth($width);
        }
    }

    /**
     * Always write cell values as explicit literal strings to block Excel formula injection
     * and preserve leading zeros in phone numbers and numeric passwords.
     */
    protected function setStringCell(Worksheet $sheet, string $coordinate, string $value): void
    {
        $sheet->setCellValueExplicit($coordinate, $value, DataType::TYPE_STRING);
    }

    protected function formatClientContactPair(array $group): string
    {
        $parts = [];
        if (($group['phones_text'] ?? '—') !== '—') {
            $parts[] = "هاتف: {$group['phones_text']}";
        }
        if (($group['emails_text'] ?? '—') !== '—') {
            $parts[] = "بريد: {$group['emails_text']}";
        }
        return !empty($parts) ? implode("\n", $parts) : '—';
    }

    protected function resolveScopeLabel(string $scope, int $clientsCount, int $accountsCount, Collection $clientGroups): string
    {
        if ($scope === ExportClientVaultRequest::SCOPE_ALL) {
            return 'جميع عملاء الخزنة (' . $clientsCount . ' عميل)';
        }
        if ($scope === ExportClientVaultRequest::SCOPE_CREDENTIALS) {
            return 'حسابات محددة (' . $accountsCount . ' حساب)';
        }
        if ($clientsCount === 1) {
            $name = $clientGroups->first()['name'] ?? 'عميل';
            return "عميل واحد ({$name})";
        }
        return "عملاء محددون ({$clientsCount} عملاء)";
    }

    protected function buildDownloadFilename(string $scope, Collection $clientGroups): string
    {
        $dateStamp = date('Y_m_d');

        if ($clientGroups->count() === 1) {
            $rawName = (string) ($clientGroups->first()['name'] ?? 'client');
            $cleanName = preg_replace('/[\\\\\/:\*\?"<>\|\s]+/u', '_', trim($rawName)) ?: 'client';
            $suffix = $scope === ExportClientVaultRequest::SCOPE_CREDENTIALS ? '_حسابات_محددة' : '';
            return "خزنة_العميل_{$cleanName}{$suffix}_{$dateStamp}.xlsx";
        }

        if ($scope === ExportClientVaultRequest::SCOPE_CLIENTS) {
            return "خزنة_عملاء_محددين_{$dateStamp}.xlsx";
        }

        return "خزنة_جميع_العملاء_{$dateStamp}.xlsx";
    }
}
