import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';
import { fileURLToPath } from 'node:url';

// Lo que cursos/ toma del resto del repo, siempre por alias y nunca con
// rutas relativas sueltas (docs/ANALISIS-CURSOS.md §4.2). Cada build empaqueta
// sólo lo que importa: nada de esto engorda el bundle de rezon.ar.
//   @compartido     compartido/: código y configuración sin dependencias
//   @rezon-publico  frontend/public/: logo y tipografías de la marca, que el
//                   build copia con hash en vez de duplicar los archivos
const ruta = (relativa) => fileURLToPath(new URL(relativa, import.meta.url));
const COMPARTIDO = ruta('../compartido');
const REZON_PUBLICO = ruta('../frontend/public');

export default defineConfig({
  plugins: [react()],
  resolve: {
    alias: {
      '@compartido': COMPARTIDO,
      '@rezon-publico': REZON_PUBLICO,
    },
  },
  server: {
    port: 3100,
    fs: {
      allow: [ruta('.'), COMPARTIDO, REZON_PUBLICO],
    },
  },
  build: {
    // Todo con hash y sin nada en línea: la CSP de cursos-publico/.htaccess
    // no admite scripts, estilos ni fuentes embebidos en el HTML.
    assetsInlineLimit: 0,
  },
  test: {
    environment: 'jsdom',
    globals: true,
    setupFiles: ['./vitest.setup.js'],
    include: ['tests/**/*.test.{js,jsx}'],
    restoreMocks: true,
    coverage: {
      provider: 'v8',
      include: ['src/**/*.{js,jsx}'],
      exclude: ['src/main.jsx'],
      reporter: ['text', 'json-summary'],
    },
  },
});
