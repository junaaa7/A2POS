import { describe, expect, it, vi } from 'vitest';
import { isValidPhoneNumber, sanitizePhoneInput, sanitizePhonePasteEvent } from '../utils/phone';

describe('phone sanitizer utility', () => {
  it('menghapus karakter non-angka dan membatasi maksimal 13 digit', () => {
    expect(sanitizePhoneInput('0812-3456-7890123')).toBe('0812345678901');
    expect(sanitizePhoneInput('0812abc3456!@#')).toBe('08123456');
    expect(sanitizePhoneInput('+62 812 3456 7890 99')).toBe('6281234567890');
    expect(sanitizePhoneInput('08123456789012', 13)).toBe('0812345678901');
    expect(sanitizePhoneInput('')).toBe('');
  });

  it('membersihkan teks saat paste sebelum terpotong maxlength', () => {
    const setSelectionRange = vi.fn();
    const target = {
      value: '',
      selectionStart: 0,
      selectionEnd: 0,
      setSelectionRange,
    } as unknown as HTMLInputElement;
    const preventDefault = vi.fn();
    const event = {
      target,
      clipboardData: { getData: () => '0812-3456-7890123' },
      preventDefault,
    } as unknown as ClipboardEvent;

    expect(sanitizePhonePasteEvent(event, 13)).toBe('0812345678901');
    expect(target.value).toBe('0812345678901');
    expect(preventDefault).toHaveBeenCalledOnce();
    expect(setSelectionRange).toHaveBeenCalledWith(13, 13);
  });

  it('memvalidasi nomor HP opsional hanya angka maksimal 13 digit', () => {
    expect(isValidPhoneNumber('')).toBe(true);
    expect(isValidPhoneNumber('0812345678901')).toBe(true);
    expect(isValidPhoneNumber('08123456789012')).toBe(false);
    expect(isValidPhoneNumber('0812-3456-789')).toBe(false);
    expect(isValidPhoneNumber('0812abc12345')).toBe(false);
  });
});
