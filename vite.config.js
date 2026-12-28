import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
  plugins: [react(), tailwindcss()],
  publicDir: false,
  build: {
    outDir: 'public/assets/build',
    emptyOutDir: true,
    manifest: true,
    rollupOptions: { input: 'assets/js/app.jsx' },
  },
});
