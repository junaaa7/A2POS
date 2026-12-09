import { describe, expect, it, vi } from 'vitest';
import { HidBarcodeListener } from '../services/hardware/BarcodeScanner';

function makeKeyEvent(key: string): KeyboardEvent {
  return new KeyboardEvent('keydown', { key, cancelable: true });
}

describe('HidBarcodeListener', () => {
  it('mendeteksi burst keystroke cepat scanner (<50ms) diakhiri Enter dan memanggil callback', () => {
    const onScan = vi.fn();
    const listener = new HidBarcodeListener({
      onScan,
      minLength: 4,
      maxIntervalMs: 50,
      ignoreWhenFocusedOnInputs: false,
    });

    const barcode = '899000111222';
    let now = 1000;
    for (const ch of barcode) {
      listener.handleKeyEvent(makeKeyEvent(ch), now);
      now += 12; // 12ms antar karakter (kecepatan khas USB/BT HID scanner)
    }

    const handled = listener.handleKeyEvent(makeKeyEvent('Enter'), now + 10);
    expect(handled).toBe(true);
    expect(onScan).toHaveBeenCalledTimes(1);
    expect(onScan).toHaveBeenCalledWith('899000111222');
  });

  it('tidak memicu false-positive pada ketikan manusia yang lambat', () => {
    const onScan = vi.fn();
    const listener = new HidBarcodeListener({
      onScan,
      minLength: 4,
      maxIntervalMs: 50,
      ignoreWhenFocusedOnInputs: false,
    });

    const typed = 'KOPI1234';
    let now = 2000;
    for (const ch of typed) {
      listener.handleKeyEvent(makeKeyEvent(ch), now);
      now += 140; // 140ms antar huruf (kecepatan mengetik manusia)
    }

    const handled = listener.handleKeyEvent(makeKeyEvent('Enter'), now + 120);
    expect(handled).toBe(false);
    expect(onScan).not.toHaveBeenCalled();
  });
});
