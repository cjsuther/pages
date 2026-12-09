import { API_URL } from '../config';
import { tokenDeAcceso, refrescar } from '../auth/sesion';

/** Un error de la API con el mensaje para mostrar y el status. */
export class ErrorDeApi extends Error {
  constructor(mensaje, status = 0, cuerpo = null) {
    super(mensaje);
    this.name = 'ErrorDeApi';
    this.status = status;
    this.cuerpo = cuerpo;
  }
}

const SIN_SESION = 'Tu sesión terminó. Volvé a entrar con tu cuenta de Rezon.ar.';
const SIN_RED = 'No pudimos conectarnos. Revisá tu conexión y probá de nuevo.';

function url(ruta, query) {
  const params = new URLSearchParams();

  Object.entries(query || {}).forEach(([clave, valor]) => {
    if (valor !== undefined && valor !== null && valor !== '') {
      params.set(clave, String(valor));
    }
  });

  const texto = params.toString();

  return `${API_URL}/${ruta}${texto ? `?${texto}` : ''}`;
}

/**
 * Un pedido a la API de rezon.ar con el token de cursos.
 *
 * Si el token venció en el camino (401), se refresca una vez y se repite.
 *
 * @param {string} ruta    p. ej. 'cursos/admin/cursos.php'
 * @param {object} opciones
 *   method, query, body (objeto, va como JSON), archivo (FormData),
 *   crudo (true: devuelve el Blob, para descargas)
 */
export async function api(ruta, { method = 'GET', query, body, archivo, crudo = false } = {}) {
  const token = await tokenDeAcceso();

  if (!token) {
    throw new ErrorDeApi(SIN_SESION, 401);
  }

  const pedir = (conToken) => {
    const headers = { Authorization: `Bearer ${conToken}` };
    let cuerpo;

    if (archivo) {
      cuerpo = archivo;
    } else if (body !== undefined) {
      headers['Content-Type'] = 'application/json';
      cuerpo = JSON.stringify(body);
    }

    return fetch(url(ruta, query), { method, headers, body: cuerpo });
  };

  let respuesta;

  try {
    respuesta = await pedir(token);

    if (respuesta.status === 401) {
      // Si otra pestaña ya refrescó, `refrescar` devuelve el token que trajo.
      const nuevo = await refrescar(token);

      if (!nuevo) {
        throw new ErrorDeApi(SIN_SESION, 401);
      }

      respuesta = await pedir(nuevo);
    }
  } catch (e) {
    if (e instanceof ErrorDeApi) {
      throw e;
    }

    throw new ErrorDeApi(SIN_RED, 0);
  }

  if (crudo && respuesta.ok) {
    return respuesta.blob();
  }

  const cuerpo = await respuesta.json().catch(() => ({}));

  if (!respuesta.ok) {
    const mensaje = respuesta.status === 401
      ? SIN_SESION
      : (cuerpo && typeof cuerpo.error === 'string' ? cuerpo.error : 'Algo salió mal. Probá de nuevo.');

    throw new ErrorDeApi(mensaje, respuesta.status, cuerpo);
  }

  return cuerpo;
}
