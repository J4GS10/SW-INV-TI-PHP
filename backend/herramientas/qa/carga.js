// Carga con muchas personas a la vez por el borde de la instalación aislada (Caddy -> API -> Oracle/Redis), con k6.
// La lanza carga.sh. Cada usuario virtual es una cuenta distinta: abre una pantalla (las peticiones que hace la
// interfaz, en paralelo), la mira entre 3 y 8 segundos y sigue. Los técnicos y administradores de TI
// registran algo en el 25 % de sus pantallas.
// Al final, «estres» quita las pausas para encontrar el máximo que atiende.
import http from 'k6/http';
import exec from 'k6/execution';
import { sleep } from 'k6';
import { Counter, Gauge } from 'k6/metrics';

const BASE = 'https://carga.inventario.local/api/v1';
const D = JSON.parse(open('/salida/datos.json'));
const MIN = Number(__ENV.MINUTOS);
const ESCALONES = __ENV.ESCALONES.split(',').map(Number);
const DESCANSO = 10;

const altas = new Counter('altas');
const entregas = new Counter('entregas');
const salidas = new Counter('salidas');
const caidas = new Counter('errores_5xx');
const limitadas = new Counter('limitadas_429');
const inesperadas = new Counter('otros_4xx');
const sello = new Gauge('sello_ok');
const ingresos = new Gauge('ingresos_segundos');

const scenarios = {};
ESCALONES.forEach((n, i) => {
  scenarios[`p${n}`] = { executor: 'constant-vus', vus: n, duration: `${MIN * 60}s`, startTime: `${i * (MIN * 60 + DESCANSO)}s`, gracefulStop: '10s', exec: 'persona' };
});
scenarios.estres = { executor: 'constant-vus', vus: 100, duration: '60s', startTime: `${ESCALONES.length * (MIN * 60 + DESCANSO)}s`, gracefulStop: '20s', exec: 'sinPausas' };
const nombres = Object.keys(scenarios);
const thresholds = {};
for (const s of nombres) {
  thresholds[`http_req_duration{scenario:${s}}`] = ['p(95)<60000'];
  for (const m of ['http_reqs', 'errores_5xx', 'limitadas_429', 'otros_4xx']) thresholds[`${m}{scenario:${s}}`] = ['count>=0'];
  for (const t of ['lectura', 'registro']) thresholds[`http_req_duration{scenario:${s},clase:${t}}`] = ['p(95)<60000'];
}
export const options = {
  insecureSkipTLSVerify: true, scenarios, thresholds, setupTimeout: '10m', teardownTimeout: '3m',
  summaryTrendStats: ['med', 'p(95)', 'p(99)', 'max'],
};

export function setup() {
  const t0 = Date.now();
  const tokens = [];
  for (let i = 0; i < D.cuentas.length; i += 20) {
    http.batch(D.cuentas.slice(i, i + 20).map((c) => ['POST', `${BASE}/login/access-token`, { username: c.usuario, password: __ENV.CLAVE }])).forEach((r) => {
      if (r.status !== 200) throw new Error(`ingreso: ${r.status} ${r.body}`);
      tokens.push(r.json('access_token'));
    });
  }
  ingresos.add((Date.now() - t0) / 1000);
  return tokens;
}

const anotar = (r, esperados, rol) => {
  if (r.status === 0 || r.status >= 500) caidas.add(1);
  else if (r.status === 429) limitadas.add(1);
  else if (!esperados.includes(r.status)) {
    inesperadas.add(1);
    if (exec.vu.iterationInScenario < 3) console.warn(`${rol} ${r.status} ${r.url} ${String(r.body).slice(0, 160)}`);
  }
  return r;
};

function pantalla(c, token, n) {
  const op = (clase) => ({ headers: { Authorization: `Bearer ${token}`, 'Content-Type': 'application/json' }, tags: { clase }, timeout: '60s' });
  const leer = (...rutas) => http.batch(rutas.map((r) => ['GET', BASE + r, null, op('lectura')])).map((r) => anotar(r, [200], c.rol));
  const enviar = (ruta, datos, esperados, clase = 'registro') => anotar(http.post(BASE + ruta, JSON.stringify(datos), op(clase)), esperados, c.rol);
  const x = Math.random();
  if (['TECNICO', 'ADMIN_TI'].includes(c.rol) && x < 0.25) {
    if (c.rol === 'ADMIN_TI' && x < 0.15) {
      const r = enviar('/core/activos', { ACT_Serie_Fabricante: `K6-${exec.vu.idInTest}-${n}-${Date.now()}`, ACT_Fecha_Compra: '2026-10-01', MOD_Modelo: D.modelo,
        TAC_Tipo_Activo: D.tipo, EOP_Estado_Operativo: D.estado, SED_Sede: c.sede }, [201]);
      if (r.status === 201) altas.add(1);
    } else if (x < 0.16) {
      const codigo = `KBAS${String(1 + Math.floor(Math.random() * 10000)).padStart(5, '0')}`;
      const r = enviar('/core/activos/search', { q: codigo, per_page: 20 }, [200], 'lectura');
      const a = r.status === 200 ? r.json('items').find((i) => i.ACT_Codigo_Interno === codigo) : null;
      if (!a) return; // de otra sede: el filtro por sede no lo muestra
      const m = enviar('/trazabilidad/movimientos', { ACT_Activo: a.ACT_Activo, PER_Persona: c.persona, ARE_Area: c.area, TMO_Tipo_Movimiento: D.asignacion, MOV_Motivo: 'Carga' }, [201, 409]);
      if (m.status === 201) entregas.add(1);
    } else {
      const r = enviar(`/consumibles/${c.consumible}/salida`, { MOC_Cantidad: 1, MOC_Motivo: 'K6' }, [201]);
      if (r.status === 201) salidas.add(1);
    }
    return;
  }
  const y = Math.random();
  if (y < 0.35) leer('/core/activos?limit=25', '/me/notificaciones', '/inventario/atencion');
  else if (y < 0.6) enviar('/core/activos/search', { q: `HOST-${1 + Math.floor(Math.random() * 10000)}`, per_page: 20 }, [200], 'lectura');
  else if (y < 0.75) leer('/stats/dashboard', '/me/notificaciones');
  else if (y < 0.85) leer('/inventario/kardex?limit=25');
  else if (y < 0.95) leer('/consumibles', '/me/notificaciones');
  else leer('/me', '/gov/config');
}

export function persona(tokens) {
  const i = (exec.vu.idInTest - 1) % D.cuentas.length;
  if (exec.vu.iterationInScenario === 0) sleep(Math.random() * 8); // no llegan todas en el mismo segundo
  pantalla(D.cuentas[i], tokens[i], exec.vu.iterationInScenario);
  sleep(3 + Math.random() * 5);
}
export function sinPausas(tokens) {
  const i = Math.floor(Math.random() * D.cuentas.length);
  pantalla(D.cuentas[i], tokens[i], exec.vu.iterationInScenario);
}
export function teardown(tokens) {
  const r = http.get(`${BASE}/inventario/kardex/verificar`, { headers: { Authorization: `Bearer ${tokens[0]}` }, timeout: '120s' });
  console.log(`Sello del kardex: ${r.status} ${String(r.body).slice(0, 300)}`);
  sello.add(r.status === 200 ? 1 : 0);
}

export function handleSummary(d) {
  const v = (m, k) => (d.metrics[m] ? d.metrics[m].values[k] || 0 : 0);
  const filas = nombres.map((s) => {
    const seg = s === 'estres' ? 60 : MIN * 60;
    const dur = (clase, k) => Math.round(v(`http_req_duration{scenario:${s}${clase ? `,clase:${clase}` : ''}}`, k));
    return { escalon: s, peticiones: v(`http_reqs{scenario:${s}}`, 'count'), por_segundo: Math.round(v(`http_reqs{scenario:${s}}`, 'count') / seg),
      lectura_med: dur('lectura', 'med'), lectura_p95: dur('lectura', 'p(95)'), registro_med: dur('registro', 'med'), registro_p95: dur('registro', 'p(95)'),
      max: dur('', 'max'), e5xx: v(`errores_5xx{scenario:${s}}`, 'count'), e429: v(`limitadas_429{scenario:${s}}`, 'count'), otros4xx: v(`otros_4xx{scenario:${s}}`, 'count') };
  });
  const resumen = { ingresos_500_segundos: v('ingresos_segundos', 'value'), filas, confirmado: { altas: v('altas', 'count'), entregas: v('entregas', 'count'), salidas: v('salidas', 'count') } };
  const campos = Object.keys(filas[0]);
  return { '/salida/resumen.json': JSON.stringify(resumen, null, 1),
    stdout: `500 ingresos en ${resumen.ingresos_500_segundos} s\n${campos.join('\t')}\n${filas.map((f) => campos.map((k) => f[k]).join('\t')).join('\n')}\n${JSON.stringify(resumen.confirmado)}\n` };
}
