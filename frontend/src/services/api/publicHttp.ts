import axios from 'axios';
import { resolvePublicApiBaseUrl } from '../../utils/publicMenuUrl';

/**
 * Instance Axios khusus endpoint publik (/api/v1/public/*).
 * Tidak menyertakan Bearer Token, X-Device-Fingerprint, atau interceptor redirect /login.
 */
export const publicHttp = axios.create({
  baseURL: resolvePublicApiBaseUrl(),
  timeout: Number(import.meta.env.VITE_API_TIMEOUT) || 15000,
  headers: {
    Accept: 'application/json',
    'Content-Type': 'application/json',
  },
});

publicHttp.interceptors.request.use((config) => {
  if (config.data instanceof FormData && config.headers) {
    delete config.headers['Content-Type'];
  }
  return config;
});
