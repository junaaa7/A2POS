import QRCode from 'qrcode';

export interface TableQrCardData {
  storeName: string;
  branchName?: string | null;
  tableCode: string;
  tableName: string;
  tableArea?: string | null;
  menuUrl: string;
}

export async function generateQrDataUrl(url: string, width = 360): Promise<string> {
  return QRCode.toDataURL(url, {
    width,
    margin: 2,
    errorCorrectionLevel: 'M',
    color: {
      dark: '#0f172a',
      light: '#ffffff',
    },
  });
}

function drawRoundedRect(
  ctx: CanvasRenderingContext2D,
  x: number,
  y: number,
  w: number,
  h: number,
  r: number
) {
  const radius = Math.min(r, w / 2, h / 2);
  ctx.beginPath();
  ctx.moveTo(x + radius, y);
  ctx.arcTo(x + w, y, x + w, y + h, radius);
  ctx.arcTo(x + w, y + h, x, y + h, radius);
  ctx.arcTo(x, y + h, x, y, radius);
  ctx.arcTo(x, y, x + w, y, radius);
  ctx.closePath();
}

function loadImage(src: string): Promise<HTMLImageElement> {
  return new Promise((resolve, reject) => {
    const img = new Image();
    img.onload = () => resolve(img);
    img.onerror = (err) => reject(err);
    img.src = src;
  });
}

/**
 * Merender kartu Table Tent QR Code beresolusi tinggi (800x1060px) siap unduh/cetak PNG.
 */
export async function renderTableQrCardPng(card: TableQrCardData): Promise<string> {
  const width = 800;
  const height = 1060;
  const canvas = document.createElement('canvas');
  canvas.width = width;
  canvas.height = height;

  const ctx = canvas.getContext('2d');
  if (!ctx) {
    throw new Error('Browser tidak mendukung rendering canvas untuk unduh PNG.');
  }

  // Latar belakang putih bersih + bingkai luar halus
  ctx.fillStyle = '#ffffff';
  ctx.fillRect(0, 0, width, height);

  // Header aksen indigo
  ctx.fillStyle = '#4f46e5';
  drawRoundedRect(ctx, 36, 36, width - 72, 178, 28);
  ctx.fill();

  ctx.textAlign = 'center';
  ctx.fillStyle = '#e0e7ff';
  ctx.font = '600 22px "Plus Jakarta Sans", Inter, system-ui, sans-serif';
  ctx.fillText('MENU DIGITAL & PESAN MEJA', width / 2, 88);

  ctx.fillStyle = '#ffffff';
  ctx.font = '700 38px "Plus Jakarta Sans", Inter, system-ui, sans-serif';
  const storeTitle = card.storeName.length > 26 ? `${card.storeName.slice(0, 25)}…` : card.storeName;
  ctx.fillText(storeTitle, width / 2, 140);

  if (card.branchName) {
    ctx.fillStyle = '#c7d2fe';
    ctx.font = '500 22px "Plus Jakarta Sans", Inter, system-ui, sans-serif';
    ctx.fillText(card.branchName, width / 2, 180);
  }

  // Info Meja
  ctx.fillStyle = '#0f172a';
  ctx.font = '700 42px "Plus Jakarta Sans", Inter, system-ui, sans-serif';
  const tableTitle = `${card.tableCode} • ${card.tableName}`;
  ctx.fillText(tableTitle.length > 28 ? `${tableTitle.slice(0, 27)}…` : tableTitle, width / 2, 286);

  if (card.tableArea) {
    const areaText = `Area: ${card.tableArea}`;
    ctx.font = '600 22px "Plus Jakarta Sans", Inter, system-ui, sans-serif';
    const textW = ctx.measureText(areaText).width;
    const pillW = Math.min(width - 140, textW + 48);
    ctx.fillStyle = '#eef2ff';
    drawRoundedRect(ctx, (width - pillW) / 2, 306, pillW, 42, 21);
    ctx.fill();
    ctx.fillStyle = '#4338ca';
    ctx.fillText(areaText, width / 2, 334);
  }

  // Bingkai QR Code
  const qrBoxSize = 470;
  const qrBoxX = (width - qrBoxSize) / 2;
  const qrBoxY = 382;
  ctx.fillStyle = '#f8fafc';
  drawRoundedRect(ctx, qrBoxX, qrBoxY, qrBoxSize, qrBoxSize, 32);
  ctx.fill();
  ctx.lineWidth = 3;
  ctx.strokeStyle = '#e2e8f0';
  ctx.stroke();

  const qrDataUrl = await generateQrDataUrl(card.menuUrl, 440);
  const qrImg = await loadImage(qrDataUrl);
  const qrSize = 420;
  ctx.drawImage(qrImg, (width - qrSize) / 2, qrBoxY + (qrBoxSize - qrSize) / 2, qrSize, qrSize);

  // Teks ajakan utama
  ctx.fillStyle = '#0f172a';
  ctx.font = '700 30px "Plus Jakarta Sans", Inter, system-ui, sans-serif';
  ctx.fillText('Scan untuk Lihat Menu & Pesan', width / 2, 916);

  ctx.fillStyle = '#64748b';
  ctx.font = '500 21px "Plus Jakarta Sans", Inter, system-ui, sans-serif';
  ctx.fillText('Arahkan kamera HP ke QR Code — Bayar di Kasir', width / 2, 956);

  // Garis pemisah & footer URL ringkas
  ctx.strokeStyle = '#e2e8f0';
  ctx.lineWidth = 2;
  ctx.beginPath();
  ctx.moveTo(80, 990);
  ctx.lineTo(width - 80, 990);
  ctx.stroke();

  ctx.fillStyle = '#94a3b8';
  ctx.font = '500 17px ui-monospace, SFMono-Regular, Menlo, monospace';
  const shortUrl = card.menuUrl.length > 56 ? `${card.menuUrl.slice(0, 53)}...` : card.menuUrl;
  ctx.fillText(shortUrl, width / 2, 1026);

  return canvas.toDataURL('image/png');
}

function escapeHtml(value: string): string {
  return value
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');
}

/**
 * Mencetak 1 kartu QR meja atau seluruh kartu QR meja (layout grid siap potong)
 * melalui dokumen print HTML bersih agar tidak bentrok dengan CSS thermal 58mm/80mm.
 */
export async function printTableQrCards(cards: TableQrCardData[], documentTitle = 'QR Code Meja'): Promise<void> {
  if (cards.length === 0) return;

  const renderedCards = await Promise.all(
    cards.map(async (card) => ({
      ...card,
      qrDataUrl: await generateQrDataUrl(card.menuUrl, 360),
    }))
  );

  const isSingle = renderedCards.length === 1;
  const cardsHtml = renderedCards
    .map(
      (c) => `
      <div class="qr-card ${isSingle ? 'qr-card--single' : ''}">
        <div class="qr-header">
          <div class="qr-eyebrow">MENU DIGITAL &amp; PESAN MEJA</div>
          <div class="qr-store">${escapeHtml(c.storeName)}</div>
          ${c.branchName ? `<div class="qr-branch">${escapeHtml(c.branchName)}</div>` : ''}
        </div>
        <div class="qr-body">
          <div class="qr-table">${escapeHtml(c.tableCode)} &bull; ${escapeHtml(c.tableName)}</div>
          ${c.tableArea ? `<div class="qr-area">Area: ${escapeHtml(c.tableArea)}</div>` : ''}
          <div class="qr-frame">
            <img src="${c.qrDataUrl}" alt="QR ${escapeHtml(c.tableCode)}" />
          </div>
          <div class="qr-cta">Scan untuk Lihat Menu &amp; Pesan</div>
          <div class="qr-sub">Arahkan kamera HP ke QR Code &bull; Bayar di Kasir</div>
        </div>
      </div>`
    )
    .join('');

  const html = `<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="utf-8" />
  <title>${escapeHtml(documentTitle)}</title>
  <style>
    @page { size: A4 portrait; margin: 12mm; }
    * { box-sizing: border-box; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    body {
      margin: 0;
      font-family: "Plus Jakarta Sans", Inter, system-ui, -apple-system, sans-serif;
      color: #0f172a;
      background: #ffffff;
    }
    .grid {
      display: grid;
      grid-template-columns: ${isSingle ? '1fr' : 'repeat(2, 1fr)'};
      gap: 12mm;
      justify-items: center;
      align-items: start;
    }
    .qr-card {
      width: 100%;
      max-width: ${isSingle ? '115mm' : '88mm'};
      border: 1.5px dashed #94a3b8;
      border-radius: 16px;
      padding: 12px;
      break-inside: avoid;
      page-break-inside: avoid;
      text-align: center;
      background: #ffffff;
    }
    .qr-card--single {
      margin: 10mm auto 0;
      border-style: solid;
      border-color: #cbd5e1;
      padding: 16px;
    }
    .qr-header {
      background: #4f46e5;
      color: #ffffff;
      border-radius: 12px;
      padding: 12px 10px;
    }
    .qr-eyebrow {
      font-size: 9px;
      font-weight: 700;
      letter-spacing: 0.08em;
      color: #e0e7ff;
    }
    .qr-store {
      font-size: ${isSingle ? '20px' : '16px'};
      font-weight: 700;
      margin-top: 3px;
    }
    .qr-branch {
      font-size: 11px;
      color: #c7d2fe;
      margin-top: 2px;
    }
    .qr-body {
      padding: 12px 6px 6px;
    }
    .qr-table {
      font-size: ${isSingle ? '22px' : '17px'};
      font-weight: 800;
      color: #0f172a;
    }
    .qr-area {
      display: inline-block;
      margin-top: 5px;
      padding: 3px 12px;
      border-radius: 999px;
      background: #eef2ff;
      color: #4338ca;
      font-size: 11px;
      font-weight: 600;
    }
    .qr-frame {
      margin: 12px auto;
      padding: 10px;
      border-radius: 14px;
      border: 1.5px solid #e2e8f0;
      background: #f8fafc;
      display: inline-flex;
    }
    .qr-frame img {
      width: ${isSingle ? '64mm' : '48mm'};
      height: ${isSingle ? '64mm' : '48mm'};
      display: block;
    }
    .qr-cta {
      font-size: ${isSingle ? '15px' : '12.5px'};
      font-weight: 700;
      color: #0f172a;
    }
    .qr-sub {
      font-size: 10px;
      color: #64748b;
      margin-top: 3px;
    }
  </style>
</head>
<body>
  <div class="grid">${cardsHtml}</div>
</body>
</html>`;

  // Gunakan hidden iframe agar bebas dari popup blocker & tidak mengubah DOM aplikasi
  const iframe = document.createElement('iframe');
  iframe.style.position = 'fixed';
  iframe.style.right = '0';
  iframe.style.bottom = '0';
  iframe.style.width = '0';
  iframe.style.height = '0';
  iframe.style.border = '0';
  document.body.appendChild(iframe);

  const doc = iframe.contentWindow?.document;
  if (!doc || !iframe.contentWindow) {
    iframe.remove();
    throw new Error('Tidak dapat menyiapkan tampilan cetak browser.');
  }

  doc.open();
  doc.write(html);
  doc.close();

  await new Promise<void>((resolve) => {
    const triggerPrint = () => {
      try {
        iframe.contentWindow?.focus();
        iframe.contentWindow?.print();
      } finally {
        window.setTimeout(() => {
          iframe.remove();
          resolve();
        }, 500);
      }
    };

    const images = Array.from(doc.images);
    if (images.length === 0 || images.every((img) => img.complete)) {
      window.setTimeout(triggerPrint, 120);
    } else {
      let loaded = 0;
      const done = () => {
        loaded++;
        if (loaded >= images.length) {
          window.setTimeout(triggerPrint, 100);
        }
      };
      images.forEach((img) => {
        img.onload = done;
        img.onerror = done;
      });
    }
  });
}
