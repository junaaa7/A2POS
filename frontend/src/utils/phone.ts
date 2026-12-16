export const MAX_PHONE_DIGITS = 13;

export function sanitizePhoneInput(value: string, maxDigits = MAX_PHONE_DIGITS): string {
  return value.replace(/\D/g, '').slice(0, maxDigits);
}

/**
 * Membersihkan input langsung pada DOM element & mengembalikan string angka bersih,
 * sehingga huruf/simbol/tanda hubung maupun digit ke-14 langsung terbuang saat mengetik atau paste.
 */
export function sanitizePhoneEvent(event: Event, maxDigits = MAX_PHONE_DIGITS): string {
  const target = event.target as HTMLInputElement | null;
  if (!target) return '';
  const cleaned = sanitizePhoneInput(target.value, maxDigits);
  if (target.value !== cleaned) {
    target.value = cleaned;
  }
  return cleaned;
}

/**
 * Menangani event paste sebelum atribut maxlength memotong karakter tanda hubung/spasi,
 * sehingga paste "0812-3456-7890123" tetap menghasilkan 13 digit bersih "0812345678901".
 */
export function sanitizePhonePasteEvent(event: ClipboardEvent, maxDigits = MAX_PHONE_DIGITS): string {
  const target = event.target as HTMLInputElement | null;
  if (!target) return '';
  const pasted = event.clipboardData?.getData('text') ?? '';
  event.preventDefault();
  const start = target.selectionStart ?? target.value.length;
  const end = target.selectionEnd ?? target.value.length;
  const prefix = target.value.slice(0, start);
  const suffix = target.value.slice(end);
  const cleaned = sanitizePhoneInput(prefix + pasted + suffix, maxDigits);
  target.value = cleaned;
  if (typeof target.setSelectionRange === 'function') {
    const caret = sanitizePhoneInput(prefix + pasted, maxDigits).length;
    target.setSelectionRange(caret, caret);
  }
  return cleaned;
}

export function isValidPhoneNumber(value: string, maxDigits = MAX_PHONE_DIGITS): boolean {
  const trimmed = value.trim();
  if (!trimmed) return true;
  return new RegExp(`^[0-9]{1,${maxDigits}}$`).test(trimmed);
}
