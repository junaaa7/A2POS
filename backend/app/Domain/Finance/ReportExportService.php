<?php

namespace App\Domain\Finance;

use Dompdf\Dompdf;
use Dompdf\Options;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class ReportExportService
{
    public function exportPdf(string $reportType, array $reportData, array $meta): string
    {
        $structured = $this->extractTabularStructure($reportType, $reportData);
        $html = $this->buildPdfHtml($structured, $meta);

        $options = new Options();
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isRemoteEnabled', false);

        $dompdf = new Dompdf($options);
        $orientation = count($structured['headers']) >= 7 ? 'landscape' : 'portrait';
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', $orientation);
        $dompdf->render();

        return $dompdf->output();
    }

    public function exportExcel(string $reportType, array $reportData, array $meta): string
    {
        $structured = $this->extractTabularStructure($reportType, $reportData);

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle(substr($structured['sheet_title'], 0, 31));

        $colCount = max(2, count($structured['headers']));
        $lastCol = Coordinate::stringFromColumnIndex($colCount);

        // Header Toko & Judul
        $sheet->setCellValue('A1', $meta['store_name'] ?? 'A2POS');
        $sheet->mergeCells("A1:{$lastCol}1");
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);

        $sheet->setCellValue('A2', $structured['title']);
        $sheet->mergeCells("A2:{$lastCol}2");
        $sheet->getStyle('A2')->getFont()->setBold(true)->setSize(11)->getColor()->setRGB('4338CA');

        $periodLine = sprintf(
            'Periode: %s s/d %s | Cabang: %s',
            $meta['date_from'] ?? '-',
            $meta['date_to'] ?? '-',
            $meta['branch_label'] ?? 'Cabang Aktif'
        );
        $sheet->setCellValue('A3', $periodLine);
        $sheet->mergeCells("A3:{$lastCol}3");
        $sheet->getStyle('A3')->getFont()->setSize(9)->getColor()->setRGB('475569');

        // Ringkasan KPI
        $rowIdx = 5;
        $sheet->setCellValue("A{$rowIdx}", 'RINGKASAN');
        $sheet->getStyle("A{$rowIdx}")->getFont()->setBold(true)->setSize(10);
        $rowIdx++;

        foreach ($structured['kpis'] as $kpi) {
            $sheet->setCellValue("A{$rowIdx}", $kpi['label']);
            $sheet->setCellValue("B{$rowIdx}", $kpi['raw']);
            if ($kpi['format'] === 'currency') {
                $sheet->getStyle("B{$rowIdx}")->getNumberFormat()->setFormatCode('#,##0');
            } elseif ($kpi['format'] === 'percent') {
                $sheet->getStyle("B{$rowIdx}")->getNumberFormat()->setFormatCode('0.00"%"');
            }
            $sheet->getStyle("A{$rowIdx}")->getFont()->setBold(true);
            $rowIdx++;
        }

        $rowIdx++; // Spasi 1 baris

        // Header Tabel
        $headerRow = $rowIdx;
        foreach ($structured['headers'] as $colIdx => $label) {
            $colLetter = Coordinate::stringFromColumnIndex($colIdx + 1);
            $sheet->setCellValue("{$colLetter}{$headerRow}", $label);
        }
        $sheet->getStyle("A{$headerRow}:{$lastCol}{$headerRow}")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => '1E1B4B']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E0E7FF']],
            'borders' => [
                'allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'CBD5E1']],
            ],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $rowIdx++;

        // Baris Data
        foreach ($structured['rows'] as $dataRow) {
            foreach ($dataRow as $colIdx => $cell) {
                $colLetter = Coordinate::stringFromColumnIndex($colIdx + 1);
                $sheet->setCellValue("{$colLetter}{$rowIdx}", $cell['value']);

                if (($cell['format'] ?? 'text') === 'currency') {
                    $sheet->getStyle("{$colLetter}{$rowIdx}")->getNumberFormat()->setFormatCode('#,##0');
                    $sheet->getStyle("{$colLetter}{$rowIdx}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
                } elseif (($cell['format'] ?? 'text') === 'number') {
                    $sheet->getStyle("{$colLetter}{$rowIdx}")->getNumberFormat()->setFormatCode('#,##0.##');
                    $sheet->getStyle("{$colLetter}{$rowIdx}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
                } elseif (($cell['format'] ?? 'text') === 'percent') {
                    $sheet->getStyle("{$colLetter}{$rowIdx}")->getNumberFormat()->setFormatCode('0.00"%"');
                    $sheet->getStyle("{$colLetter}{$rowIdx}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
                }
            }
            $sheet->getStyle("A{$rowIdx}:{$lastCol}{$rowIdx}")->applyFromArray([
                'borders' => [
                    'allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'E2E8F0']],
                ],
            ]);
            $rowIdx++;
        }

        // Auto-size kolom
        for ($c = 1; $c <= $colCount; $c++) {
            $colLetter = Coordinate::stringFromColumnIndex($c);
            $sheet->getColumnDimension($colLetter)->setAutoSize(true);
        }

        $writer = new Xlsx($spreadsheet);
        $stream = fopen('php://temp', 'r+');
        $writer->save($stream);
        rewind($stream);
        $binary = stream_get_contents($stream);
        fclose($stream);

        return (string) $binary;
    }

    private function extractTabularStructure(string $reportType, array $data): array
    {
        $summary = $data['summary'] ?? [];

        return match ($reportType) {
            'sales' => [
                'title' => 'Laporan Penjualan',
                'sheet_title' => 'Laporan Penjualan',
                'kpis' => [
                    ['label' => 'Penjualan Bruto', 'raw' => $summary['gross_sales'] ?? 0, 'format' => 'currency'],
                    ['label' => 'Total Diskon', 'raw' => $summary['total_discounts'] ?? 0, 'format' => 'currency'],
                    ['label' => 'Total Pajak', 'raw' => $summary['total_tax'] ?? 0, 'format' => 'currency'],
                    ['label' => 'Total Retur/Refund', 'raw' => $summary['total_refunds'] ?? 0, 'format' => 'currency'],
                    ['label' => 'Penjualan Neto', 'raw' => $summary['net_sales'] ?? 0, 'format' => 'currency'],
                    ['label' => 'Jumlah Transaksi', 'raw' => $summary['transaction_count'] ?? 0, 'format' => 'number'],
                    ['label' => 'Rata-rata Transaksi', 'raw' => $summary['average_order_value'] ?? 0, 'format' => 'currency'],
                ],
                'headers' => ['Periode', 'Transaksi', 'Bruto (Rp)', 'Diskon (Rp)', 'Pajak (Rp)', 'Retur (Rp)', 'Neto (Rp)'],
                'rows' => array_map(fn ($r) => [
                    ['value' => $r['label'], 'format' => 'text'],
                    ['value' => $r['transaction_count'], 'format' => 'number'],
                    ['value' => $r['gross_sales'], 'format' => 'currency'],
                    ['value' => $r['discounts'], 'format' => 'currency'],
                    ['value' => $r['tax'], 'format' => 'currency'],
                    ['value' => $r['refunds'], 'format' => 'currency'],
                    ['value' => $r['net_sales'], 'format' => 'currency'],
                ], $data['series'] ?? []),
            ],
            'gross-profit' => [
                'title' => 'Laporan Laba Kotor',
                'sheet_title' => 'Laba Kotor',
                'kpis' => [
                    ['label' => 'Penjualan Sebelum Pajak', 'raw' => $summary['sales_before_tax'] ?? 0, 'format' => 'currency'],
                    ['label' => 'Total Refund', 'raw' => $summary['refunds'] ?? 0, 'format' => 'currency'],
                    ['label' => 'Pendapatan Neto', 'raw' => $summary['net_revenue'] ?? 0, 'format' => 'currency'],
                    ['label' => 'Total HPP (COGS)', 'raw' => $summary['total_cogs'] ?? 0, 'format' => 'currency'],
                    ['label' => 'Laba Kotor', 'raw' => $summary['gross_profit'] ?? 0, 'format' => 'currency'],
                    ['label' => 'Margin Kotor (%)', 'raw' => $summary['gross_margin_percent'] ?? 0, 'format' => 'percent'],
                ],
                'headers' => ['Produk', 'SKU', 'Qty Terjual', 'Qty Retur', 'Pendapatan Neto (Rp)', 'HPP (Rp)', 'Laba Kotor (Rp)', 'Margin (%)'],
                'rows' => array_map(fn ($r) => [
                    ['value' => $r['product_name'], 'format' => 'text'],
                    ['value' => $r['sku'], 'format' => 'text'],
                    ['value' => $r['qty_sold'], 'format' => 'number'],
                    ['value' => $r['qty_returned'], 'format' => 'number'],
                    ['value' => $r['net_revenue'], 'format' => 'currency'],
                    ['value' => $r['cogs'], 'format' => 'currency'],
                    ['value' => $r['gross_profit'], 'format' => 'currency'],
                    ['value' => $r['margin_percent'], 'format' => 'percent'],
                ], $data['by_product'] ?? []),
            ],
            'top-products' => [
                'title' => 'Laporan Produk Terlaris',
                'sheet_title' => 'Produk Terlaris',
                'kpis' => [
                    ['label' => 'Total Produk Terjual', 'raw' => $summary['product_count'] ?? 0, 'format' => 'number'],
                    ['label' => 'Total Qty Neto', 'raw' => $summary['total_net_qty'] ?? 0, 'format' => 'number'],
                    ['label' => 'Total Omzet Neto', 'raw' => $summary['total_net_revenue'] ?? 0, 'format' => 'currency'],
                    ['label' => 'Total Laba Kotor', 'raw' => $summary['total_gross_profit'] ?? 0, 'format' => 'currency'],
                ],
                'headers' => ['Rank', 'Produk', 'SKU', 'Qty Neto', 'Omzet Neto (Rp)', 'HPP (Rp)', 'Laba Kotor (Rp)'],
                'rows' => array_map(fn ($r) => [
                    ['value' => $r['rank'], 'format' => 'number'],
                    ['value' => $r['product_name'], 'format' => 'text'],
                    ['value' => $r['sku'], 'format' => 'text'],
                    ['value' => $r['net_qty'], 'format' => 'number'],
                    ['value' => $r['net_revenue'], 'format' => 'currency'],
                    ['value' => $r['cogs'], 'format' => 'currency'],
                    ['value' => $r['gross_profit'], 'format' => 'currency'],
                ], $data['items'] ?? []),
            ],
            'inventory' => [
                'title' => 'Laporan Stok & Valuasi Inventori',
                'sheet_title' => 'Stok Inventori',
                'kpis' => [
                    ['label' => 'Total SKU', 'raw' => $summary['total_sku'] ?? 0, 'format' => 'number'],
                    ['label' => 'Total Unit', 'raw' => $summary['total_units'] ?? 0, 'format' => 'number'],
                    ['label' => 'Stok Menipis / Habis', 'raw' => ($summary['low_count'] ?? 0) + ($summary['out_count'] ?? 0), 'format' => 'number'],
                    ['label' => 'Valuasi Modal (HPP)', 'raw' => $summary['total_cost_value'] ?? 0, 'format' => 'currency'],
                    ['label' => 'Valuasi Harga Jual', 'raw' => $summary['total_retail_value'] ?? 0, 'format' => 'currency'],
                ],
                'headers' => ['Cabang', 'Produk', 'SKU', 'Stok', 'Min', 'Status', 'HPP (Rp)', 'Nilai Modal (Rp)', 'Nilai Jual (Rp)'],
                'rows' => array_map(fn ($r) => [
                    ['value' => $r['branch_name'], 'format' => 'text'],
                    ['value' => $r['product_name'] . ($r['variant_name'] ? " ({$r['variant_name']})" : ''), 'format' => 'text'],
                    ['value' => $r['sku'], 'format' => 'text'],
                    ['value' => $r['quantity'], 'format' => 'number'],
                    ['value' => $r['min_stock'], 'format' => 'number'],
                    ['value' => strtoupper($r['status']), 'format' => 'text'],
                    ['value' => $r['cost_price'], 'format' => 'currency'],
                    ['value' => $r['stock_cost_value'], 'format' => 'currency'],
                    ['value' => $r['stock_retail_value'], 'format' => 'currency'],
                ], $data['items'] ?? []),
            ],
            'expenses' => [
                'title' => 'Laporan Pengeluaran',
                'sheet_title' => 'Pengeluaran',
                'kpis' => [
                    ['label' => 'Total Pengeluaran', 'raw' => $summary['total_expenses'] ?? 0, 'format' => 'currency'],
                    ['label' => 'Jumlah Catatan', 'raw' => $summary['expense_count'] ?? 0, 'format' => 'number'],
                    ['label' => 'Dari Kas Laci Kasir', 'raw' => $summary['cash_drawer_total'] ?? 0, 'format' => 'currency'],
                    ['label' => 'Dari Transfer Bank', 'raw' => $summary['bank_total'] ?? 0, 'format' => 'currency'],
                ],
                'headers' => ['Tanggal', 'Referensi', 'Kategori', 'Cabang', 'Sumber', 'Keterangan', 'Nominal (Rp)'],
                'rows' => array_map(fn ($r) => [
                    ['value' => $r['expense_date'], 'format' => 'text'],
                    ['value' => $r['reference_number'], 'format' => 'text'],
                    ['value' => $r['category_name'], 'format' => 'text'],
                    ['value' => $r['branch_name'], 'format' => 'text'],
                    ['value' => $r['payment_source'], 'format' => 'text'],
                    ['value' => $r['description'] ?? '-', 'format' => 'text'],
                    ['value' => $r['amount'], 'format' => 'currency'],
                ], $data['items'] ?? []),
            ],
            'payments' => [
                'title' => 'Laporan Metode Pembayaran',
                'sheet_title' => 'Metode Pembayaran',
                'kpis' => [
                    ['label' => 'Total Transaksi', 'raw' => $summary['total_transactions'] ?? 0, 'format' => 'number'],
                    ['label' => 'Total Bruto', 'raw' => $summary['total_gross'] ?? 0, 'format' => 'currency'],
                    ['label' => 'Total Kembalian', 'raw' => $summary['total_change'] ?? 0, 'format' => 'currency'],
                    ['label' => 'Total Neto Diterima', 'raw' => $summary['total_net'] ?? 0, 'format' => 'currency'],
                ],
                'headers' => ['Metode Pembayaran', 'Kode', 'Tipe', 'Transaksi', 'Bruto (Rp)', 'Kembalian (Rp)', 'Neto (Rp)'],
                'rows' => array_map(fn ($r) => [
                    ['value' => $r['method_name'], 'format' => 'text'],
                    ['value' => $r['method_code'], 'format' => 'text'],
                    ['value' => strtoupper($r['method_type']), 'format' => 'text'],
                    ['value' => $r['transaction_count'], 'format' => 'number'],
                    ['value' => $r['gross_amount'], 'format' => 'currency'],
                    ['value' => $r['change_amount'], 'format' => 'currency'],
                    ['value' => $r['net_amount'], 'format' => 'currency'],
                ], $data['items'] ?? []),
            ],
            default => [
                'title' => 'Laporan A2POS',
                'sheet_title' => 'Laporan',
                'kpis' => [],
                'headers' => [],
                'rows' => [],
            ],
        };
    }

    private function formatDisplay(mixed $val, string $format): string
    {
        if ($format === 'currency') {
            return 'Rp ' . number_format((float) $val, 0, ',', '.');
        }
        if ($format === 'percent') {
            return number_format((float) $val, 2, ',', '.') . '%';
        }
        if ($format === 'number') {
            $num = (float) $val;
            return floor($num) == $num ? number_format($num, 0, ',', '.') : number_format($num, 2, ',', '.');
        }
        return htmlspecialchars((string) ($val ?? '-'), ENT_QUOTES, 'UTF-8');
    }

    private function buildPdfHtml(array $structured, array $meta): string
    {
        $storeName = htmlspecialchars((string) ($meta['store_name'] ?? 'A2POS'), ENT_QUOTES, 'UTF-8');
        $storeAddress = htmlspecialchars((string) ($meta['store_address'] ?? ''), ENT_QUOTES, 'UTF-8');
        $title = htmlspecialchars($structured['title'], ENT_QUOTES, 'UTF-8');
        $dateRange = htmlspecialchars(($meta['date_from'] ?? '-') . ' s/d ' . ($meta['date_to'] ?? '-'), ENT_QUOTES, 'UTF-8');
        $branchLabel = htmlspecialchars((string) ($meta['branch_label'] ?? 'Cabang Aktif'), ENT_QUOTES, 'UTF-8');
        $generatedAt = now()->format('d/m/Y H:i');

        $kpiCells = '';
        foreach ($structured['kpis'] as $kpi) {
            $kLabel = htmlspecialchars($kpi['label'], ENT_QUOTES, 'UTF-8');
            $kVal = $this->formatDisplay($kpi['raw'], $kpi['format']);
            $kpiCells .= "<td class='kpi-cell'><div class='kpi-label'>{$kLabel}</div><div class='kpi-val'>{$kVal}</div></td>";
        }

        $headerHtml = '';
        foreach ($structured['headers'] as $h) {
            $headerHtml .= '<th>' . htmlspecialchars($h, ENT_QUOTES, 'UTF-8') . '</th>';
        }

        $rowsHtml = '';
        if (empty($structured['rows'])) {
            $colspan = max(1, count($structured['headers']));
            $rowsHtml = "<tr><td colspan='{$colspan}' style='text-align:center;color:#64748b;padding:14px;'>Tidak ada data pada periode ini.</td></tr>";
        } else {
            foreach ($structured['rows'] as $row) {
                $rowsHtml .= '<tr>';
                foreach ($row as $cell) {
                    $fmt = $cell['format'] ?? 'text';
                    $align = in_array($fmt, ['currency', 'number', 'percent'], true) ? 'text-align:right;' : 'text-align:left;';
                    $rowsHtml .= "<td style='{$align}'>" . $this->formatDisplay($cell['value'], $fmt) . '</td>';
                }
                $rowsHtml .= '</tr>';
            }
        }

        return <<<HTML
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<style>
  body { font-family: "DejaVu Sans", sans-serif; font-size: 10px; color: #1e293b; margin: 0; padding: 18px; }
  .header { border-bottom: 2px solid #4f46e5; padding-bottom: 10px; margin-bottom: 14px; }
  .store-name { font-size: 16px; font-weight: bold; color: #0f172a; }
  .store-addr { font-size: 9px; color: #64748b; margin-top: 2px; }
  .report-title { font-size: 13px; font-weight: bold; color: #4f46e5; margin-top: 8px; }
  .meta { font-size: 9px; color: #475569; margin-top: 3px; }
  .kpi-table { width: 100%; border-collapse: separate; border-spacing: 6px; margin: 0 -6px 14px -6px; }
  .kpi-cell { background: #f8fafc; border: 1px solid #e2e8f0; padding: 7px 9px; border-radius: 4px; }
  .kpi-label { font-size: 8px; color: #64748b; text-transform: uppercase; }
  .kpi-val { font-size: 11px; font-weight: bold; color: #0f172a; margin-top: 3px; }
  table.data { width: 100%; border-collapse: collapse; margin-top: 6px; }
  table.data th { background: #eef2ff; color: #1e1b4b; font-weight: bold; font-size: 9px; text-align: left; padding: 7px 6px; border: 1px solid #cbd5e1; }
  table.data td { padding: 6px; border: 1px solid #e2e8f0; font-size: 9px; }
  table.data tr:nth-child(even) td { background: #f8fafc; }
  .footer { margin-top: 16px; font-size: 8px; color: #94a3b8; text-align: right; }
</style>
</head>
<body>
  <div class="header">
    <div class="store-name">{$storeName}</div>
    <div class="store-addr">{$storeAddress}</div>
    <div class="report-title">{$title}</div>
    <div class="meta">Periode: {$dateRange} &bull; Cabang: {$branchLabel}</div>
  </div>
  <table class="kpi-table"><tr>{$kpiCells}</tr></table>
  <table class="data">
    <thead><tr>{$headerHtml}</tr></thead>
    <tbody>{$rowsHtml}</tbody>
  </table>
  <div class="footer">Dicetak oleh A2POS pada {$generatedAt}</div>
</body>
</html>
HTML;
    }
}
