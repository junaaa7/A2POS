import axios from 'axios';
import { clearTerminalBinding } from '../auth/terminalBinding';
import { getDeviceFingerprint } from '../license/DeviceFingerprint';
import { getAppVersion, getDevicePlatform, getOrCreateDeviceUuid } from '../sync/DeviceIdentity';

export const DEVICE_REVOKED_NOTICE_KEY = 'a2pos_device_revoked_notice';

export const http = axios.create({
  baseURL: import.meta.env.VITE_API_BASE_URL || 'http://localhost:8000/api/v1',
  timeout: Number(import.meta.env.VITE_API_TIMEOUT) || 15000,
  headers: {
    Accept: 'application/json',
    'Content-Type': 'application/json',
  },
});

http.interceptors.request.use(async (config) => {
  const token = localStorage.getItem('a2pos_token');
  if (token) {
    config.headers.Authorization = `Bearer ${token}`;
  }
  const branchId = localStorage.getItem('a2pos_branch_id');
  if (branchId) {
    config.headers['X-Branch-ID'] = branchId;
  }
  const deviceUuid = getOrCreateDeviceUuid();
  config.headers['X-Device-ID'] = deviceUuid;
  try {
    config.headers['X-Device-Fingerprint'] = await getDeviceFingerprint();
  } catch {
    config.headers['X-Device-Fingerprint'] = deviceUuid;
  }
  config.headers['X-Device-Platform'] = getDevicePlatform();
  config.headers['X-App-Version'] = getAppVersion();
  if (config.data instanceof FormData) {
    delete config.headers['Content-Type'];
  }
  return config;
});

http.interceptors.response.use(
  (res) => res,
  (error) => {
    const status = error.response?.status;
    const code = error.response?.data?.code;

    if (status === 401) {
      localStorage.removeItem('a2pos_token');
      localStorage.removeItem('a2pos_branch_id');
      localStorage.removeItem('a2pos_user_cache');
      if (window.location.pathname !== '/login') {
        window.location.href = '/login';
      }
    } else if (status === 403 && code === 'DEVICE_REVOKED') {
      localStorage.removeItem('a2pos_token');
      localStorage.removeItem('a2pos_branch_id');
      localStorage.removeItem('a2pos_user_cache');
      clearTerminalBinding();
      sessionStorage.setItem(
        DEVICE_REVOKED_NOTICE_KEY,
        error.response?.data?.message ||
          'Perangkat ini telah dilepas dari lisensi toko oleh Pemilik Toko. Minta Owner login kembali di perangkat ini untuk mengaktifkannya.'
      );
      if (window.location.pathname !== '/login') {
        window.location.href = '/login';
      }
    } else if (
      status === 402 ||
      (status === 403 && ['LICENSE_SUSPENDED', 'LICENSE_REVOKED'].includes(code))
    ) {
      window.dispatchEvent(
        new CustomEvent('a2pos:license-blocked', { detail: error.response.data })
      );
    }
    return Promise.reject(error);
  }
);
