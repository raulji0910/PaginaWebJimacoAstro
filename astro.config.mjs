import { defineConfig } from 'astro/config';
import tailwind from '@astrojs/tailwind';
import devWompi from './dev-wompi.mjs';

// https://astro.build/config
export default defineConfig({
  integrations: [tailwind(), devWompi()],
  build: {
    format: 'directory'
  },
  redirects: {
    '/ferreteria': '/catalogo',
    '/suministros': '/catalogo'
  },
  prefetch: false
});
