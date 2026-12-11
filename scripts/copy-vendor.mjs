// Copies third-party browser assets into public/assets so production needs no CDN or Node.
import { copyFileSync, mkdirSync } from 'node:fs';
const out = 'public/assets/vendor';
mkdirSync(out, { recursive: true });
mkdirSync('public/assets/fonts', { recursive: true });
copyFileSync('node_modules/chart.js/dist/chart.umd.js', `${out}/chart.umd.min.js`);
copyFileSync('node_modules/lucide/dist/umd/lucide.min.js', `${out}/lucide.min.js`);
const f = 'node_modules/@fontsource-variable/plus-jakarta-sans/files';
copyFileSync(`${f}/plus-jakarta-sans-latin-wght-normal.woff2`, 'public/assets/fonts/plus-jakarta-sans-latin.woff2');
copyFileSync(`${f}/plus-jakarta-sans-latin-ext-wght-normal.woff2`, 'public/assets/fonts/plus-jakarta-sans-latin-ext.woff2');
console.log('vendor assets copied');
