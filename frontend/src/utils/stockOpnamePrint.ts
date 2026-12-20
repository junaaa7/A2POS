export interface StockOpnameUserRef {
  id: number;
  name: string;
}

export interface StockOpnameBranchRef {
  id: number;
  code: string;
  name: string;
  address?: string | null;
  phone?: string | null;
}

export interface StockOpnameHeader {
  id: number;
  opname_number: string;
  branch_id: number;
  branch: StockOpnameBranchRef | null;
  status: 'draft' | 'pending_approval' | 'completed' | 'cancelled' | string;
  is_blind_count: boolean;
  blind_masked: boolean;
  scope_type: 'all' | 'category' | string;
  category_id: number | null;
  category: { id: number; name: string } | null;
  total_items: number;
  counted_items: number;
  discrepancy_items: number | null;
  total_variance_qty: number | null;
  total_variance_value: number | null;
  notes: string | null;
  rejection_reason: string | null;
  created_by: number | null;
  creator: StockOpnameUserRef | null;
  submitted_by: number | null;
  submitter: StockOpnameUserRef | null;
  submitted_at: string | null;
  approved_by: number | null;
  approver: StockOpnameUserRef | null;
  approved_at: string | null;
  cancelled_by: number | null;
  canceller: StockOpnameUserRef | null;
  cancelled_at: string | null;
  completed_at: string | null;
  created_at: string | null;
  updated_at: string | null;
}

export interface StockOpnameItemRow {
  id: number;
  product_id: number;
  product_variant_id: number | null;
  product_name: string;
  variant_name: string | null;
  sku: string;
  barcode: string | null;
  category_id: number | null;
  category_name: string;
  unit_short: string;
  system_qty: string | number | null;
  physical_qty: string | number | null;
  difference_qty: string | number | null;
  variance_qty: string | number | null;
  unit_cost: number | null;
  variance_value: number | null;
  notes: string | null;
}

export interface StockOpnameDetail extends StockOpnameHeader {
  has_open_cash_session: boolean;
  items: StockOpnameItemRow[];
}

export const QUICK_DISCREPANCY_REASONS = [
  'Rusak/Kedaluwarsa',
  'Hilang',
  'Pemakaian Internal',
  'Salah Input',
] as const;

export function escapeHtml(value: unknown): string {
  return String(value ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');
}

export function formatQty(value: string | number | null | undefined): string {
  if (value === null || value === undefined || value === '') return '—';
  const num = Number(value);
  if (Number.isNaN(num)) return '—';
  return Number.isInteger(num) ? String(num) : Number(num.toFixed(4)).toString();
}

export function formatSignedQty(value: string | number | null | undefined): string {
  if (value === null || value === undefined || value === '') return '—';
  const num = Number(value);
  if (Number.isNaN(num)) return '—';
  const formatted = Number.isInteger(num) ? String(Math.abs(num)) : Number(Math.abs(num).toFixed(4)).toString();
  if (num > 0) return `+${formatted}`;
  if (num < 0) return `-${formatted}`;
  return '0';
}

export function formatRp(value: number | null | undefined, signed = false): string {
  if (value === null || value === undefined || Number.isNaN(Number(value))) return '—';
  const num = Number(value);
  const absFormatted = new Intl.NumberFormat('id-ID', {
    style: 'currency',
    currency: 'IDR',
    maximumFractionDigits: 0,
  }).format(Math.abs(num));

  if (num < 0) return `-${absFormatted}`;
  if (signed && num > 0) return `+${absFormatted}`;
  return absFormatted;
}

export function formatOpnameDateTime(value?: string | null): string {
  if (!value) return '—';
  const d = new Date(value);
  if (Number.isNaN(d.getTime())) return '—';
  return d.toLocaleString('id-ID', {
    day: '2-digit',
    month: 'short',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  });
}

export function opnameStatusLabel(status: string): string {
  const map: Record<string, string> = {
    draft: 'Draft',
    pending_approval: 'Menunggu Persetujuan Owner',
    completed: 'Selesai (Final)',
    cancelled: 'Dibatalkan',
  };
  return map[status] || status;
}

function openPrintPopup(html: string): boolean {
  const win = window.open('', '_blank', 'width=960,height=720');
  if (!win) {
    return false;
  }
  win.document.open();
  win.document.write(html);
  win.document.close();
  win.focus();
  setTimeout(() => {
    try {
      win.print();
    } catch {
      // Abaikan jika dialog print dibatalkan
    }
  }, 250);
  return true;
}

/**
 * Cetak Lembar Hitung (Counting Sheet) untuk penghitungan fisik di rak/gudang.
 * TIDAK PERNAH menampilkan stok sistem maupun nilai selisih agar penghitungan objektif.
 */
export function printCountingSheet(
  opname: StockOpnameDetail,
  storeName: string,
  branchName: string
): boolean {
  const scopeText =
    opname.scope_type === 'category' && opname.category?.name
      ? `Kategori: ${opname.category.name}`
      : 'Semua Produk Cabang';

  const rowsHtml = opname.items
    .map((item, idx) => {
      const skuBarcode = [item.sku, item.barcode].filter(Boolean).join(' / ');
      return `
        <tr>
          <td class="num center">${idx + 1}</td>
          <td class="mono">${escapeHtml(skuBarcode || '-')}</td>
          <td>
            <div class="bold">${escapeHtml(item.product_name)}</div>
            ${item.variant_name ? `<div class="sub">${escapeHtml(item.variant_name)}</div>` : ''}
          </td>
          <td>${escapeHtml(item.category_name)}</td>
          <td class="center">${escapeHtml(item.unit_short)}</td>
          <td class="box-cell">&nbsp;</td>
          <td class="notes-cell">&nbsp;</td>
        </tr>
      `;
    })
    .join('');

  const html = `<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8" />
  <title>Lembar Hitung Stock Opname — ${escapeHtml(opname.opname_number)}</title>
  <style>
    @page { size: A4 portrait; margin: 14mm 12mm; }
    * { box-sizing: border-box; }
    body { font-family: 'Segoe UI', Arial, sans-serif; color: #0f172a; margin: 0; font-size: 11px; line-height: 1.4; }
    .header { display: flex; justify-content: space-between; align-items: flex-start; border-bottom: 2px solid #0f172a; padding-bottom: 10px; margin-bottom: 12px; }
    .brand { font-size: 16px; font-weight: 800; margin: 0; }
    .sub-header { color: #475569; font-size: 11px; margin-top: 2px; }
    .doc-title { text-align: right; }
    .doc-title h1 { margin: 0; font-size: 14px; letter-spacing: 0.5px; text-transform: uppercase; }
    .doc-title .no { font-family: Consolas, monospace; font-size: 12px; font-weight: 700; color: #312e81; margin-top: 2px; }
    .meta { display: grid; grid-template-columns: repeat(2, 1fr); gap: 6px 16px; background: #f8fafc; border: 1px solid #cbd5e1; border-radius: 6px; padding: 8px 10px; margin-bottom: 12px; }
    .meta-row span { color: #64748b; }
    .meta-row strong { color: #0f172a; }
    table { width: 100%; border-collapse: collapse; margin-bottom: 18px; }
    th, td { border: 1px solid #cbd5e1; padding: 6px 7px; vertical-align: middle; }
    th { background: #f1f5f9; text-align: left; font-size: 10px; text-transform: uppercase; letter-spacing: 0.4px; color: #334155; }
    .center { text-align: center; }
    .num { font-variant-numeric: tabular-nums; width: 32px; }
    .mono { font-family: Consolas, monospace; font-size: 10px; white-space: nowrap; }
    .bold { font-weight: 600; }
    .sub { font-size: 10px; color: #4f46e5; }
    .box-cell { width: 84px; height: 26px; background: #ffffff; }
    .notes-cell { width: 150px; background: #ffffff; }
    .sign-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 36px; margin-top: 24px; page-break-inside: avoid; }
    .sign-box { text-align: center; }
    .sign-line { margin-top: 52px; border-top: 1px solid #475569; padding-top: 4px; font-weight: 600; }
    .tip { font-size: 10px; color: #64748b; margin-bottom: 10px; }
  </style>
</head>
<body>
  <div class="header">
    <div>
      <p class="brand">${escapeHtml(storeName)}</p>
      <div class="sub-header">Cabang: ${escapeHtml(branchName)}</div>
    </div>
    <div class="doc-title">
      <h1>Lembar Hitung Stock Opname</h1>
      <div class="no">${escapeHtml(opname.opname_number)}</div>
    </div>
  </div>

  <div class="meta">
    <div class="meta-row"><span>Tanggal Sesi:</span> <strong>${escapeHtml(formatOpnameDateTime(opname.created_at))}</strong></div>
    <div class="meta-row"><span>Cakupan:</span> <strong>${escapeHtml(scopeText)} (${opname.items.length} item)</strong></div>
    <div class="meta-row"><span>Mode Hitung:</span> <strong>${opname.is_blind_count ? 'Blind Count (Tanpa Stok Sistem)' : 'Standar'}</strong></div>
    <div class="meta-row"><span>Catatan:</span> <strong>${escapeHtml(opname.notes || '-')}</strong></div>
  </div>

  <div class="tip">Petunjuk: Tuliskan jumlah fisik aktual yang ditemukan di rak/gudang pada kolom <strong>Qty Fisik</strong>, lalu pindahkan hasil ke sistem A2POS.</div>

  <table>
    <thead>
      <tr>
        <th class="center">No</th>
        <th>SKU / Barcode</th>
        <th>Produk / Varian</th>
        <th>Kategori</th>
        <th class="center">Satuan</th>
        <th class="center">Qty Fisik</th>
        <th>Catatan / Kondisi</th>
      </tr>
    </thead>
    <tbody>
      ${rowsHtml}
    </tbody>
  </table>

  <div class="sign-grid">
    <div class="sign-box">
      <div>Dihitung Oleh,</div>
      <div class="sign-line">${escapeHtml(opname.creator?.name || '( .............................. )')}</div>
      <div class="sub-header">Tanggal: ____ / ____ / ________</div>
    </div>
    <div class="sign-box">
      <div>Diperiksa / Diketahui Oleh,</div>
      <div class="sign-line">( .............................. )</div>
      <div class="sub-header">Pemilik / Penanggung Jawab Cabang</div>
    </div>
  </div>
</body>
</html>`;

  return openPrintPopup(html);
}

/**
 * Cetak Berita Acara Stock Opname formal (siap Print / Save as PDF).
 */
export function printBeritaAcara(
  opname: StockOpnameDetail,
  storeName: string,
  storeAddress: string,
  branchName: string
): boolean {
  const scopeText =
    opname.scope_type === 'category' && opname.category?.name
      ? `Kategori: ${opname.category.name}`
      : 'Semua Produk Cabang';

  const countedItems = opname.items.filter((i) => i.physical_qty !== null);
  const rowsToPrint = countedItems.length > 0 ? opname.items : opname.items;

  const rowsHtml = rowsToPrint
    .map((item, idx) => {
      const diffNum = item.difference_qty !== null ? Number(item.difference_qty) : null;
      const valNum = item.variance_value !== null ? Number(item.variance_value) : null;
      const diffClass = diffNum === null ? 'muted' : diffNum < 0 ? 'neg' : diffNum > 0 ? 'pos' : '';
      return `
        <tr>
          <td class="num center">${idx + 1}</td>
          <td>
            <div class="bold">${escapeHtml(item.product_name)}</div>
            <div class="sub">${escapeHtml(item.sku)}${item.variant_name ? ` • ${escapeHtml(item.variant_name)}` : ''}</div>
          </td>
          <td class="right num">${escapeHtml(formatQty(item.system_qty))} ${escapeHtml(item.unit_short)}</td>
          <td class="right num bold">${item.physical_qty !== null ? `${escapeHtml(formatQty(item.physical_qty))} ${escapeHtml(item.unit_short)}` : '<span class="muted">Belum dihitung</span>'}</td>
          <td class="right num ${diffClass}">${escapeHtml(formatSignedQty(item.difference_qty))}</td>
          <td class="right num">${escapeHtml(formatRp(item.unit_cost))}</td>
          <td class="right num ${diffClass}">${valNum !== null ? escapeHtml(formatRp(valNum, true)) : '—'}</td>
          <td>${escapeHtml(item.notes || '-')}</td>
        </tr>
      `;
    })
    .join('');

  const totalVarVal = opname.total_variance_value ?? 0;
  const totalVarClass = totalVarVal < 0 ? 'neg' : totalVarVal > 0 ? 'pos' : '';
  const branchAddress = opname.branch?.address || storeAddress || '';

  const html = `<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8" />
  <title>Berita Acara Stock Opname — ${escapeHtml(opname.opname_number)}</title>
  <style>
    @page { size: A4 portrait; margin: 14mm 12mm; }
    * { box-sizing: border-box; }
    body { font-family: 'Segoe UI', Arial, sans-serif; color: #0f172a; margin: 0; font-size: 11px; line-height: 1.45; }
    .letterhead { display: flex; justify-content: space-between; align-items: flex-start; border-bottom: 2px solid #0f172a; padding-bottom: 10px; margin-bottom: 14px; }
    .store-name { font-size: 17px; font-weight: 800; margin: 0; color: #0f172a; }
    .store-meta { font-size: 10.5px; color: #475569; margin-top: 2px; }
    .doc-box { text-align: right; }
    .doc-box h1 { margin: 0; font-size: 14px; text-transform: uppercase; letter-spacing: 0.6px; }
    .doc-box .num-code { font-family: Consolas, monospace; font-size: 12px; font-weight: 700; color: #3730a3; margin-top: 2px; }
    .doc-box .status-pill { display: inline-block; margin-top: 4px; padding: 2px 8px; border-radius: 999px; font-size: 10px; font-weight: 700; background: #eef2ff; color: #3730a3; border: 1px solid #c7d2fe; }
    .meta-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 5px 18px; background: #f8fafc; border: 1px solid #cbd5e1; border-radius: 6px; padding: 9px 12px; margin-bottom: 12px; }
    .meta-grid span { color: #64748b; }
    .kpi-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 8px; margin-bottom: 14px; }
    .kpi { border: 1px solid #cbd5e1; border-radius: 6px; padding: 8px 10px; background: #fff; }
    .kpi .k-label { font-size: 9.5px; text-transform: uppercase; color: #64748b; font-weight: 600; }
    .kpi .k-val { font-size: 14px; font-weight: 800; margin-top: 2px; font-variant-numeric: tabular-nums; }
    table { width: 100%; border-collapse: collapse; margin-bottom: 14px; }
    th, td { border: 1px solid #cbd5e1; padding: 5px 6px; vertical-align: top; }
    th { background: #f1f5f9; font-size: 9.5px; text-transform: uppercase; letter-spacing: 0.3px; color: #334155; text-align: left; }
    .right { text-align: right; }
    .center { text-align: center; }
    .num { font-variant-numeric: tabular-nums; white-space: nowrap; }
    .bold { font-weight: 600; }
    .sub { font-size: 9.5px; color: #64748b; font-family: Consolas, monospace; }
    .neg { color: #dc2626; font-weight: 700; }
    .pos { color: #16a34a; font-weight: 700; }
    .muted { color: #94a3b8; }
    tfoot td { background: #f8fafc; font-weight: 700; }
    .statement { font-size: 10.5px; color: #334155; margin: 12px 0 18px; }
    .sign-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 40px; margin-top: 20px; page-break-inside: avoid; }
    .sign-box { text-align: center; }
    .sign-role { font-size: 10.5px; color: #475569; }
    .sign-line { margin-top: 56px; border-top: 1px solid #334155; padding-top: 5px; font-weight: 700; }
    .sign-sub { font-size: 10px; color: #64748b; margin-top: 2px; }
  </style>
</head>
<body>
  <div class="letterhead">
    <div>
      <p class="store-name">${escapeHtml(storeName)}</p>
      <div class="store-meta">Cabang: <strong>${escapeHtml(branchName)}</strong></div>
      ${branchAddress ? `<div class="store-meta">${escapeHtml(branchAddress)}</div>` : ''}
    </div>
    <div class="doc-box">
      <h1>Berita Acara Stock Opname</h1>
      <div class="num-code">${escapeHtml(opname.opname_number)}</div>
      <div class="status-pill">${escapeHtml(opnameStatusLabel(opname.status))}</div>
    </div>
  </div>

  <div class="meta-grid">
    <div><span>Tanggal Dibuat:</span> <strong>${escapeHtml(formatOpnameDateTime(opname.created_at))}</strong></div>
    <div><span>Tanggal Disetujui:</span> <strong>${escapeHtml(formatOpnameDateTime(opname.approved_at || opname.completed_at))}</strong></div>
    <div><span>Cakupan:</span> <strong>${escapeHtml(scopeText)}</strong></div>
    <div><span>Mode Perhitungan:</span> <strong>${opname.is_blind_count ? 'Blind Count' : 'Standar'}</strong></div>
    <div><span>Dihitung / Dibuat Oleh:</span> <strong>${escapeHtml(opname.submitter?.name || opname.creator?.name || '-')}</strong></div>
    <div><span>Disetujui Oleh (Owner):</span> <strong>${escapeHtml(opname.approver?.name || '-')}</strong></div>
    <div style="grid-column: span 2;"><span>Catatan Sesi:</span> <strong>${escapeHtml(opname.notes || '-')}</strong></div>
  </div>

  <div class="kpi-grid">
    <div class="kpi">
      <div class="k-label">Total Item</div>
      <div class="k-val">${opname.total_items}</div>
    </div>
    <div class="kpi">
      <div class="k-label">Item Dihitung</div>
      <div class="k-val">${opname.counted_items}</div>
    </div>
    <div class="kpi">
      <div class="k-label">Item Berselisih</div>
      <div class="k-val">${opname.discrepancy_items ?? 0}</div>
    </div>
    <div class="kpi">
      <div class="k-label">Total Nilai Selisih (HPP)</div>
      <div class="k-val ${totalVarClass}">${escapeHtml(formatRp(totalVarVal, true))}</div>
    </div>
  </div>

  <table>
    <thead>
      <tr>
        <th class="center">No</th>
        <th>Produk / SKU</th>
        <th class="right">Stok Sistem</th>
        <th class="right">Qty Fisik</th>
        <th class="right">Selisih</th>
        <th class="right">HPP Satuan</th>
        <th class="right">Nilai Selisih</th>
        <th>Alasan / Catatan</th>
      </tr>
    </thead>
    <tbody>
      ${rowsHtml}
    </tbody>
    <tfoot>
      <tr>
        <td colspan="4" class="right">TOTAL SELISIH</td>
        <td class="right num">${escapeHtml(formatSignedQty(opname.total_variance_qty ?? 0))}</td>
        <td></td>
        <td class="right num ${totalVarClass}">${escapeHtml(formatRp(totalVarVal, true))}</td>
        <td></td>
      </tr>
    </tfoot>
  </table>

  <div class="statement">
    Demikian Berita Acara Stock Opname ini dibuat dengan sebenar-benarnya berdasarkan hasil pemeriksaan fisik persediaan pada cabang
    <strong>${escapeHtml(branchName)}</strong>. Penyesuaian stok yang tercantum telah diverifikasi dan dicatat ke dalam buku besar persediaan sistem.
  </div>

  <div class="sign-grid">
    <div class="sign-box">
      <div class="sign-role">Dihitung Oleh,</div>
      <div class="sign-line">${escapeHtml(opname.submitter?.name || opname.creator?.name || '..............................')}</div>
      <div class="sign-sub">Petugas / Admin Inventori</div>
    </div>
    <div class="sign-box">
      <div class="sign-role">Disetujui Oleh,</div>
      <div class="sign-line">${escapeHtml(opname.approver?.name || '..............................')}</div>
      <div class="sign-sub">Pemilik Toko (Owner)</div>
    </div>
  </div>
</body>
</html>`;

  return openPrintPopup(html);
}

function csvCell(value: unknown): string {
  const s = String(value ?? '');
  if (/[",\r\n]/.test(s)) {
    return `"${s.replace(/"/g, '""')}"`;
  }
  return s;
}

/**
 * Ekspor rincian Stock Opname ke file CSV (UTF-8 BOM untuk kompatibilitas Excel).
 */
export function exportStockOpnameCsv(opname: StockOpnameDetail): void {
  const headers = [
    'No. Opname',
    'Status',
    'SKU',
    'Barcode',
    'Produk',
    'Varian',
    'Kategori',
    'Satuan',
    'Stok Sistem',
    'Qty Fisik',
    'Selisih',
    'HPP Satuan (Rp)',
    'Nilai Selisih (Rp)',
    'Alasan / Catatan',
  ];

  const rows = opname.items.map((item) => [
    opname.opname_number,
    opnameStatusLabel(opname.status),
    item.sku,
    item.barcode ?? '',
    item.product_name,
    item.variant_name ?? '',
    item.category_name,
    item.unit_short,
    item.system_qty ?? '',
    item.physical_qty ?? '',
    item.difference_qty ?? '',
    item.unit_cost ?? '',
    item.variance_value ?? '',
    item.notes ?? '',
  ]);

  const lines = [headers.map(csvCell).join(','), ...rows.map((r) => r.map(csvCell).join(','))];
  const blob = new Blob(['\uFEFF' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8;' });
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = `stock-opname-${opname.opname_number}.csv`;
  document.body.appendChild(a);
  a.click();
  document.body.removeChild(a);
  URL.revokeObjectURL(url);
}
