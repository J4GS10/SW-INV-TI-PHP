/*
 * Qué rutas de la API ejerció la suite de navegador y cuáles no: cruza las rutas que registra la aplicación
 * (debug:router --format=json) con las peticiones que atendió la API de prueba (su registro de acceso).
 * «Ejercida» = al menos una respuesta 2xx/3xx; una ruta que solo respondió errores no cuenta como probada.
 *
 *   node cobertura_rutas.mjs rutas.json api.log [api2.log …] > rutas_ejercidas.md
 */
import { readFileSync } from 'node:fs';

const [, , archivoRutas, ...registros] = process.argv;
const rutas = Object.values(JSON.parse(readFileSync(archivoRutas, 'utf8')))
  .flatMap((r) => r.method.split('|').map((metodo) => ({ metodo, ruta: r.path, re: new RegExp(`^${r.path.replace(/[.*+?^$()|[\]\\]/g, '\\$&')
    .replace(/\{([^}]+)\}/g, (_, p) => (String(r.requirements?.[p] ?? '').includes('\\d') ? '\\d+' : '[^/]+'))}$`), bien: 0, mal: 0 })));
// Las rutas fijas van antes que las de parámetros: /x/buscar no es /x/{id}.
rutas.sort((a, b) => (a.ruta.split('{').length - b.ruta.split('{').length) || b.ruta.length - a.ruta.length);
const indice = Map.groupBy(rutas, (r) => r.metodo);

for (const archivo of registros) {
  for (const linea of readFileSync(archivo, 'utf8').split('\n')) {
    if (!linea.includes('"handled request"')) continue;
    let x;
    try { x = JSON.parse(linea.slice(linea.indexOf('{'))); } catch { continue; }
    const camino = x.request.uri.split('?')[0];
    const r = indice.get(x.request.method)?.find((y) => y.re.test(camino));
    if (r) r[x.status < 400 ? 'bien' : 'mal']++;
  }
}
const sin = rutas.filter((r) => r.bien === 0).sort((a, b) => a.ruta.localeCompare(b.ruta) || a.metodo.localeCompare(b.metodo));
console.log(`# Rutas ejercidas por la suite\n\n${rutas.length - sin.length} de ${rutas.length} respondieron bien al menos una vez.\n\n## Sin una respuesta correcta (${sin.length})\n`);
for (const r of sin) console.log(`- ${r.metodo} \`${r.ruta}\`${r.mal ? ` (solo errores: ${r.mal})` : ''}`);
