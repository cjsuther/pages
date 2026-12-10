import React, { useState } from 'react';
import { ArrowDown, ArrowUp, ClipboardCheck, FileText, Pencil, Plus, Trash2, Video } from 'lucide-react';
import { api } from '../../api/cliente';
import EditorDeLeccion from './EditorDeLeccion';
import { BOTON, BOTON_ICONO, BOTON_SECUNDARIO, CAMPO, duracion } from './estilos';

const ESTADO_DEL_VIDEO = {
  ok: ['Se ve bien', 'text-verde-oscuro bg-verde-claro'],
  sin_verificar: ['Sin probar', 'text-tinta-media bg-papel-hueso'],
  no_disponible: ['No se ve', 'text-red-700 bg-red-50'],
};

/**
 * Cambia de lugar un elemento y guarda el orden de todos los que quedaron
 * en otra posición (el orden pasa a ser 0, 1, 2…). Devuelve la última
 * respuesta, que trae el temario actualizado.
 */
async function mover(items, indice, delta, ruta) {
  const lista = [...items];
  const destino = indice + delta;
  [lista[indice], lista[destino]] = [lista[destino], lista[indice]];
  let ultima = null;

  for (let i = 0; i < lista.length; i += 1) {
    if (lista[i].orden !== i) {
      // eslint-disable-next-line no-await-in-loop
      ultima = await api(ruta, { method: 'PUT', query: { id: lista[i].id }, body: { orden: i } });
    }
  }

  return ultima;
}

/** Un botón de borrar que pide confirmar con un segundo toque (sin diálogos del navegador). */
function Borrar({ etiqueta, alBorrar }) {
  const [seguro, setSeguro] = useState(false);

  if (seguro) {
    return (
      <span className="inline-flex items-center">
        <button type="button" className="min-h-[44px] px-2 text-sm font-semibold text-red-700 hover:underline" onClick={alBorrar}>
          Sí, borrar
        </button>
        <button type="button" className="min-h-[44px] min-w-[44px] px-2 text-sm text-tinta-media hover:underline" onClick={() => setSeguro(false)}>
          No
        </button>
      </span>
    );
  }

  return (
    <button type="button" className={BOTON_ICONO} aria-label={etiqueta} onClick={() => setSeguro(true)}>
      <Trash2 className="w-4 h-4" aria-hidden="true" />
    </button>
  );
}

/** Curso → módulos → lecciones: crear, renombrar, ordenar, editar y borrar. */
function Temario({ curso, modulos, alActualizar }) {
  const [nuevoModulo, setNuevoModulo] = useState('');
  const [editando, setEditando] = useState(null); // id de lección o `nueva-<módulo>`
  const [renombrando, setRenombrando] = useState(null); // { id, titulo }
  const [error, setError] = useState(null);

  const ejecutar = async (accion) => {
    setError(null);

    try {
      const r = await accion();

      if (r) {
        alActualizar(r);
      }
    } catch (e) {
      setError(e.message);
    }
  };

  const crearModulo = (e) => {
    e.preventDefault();
    ejecutar(async () => {
      const r = await api('cursos/admin/modulos.php', { method: 'POST', body: { course_id: curso.id, titulo: nuevoModulo } });
      setNuevoModulo('');

      return r;
    });
  };

  const renombrar = (e) => {
    e.preventDefault();
    ejecutar(async () => {
      const r = await api('cursos/admin/modulos.php', { method: 'PUT', query: { id: renombrando.id }, body: { titulo: renombrando.titulo } });
      setRenombrando(null);

      return r;
    });
  };

  const alGuardarLeccion = (r, cerrar, abrir = null) => {
    alActualizar(r);

    if (abrir) {
      setEditando(abrir);
    } else if (cerrar) {
      setEditando(null);
    }
  };

  return (
    <div className="space-y-6">
      {error && <p role="alert" className="text-sm font-semibold text-red-700">{error}</p>}

      {modulos.length === 0 && (
        <p className="text-tinta-media">Empezá por un módulo (por ejemplo, “Primeros pasos”) y después sumale lecciones.</p>
      )}

      {modulos.map((modulo, i) => (
        <section key={modulo.id} aria-label={`Módulo ${modulo.titulo}`} className="rounded-2xl border border-borde">
          {/* En el celular el título ocupa su propia línea y los botones van abajo. */}
          <header className="flex flex-wrap items-center gap-x-2 gap-y-1 px-3 sm:px-5 py-2 sm:py-3 border-b border-borde bg-papel-hueso rounded-t-2xl">
            {renombrando && renombrando.id === modulo.id ? (
              <form onSubmit={renombrar} className="flex basis-full sm:basis-0 flex-1 min-w-0 gap-2">
                <input
                  aria-label="Nuevo nombre del módulo"
                  className={CAMPO}
                  value={renombrando.titulo}
                  maxLength={200}
                  onChange={(e) => setRenombrando({ ...renombrando, titulo: e.target.value })}
                />
                <button type="submit" className={`${BOTON_SECUNDARIO} shrink-0`}>Guardar</button>
              </form>
            ) : (
              <h3 className="basis-full sm:basis-0 flex-1 min-w-0 break-words font-semibold text-tinta">{modulo.titulo}</h3>
            )}
            <div className="flex items-center ml-auto">
              <button type="button" className={BOTON_ICONO} aria-label={`Renombrar ${modulo.titulo}`} onClick={() => setRenombrando({ id: modulo.id, titulo: modulo.titulo })}>
                <Pencil className="w-4 h-4" aria-hidden="true" />
              </button>
              <button type="button" className={BOTON_ICONO} aria-label={`Subir ${modulo.titulo}`} disabled={i === 0}
                onClick={() => ejecutar(() => mover(modulos, i, -1, 'cursos/admin/modulos.php'))}>
                <ArrowUp className="w-4 h-4" aria-hidden="true" />
              </button>
              <button type="button" className={BOTON_ICONO} aria-label={`Bajar ${modulo.titulo}`} disabled={i === modulos.length - 1}
                onClick={() => ejecutar(() => mover(modulos, i, 1, 'cursos/admin/modulos.php'))}>
                <ArrowDown className="w-4 h-4" aria-hidden="true" />
              </button>
              <Borrar etiqueta={`Borrar ${modulo.titulo}`}
                alBorrar={() => ejecutar(() => api('cursos/admin/modulos.php', { method: 'DELETE', query: { id: modulo.id } }))} />
            </div>
          </header>

          <ul className="divide-y divide-borde">
            {modulo.lecciones.map((leccion, j) => (
              <li key={leccion.id} className="px-3 sm:px-5 py-2 sm:py-3">
                <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
                  <div className="flex basis-full sm:basis-0 flex-1 min-w-0 items-center gap-2">
                    {leccion.tipo === 'video' && <Video className="w-4 h-4 shrink-0 text-tinta-suave" aria-hidden="true" />}
                    {leccion.tipo === 'evaluacion' && <ClipboardCheck className="w-4 h-4 shrink-0 text-tinta-suave" aria-label="Evaluación" />}
                    {leccion.tipo !== 'video' && leccion.tipo !== 'evaluacion' && <FileText className="w-4 h-4 shrink-0 text-tinta-suave" aria-hidden="true" />}
                    <span className="flex-1 min-w-0 break-words text-sm text-tinta">
                      {leccion.titulo}
                      {leccion.vista_previa && <span className="ml-2 text-xs font-semibold text-verde-oscuro">Vista previa</span>}
                      {duracion(leccion.duracion_seg) && <span className="ml-2 text-xs text-tinta-suave">{duracion(leccion.duracion_seg)}</span>}
                    </span>
                  </div>
                  {leccion.video && ESTADO_DEL_VIDEO[leccion.video.estado] && (
                    <span title={leccion.video.mensaje || undefined}
                      className={`shrink-0 whitespace-nowrap text-xs font-semibold px-2 py-0.5 rounded-full ${ESTADO_DEL_VIDEO[leccion.video.estado][1]}`}>
                      {ESTADO_DEL_VIDEO[leccion.video.estado][0]}
                    </span>
                  )}
                  <div className="flex items-center ml-auto">
                    <button type="button" className={BOTON_ICONO} aria-label={`Editar ${leccion.titulo}`} onClick={() => setEditando(leccion.id)}>
                      <Pencil className="w-4 h-4" aria-hidden="true" />
                    </button>
                    <button type="button" className={BOTON_ICONO} aria-label={`Subir ${leccion.titulo}`} disabled={j === 0}
                      onClick={() => ejecutar(() => mover(modulo.lecciones, j, -1, 'cursos/admin/lecciones.php'))}>
                      <ArrowUp className="w-4 h-4" aria-hidden="true" />
                    </button>
                    <button type="button" className={BOTON_ICONO} aria-label={`Bajar ${leccion.titulo}`} disabled={j === modulo.lecciones.length - 1}
                      onClick={() => ejecutar(() => mover(modulo.lecciones, j, 1, 'cursos/admin/lecciones.php'))}>
                      <ArrowDown className="w-4 h-4" aria-hidden="true" />
                    </button>
                    <Borrar etiqueta={`Borrar ${leccion.titulo}`}
                      alBorrar={() => ejecutar(() => api('cursos/admin/lecciones.php', { method: 'DELETE', query: { id: leccion.id } }))} />
                  </div>
                </div>
                {editando === leccion.id && (
                  <div className="mt-3">
                    <EditorDeLeccion curso={curso} moduloId={modulo.id} leccion={leccion}
                      alGuardar={alGuardarLeccion} alCerrar={() => setEditando(null)} />
                  </div>
                )}
              </li>
            ))}
          </ul>

          <div className="px-3 sm:px-5 py-3">
            {editando === `nueva-${modulo.id}` ? (
              <EditorDeLeccion curso={curso} moduloId={modulo.id} leccion={null}
                alGuardar={alGuardarLeccion} alCerrar={() => setEditando(null)} />
            ) : (
              <button type="button" className={BOTON_SECUNDARIO} onClick={() => setEditando(`nueva-${modulo.id}`)}>
                <Plus className="w-4 h-4" aria-hidden="true" />
                Agregar lección
              </button>
            )}
          </div>
        </section>
      ))}

      <form onSubmit={crearModulo} className="flex flex-col sm:flex-row gap-2" aria-label="Nuevo módulo">
        <input
          aria-label="Título del nuevo módulo"
          className={CAMPO}
          placeholder="Título del nuevo módulo"
          value={nuevoModulo}
          maxLength={200}
          onChange={(e) => setNuevoModulo(e.target.value)}
        />
        <button type="submit" className={`${BOTON} shrink-0 whitespace-nowrap`} disabled={!nuevoModulo.trim()}>
          <Plus className="w-4 h-4" aria-hidden="true" />
          Agregar módulo
        </button>
      </form>
    </div>
  );
}

export default Temario;
