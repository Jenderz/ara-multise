import fs from 'node:fs';
import path from 'node:path';
import { execSync } from 'node:child_process';
import { defineConfig, type Plugin } from 'vite';
import react from '@vitejs/plugin-react';
import { VitePWA } from 'vite-plugin-pwa';

const releaseMetaPlugin = (): Plugin => ({
  name: 'ara-release-meta',
  apply: 'build',
  closeBundle() {
    try {
      const pkg = JSON.parse(fs.readFileSync(path.resolve(__dirname, 'package.json'), 'utf8'));
      const versionTs = fs.readFileSync(path.resolve(__dirname, 'data/versionUpdates.ts'), 'utf8');
      const schemaPhp = fs.readFileSync(path.resolve(__dirname, 'public/lib/schema.php'), 'utf8');

      const subtitleMatch = versionTs.match(/subtitle:\s*['"`]([^'"`]+)['"`]/);
      const schemaMatch = schemaPhp.match(/define\(\s*'ARA_SCHEMA_VERSION'\s*,\s*(\d+)\s*\)/);

      let gitCommit = '';
      try {
        gitCommit = execSync('git rev-parse --short HEAD', { cwd: __dirname, stdio: ['ignore', 'pipe', 'ignore'] })
          .toString()
          .trim();
      } catch {}

      const distDir = path.resolve(__dirname, 'dist');
      const assetsDir = path.join(distDir, 'assets');
      const assetFiles = fs.existsSync(assetsDir) ? fs.readdirSync(assetsDir) : [];
      const adminBundle = assetFiles.find((f) => /^Admin-.*\.js$/i.test(f)) || '';
      const mainBundle = assetFiles.find((f) => /^index-.*\.js$/i.test(f)) || '';

      const meta = {
        appVersion: String(pkg.version || '0.0.0'),
        schemaVersion: schemaMatch ? Number(schemaMatch[1]) : 14,
        summary: subtitleMatch ? subtitleMatch[1].trim() : '',
        gitCommit,
        adminBundle,
        mainBundle,
        builtAt: new Date().toISOString(),
      };

      const libDir = path.join(distDir, 'lib');
      fs.mkdirSync(libDir, { recursive: true });
      fs.writeFileSync(path.join(libDir, 'release.json'), JSON.stringify(meta, null, 2) + '\n', 'utf8');
    } catch (err) {
      console.warn('[ara-release-meta] No se pudo generar lib/release.json:', err);
    }
  },
});

export default defineConfig(() => {
    return {
      server: {
        port: 3000,
        host: '0.0.0.0',
      },
      plugins: [
        react(),
        VitePWA({
          strategies: 'injectManifest',
          srcDir: 'src',
          filename: 'sw.ts',
          registerType: 'prompt',
          injectRegister: null,
          manifest: false,
          injectManifest: {
            globPatterns: ['**/*.{js,css,html,ico,png,svg,webp,jpg,jpeg}'],
            maximumFileSizeToCacheInBytes: 5 * 1024 * 1024,
          },
          devOptions: {
            enabled: false,
          },
        }),
        releaseMetaPlugin(),
      ],
      resolve: {
        alias: {
          '@': path.resolve(__dirname, '.'),
        }
      }
    };
});
