import axios from 'axios';
import { getAppVersion, getDevicePlatform, getOrCreateDeviceUuid } from '../sync/DeviceIdentity';

export const http = axios.create({
  baseURL: import.meta.env.VITE_API_BASE_URL || 'http://localhost:8000/api/v1',
  timeout: Number(import.meta.env.VITE_API_TIMEOUT) || 15000,
  headers: {
    Accept: 'application/json',
    'Content-Type': 'application/json',
  },
});

http.interceptors.request.use((config) => {
  const token = localStorage.getItem('a2pos_token');
  if (token) {
    config.headers.Authorization = `Bearer ${token}`;
  }
  const branchId = localStorage.getItem('a2pos_branch_id');
  if (branchId) {
    config.headers['X-Branch-ID'] = branchId;
  }
  config.headers['X-Device-ID'] = getOrCreateDeviceUuid();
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
    if (error.response?.status === 401) {
      localStorage.removeItem('a2pos_token');
      localStorage.removeItem('a2pos_branch_id');
      localStorage.removeItem('a2pos_user_cache');
      if (window.location.pathname !== '/login') {
        window.location.href = '/login';
      }
    } else if (
      error.response?.status === 402 ||
      (error.response?.status === 403 &&
        ['LICENSE_SUSPENDED', 'LICENSE_REVOKED'].includes(error.response?.data?.code))
    ) {
      window.dispatchEvent(
        new CustomEvent('a2pos:license-blocked', { detail: error.response.data })
      );
    }
    return Promise.reject(error);
  }
);
