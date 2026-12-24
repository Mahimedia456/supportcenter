import { defineConfig, loadEnv } from 'vite';
import react from '@vitejs/plugin-react';
import { proxy } from './server/proxy.mjs';

export default defineConfig(({ mode }) => {
  const env = loadEnv(mode, process.cwd(), '');
  const localProxy = {
    name: 'support-api-proxy',
    configureServer(server) {
      server.middlewares.use((req, res, next) => {
        if (!req.url?.startsWith('/api/support?')) return next();
        return proxy(req, res, env.SUPPORT_API_BASE_URL || process.env.SUPPORT_API_BASE_URL);
      });
    }
  };
  return { plugins:[react(), localProxy], server:{port:5173} };
});
