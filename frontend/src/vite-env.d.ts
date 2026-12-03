/// <reference types="vite/client" />

/** The VITE_ variables from .env.development, so import.meta.env.VITE_... is typed. */
interface ImportMetaEnv {
  readonly VITE_REVERB_APP_KEY: string
}

interface ImportMeta {
  readonly env: ImportMetaEnv
}
