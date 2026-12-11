import { beforeEach, describe, expect, it } from 'vitest';
import {
  clearTerminalBinding,
  getTerminalBinding,
  isPinLoginEligible,
  saveTerminalBinding,
} from '../services/auth/terminalBinding';

describe('terminalBinding defensive role filter', () => {
  beforeEach(() => {
    localStorage.clear();
  });

  it('hanya mengizinkan role admin dan cashier untuk Quick PIN Login', () => {
    expect(isPinLoginEligible({ roles: ['cashier'] })).toBe(true);
    expect(isPinLoginEligible({ roles: ['admin'] })).toBe(true);
    expect(isPinLoginEligible({ roles: ['owner'] })).toBe(false);
    expect(isPinLoginEligible({ roles: ['super_admin'] })).toBe(false);
    expect(isPinLoginEligible({ roles: ['owner', 'cashier'] })).toBe(false);
    expect(isPinLoginEligible({ roles: [] })).toBe(false);
  });

  it('menyaring otomatis kartu owner/super_admin dari localStorage lama maupun saat save', () => {
    localStorage.setItem(
      'a2pos_terminal_binding',
      JSON.stringify({
        tenantCode: 'TOKO-NUSANTARA',
        storeName: 'Nusantara Mart',
        branchId: 1,
        branchName: 'Cabang Pusat',
        updatedAt: '2026-12-10T00:00:00Z',
        staff: [
          { id: 1, name: 'Budi Owner', roles: ['owner'], has_pin: true },
          { id: 2, name: 'Siti Kasir', roles: ['cashier'], has_pin: true },
          { id: 3, name: 'Andi Admin', roles: ['admin'], has_pin: true },
          { id: 4, name: 'Super Admin', roles: ['super_admin'], has_pin: true },
        ],
      })
    );

    const loaded = getTerminalBinding();
    expect(loaded?.staff.map((s) => s.id)).toEqual([2, 3]);

    const saved = saveTerminalBinding({
      tenantCode: 'TOKO-NUSANTARA',
      storeName: 'Nusantara Mart',
      branchId: 1,
      branchName: 'Cabang Pusat',
      updatedAt: '2026-12-11T00:00:00Z',
      staff: [
        { id: 1, name: 'Budi Owner', roles: ['owner'], has_pin: true },
        { id: 2, name: 'Siti Kasir', roles: ['cashier'], has_pin: true },
      ],
    });
    expect(saved.staff.map((s) => s.id)).toEqual([2]);

    clearTerminalBinding();
    expect(getTerminalBinding()).toBeNull();
  });
});
