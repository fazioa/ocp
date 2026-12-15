import { cp, mkdir, readFile, rm, writeFile } from 'node:fs/promises';
import { resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';

const scriptDir = resolve(fileURLToPath(new URL('.', import.meta.url)));
const mobileDir = resolve(scriptDir, '..');
const projectDir = resolve(mobileDir, '..');
const publicDir = resolve(projectDir, 'public');
const webDir = resolve(mobileDir, 'www');
const apiBase = process.env.OBSERVAZIONE_API_BASE || 'https://www.xorse.it/ocp/api';

await rm(webDir, { recursive: true, force: true });
await mkdir(webDir, { recursive: true });
await cp(publicDir, webDir, { recursive: true });

const indexPath = resolve(webDir, 'index.html');
let html = await readFile(indexPath, 'utf8');
const expected = '<script src="./assets/config.js"></script>\n<script src="./assets/app.js"></script>';
if (!html.includes(expected)) throw new Error('Sequenza script non riconosciuta in public/index.html');
html = html.replace(expected, `<script>window.OBSERVAZIONE_API_BASE=${JSON.stringify(apiBase)};</script>\n<script src="./assets/config.js"></script>\n<script src="./native-entry.js"></script>\n<script src="./assets/app.js"></script>`);
await writeFile(indexPath, html);

await build({
  entryPoints: [resolve(mobileDir, 'native-entry.js')],
  outfile: resolve(webDir, 'native-entry.js'),
  bundle: true,
  platform: 'browser',
  format: 'iife',
  target: ['es2020']
});

console.log(`Web app pronta per Capacitor. API: ${apiBase}`);
