# Panduan Setup Perangkat Keras (Hardware) — A2POS v1.0.0

A2POS mendukung integrasi hardware kasir berlapis (*Hardware Abstraction Layer*) agar dapat berjalan di Windows, macOS, Linux, Android, dan iOS dengan degradasi yang mulus sesuai batasan sandbox masing-masing browser.

Semua pengaturan perangkat disimpan **lokal di browser perangkat kasir** melalui menu **Perangkat (`/settings/hardware`)**.

---

## 1. Thermal Printer (58mm & 80mm)

A2POS menyediakan **4 mode koneksi printer**:

### Mode A: Browser Print Universal (Fallback Default — Semua OS)
Bekerja di **semua OS & browser** (Windows, macOS, Linux, Android, iOS Safari) tanpa konfigurasi khusus:
1. Pasang driver thermal printer standar dari vendor (Epson, Xprinter, Panda, Eppos, VSC, Star, dll.) di sistem operasi.
2. Pada halaman `/settings/hardware`, pilih **Browser Print**, pilih ukuran kertas (**58mm** atau **80mm**), lalu klik **Simpan Konfigurasi**.
3. Saat dialog cetak browser muncul:
   - Pilih thermal printer sebagai tujuan (*Destination*).
   - Set **Margins: None** dan matikan **Headers and footers**.
4. **Android:** Gunakan aplikasi layanan cetak seperti **RawBT** atau *Print Service* bawaan printer Bluetooth agar printer Bluetooth 58mm muncul di dialog cetak Chrome Android.
5. **iOS / iPadOS:** Gunakan printer yang mendukung **AirPrint** atau gunakan **Mode D (Local Print Bridge)** di jaringan LAN toko.

### Mode B: Direct WebUSB (ESC/POS Langsung Tanpa Dialog)
Cocok untuk **Chrome / Edge di Windows, Linux, macOS, dan Android (USB OTG)**:
- **Persyaratan:** Aplikasi wajib diakses melalui **HTTPS** (atau `http://localhost` saat pengembangan).
- **Khusus Windows (Penting!):** Browser Chromium hanya dapat mengakses perangkat USB lewat driver **WinUSB** (bukan driver spooler `usbprint` bawaan Windows):
  1. Unduh utilitas gratis **Zadig** (`https://zadig.akeo.ie/`).
  2. Colokkan printer thermal USB, jalankan Zadig -> menu **Options** -> centang **List All Devices**.
  3. Pilih perangkat printer thermal Anda, ganti driver target menjadi **WinUSB**, lalu klik **Replace Driver**.
  4. *(Catatan: setelah diganti ke WinUSB, printer dipakai langsung oleh WebUSB browser dan tidak lagi mencetak lewat spooler Windows. Jika ingin menggunakan spooler Windows + cetak otomatis, gunakan Mode C Web Serial atau Mode D Print Bridge).*
- **Khusus Linux:** Tambahkan aturan `udev` agar user browser memiliki izin baca/tulis USB:
  ```bash
  # /etc/udev/rules.d/99-a2pos-thermal-printer.rules (ganti idVendor sesuai hasil lsusb)
  SUBSYSTEM=="usb", ATTR{idVendor}=="0483", MODE="0666"
  ```
  Lalu jalankan `sudo udevadm control --reload-rules && sudo udevadm trigger`.
- Buka `/settings/hardware` -> pilih **Direct WebUSB** -> klik **Hubungkan Perangkat** -> pilih printer dari popup browser -> klik **Test Cetak Struk**.

### Mode C: Direct Web Serial (Port COM / USB-Serial / Bluetooth SPP)
Cocok untuk printer thermal USB yang menyediakan **Virtual COM Port** atau printer Bluetooth Classic yang dipasangkan sebagai **Outgoing COM Port** di Windows/macOS/Linux (Chrome / Edge Desktop):
1. Pastikan driver USB-to-Serial (CH340/PL2303/FTDI/Virtual COM) terpasang dan port COM terlihat di Device Manager (mis. `COM3`).
2. Di `/settings/hardware`, pilih **Direct Web Serial** dan atur **Baud Rate** (umumnya `9600` bps; beberapa printer 80mm memakai `19200` atau `115200` bps).
3. Klik **Hubungkan Perangkat**, pilih port COM printer, lalu klik **Test Cetak Struk**.

### Mode D: Local Print Bridge (WebSocket Agent)
Pilihan terbaik untuk kasir multi-perangkat (termasuk iPad/iOS, printer LAN/Ethernet, atau Windows tanpa mengubah driver WinUSB):
1. Jalankan service lokal WebSocket di komputer kasir/server lokal (default `ws://127.0.0.1:8181`, dapat diubah di `/settings/hardware` atau `VITE_PRINT_BRIDGE_WS_URL`).
2. Protokol pesan JSON yang dikirim A2POS ke Print Bridge:
   ```json
   {
     "type": "escpos",
     "payload_base64": "G0AbYQE..."
   }
   ```
   Bridge cukup men-decode `payload_base64` menjadi buffer biner mentah dan meneruskannya ke port printer USB/Serial/TCP `:9100`, lalu membalas `{ "ok": true }`.
3. Di `/settings/hardware`, pilih **Local Print Bridge**, masukkan URL WebSocket, klik **Hubungkan Perangkat** dan **Test Cetak Struk**.

---

## 2. Laci Kas (Cash Drawer RJ11)

1. Hubungkan kabel **RJ11 (6-pin)** dari laci kas ke port **DK / Cash Drawer** di bagian belakang thermal printer (bukan ke port LAN router!).
2. A2POS mengirim perintah standar ESC/POS pin-2 (`ESC p 0 25 250` / `0x1B 0x70 0x00 0x19 0xFA`).
3. **Catatan Penting:**
   - Sinyal pulsa RJ11 **langsung dari aplikasi** membutuhkan koneksi **Direct WebUSB**, **Direct Web Serial**, atau **Local Print Bridge**.
   - Jika menggunakan **Browser Print**, browser tidak dapat mengirim pulsa RJ11 secara langsung — aktifkan opsi *"Open Cash Drawer Before/After Printing"* langsung pada **Printer Preferences** di driver OS Windows/macOS.
4. Aktifkan toggle **Otomatis buka laci kas saat pembayaran Tunai** di `/settings/hardware` dan uji dengan tombol **Test Buka Laci Kas**.

---

## 3. Barcode & QR Scanner

### A. USB / Bluetooth HID Scanner (Mode Keyboard Wedge — Direkomendasikan)
Bekerja langsung di semua OS tanpa driver tambahan:
1. Colokkan receiver USB atau pasangkan (*pair*) scanner Bluetooth dalam mode **HID Keyboard**.
2. Pastikan konfigurasi scanner mengaktifkan akhiran **CR / Enter Suffix** (umumnya aktif secara default; lihat buku manual barcode konfigurasi bawaan scanner jika tidak otomatis menekan Enter).
3. Di halaman **Kasir (POS)**, `HidBarcodeListener` A2POS aktif secara otomatis:
   - Kasir dapat langsung memindai barcode **kapan saja** tanpa harus mengklik kotak pencarian terlebih dahulu.
   - Input scanner (jeda `< 50ms` antar karakter diakhiri `Enter`) otomatis dibedakan dari ketikan manual manusia sehingga tidak mengganggu pengisian form lain.
   - Mendukung barcode produk utama, barcode varian (ukuran/warna), maupun barcode multi-satuan (mis. barcode khusus 1 Dus).
4. Gunakan panel **Uji Barcode / QR Scanner** di `/settings/hardware` untuk memverifikasi pembacaan scanner.

### B. Kamera HP / Tablet / Webcam (`Scan Kamera`)
1. Klik tombol **Scan Kamera** pada halaman Kasir (POS) atau `/settings/hardware`.
2. Izinkan akses kamera saat diminta browser (membutuhkan koneksi **HTTPS** di produksi).
3. Pemindaian otomatis didukung langsung pada **Chrome / Edge (Android, macOS, Windows)** via native `BarcodeDetector` API (EAN-13, EAN-8, Code 128, Code 39, UPC-A/E, QR Code).
4. Pada browser yang belum mendukung `BarcodeDetector` (mis. Firefox desktop / sebagian versi Safari), modal otomatis menampilkan panduan fallback beserta input kode manual.
