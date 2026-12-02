// p50, p95 y máximo por ruta de la API, leídos del registro de acceso de Caddy (JSON por línea). Solo lectura.
// Uso (desde backend/):
//   docker logs inventario-caddy-1 --since 72h 2>&1 | MSYS_NO_PATHCONV=1 docker run -i --rm --network none \
//     -v "$(pwd -W)/herramientas/qa:/h:ro" node:22-alpine node /h/p95_rutas.cjs
// Los ids (números, uuid, hex de 32) se cambian por :id para agrupar; la consulta (?…) se descarta.
const lineas = require('fs').readFileSync(0, 'utf8').split('\n');
const rutas = new Map();
let total = 0;
for (const l of lineas) {
  if (!l.startsWith('{')) continue;
  let e;
  try { e = JSON.parse(l); } catch { continue; }
  const uri = e.request && e.request.uri;
  if (!uri || !uri.startsWith('/api/') || typeof e.duration !== 'number') continue;
  const ruta = uri.split('?')[0]
    .replace(/\/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}(?=\/|$)/gi, '/:id')
    .replace(/\/[0-9a-f]{32}(?=\/|$)/gi, '/:id')
    .replace(/\/\d+(?=\/|$)/g, '/:id');
  const clave = `${e.request.method} ${ruta}`;
  if (!rutas.has(clave)) rutas.set(clave, []);
  rutas.get(clave).push(e.duration * 1000);
  total++;
}
const pct = (v, p) => v[Math.min(v.length - 1, Math.ceil((p / 100) * v.length) - 1)];
const filas = [...rutas.entries()].map(([r, v]) => {
  v.sort((a, b) => a - b);
  return { r, n: v.length, p50: pct(v, 50), p95: pct(v, 95), max: v[v.length - 1], lentas: v.filter((x) => x > 2000).length };
}).sort((a, b) => b.p95 - a.p95);
const ms = (x) => `${Math.round(x)} ms`.padStart(9);
console.log(`${total} peticiones de la API, ${filas.length} rutas. Ordenadas por p95 (las 30 más lentas):`);
console.log('    n      p50      p95      máx   >2s  ruta');
for (const f of filas.slice(0, 30)) console.log(`${String(f.n).padStart(5)} ${ms(f.p50)}${ms(f.p95)}${ms(f.max)} ${String(f.lentas).padStart(5)}  ${f.r}`);
const todas = [...rutas.values()].flat().sort((a, b) => a - b);
if (todas.length) console.log(`\nGlobal: p50 ${Math.round(pct(todas, 50))} ms, p95 ${Math.round(pct(todas, 95))} ms, máx ${Math.round(todas[todas.length - 1])} ms`);
