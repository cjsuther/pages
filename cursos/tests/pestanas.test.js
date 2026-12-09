import { vi } from 'vitest';
import { conCandadoLocal, crearSesion } from '../src/auth/sesion';

// Varias pestañas de cursos.rezon.ar con la misma sesión. Cada "pestaña" es
// una sesión propia (su memoria) sobre el mismo localStorage, el mismo
// candado y el mismo canal, como en el navegador. El servidor simula
// OAuth::refrescar: el refresco rota, revoca el acceso de esa vuelta, y si
// un refresco llega dos veces revoca la cadena entera.

const dormir = (ms) => new Promise((resolve) => { setTimeout(resolve, ms); });

function servidor({ demora = 20 } = {}) {
  const estado = { n: 0, refrescos: new Set(['r0']), accesos: new Set(['a0']), reusos: 0, pedidos: [] };

  global.fetch = vi.fn(async (url, opciones = {}) => {
    const camino = new URL(url).pathname;
    const campos = opciones.body;

    if (camino.endsWith('/oauth/revocar.php')) {
      estado.refrescos.clear();
      estado.accesos.clear();
      return { ok: true, status: 200, json: async () => ({}) };
    }

    const refresco = campos.get('refresh_token');
    estado.pedidos.push(refresco);
    // Mientras viaja el pedido, la otra pestaña puede estar haciendo lo mismo.
    await dormir(demora);

    if (!estado.refrescos.has(refresco)) {
      estado.reusos += 1;
      estado.refrescos.clear();
      estado.accesos.clear();
      return { ok: false, status: 400, json: async () => ({ error: 'invalid_grant' }) };
    }

    estado.refrescos.delete(refresco);
    estado.accesos.delete(`a${estado.n}`);
    estado.n += 1;
    estado.refrescos.add(`r${estado.n}`);
    estado.accesos.add(`a${estado.n}`);

    return {
      ok: true,
      status: 200,
      json: async () => ({ access_token: `a${estado.n}`, refresh_token: `r${estado.n}`, expires_in: 3600 }),
    };
  });

  return estado;
}

/** Un BroadcastChannel de mentira: entrega a las otras pestañas, no a la que manda. */
function bus() {
  const abiertos = new Set();

  return () => {
    const oyentes = new Set();
    const canal = {
      postMessage: (data) => {
        abiertos.forEach((otro) => {
          if (otro !== canal) {
            setTimeout(() => otro.oyentes.forEach((o) => o({ data })), 0);
          }
        });
      },
      addEventListener: (tipo, oyente) => oyentes.add(oyente),
      removeEventListener: (tipo, oyente) => oyentes.delete(oyente),
      close: () => abiertos.delete(canal),
      oyentes,
    };
    abiertos.add(canal);

    return canal;
  };
}

/** Web Locks de mentira: uno a la vez por nombre, en orden de llegada. */
function candados() {
  const colas = {};

  return {
    request: (nombre, fn) => {
      const antes = colas[nombre] || Promise.resolve();
      const ahora = antes.then(() => fn());
      colas[nombre] = ahora.catch(() => {});

      return ahora;
    },
  };
}

function pestanas({ conLocks = true, conCanal = true } = {}) {
  const locks = conLocks ? candados() : null;
  const canal = conCanal ? bus() : () => null;
  const crear = () => {
    const s = crearSesion({ almacen: () => localStorage, candados: () => locks, canal, ventana: () => null });
    s.conectar();

    return s;
  };

  return [crear(), crear()];
}

beforeEach(() => {
  localStorage.setItem('cursos.refresco', 'r0');
});

describe('dos pestañas con la misma sesión', () => {
  it.each([
    ['con Web Locks', { conLocks: true }],
    ['sin Web Locks (candado en localStorage)', { conLocks: false }],
  ])('refrescan a la vez sin que cuente como reuso, %s', async (nombre, opciones) => {
    const srv = servidor();
    const [a, b] = pestanas(opciones);

    const [ta, tb] = await Promise.all([a.tokenDeAcceso(), b.tokenDeAcceso()]);

    expect(srv.reusos).toBe(0);
    expect(ta).toBe('a1');
    // La que esperó el candado usa el acceso que trajo la otra: un solo refresco.
    expect(tb).toBe('a1');
    expect(srv.pedidos).toEqual(['r0']);
    expect(localStorage.getItem('cursos.refresco')).toBe('r1');
    expect(srv.accesos.has(ta)).toBe(true);
  });

  it('sin canal, la segunda refresca con el refresco nuevo, nunca con el usado', async () => {
    const srv = servidor();
    const [a, b] = pestanas({ conCanal: false, conLocks: false });

    const [ta, tb] = await Promise.all([a.tokenDeAcceso(), b.tokenDeAcceso()]);

    expect(srv.reusos).toBe(0);
    expect(srv.pedidos).toEqual(['r0', 'r1']);
    expect([ta, tb].sort()).toEqual(['a1', 'a2']);
    expect(localStorage.getItem('cursos.refresco')).toBe('r2');
  });

  it('cuando una refresca, la otra toma el acceso nuevo (el viejo quedó revocado)', async () => {
    const srv = servidor();
    const [a, b] = pestanas();
    expect(await a.tokenDeAcceso()).toBe('a1');
    await dormir(5);

    // La API le rechaza a la pestaña B un token que ya no sirve…
    const nuevo = await b.refrescar('a0');

    // …y B usa el que trajo A, sin gastar otro refresco.
    expect(nuevo).toBe('a1');
    expect(srv.pedidos).toEqual(['r0']);

    // Si la API rechaza el de ahora, sí se refresca, y A se entera.
    expect(await b.refrescar('a1')).toBe('a2');
    await dormir(5);
    expect(await a.tokenDeAcceso()).toBe('a2');
    expect(srv.pedidos).toEqual(['r0', 'r1']);
    expect(srv.reusos).toBe(0);
  });

  it('salir en una pestaña saca a las otras', async () => {
    servidor();
    const [a, b] = pestanas();
    await Promise.all([a.tokenDeAcceso(), b.tokenDeAcceso()]);
    const oyente = vi.fn();
    b.suscribir(oyente);

    await a.cerrarSesion();
    await dormir(5);

    expect(oyente).toHaveBeenCalledWith(false);
    expect(await b.tokenDeAcceso()).toBeNull();
  });

  it('si otra pestaña dejó un refresco nuevo mientras viajaba el pedido, prueba con ese', async () => {
    let llamadas = 0;
    global.fetch = vi.fn(async (url, opciones) => {
      llamadas += 1;

      if (opciones.body.get('refresh_token') === 'r0') {
        // Otra pestaña (sin coordinación) rotó primero.
        localStorage.setItem('cursos.refresco', 'r1');
        return { ok: false, status: 400, json: async () => ({ error: 'invalid_grant' }) };
      }

      return { ok: true, status: 200, json: async () => ({ access_token: 'a2', refresh_token: 'r2', expires_in: 3600 }) };
    });
    const [a] = pestanas();

    expect(await a.tokenDeAcceso()).toBe('a2');
    expect(llamadas).toBe(2);
    expect(localStorage.getItem('cursos.refresco')).toBe('r2');
  });

  it('un mensaje raro o vencido del canal no cambia nada', async () => {
    const abrir = bus();
    const s = crearSesion({ almacen: () => localStorage, candados: () => candados(), canal: abrir, ventana: () => null });
    s.conectar();
    const otro = abrir();
    servidor();

    otro.postMessage(null);
    otro.postMessage({ tipo: 'acceso', token: 'viejo', venceEn: Date.now() - 1000 });
    otro.postMessage({ tipo: 'acceso', token: 42, venceEn: Date.now() + 100000 });
    await dormir(5);

    expect(await s.tokenDeAcceso()).toBe('a1');
  });

  it('sin BroadcastChannel, la salida se nota por el evento storage', async () => {
    servidor();
    const s = crearSesion({ almacen: () => localStorage, candados: () => candados(), canal: () => null });
    const desconectar = s.conectar();
    await s.tokenDeAcceso();
    const oyente = vi.fn();
    s.suscribir(oyente);

    window.dispatchEvent(new StorageEvent('storage', { key: 'otra.cosa', newValue: null }));
    expect(oyente).not.toHaveBeenCalled();

    localStorage.removeItem('cursos.refresco');
    window.dispatchEvent(new StorageEvent('storage', { key: 'cursos.refresco', newValue: null }));
    expect(oyente).toHaveBeenCalledWith(false);

    desconectar();
  });
});

describe('candado en localStorage', () => {
  it('de a uno: el segundo entra cuando el primero termina', async () => {
    const orden = [];
    const tarea = (nombre) => async () => {
      orden.push(`${nombre}:entra`);
      await dormir(30);
      orden.push(`${nombre}:sale`);

      return nombre;
    };

    const r = await Promise.all([
      conCandadoLocal(localStorage, tarea('a'), { paso: 5 }),
      conCandadoLocal(localStorage, tarea('b'), { paso: 5 }),
    ]);

    expect(r).toEqual(['a', 'b']);
    expect(orden[1]).toBe(`${orden[0].split(':')[0]}:sale`);
    expect(localStorage.getItem('cursos.refresco.candado')).toBeNull();
  });

  it('un candado vencido (la pestaña se cerró) se toma', async () => {
    localStorage.setItem('cursos.refresco.candado', JSON.stringify({ id: 'otra', hasta: Date.now() - 1 }));

    expect(await conCandadoLocal(localStorage, async () => 'listo', { paso: 1 })).toBe('listo');
  });

  it('si queda trabado, deja de esperar en vez de colgar la pestaña', async () => {
    localStorage.setItem('cursos.refresco.candado', JSON.stringify({ id: 'otra', hasta: Date.now() + 60000 }));

    expect(await conCandadoLocal(localStorage, async () => 'siguió', { paso: 1, espera: 10 })).toBe('siguió');
    // No suelta un candado que no es suyo.
    expect(JSON.parse(localStorage.getItem('cursos.refresco.candado')).id).toBe('otra');
  });

  it('un candado ilegible cuenta como libre', async () => {
    localStorage.setItem('cursos.refresco.candado', '{roto');

    expect(await conCandadoLocal(localStorage, async () => 'ok', { paso: 1 })).toBe('ok');
  });
});
