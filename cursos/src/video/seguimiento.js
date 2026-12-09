// El progreso de una lección (docs/ANALISIS-CURSOS.md §6.3).
//
// El reproductor informa por dónde va; acá se guarda la posición máxima y se
// manda a la API cada ~15 s, al pausar, al terminar y al salir de la página.
// La lección queda completada al 90 % o con el evento de fin. Lo informa el
// navegador: sirve para reanudar y para la barra de avance, no como prueba.

export const CADA_MS = 15 * 1000;
export const PARTE_PARA_COMPLETAR = 0.9;

/** Si una posición ya alcanza para dar el video por visto. */
export function llegoAlFinal(segundos, duracion) {
  return Number(duracion) > 0 && Number(segundos) >= Number(duracion) * PARTE_PARA_COMPLETAR;
}

/**
 * Desde dónde retomar: donde quedó, salvo que ya lo haya terminado (o le
 * falte casi nada), que entonces empieza de nuevo.
 */
export function desdeDonde(segundosVistos, duracion, completada) {
  const visto = Math.max(0, Math.floor(Number(segundosVistos) || 0));

  if (visto < 5) {
    return 0;
  }

  if (completada || (Number(duracion) > 0 && visto >= Number(duracion) - 10)) {
    return 0;
  }

  return visto;
}

/**
 * @param {object} opciones
 *   enviar      ({ segundos, completada }) => Promise; lo manda a la API
 *   inicial     segundos ya vistos (lo que dijo la API)
 *   completada  si ya estaba completada
 *   duracion    la que guardó el editor (la del reproductor la reemplaza)
 *   alCompletar () => void, una vez, cuando se completa ahora
 *   cadaMs, ahora  para los tests
 */
export function crearSeguimiento({
  enviar, inicial = 0, completada = false, duracion = null, alCompletar = () => {}, cadaMs = CADA_MS, ahora = () => Date.now(),
}) {
  let maximo = Math.max(0, Math.floor(Number(inicial) || 0));
  let enviado = maximo;
  let completa = Boolean(completada);
  let completaEnviada = completa;
  let dur = Number(duracion) > 0 ? Number(duracion) : null;
  let ultimoEnvio = ahora();
  let enCurso = null;

  function mandar() {
    if (maximo <= enviado && completa === completaEnviada) {
      return enCurso || Promise.resolve();
    }

    const datos = { segundos: maximo, completada: completa };
    ultimoEnvio = ahora();

    const pedido = Promise.resolve(enviar(datos))
      .then(() => {
        enviado = Math.max(enviado, datos.segundos);
        completaEnviada = completaEnviada || datos.completada;
      })
      .catch(() => {
        // Se reintenta en el próximo envío: lo pendiente sigue pendiente.
      });
    enCurso = pedido.finally(() => {
      if (enCurso === pedido) {
        enCurso = null;
      }
    });

    return pedido;
  }

  function completar() {
    if (!completa) {
      completa = true;
      alCompletar();
    }
  }

  return {
    /** El reproductor dice por dónde va. */
    posicion(segundos, duracionDelReproductor) {
      if (Number(duracionDelReproductor) > 0) {
        dur = Number(duracionDelReproductor);
      }

      const s = Math.floor(Number(segundos) || 0);

      if (s > maximo) {
        maximo = s;
      }

      if (!completa && llegoAlFinal(maximo, dur)) {
        completar();
        return mandar();
      }

      if (ahora() - ultimoEnvio >= cadaMs) {
        return mandar();
      }

      return Promise.resolve();
    },

    /** Al pausar, se guarda ya. */
    pausa(segundos) {
      this.posicion(segundos);

      return mandar();
    },

    /** Terminó el video (o el alumno marcó una lección de texto). */
    fin() {
      if (dur && maximo < dur) {
        maximo = Math.floor(dur);
      }

      completar();

      return mandar();
    },

    /** Lo que haya pendiente (al salir de la lección). */
    guardar: mandar,

    get maximo() { return maximo; },
    get completada() { return completa; },
  };
}
