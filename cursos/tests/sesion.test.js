import { createHash } from 'node:crypto';
import { vi } from 'vitest';
import {
  cerrarSesion, completarLogin, hayRefresco, iniciarLogin, navegador, refrescar, rutaSegura, suscribir, tokenDeAcceso,
} from '../src/auth/sesion';
import { aleatorio, desafioS256 } from '../src/auth/pkce';
import { api, ErrorDeApi } from '../src/api/cliente';
import { conSesion, reiniciar, simularApi } from './ayudantes';

beforeEach(reiniciar);

describe('PKCE', () => {
  it('genera textos aleatorios aptos para URL', () => {
    const a = aleatorio(32);
    expect(a).toMatch(/^[A-Za-z0-9_-]{43}$/);
    expect(aleatorio(32)).not.toBe(a);
  });

  it('el desafío es el SHA-256 en base64url sin relleno, como lo calcula el servidor', async () => {
    // El mismo valor da OAuth::pkceCoincide en PHP y `openssl dgst -sha256`.
    const verificador = 'dBjftJeZ4CVP-mJ92K1qUdTn0Z0VWEbx5D9twpNQFS8';
    const esperado = createHash('sha256').update(verificador).digest('base64url');

    expect(await desafioS256(verificador)).toBe(esperado);
    expect(esperado).toBe('AKPJf4AQtFaHP6nTF9WjXKQ2u_Wjhc5FxZAJnSDAm88');
  });
});

describe('entrar con rezon.ar', () => {
  it('manda a autorizar con PKCE, alcance y recurso de cursos', async () => {
    const ir = vi.spyOn(navegador, 'ir').mockImplementation(() => {});

    await iniciarLogin('/admin/cursos/3');

    const url = new URL(ir.mock.calls[0][0]);
    expect(url.origin + url.pathname).toBe('https://rezon.ar/oauth/authorize');
    expect(url.searchParams.get('client_id')).toBe('cursos');
    expect(url.searchParams.get('response_type')).toBe('code');
    expect(url.searchParams.get('code_challenge_method')).toBe('S256');
    expect(url.searchParams.get('scope')).toBe('cursos');
    expect(url.searchParams.get('resource')).toBe('https://cursos.rezon.ar');
    expect(url.searchParams.get('redirect_uri')).toBe(`${window.location.origin}/auth/vuelta`);

    const guardado = JSON.parse(sessionStorage.getItem('cursos.pedido-de-entrada'));
    expect(guardado.estado).toBe(url.searchParams.get('state'));
    expect(guardado.volverA).toBe('/admin/cursos/3');
    expect(await desafioS256(guardado.verificador)).toBe(url.searchParams.get('code_challenge'));
  });

  it('nunca vuelve a otro sitio', () => {
    expect(rutaSegura('/admin')).toBe('/admin');
    expect(rutaSegura('//evil.example')).toBe('/');
    expect(rutaSegura('/\\evil.example')).toBe('/');
    expect(rutaSegura('https://evil.example')).toBe('/');
    expect(rutaSegura(null)).toBe('/');
  });

  async function pedidoGuardado(volverA = '/admin') {
    vi.spyOn(navegador, 'ir').mockImplementation(() => {});
    await iniciarLogin(volverA);

    return JSON.parse(sessionStorage.getItem('cursos.pedido-de-entrada'));
  }

  it('canjea el código y deja la sesión: el acceso en memoria, el refresco guardado', async () => {
    const { estado, verificador } = await pedidoGuardado();
    const pedidos = simularApi({
      'POST oauth/token.php': { body: { access_token: 'acceso-1', refresh_token: 'refresco-1', expires_in: 3600 } },
    });
    const oyente = vi.fn();
    suscribir(oyente);

    const destino = await completarLogin(new URLSearchParams({ code: 'codigo', state: estado }));

    expect(destino).toBe('/admin');
    const campos = pedidos[0].opciones.body;
    expect(campos.get('grant_type')).toBe('authorization_code');
    expect(campos.get('code_verifier')).toBe(verificador);
    expect(campos.get('client_id')).toBe('cursos');
    expect(localStorage.getItem('cursos.refresco')).toBe('refresco-1');
    expect(Object.values(localStorage).join()).not.toContain('acceso-1');
    expect(await tokenDeAcceso()).toBe('acceso-1');
    expect(oyente).toHaveBeenCalledWith(true);
    expect(sessionStorage.getItem('cursos.pedido-de-entrada')).toBeNull();
  });

  it('rechaza un state que no es el de esta pestaña', async () => {
    await pedidoGuardado();
    const pedidos = simularApi();

    await expect(completarLogin(new URLSearchParams({ code: 'c', state: 'otro' }))).rejects.toThrow('no es de esta pestaña');
    expect(pedidos).toHaveLength(0);
  });

  it('sin pedido guardado tampoco sigue', async () => {
    await expect(completarLogin(new URLSearchParams({ code: 'c', state: 'x' }))).rejects.toThrow('Probá de nuevo');
  });

  it('si rezon.ar devuelve un error lo dice', async () => {
    await pedidoGuardado();
    await expect(completarLogin(new URLSearchParams({ error: 'access_denied' }))).rejects.toThrow('No pudimos entrar');
  });

  it('si el canje falla no queda sesión', async () => {
    const { estado } = await pedidoGuardado();
    simularApi({ 'POST oauth/token.php': { status: 400, body: { error: 'invalid_grant' } } });

    await expect(completarLogin(new URLSearchParams({ code: 'c', state: estado }))).rejects.toThrow('No pudimos terminar');
    expect(hayRefresco()).toBe(false);
  });
});

describe('refresco y salida', () => {
  it('sin nada guardado no hay sesión', async () => {
    simularApi();
    expect(await tokenDeAcceso()).toBeNull();
  });

  it('pide un acceso con el refresco guardado, una sola vez aunque lo pidan juntos', async () => {
    conSesion();
    const pedidos = simularApi();

    const [a, b] = await Promise.all([tokenDeAcceso(), tokenDeAcceso()]);

    expect(a).toBe('acceso-nuevo');
    expect(b).toBe('acceso-nuevo');
    expect(pedidos).toHaveLength(1);
    expect(pedidos[0].opciones.body.get('refresh_token')).toBe('refresco-guardado');
    expect(localStorage.getItem('cursos.refresco')).toBe('refresco-nuevo');

    // Ya en memoria: no vuelve a pedir.
    expect(await tokenDeAcceso()).toBe('acceso-nuevo');
    expect(pedidos).toHaveLength(1);
  });

  it('usa el candado entre pestañas si el navegador lo tiene', async () => {
    conSesion();
    simularApi();
    const request = vi.fn((nombre, fn) => fn());
    Object.defineProperty(navigator, 'locks', { value: { request }, configurable: true });

    try {
      expect(await refrescar()).toBe('acceso-nuevo');
      expect(request).toHaveBeenCalledWith('cursos.refresco', expect.any(Function));
    } finally {
      delete navigator.locks;
    }
  });

  it('un refresco rechazado cierra la sesión', async () => {
    conSesion();
    simularApi({ 'POST oauth/token.php': { status: 400, body: { error: 'invalid_grant' } } });
    const oyente = vi.fn();
    suscribir(oyente);

    expect(await refrescar()).toBeNull();
    expect(hayRefresco()).toBe(false);
    expect(oyente).toHaveBeenCalledWith(false);
  });

  it.each([500, 503, 429])('un %s del servidor no cierra la sesión', async (status) => {
    conSesion();
    simularApi({ 'POST oauth/token.php': { status, body: { error: 'server_error' } } });

    expect(await refrescar()).toBeNull();
    expect(hayRefresco()).toBe(true);
  });

  it('sin red no se pierde la sesión', async () => {
    conSesion();
    global.fetch = vi.fn(() => Promise.reject(new Error('sin red')));

    expect(await refrescar()).toBeNull();
    expect(hayRefresco()).toBe(true);
  });

  it('salir revoca el refresco y olvida todo', async () => {
    conSesion();
    const pedidos = simularApi();
    await tokenDeAcceso();

    await cerrarSesion();

    const revocar = pedidos.find((p) => p.clave === 'POST oauth/revocar.php');
    expect(revocar.opciones.body.get('token')).toBe('refresco-nuevo');
    expect(revocar.opciones.body.get('client_id')).toBe('cursos');
    expect(hayRefresco()).toBe(false);
    expect(await tokenDeAcceso()).toBeNull();
  });

  it('salir sin red igual olvida la sesión', async () => {
    conSesion();
    global.fetch = vi.fn(() => Promise.reject(new Error('sin red')));

    await cerrarSesion();

    expect(hayRefresco()).toBe(false);
  });
});

describe('cliente de la API', () => {
  it('sin sesión ni pregunta', async () => {
    const pedidos = simularApi();

    await expect(api('cursos/admin/paginas.php')).rejects.toMatchObject({ status: 401 });
    expect(pedidos).toHaveLength(0);
  });

  it('manda el token de cursos, el query y el cuerpo en JSON', async () => {
    conSesion();
    const pedidos = simularApi({ 'PUT cursos/admin/cursos.php': { body: { curso: { id: 3 } } } });

    const r = await api('cursos/admin/cursos.php', { method: 'PUT', query: { id: 3, vacio: '', nada: null }, body: { titulo: 'x' } });

    expect(r).toEqual({ curso: { id: 3 } });
    const pedido = pedidos.find((p) => p.clave === 'PUT cursos/admin/cursos.php');
    expect(pedido.url.search).toBe('?id=3');
    expect(pedido.opciones.headers.Authorization).toBe('Bearer acceso-nuevo');
    expect(pedido.opciones.headers['Content-Type']).toBe('application/json');
    expect(pedido.opciones.body).toBe('{"titulo":"x"}');
  });

  it('si el token venció en el camino, lo refresca y repite una vez', async () => {
    conSesion();
    let veces = 0;
    const pedidos = simularApi({
      'GET cursos/admin/paginas.php': () => {
        veces += 1;
        return veces === 1 ? { status: 401, body: { error: 'Unauthorized' } } : { body: { paginas: [] } };
      },
    });

    expect(await api('cursos/admin/paginas.php')).toEqual({ paginas: [] });
    expect(pedidos.filter((p) => p.clave === 'POST oauth/token.php')).toHaveLength(2);
  });

  it('si no se puede refrescar, la sesión terminó', async () => {
    conSesion();
    let refrescos = 0;
    simularApi({
      'POST oauth/token.php': () => {
        refrescos += 1;
        return refrescos === 1
          ? { body: { access_token: 'a', refresh_token: 'r', expires_in: 3600 } }
          : { status: 400, body: { error: 'invalid_grant' } };
      },
      'GET cursos/admin/paginas.php': { status: 401, body: {} },
    });

    await expect(api('cursos/admin/paginas.php')).rejects.toThrow('Tu sesión terminó');
  });

  it('devuelve el mensaje de error del backend', async () => {
    conSesion();
    simularApi({ 'POST cursos/admin/publicar.php': { status: 409, body: { error: 'Tiene que tener una lección.' } } });

    const error = await api('cursos/admin/publicar.php', { method: 'POST', body: {} }).catch((e) => e);

    expect(error).toBeInstanceOf(ErrorDeApi);
    expect(error.message).toBe('Tiene que tener una lección.');
    expect(error.status).toBe(409);
  });

  it('un error sin cuerpo tiene un mensaje genérico', async () => {
    conSesion();
    simularApi({ 'GET cursos/admin/paginas.php': { status: 500 } });

    await expect(api('cursos/admin/paginas.php')).rejects.toThrow('Algo salió mal');
  });

  it('sin red lo dice', async () => {
    conSesion();
    simularApi({ 'GET cursos/admin/paginas.php': () => { throw new Error('caída'); } });

    await expect(api('cursos/admin/paginas.php')).rejects.toThrow('No pudimos conectarnos');
  });

  it('sube archivos como multipart y baja binarios', async () => {
    conSesion();
    const pedidos = simularApi({
      'POST cursos/admin/materiales.php': { status: 201, body: { materiales: [] } },
      'GET cursos/material.php': { archivo: 'pdf' },
    });
    const datos = new FormData();

    await api('cursos/admin/materiales.php', { method: 'POST', archivo: datos });
    const blob = await api('cursos/material.php', { query: { id: 1 }, crudo: true });

    const subida = pedidos.find((p) => p.clave === 'POST cursos/admin/materiales.php');
    expect(subida.opciones.body).toBe(datos);
    expect(subida.opciones.headers['Content-Type']).toBeUndefined();
    expect(blob).toBeInstanceOf(Blob);
  });
});
