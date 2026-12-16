import {
  EscPosBuilder,
  buildKitchenTicketBytes,
  buildReceiptBytes,
  type KitchenTicketPrintableData,
  type PaperWidth,
  type ReceiptPrintableData,
} from './EscPosBuilder';

export type PrinterConnectionType = 'browser_print' | 'webusb' | 'webserial' | 'print_bridge';

export interface HardwareConfig {
  connectionType: PrinterConnectionType;
  paperSize: PaperWidth;
  autoPrintReceipt: boolean;
  autoOpenDrawerOnCash: boolean;
  bridgeUrl: string;
  usbVendorId: number | null;
  usbProductId: number | null;
  baudRate: number;
}

export interface BrowserCapabilities {
  webUsb: boolean;
  webSerial: boolean;
  barcodeDetector: boolean;
  secureContext: boolean;
}

export interface HardwareActionResult {
  ok: boolean;
  mode: PrinterConnectionType;
  message: string;
  usedBrowserFallback?: boolean;
}

const STORAGE_KEY = 'a2pos_hardware_config';

const DEFAULT_CONFIG: HardwareConfig = {
  connectionType: 'browser_print',
  paperSize: '58mm',
  autoPrintReceipt: false,
  autoOpenDrawerOnCash: false,
  bridgeUrl: import.meta.env.VITE_PRINT_BRIDGE_WS_URL || 'ws://127.0.0.1:8181',
  usbVendorId: null,
  usbProductId: null,
  baudRate: 9600,
};

// Active runtime device handles (session-scoped)
let activeUsbDevice: any = null;
let activeUsbEndpointOut: number | null = null;
let activeSerialPort: any = null;

export function loadHardwareConfig(): HardwareConfig {
  try {
    const raw = localStorage.getItem(STORAGE_KEY);
    if (!raw) return { ...DEFAULT_CONFIG };
    const parsed = JSON.parse(raw) as Partial<HardwareConfig>;
    return {
      ...DEFAULT_CONFIG,
      ...parsed,
      paperSize: parsed.paperSize === '80mm' ? '80mm' : '58mm',
      baudRate: Number(parsed.baudRate) > 0 ? Number(parsed.baudRate) : 9600,
      bridgeUrl: parsed.bridgeUrl || DEFAULT_CONFIG.bridgeUrl,
    };
  } catch {
    return { ...DEFAULT_CONFIG };
  }
}

export function saveHardwareConfig(partial: Partial<HardwareConfig>): HardwareConfig {
  const next: HardwareConfig = {
    ...loadHardwareConfig(),
    ...partial,
  };
  localStorage.setItem(STORAGE_KEY, JSON.stringify(next));
  return next;
}

export function detectCapabilities(): BrowserCapabilities {
  const nav = typeof navigator !== 'undefined' ? (navigator as any) : null;
  const win = typeof window !== 'undefined' ? (window as any) : null;

  return {
    webUsb: Boolean(nav && 'usb' in nav),
    webSerial: Boolean(nav && 'serial' in nav),
    barcodeDetector: Boolean(win && 'BarcodeDetector' in win),
    secureContext: Boolean(win && win.isSecureContext),
  };
}

export function getActiveDeviceLabel(): string {
  const cfg = loadHardwareConfig();
  if (cfg.connectionType === 'webusb') {
    if (activeUsbDevice) {
      return activeUsbDevice.productName || `USB Printer (${activeUsbDevice.vendorId}:${activeUsbDevice.productId})`;
    }
    return cfg.usbVendorId ? `USB (${cfg.usbVendorId}:${cfg.usbProductId}) — Belum tersambung sesi ini` : 'Belum dihubungkan';
  }
  if (cfg.connectionType === 'webserial') {
    return activeSerialPort ? `Serial Port (${cfg.baudRate} bps) — Tersambung` : 'Belum dihubungkan';
  }
  if (cfg.connectionType === 'print_bridge') {
    return `Print Bridge (${cfg.bridgeUrl})`;
  }
  return 'Browser Print Universal (58mm/80mm CSS)';
}

function uint8ToBase64(bytes: Uint8Array): string {
  let binary = '';
  for (let i = 0; i < bytes.length; i++) {
    binary += String.fromCharCode(bytes[i]!);
  }
  return btoa(binary);
}

async function claimUsbOutEndpoint(device: any): Promise<number> {
  if (!device.opened) {
    await device.open();
  }
  if (device.configuration === null && device.configurations?.length > 0) {
    await device.selectConfiguration(device.configurations[0].configurationValue);
  }

  const interfaces = device.configuration?.interfaces ?? [];
  for (const iface of interfaces) {
    for (const alt of iface.alternates ?? []) {
      const outEp = (alt.endpoints ?? []).find((ep: any) => ep.direction === 'out');
      if (outEp) {
        await device.claimInterface(iface.interfaceNumber);
        return outEp.endpointNumber;
      }
    }
  }
  throw new Error('Tidak ditemukan endpoint OUT pada perangkat USB thermal printer.');
}

async function sendViaPrintBridge(bytes: Uint8Array, bridgeUrl: string): Promise<void> {
  return new Promise((resolve, reject) => {
    let settled = false;
    let ws: WebSocket;
    try {
      ws = new WebSocket(bridgeUrl);
    } catch {
      reject(new Error(`URL Local Print Bridge tidak valid: ${bridgeUrl}`));
      return;
    }

    const timer = window.setTimeout(() => {
      if (!settled) {
        settled = true;
        try {
          ws.close();
        } catch {
          // ignore
        }
        reject(new Error(`Koneksi ke Local Print Bridge (${bridgeUrl}) timeout setelah 5 detik. Pastikan aplikasi bridge sudah berjalan.`));
      }
    }, 5000);

    ws.onopen = () => {
      ws.send(
        JSON.stringify({
          type: 'escpos',
          payload_base64: uint8ToBase64(bytes),
        })
      );
      window.setTimeout(() => {
        if (!settled) {
          settled = true;
          window.clearTimeout(timer);
          ws.close();
          resolve();
        }
      }, 250);
    };

    ws.onmessage = (event) => {
      if (settled) return;
      settled = true;
      window.clearTimeout(timer);
      try {
        const res = JSON.parse(String(event.data));
        if (res.ok === false) {
          ws.close();
          reject(new Error(res.message || 'Print Bridge gagal mencetak.'));
          return;
        }
      } catch {
        // plain ack text
      }
      ws.close();
      resolve();
    };

    ws.onerror = () => {
      if (!settled) {
        settled = true;
        window.clearTimeout(timer);
        reject(new Error(`Tidak dapat terhubung ke Local Print Bridge di ${bridgeUrl}. Pastikan service print bridge aktif.`));
      }
    };
  });
}

export async function connectPrinter(): Promise<HardwareActionResult> {
  const cfg = loadHardwareConfig();
  const caps = detectCapabilities();

  if (cfg.connectionType === 'browser_print') {
    return {
      ok: true,
      mode: 'browser_print',
      message: 'Mode Browser Print siap digunakan di semua OS & perangkat tanpa driver tambahan.',
    };
  }

  if (cfg.connectionType === 'webusb') {
    if (!caps.webUsb) {
      return {
        ok: false,
        mode: 'webusb',
        message: 'Browser ini tidak mendukung WebUSB. Gunakan Chrome/Edge desktop atau ganti ke Print Bridge / Browser Print.',
      };
    }
    try {
      const device = await (navigator as any).usb.requestDevice({ filters: [] });
      const ep = await claimUsbOutEndpoint(device);
      activeUsbDevice = device;
      activeUsbEndpointOut = ep;
      saveHardwareConfig({
        usbVendorId: device.vendorId ?? null,
        usbProductId: device.productId ?? null,
      });
      return {
        ok: true,
        mode: 'webusb',
        message: `Printer USB "${device.productName || 'Thermal Printer'}" berhasil dihubungkan (Endpoint OUT #${ep}).`,
      };
    } catch (err: any) {
      return {
        ok: false,
        mode: 'webusb',
        message: err?.message || 'Gagal menghubungkan printer WebUSB.',
      };
    }
  }

  if (cfg.connectionType === 'webserial') {
    if (!caps.webSerial) {
      return {
        ok: false,
        mode: 'webserial',
        message: 'Browser ini tidak mendukung Web Serial API. Gunakan Chrome/Edge desktop atau ganti ke Browser Print.',
      };
    }
    try {
      const port = await (navigator as any).serial.requestPort();
      if (!port.readable && !port.writable) {
        await port.open({ baudRate: cfg.baudRate });
      }
      activeSerialPort = port;
      return {
        ok: true,
        mode: 'webserial',
        message: `Port Serial berhasil dihubungkan (${cfg.baudRate} bps).`,
      };
    } catch (err: any) {
      return {
        ok: false,
        mode: 'webserial',
        message: err?.message || 'Gagal menghubungkan port Web Serial.',
      };
    }
  }

  // print_bridge connectivity test (send ESC @ init bytes)
  try {
    const initBytes = new EscPosBuilder(cfg.paperSize).init().build();
    await sendViaPrintBridge(initBytes, cfg.bridgeUrl);
    return {
      ok: true,
      mode: 'print_bridge',
      message: `Local Print Bridge (${cfg.bridgeUrl}) merespons normal.`,
    };
  } catch (err: any) {
    return {
      ok: false,
      mode: 'print_bridge',
      message: err?.message || 'Gagal terhubung ke Local Print Bridge.',
    };
  }
}

export async function sendRawEscPos(bytes: Uint8Array): Promise<HardwareActionResult> {
  const cfg = loadHardwareConfig();

  if (cfg.connectionType === 'browser_print') {
    return {
      ok: false,
      mode: 'browser_print',
      usedBrowserFallback: true,
      message: 'Mode saat ini adalah Browser Print (tidak mengirim byte ESC/POS langsung).',
    };
  }

  if (cfg.connectionType === 'webusb') {
    if (!activeUsbDevice || activeUsbEndpointOut === null) {
      const conn = await connectPrinter();
      if (!conn.ok) return conn;
    }
    try {
      if (!activeUsbDevice.opened) {
        activeUsbEndpointOut = await claimUsbOutEndpoint(activeUsbDevice);
      }
      await activeUsbDevice.transferOut(activeUsbEndpointOut, bytes);
      return { ok: true, mode: 'webusb', message: 'Perintah ESC/POS terkirim via WebUSB.' };
    } catch (err: any) {
      return { ok: false, mode: 'webusb', message: err?.message || 'Gagal mengirim data ke printer WebUSB.' };
    }
  }

  if (cfg.connectionType === 'webserial') {
    if (!activeSerialPort) {
      const conn = await connectPrinter();
      if (!conn.ok) return conn;
    }
    try {
      if (!activeSerialPort.writable) {
        await activeSerialPort.open({ baudRate: cfg.baudRate });
      }
      const writer = activeSerialPort.writable.getWriter();
      try {
        await writer.write(bytes);
      } finally {
        writer.releaseLock();
      }
      return { ok: true, mode: 'webserial', message: 'Perintah ESC/POS terkirim via Web Serial.' };
    } catch (err: any) {
      return { ok: false, mode: 'webserial', message: err?.message || 'Gagal mengirim data ke port Web Serial.' };
    }
  }

  try {
    await sendViaPrintBridge(bytes, cfg.bridgeUrl);
    return { ok: true, mode: 'print_bridge', message: 'Perintah ESC/POS terkirim via Local Print Bridge.' };
  } catch (err: any) {
    return { ok: false, mode: 'print_bridge', message: err?.message || 'Gagal mencetak melalui Local Print Bridge.' };
  }
}

export async function printReceipt(
  receiptData: ReceiptPrintableData,
  paperOverride?: PaperWidth,
  options: { openDrawer?: boolean } = {}
): Promise<HardwareActionResult> {
  const cfg = loadHardwareConfig();
  const paper = paperOverride ?? cfg.paperSize;

  if (cfg.connectionType === 'browser_print') {
    return {
      ok: true,
      mode: 'browser_print',
      usedBrowserFallback: true,
      message: 'Mencetak struk melalui dialog Browser Print thermal.',
    };
  }

  const bytes = buildReceiptBytes(receiptData, paper, options);
  return sendRawEscPos(bytes);
}

function escapeHtml(value: string): string {
  return value
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');
}

export async function printKitchenTicket(
  ticketData: KitchenTicketPrintableData,
  paperOverride?: PaperWidth
): Promise<HardwareActionResult> {
  const cfg = loadHardwareConfig();
  const paper = paperOverride ?? cfg.paperSize;

  if (cfg.connectionType === 'browser_print') {
    const popup = window.open('', '_blank', 'width=360,height=600');
    if (!popup) {
      return {
        ok: false,
        mode: 'browser_print',
        message: 'Popup cetak diblokir browser. Izinkan popup untuk mencetak Tiket Dapur.',
      };
    }
    const displayCustomerName = (
      ticketData.customer_name ||
      ticketData.transaction?.customer_name ||
      ticketData.transaction?.customer?.name ||
      ''
    ).trim();
    const itemsHtml = ticketData.items_snapshot
      .map((item) => {
        const mods = (item.modifiers ?? [])
          .map((m) => `<div style="padding-left:10px;font-size:11px;">+ ${escapeHtml(m.name)}</div>`)
          .join('');
        const note = item.notes
          ? `<div style="padding-left:10px;font-style:italic;font-size:11px;">* ${escapeHtml(item.notes)}</div>`
          : '';
        return `<div style="margin-bottom:6px;">
          <div style="font-weight:bold;">${item.quantity}x ${escapeHtml(item.product_name)}${item.variant_name ? ` (${escapeHtml(item.variant_name)})` : ''}</div>
          ${mods}${note}
        </div>`;
      })
      .join('');

    popup.document.write(`<!DOCTYPE html><html><head><title>KOT ${escapeHtml(ticketData.ticket_number)}</title>
      <style>
        @page { size: ${paper} auto; margin: 0; }
        body { font-family: monospace; font-size: 12px; width: ${paper}; margin: 0; padding: 8px; }
        .center { text-align: center; }
        .sep { border-top: 1px dashed #000; margin: 6px 0; }
      </style></head><body>
      <div class="center"><strong>TIKET DAPUR (KOT)</strong><br/>${ticketData.order_type === 'takeaway' ? 'TAKEAWAY' : 'DINE-IN'}</div>
      <div class="sep"></div>
      <div><strong>No:</strong> ${escapeHtml(ticketData.ticket_number)}</div>
      ${ticketData.dining_table?.name ? `<div><strong>Meja:</strong> ${escapeHtml(`${ticketData.dining_table.code || ''} ${ticketData.dining_table.name}`.trim())}</div>` : ''}
      ${displayCustomerName ? `<div><strong>Pelanggan:</strong> ${escapeHtml(displayCustomerName)}</div>` : ''}
      ${ticketData.transaction?.invoice_number ? `<div><strong>Invoice:</strong> ${escapeHtml(ticketData.transaction.invoice_number)}</div>` : ''}
      <div class="sep"></div>
      ${itemsHtml}
      ${ticketData.notes ? `<div class="sep"></div><div><strong>Catatan:</strong> ${escapeHtml(ticketData.notes)}</div>` : ''}
      <script>window.onload=function(){window.print();setTimeout(function(){window.close();},400);};</script>
    </body></html>`);
    popup.document.close();

    return {
      ok: true,
      mode: 'browser_print',
      usedBrowserFallback: true,
      message: `Tiket dapur ${ticketData.ticket_number} dikirim ke Browser Print.`,
    };
  }

  const bytes = buildKitchenTicketBytes(ticketData, paper);
  return sendRawEscPos(bytes);
}

export async function kickCashDrawer(): Promise<HardwareActionResult> {
  const cfg = loadHardwareConfig();
  if (cfg.connectionType === 'browser_print') {
    return {
      ok: false,
      mode: 'browser_print',
      message:
        'Mode Browser Print tidak dapat mengirim pulsa listrik RJ11 ke laci kas secara langsung. Hubungkan printer via WebUSB, Web Serial, atau Local Print Bridge.',
    };
  }
  const bytes = new EscPosBuilder(cfg.paperSize).openCashDrawer().build();
  const res = await sendRawEscPos(bytes);
  return {
    ...res,
    message: res.ok ? 'Sinyal buka laci kas (RJ11) berhasil dikirim.' : res.message,
  };
}
