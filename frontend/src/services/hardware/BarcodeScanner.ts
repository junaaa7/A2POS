export interface HidBarcodeOptions {
  onScan: (code: string) => void;
  minLength?: number;
  maxIntervalMs?: number;
  ignoreWhenFocusedOnInputs?: boolean;
}

/**
 * Listener untuk barcode scanner USB / Bluetooth HID (keyboard-wedge).
 * Membedakan burst cepat scanner (<50ms antar tombol diakhiri Enter) dari ketikan manual manusia.
 */
export class HidBarcodeListener {
  private buffer = '';
  private lastKeyTime = 0;
  private active = false;
  private readonly onScan: (code: string) => void;
  private readonly minLength: number;
  private readonly maxIntervalMs: number;
  private readonly ignoreWhenFocusedOnInputs: boolean;
  private readonly boundHandler: (e: KeyboardEvent) => void;

  constructor(options: HidBarcodeOptions) {
    this.onScan = options.onScan;
    this.minLength = options.minLength ?? 4;
    this.maxIntervalMs = options.maxIntervalMs ?? 50;
    this.ignoreWhenFocusedOnInputs = options.ignoreWhenFocusedOnInputs ?? true;
    this.boundHandler = (e: KeyboardEvent) => this.handleKeyEvent(e);
  }

  start(): void {
    if (this.active || typeof window === 'undefined') return;
    window.addEventListener('keydown', this.boundHandler, true);
    this.active = true;
  }

  stop(): void {
    if (!this.active || typeof window === 'undefined') return;
    window.removeEventListener('keydown', this.boundHandler, true);
    this.active = false;
    this.reset();
  }

  isActive(): boolean {
    return this.active;
  }

  reset(): void {
    this.buffer = '';
    this.lastKeyTime = 0;
  }

  handleKeyEvent(e: KeyboardEvent, nowOverride?: number): boolean {
    if (e.ctrlKey || e.altKey || e.metaKey) {
      return false;
    }

    // Jangan ganggu input form biasa kecuali jika opsi eksplisit mengizinkan
    if (this.ignoreWhenFocusedOnInputs && e.target instanceof HTMLElement) {
      const tag = e.target.tagName;
      if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || e.target.isContentEditable) {
        return false;
      }
    }

    const now = nowOverride ?? Date.now();
    const gap = this.lastKeyTime > 0 ? now - this.lastKeyTime : 0;

    if (e.key === 'Enter') {
      const isBurstValid =
        this.buffer.length >= this.minLength &&
        this.lastKeyTime > 0 &&
        gap <= this.maxIntervalMs * 2;
      const scanned = this.buffer.trim();
      this.reset();

      if (isBurstValid && scanned.length >= this.minLength) {
        e.preventDefault();
        this.onScan(scanned);
        return true;
      }
      return false;
    }

    // Hanya terima karakter tunggal yang dapat dicetak
    if (e.key.length === 1) {
      if (this.lastKeyTime > 0 && gap > this.maxIntervalMs) {
        // Jeda terlalu lama -> ketikan manusia, mulai ulang buffer
        this.buffer = e.key;
      } else {
        this.buffer += e.key;
      }
      this.lastKeyTime = now;
      return false;
    }

    // Tombol kontrol lain membatalkan burst
    if (e.key !== 'Shift') {
      this.reset();
    }
    return false;
  }
}
