import { describe, expect, it } from 'vitest';
import {
  EscPosBuilder,
  buildKitchenTicketBytes,
  buildReceiptBytes,
} from '../services/hardware/EscPosBuilder';

function bytesToString(bytes: Uint8Array): string {
  return new TextDecoder('ascii').decode(bytes);
}

describe('EscPosBuilder', () => {
  it('menghasilkan byte inisialisasi ESC @ (0x1B 0x40) dan perintah cut', () => {
    const bytes = new EscPosBuilder('58mm').init().textLine('A2POS').cut().build();

    expect(bytes[0]).toBe(0x1b);
    expect(bytes[1]).toBe(0x40);
    // Akhiran cut: GS V B 0 -> 0x1D 0x56 0x42 0x00
    expect(Array.from(bytes.slice(-4))).toEqual([0x1d, 0x56, 0x42, 0x00]);
  });

  it('menghasilkan byte kick cash drawer RJ11 yang tepat (0x1B 0x70 0x00 0x19 0xFA)', () => {
    const bytes = new EscPosBuilder('58mm').openCashDrawer().build();
    expect(Array.from(bytes)).toEqual([0x1b, 0x70, 0x00, 0x19, 0xfa]);
  });

  it('memformat baris keyValueRow dan divider tepat 32 karakter (58mm) dan 48 karakter (80mm)', () => {
    const b58 = new EscPosBuilder('58mm');
    expect(b58.getColumns()).toBe(32);
    const out58 = bytesToString(b58.divider('-').keyValueRow('TOTAL', 'Rp 125.000').build());
    const lines58 = out58.trimEnd().split('\n');
    expect(lines58[0]).toHaveLength(32);
    expect(lines58[1]).toHaveLength(32);
    expect(lines58[1]?.endsWith('Rp 125.000')).toBe(true);

    const b80 = new EscPosBuilder('80mm');
    expect(b80.getColumns()).toBe(48);
    const out80 = bytesToString(b80.divider('=').keyValueRow('Subtotal', 'Rp 1.500.000').build());
    const lines80 = out80.trimEnd().split('\n');
    expect(lines80[0]).toHaveLength(48);
    expect(lines80[1]).toHaveLength(48);
    expect(lines80[1]?.endsWith('Rp 1.500.000')).toBe(true);
  });

  it('membangun byte struk lengkap dan tiket dapur (KOT) dengan modifier', () => {
    const receiptBytes = buildReceiptBytes(
      {
        invoice_number: 'INV-20261209-0001',
        subtotal: 60000,
        grand_total: 60000,
        change_amount: 40000,
        store: { name: 'Kopi Nusantara' },
        dining_table: { code: 'M-01', name: 'Meja 01' },
        order_type: 'dine_in',
        items: [
          {
            product_name: 'Iced Latte',
            quantity: 2,
            unit_name: 'cup',
            unit_price: 25000,
            modifiers: [{ name: 'Extra Shot', price: 5000 }],
            subtotal: 60000,
          },
        ],
        payments: [{ method_name: 'Tunai', amount: 100000 }],
      },
      '58mm',
      { openDrawer: true }
    );

    const receiptText = bytesToString(receiptBytes);
    expect(receiptBytes[0]).toBe(0x1b);
    expect(receiptBytes[1]).toBe(0x40);
    // Cash drawer command langsung setelah ESC @
    expect(Array.from(receiptBytes.slice(2, 7))).toEqual([0x1b, 0x70, 0x00, 0x19, 0xfa]);
    expect(receiptText).toContain('KOPI NUSANTARA');
    expect(receiptText).toContain('INV-20261209-0001');
    expect(receiptText).toContain('+ Extra Shot');
    expect(receiptText).toContain('Rp 60.000');

    const kotBytes = buildKitchenTicketBytes(
      {
        ticket_number: 'KOT-20261209-0001',
        order_type: 'dine_in',
        dining_table: { code: 'M-01', name: 'Meja 01' },
        items_snapshot: [
          {
            product_name: 'Nasi Goreng Spesial',
            quantity: 1,
            modifiers: [{ name: 'Telur Mata Sapi' }],
            notes: 'Pedas sedang',
          },
        ],
      },
      '80mm'
    );

    const kotText = bytesToString(kotBytes);
    expect(kotText).toContain('TIKET DAPUR');
    expect(kotText).toContain('KOT-20261209-0001');
    expect(kotText).toContain('1x Nasi Goreng Spesial');
    expect(kotText).toContain('+ Telur Mata Sapi');
    expect(kotText).toContain('* Pedas sedang');
    expect(kotText).not.toContain('Pelanggan');
  });

  it('mencetak nama pelanggan pada KOT dan struk baik dari customer_name walk-in maupun relasi transaksi', () => {
    const walkInKot = bytesToString(
      buildKitchenTicketBytes(
        {
          ticket_number: 'KOT-20261217-0001',
          order_type: 'takeaway',
          customer_name: 'Kak Rina',
          items_snapshot: [{ product_name: 'Kopi Aren', quantity: 1 }],
        },
        '80mm'
      )
    );
    expect(walkInKot).toContain('Pelanggan');
    expect(walkInKot).toContain('Kak Rina');

    const fallbackKot = bytesToString(
      buildKitchenTicketBytes(
        {
          ticket_number: 'KOT-20261217-0002',
          order_type: 'dine_in',
          customer_name: null,
          transaction: { invoice_number: 'INV-002', customer: { name: 'Andi Pratama' } },
          items_snapshot: [{ product_name: 'Matcha Latte', quantity: 1 }],
        },
        '80mm'
      )
    );
    expect(fallbackKot).toContain('Pelanggan');
    expect(fallbackKot).toContain('Andi Pratama');

    const walkInReceipt = bytesToString(
      buildReceiptBytes(
        {
          invoice_number: 'INV-003',
          subtotal: 20000,
          grand_total: 20000,
          customer_name: 'Kak Rina',
          items: [{ product_name: 'Kopi Aren', quantity: 1, unit_price: 20000, subtotal: 20000 }],
        },
        '58mm'
      )
    );
    expect(walkInReceipt).toContain('Pelanggan');
    expect(walkInReceipt).toContain('Kak Rina');
  });
});
