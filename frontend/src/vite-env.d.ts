/// <reference types="vite/client" />
/// <reference types="vite-plugin-pwa/client" />

declare module '*.vue' {
  import type { DefineComponent } from 'vue';
  const component: DefineComponent<{}, {}, any>;
  export default component;
}

interface ImportMetaEnv {
  readonly VITE_APP_NAME: string;
  readonly VITE_APP_SHORT_NAME: string;
  readonly VITE_APP_VERSION: string;
  readonly VITE_APP_ENV: 'development' | 'staging' | 'production';
  readonly VITE_API_BASE_URL: string;
  readonly VITE_API_ORIGIN: string;
  readonly VITE_API_TIMEOUT: string;
  readonly VITE_DEFAULT_CURRENCY: string;
  readonly VITE_DEFAULT_LOCALE: string;
  readonly VITE_STORAGE_PREFIX: string;
  readonly VITE_SYNC_INTERVAL_MS: string;
  readonly VITE_SYNC_MAX_RETRY: string;
  readonly VITE_LICENSE_PUBLIC_KEY: string;
  readonly VITE_PRINT_BRIDGE_WS_URL: string;
}

interface ImportMeta {
  readonly env: ImportMetaEnv;
}