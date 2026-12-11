export interface TerminalStaffMember {
  id: number;
  name: string;
  roles: string[];
  branch_id?: number | null;
  has_pin: boolean;
}

export interface TerminalBinding {
  tenantCode: string;
  storeName: string;
  storeLogoUrl?: string | null;
  branchId: number | null;
  branchName: string;
  updatedAt: string;
  staff: TerminalStaffMember[];
}

const STORAGE_KEY = 'a2pos_terminal_binding';

export function isPinLoginEligible(member: Pick<TerminalStaffMember, 'roles'>): boolean {
  const roles = Array.isArray(member.roles) ? member.roles : [];
  return (
    (roles.includes('admin') || roles.includes('cashier')) &&
    !roles.includes('owner') &&
    !roles.includes('super_admin')
  );
}

function sanitizeStaff(list: unknown): TerminalStaffMember[] {
  if (!Array.isArray(list)) return [];
  return list
    .filter((item): item is Record<string, unknown> => Boolean(item && typeof item === 'object'))
    .map((item) => ({
      id: Number(item.id),
      name: String(item.name || ''),
      roles: Array.isArray(item.roles) ? item.roles.map((r) => String(r)) : [],
      branch_id: item.branch_id !== undefined && item.branch_id !== null ? Number(item.branch_id) : null,
      has_pin: Boolean(item.has_pin),
    }))
    .filter((s) => Number.isFinite(s.id) && s.id > 0 && s.name.length > 0 && isPinLoginEligible(s));
}

export function getTerminalBinding(): TerminalBinding | null {
  try {
    const raw = localStorage.getItem(STORAGE_KEY);
    if (!raw) return null;
    const parsed = JSON.parse(raw) as Record<string, unknown>;
    if (!parsed || typeof parsed.tenantCode !== 'string' || !parsed.tenantCode.trim()) {
      return null;
    }
    return {
      tenantCode: parsed.tenantCode.trim(),
      storeName: String(parsed.storeName || 'Toko Anda'),
      storeLogoUrl: typeof parsed.storeLogoUrl === 'string' && parsed.storeLogoUrl.trim() ? parsed.storeLogoUrl.trim() : null,
      branchId: parsed.branchId !== undefined && parsed.branchId !== null ? Number(parsed.branchId) : null,
      branchName: String(parsed.branchName || 'Cabang Utama'),
      updatedAt: String(parsed.updatedAt || new Date().toISOString()),
      staff: sanitizeStaff(parsed.staff),
    };
  } catch {
    return null;
  }
}

export function saveTerminalBinding(binding: TerminalBinding): TerminalBinding {
  const sanitized: TerminalBinding = {
    tenantCode: binding.tenantCode.trim(),
    storeName: String(binding.storeName || 'Toko Anda'),
    storeLogoUrl: typeof binding.storeLogoUrl === 'string' && binding.storeLogoUrl.trim() ? binding.storeLogoUrl.trim() : null,
    branchId: binding.branchId !== undefined && binding.branchId !== null ? Number(binding.branchId) : null,
    branchName: String(binding.branchName || 'Cabang Utama'),
    updatedAt: binding.updatedAt || new Date().toISOString(),
    staff: sanitizeStaff(binding.staff),
  };
  localStorage.setItem(STORAGE_KEY, JSON.stringify(sanitized));
  return sanitized;
}

export function clearTerminalBinding(): void {
  localStorage.removeItem(STORAGE_KEY);
}
