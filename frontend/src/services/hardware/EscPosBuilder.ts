export type PaperWidth = '58mm' | '80mm';
export type EscPosAlign = 'left' | 'center' | 'right';

export interface ReceiptPrintableData {
  invoice_number: string;
  status?: string;
  order_type?: string;
  dining_table?: { code?: string; name?: string } | null;
  completed_at?: string | null;
  created_at?: string | null;
  subtotal: string | number;
  discount_amount?: string | number;
  tax_label?: string | null;
  tax_rate?: string | number;
  tax_inclusive?: boolean;
  tax_amount?: string | number;
  grand_total: string | number;
  paid_amount?: string | number;
  change_amount?: string | number;
  notes?: string | null;
  store?: { name?: string; address?: string | null; phone?: string | null; currency?: string } | null;
  branch?: { name?: string; address?: string | null; phone?: string | null } | null;
  cashier?: { name?: string } | null;
  customer_name?: string | null;
  customer?: { name?: string } | null;
  receipt_settings?: {
    paper_size?: PaperWidth;
    header_text?: string;
    footer_text?: string;
    show_cashier?: boolean;
  };
  items: Array<{
    product_name: string;
    variant_name?: string | null;
    quantity: string | number;
    unit_name?: string | null;
    unit_price: string | number;
    modifiers?: Array<{ name: string; price: number }> | null;
    discount_amount?: string | number;
    subtotal: string | number;
    notes?: string | null;
  }>;
  payments?: Array<{
    method_name: string;
    amount: string | number;
    reference_number?: string | null;
  }>;
}

export interface KitchenTicketPrintableData {
  ticket_number: string;
  customer_name?: string | null;
  order_type: 'dine_in' | 'takeaway';
  status?: string;
  created_at?: string | null;
  dining_table?: { code?: string; name?: string; area?: string | null } | null;
  transaction?: { invoice_number?: string; customer_name?: string | null; customer?: { name?: string } | null } | null;
  notes?: string | null;
  items_snapshot: Array<{
    product_name: string;
    variant_name?: string | null;
    quantity: string | number;
    unit_name?: string | null;
    modifiers?: Array<{ name: string; group_name?: string; price?: number }> | null;
    notes?: string | null;
  }>;
}

function sanitizeAscii(input: string): string {
  return input
    .replace(/[—–]/g, '-')
    .replace(/[•·]/g, '*')
    .replace(/[“”]/g, '"')
    .replace(/[‘’]/g, "'")
    .replace(/[^\x20-\x7E]/g, ' ');
}

function formatMoney(val: string | number | undefined | null): string {
  const num = Math.round(Number(val) || 0);
  return 'Rp ' + num.toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.');
}

function formatQty(val: string | number): string {
  const num = Number(val) || 0;
  return Number.isInteger(num) ? String(num) : num.toFixed(2).replace(/\.?0+$/, '');
}

export class EscPosBuilder {
  private readonly buffer: number[] = [];
  private readonly columns: number;

  constructor(paperWidth: PaperWidth = '58mm') {
    this.columns = paperWidth === '80mm' ? 48 : 32;
  }

  getColumns(): number {
    return this.columns;
  }

  init(): this {
    this.buffer.push(0x1b, 0x40);
    return this;
  }

  align(mode: EscPosAlign): this {
    const code = mode === 'center' ? 1 : mode === 'right' ? 2 : 0;
    this.buffer.push(0x1b, 0x61, code);
    return this;
  }

  bold(enabled: boolean): this {
    this.buffer.push(0x1b, 0x45, enabled ? 1 : 0);
    return this;
  }

  doubleSize(enabled: boolean): this {
    this.buffer.push(0x1d, 0x21, enabled ? 0x11 : 0x00);
    return this;
  }

  private pushAscii(text: string): void {
    const clean = sanitizeAscii(text);
    for (let i = 0; i < clean.length; i++) {
      this.buffer.push(clean.charCodeAt(i) & 0x7f);
    }
  }

  textLine(str: string): this {
    const clean = sanitizeAscii(str);
    if (clean.length <= this.columns) {
      this.pushAscii(clean);
      this.buffer.push(0x0a);
      return this;
    }

    // Wrap text cleanly at column boundaries
    let cursor = 0;
    while (cursor < clean.length) {
      const slice = clean.slice(cursor, cursor + this.columns);
      this.pushAscii(slice);
      this.buffer.push(0x0a);
      cursor += this.columns;
    }
    return this;
  }

  keyValueRow(left: string, right: string): this {
    const cleanLeft = sanitizeAscii(left);
    const cleanRight = sanitizeAscii(right);
    const maxLeft = Math.max(1, this.columns - cleanRight.length - 1);
    const trimmedLeft = cleanLeft.length > maxLeft ? cleanLeft.slice(0, maxLeft) : cleanLeft;
    const spaces = Math.max(1, this.columns - trimmedLeft.length - cleanRight.length);
    const row = trimmedLeft + ' '.repeat(spaces) + cleanRight;
    this.pushAscii(row.slice(0, this.columns));
    this.buffer.push(0x0a);
    return this;
  }

  divider(char = '-'): this {
    const single = sanitizeAscii(char).charAt(0) || '-';
    this.pushAscii(single.repeat(this.columns));
    this.buffer.push(0x0a);
    return this;
  }

  feed(lines = 1): this {
    const count = Math.max(1, Math.min(20, Math.floor(lines)));
    for (let i = 0; i < count; i++) {
      this.buffer.push(0x0a);
    }
    return this;
  }

  cut(): this {
    this.buffer.push(0x1d, 0x56, 0x42, 0x00);
    return this;
  }

  openCashDrawer(): this {
    // ESC p m t1 t2 (Pin 2 RJ11)
    this.buffer.push(0x1b, 0x70, 0x00, 0x19, 0xfa);
    return this;
  }

  build(): Uint8Array {
    return new Uint8Array(this.buffer);
  }
}

export function buildReceiptBytes(
  receipt: ReceiptPrintableData,
  paperWidth: PaperWidth = '58mm',
  options: { openDrawer?: boolean } = {}
): Uint8Array {
  const b = new EscPosBuilder(paperWidth);
  b.init();

  if (options.openDrawer) {
    b.openCashDrawer();
  }

  const headerText = receipt.receipt_settings?.header_text || receipt.store?.name || 'A2POS';
  const address = receipt.branch?.address || receipt.store?.address;
  const phone = receipt.branch?.phone || receipt.store?.phone;

  b.align('center').bold(true).textLine(headerText.toUpperCase()).bold(false);
  if (receipt.branch?.name) b.textLine(receipt.branch.name);
  if (address) b.textLine(address);
  if (phone) b.textLine(`Telp: ${phone}`);

  if (receipt.status === 'voided') {
    b.bold(true).textLine('*** VOID / DIBATALKAN ***').bold(false);
  } else if (receipt.invoice_number.startsWith('OFF-')) {
    b.bold(true).textLine('REF OFFLINE (MENUNGGU SYNC)').bold(false);
  }

  b.align('left').divider('-');

  const timestamp = receipt.completed_at || receipt.created_at;
  const formattedTime = timestamp
    ? new Date(timestamp).toLocaleString('id-ID', {
        day: '2-digit',
        month: '2-digit',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
      })
    : '-';

  b.keyValueRow('No', receipt.invoice_number);
  b.keyValueRow('Tgl', formattedTime);
  if ((receipt.receipt_settings?.show_cashier ?? true) && receipt.cashier?.name) {
    b.keyValueRow('Kasir', receipt.cashier.name);
  }
  const receiptCustomerName = (receipt.customer_name || receipt.customer?.name || '').trim();
  if (receiptCustomerName) {
    b.keyValueRow('Pelanggan', receiptCustomerName);
  }
  if (receipt.dining_table?.name) {
    b.keyValueRow('Meja', `${receipt.dining_table.name} (${receipt.order_type === 'takeaway' ? 'Takeaway' : 'Dine-in'})`);
  }

  b.divider('-');

  for (const item of receipt.items) {
    const title = item.variant_name ? `${item.product_name} (${item.variant_name})` : item.product_name;
    b.bold(true).textLine(title).bold(false);
    const qtyLabel = `${formatQty(item.quantity)} ${item.unit_name || 'pcs'} x ${formatMoney(item.unit_price)}`;
    b.keyValueRow(qtyLabel, formatMoney(item.subtotal));

    if (item.modifiers && item.modifiers.length > 0) {
      for (const mod of item.modifiers) {
        b.keyValueRow(`  + ${mod.name}`, mod.price > 0 ? `+${formatMoney(mod.price)}` : 'Gratis');
      }
    }
    if (Number(item.discount_amount) > 0) {
      b.keyValueRow('  Diskon item', `-${formatMoney(item.discount_amount)}`);
    }
    if (item.notes) {
      b.textLine(`  * ${item.notes}`);
    }
  }

  b.divider('-');
  b.keyValueRow('Subtotal', formatMoney(receipt.subtotal));
  if (Number(receipt.discount_amount) > 0) {
    b.keyValueRow('Diskon', `-${formatMoney(receipt.discount_amount)}`);
  }
  if (Number(receipt.tax_amount) > 0) {
    const taxTitle = `${receipt.tax_label || 'Pajak'} (${Number(receipt.tax_rate) || 0}%${receipt.tax_inclusive ? ' incl' : ''})`;
    b.keyValueRow(taxTitle, formatMoney(receipt.tax_amount));
  }
  b.divider('=');
  b.bold(true).keyValueRow('TOTAL', formatMoney(receipt.grand_total)).bold(false);

  if (receipt.payments && receipt.payments.length > 0) {
    b.divider('-');
    for (const p of receipt.payments) {
      b.keyValueRow(p.method_name, formatMoney(p.amount));
      if (p.reference_number) {
        b.textLine(`  Ref: ${p.reference_number}`);
      }
    }
    b.bold(true).keyValueRow('Kembalian', formatMoney(receipt.change_amount)).bold(false);
  }

  if (receipt.notes) {
    b.divider('-');
    b.textLine(`Catatan: ${receipt.notes}`);
  }

  b.divider('-');
  b.align('center').textLine(receipt.receipt_settings?.footer_text || 'Terima kasih atas kunjungan Anda!');
  b.textLine('Powered by A2POS');
  b.feed(3).cut();

  return b.build();
}

export function buildKitchenTicketBytes(
  ticket: KitchenTicketPrintableData,
  paperWidth: PaperWidth = '58mm'
): Uint8Array {
  const b = new EscPosBuilder(paperWidth);
  b.init();

  b.align('center').bold(true).doubleSize(true).textLine('TIKET DAPUR').doubleSize(false);
  b.textLine(ticket.order_type === 'takeaway' ? '*** TAKEAWAY ***' : '*** DINE-IN ***').bold(false);
  b.align('left').divider('=');

  b.bold(true).keyValueRow('KOT', ticket.ticket_number).bold(false);
  if (ticket.dining_table?.name) {
    b.bold(true).keyValueRow('Meja', `${ticket.dining_table.code || ''} ${ticket.dining_table.name}`.trim()).bold(false);
  }
  const ticketCustomerName = (
    ticket.customer_name ||
    ticket.transaction?.customer_name ||
    ticket.transaction?.customer?.name ||
    ''
  ).trim();
  if (ticketCustomerName) {
    b.bold(true).keyValueRow('Pelanggan', ticketCustomerName).bold(false);
  }
  if (ticket.transaction?.invoice_number) {
    b.keyValueRow('Invoice', ticket.transaction.invoice_number);
  }
  if (ticket.created_at) {
    b.keyValueRow(
      'Jam',
      new Date(ticket.created_at).toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' })
    );
  }

  b.divider('-');

  for (const item of ticket.items_snapshot) {
    const label = `${formatQty(item.quantity)}x ${item.product_name}${item.variant_name ? ` (${item.variant_name})` : ''}`;
    b.bold(true).textLine(label).bold(false);
    if (item.modifiers && item.modifiers.length > 0) {
      for (const m of item.modifiers) {
        b.textLine(`   + ${m.name}`);
      }
    }
    if (item.notes) {
      b.textLine(`   * ${item.notes}`);
    }
  }

  if (ticket.notes) {
    b.divider('-');
    b.bold(true).textLine(`CATATAN: ${ticket.notes}`).bold(false);
  }

  b.divider('=').feed(3).cut();
  return b.build();
}
