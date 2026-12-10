// Las placas sobre el video (docs/ANALISIS-CURSOS.md §6.9): preguntas y
// evaluaciones que el creador puso en un segundo del video o al final.
//
// El vigilante mira por dónde va el reproductor (lo que informan los
// adaptadores: ~cada 500 ms YouTube, ~cada 250 ms Vimeo) y, al llegar a una
// placa sin resolver, pausa y la muestra. Si el alumno adelantó más allá de
// una placa pendiente, lo vuelve a ella. La API hace lo mismo con el
// progreso (no cuenta lo visto más allá) y no completa la lección: esto es
// la experiencia, aquello la regla.

/** Segundos de margen: más allá de esto, pasar una placa es haber adelantado. */
export const MARGEN_DE_SALTO = 2;

/** Si una placa ya está resuelta para el alumno (contestada, o aprobada si es evaluación). */
export function resuelta(cuestionario) {
  return Boolean(cuestionario && cuestionario.estado && cuestionario.estado.resuelto);
}

/** 80 → "1:20"; 3725 → "1:02:05"; null → "Al final". */
export function momento(segundo) {
  if (segundo === null || segundo === undefined) {
    return 'Al final';
  }

  const s = Math.max(0, Math.floor(Number(segundo) || 0));
  const h = Math.floor(s / 3600);
  const m = Math.floor((s % 3600) / 60);
  const resto = String(s % 60).padStart(2, '0');

  return h > 0 ? `${h}:${String(m).padStart(2, '0')}:${resto}` : `${m}:${resto}`;
}

/** "1:20" → 80, "1:02:05" → 3725, "95" → 95; null si no se entiende. */
export function aSegundos(texto) {
  const limpio = String(texto === undefined || texto === null ? '' : texto).trim();

  if (!/^\d{1,5}(:\d{1,2}){0,2}$/.test(limpio)) {
    return null;
  }

  const partes = limpio.split(':').map(Number);

  if (partes.slice(1).some((p) => p > 59)) {
    return null;
  }

  return partes.reduce((total, p) => total * 60 + p, 0);
}

/**
 * @param {object} opciones
 *   placas    los cuestionarios de la lección (con segundo y estado)
 *   pausar, irA(segundos), reanudar   el reproductor
 *   mostrar   (placa | null) => void: abre o cierra la placa
 */
export function crearVigilante({ placas = [], pausar, irA, reanudar, mostrar }) {
  let pendientes = placas.filter((p) => !resuelta(p));
  let actual = null;
  let terminado = false;

  const conMomento = () => pendientes
    .filter((p) => p.segundo !== null && p.segundo !== undefined)
    .sort((a, b) => a.segundo - b.segundo);

  function abrir(placa) {
    actual = placa;
    pausar();
    mostrar(placa);
  }

  return {
    /**
     * El reproductor va por `segundos`. Devuelve true si el vigilante lo
     * frenó (hay una placa abierta): esa posición no cuenta como vista.
     */
    posicion(segundos) {
      const t = Number(segundos) || 0;

      if (actual) {
        // Con la placa abierta el video no sigue (por ejemplo, con el teclado).
        pausar();

        return true;
      }

      const placa = conMomento().find((p) => p.segundo <= t);

      if (!placa) {
        return false;
      }

      if (t > placa.segundo + MARGEN_DE_SALTO) {
        irA(placa.segundo);
      }

      abrir(placa);

      return true;
    },

    /** Terminó el video: las placas del final (o alguna que quedó). Devuelve true si abrió una. */
    fin() {
      terminado = true;

      if (actual) {
        return true;
      }

      const siguiente = conMomento()[0] || pendientes[0];

      if (!siguiente) {
        return false;
      }

      if (siguiente.segundo !== null && siguiente.segundo !== undefined) {
        // Una placa con momento que quedó sin ver: se vuelve a ese punto.
        terminado = false;
        irA(siguiente.segundo);
      }

      abrir(siguiente);

      return true;
    },

    /** El alumno resolvió la placa y sigue. */
    resolver(id) {
      pendientes = pendientes.filter((p) => p.id !== id);
      actual = null;
      mostrar(null);

      if (terminado) {
        this.fin();
      } else {
        reanudar();
      }
    },

    /** Cierra la placa sin resolverla y vuelve a ver el video desde el principio (para repasar). */
    repasar() {
      actual = null;
      terminado = false;
      mostrar(null);
      irA(0);
      reanudar();
    },

    get abierta() { return actual; },
    get pendientes() { return pendientes; },
  };
}
