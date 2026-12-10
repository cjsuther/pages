import React, { useEffect, useState } from 'react';
import { ClipboardCheck, HelpCircle, Pencil, Plus, Trash2, X } from 'lucide-react';
import { api } from '../../api/cliente';
import { aSegundos, momento } from '../../video/placas';
import { BOTON, BOTON_ICONO, BOTON_SECUNDARIO, CAMPO, ETIQUETA } from './estilos';

export const MINIMO_POR_DEFECTO = 70;
export const REINTENTOS_POR_DEFECTO = 3;

function preguntaNueva(tipo = 'opcion_multiple') {
  return tipo === 'verdadero_falso'
    ? { tipo, enunciado: '', correcta: true, explicacion: '', mostrar_correcta: true }
    : { tipo, enunciado: '', opciones: ['', ''], correcta: 0, explicacion: '', mostrar_correcta: true };
}

/** El formulario a partir de un cuestionario guardado (o uno nuevo). */
function formularioDe(cuestionario, esLeccionDeEvaluacion) {
  if (!cuestionario) {
    return {
      tipo: esLeccionDeEvaluacion ? 'evaluacion' : 'pregunta',
      alFinal: false,
      momento: '',
      titulo: '',
      minimo: String(MINIMO_POR_DEFECTO),
      reintentos: String(REINTENTOS_POR_DEFECTO),
      ilimitados: false,
      preguntas: [preguntaNueva()],
    };
  }

  return {
    tipo: cuestionario.tipo,
    alFinal: cuestionario.segundo === null,
    momento: cuestionario.segundo === null ? '' : momento(cuestionario.segundo),
    titulo: cuestionario.titulo || '',
    minimo: String(cuestionario.minimo_aprobacion),
    reintentos: cuestionario.reintentos === null ? String(REINTENTOS_POR_DEFECTO) : String(cuestionario.reintentos),
    ilimitados: cuestionario.reintentos === null,
    preguntas: cuestionario.preguntas.map((p) => ({
      tipo: p.tipo,
      enunciado: p.enunciado,
      opciones: p.opciones ? [...p.opciones] : undefined,
      correcta: p.correcta,
      explicacion: p.explicacion || '',
      mostrar_correcta: p.mostrar_correcta !== false,
    })),
  };
}

/** Lo que se manda a cursos/admin/cuestionarios.php, o un error para mostrar. */
export function cuerpoDelFormulario(f, esLeccionDeEvaluacion) {
  let segundo = null;

  if (!esLeccionDeEvaluacion && !f.alFinal) {
    segundo = aSegundos(f.momento);

    if (segundo === null) {
      return [null, 'Escribí el momento como minutos:segundos (por ejemplo, 3:20) o elegí "al final del video".'];
    }
  }

  const evaluacion = esLeccionDeEvaluacion || f.tipo === 'evaluacion';

  return [{
    tipo: evaluacion ? 'evaluacion' : 'pregunta',
    segundo,
    titulo: f.titulo,
    ...(evaluacion ? { minimo_aprobacion: f.minimo, reintentos: f.ilimitados ? null : f.reintentos } : {}),
    preguntas: (evaluacion ? f.preguntas : f.preguntas.slice(0, 1)).map((p) => ({
      tipo: p.tipo,
      enunciado: p.enunciado,
      ...(p.tipo === 'opcion_multiple' ? { opciones: p.opciones } : {}),
      correcta: p.correcta,
      explicacion: p.explicacion,
      mostrar_correcta: p.mostrar_correcta !== false,
    })),
  }, null];
}

/** Una pregunta del formulario: tipo, enunciado, opciones con la correcta y explicación. */
function EditorDeUnaPregunta({ pregunta, numero, alCambiar, alQuitar }) {
  const id = `pregunta-${numero}`;
  const cambiar = (cambios) => alCambiar({ ...pregunta, ...cambios });

  return (
    <fieldset className="space-y-3 rounded-xl border border-borde p-4">
      <legend className="px-1 text-sm font-semibold text-tinta">Pregunta {numero}</legend>
      <div className="flex flex-col sm:flex-row gap-2">
        <div className="flex-1">
          <label htmlFor={`${id}-enunciado`} className={ETIQUETA}>Pregunta</label>
          <textarea id={`${id}-enunciado`} className={CAMPO} value={pregunta.enunciado} maxLength={1000} required
            onChange={(e) => cambiar({ enunciado: e.target.value })} />
        </div>
        <div className="sm:w-48">
          <label htmlFor={`${id}-tipo`} className={ETIQUETA}>Tipo</label>
          <select id={`${id}-tipo`} className={CAMPO} value={pregunta.tipo}
            onChange={(e) => alCambiar({
              ...preguntaNueva(e.target.value),
              enunciado: pregunta.enunciado,
              explicacion: pregunta.explicacion,
              mostrar_correcta: pregunta.mostrar_correcta,
            })}>
            <option value="opcion_multiple">Opción múltiple</option>
            <option value="verdadero_falso">Verdadero o falso</option>
          </select>
        </div>
      </div>

      {pregunta.tipo === 'verdadero_falso' ? (
        <div className="flex gap-4 text-sm text-tinta" role="radiogroup" aria-label={`Respuesta correcta de la pregunta ${numero}`}>
          {[[true, 'Verdadero'], [false, 'Falso']].map(([v, texto]) => (
            <label key={texto} className="flex items-center gap-2">
              <input type="radio" name={`${id}-correcta`} checked={pregunta.correcta === v} onChange={() => cambiar({ correcta: v })} />
              {texto} es la correcta
            </label>
          ))}
        </div>
      ) : (
        <div className="space-y-2">
          <p className={ETIQUETA}>Opciones (marcá la correcta)</p>
          {pregunta.opciones.map((o, i) => (
            // eslint-disable-next-line react/no-array-index-key
            <div key={i} className="flex items-center gap-2">
              <input type="radio" name={`${id}-correcta`} aria-label={`La opción ${i + 1} es la correcta`}
                checked={pregunta.correcta === i} onChange={() => cambiar({ correcta: i })} />
              <input className={CAMPO} aria-label={`Opción ${i + 1} de la pregunta ${numero}`} value={o} maxLength={300} required
                onChange={(e) => cambiar({ opciones: pregunta.opciones.map((x, j) => (j === i ? e.target.value : x)) })} />
              <button type="button" className={BOTON_ICONO} aria-label={`Quitar la opción ${i + 1}`} disabled={pregunta.opciones.length <= 2}
                onClick={() => cambiar({
                  opciones: pregunta.opciones.filter((_, j) => j !== i),
                  correcta: pregunta.correcta === i ? 0 : (pregunta.correcta > i ? pregunta.correcta - 1 : pregunta.correcta),
                })}>
                <X className="w-4 h-4" aria-hidden="true" />
              </button>
            </div>
          ))}
          {pregunta.opciones.length < 8 && (
            <button type="button" className="text-sm font-semibold text-verde-oscuro hover:underline"
              onClick={() => cambiar({ opciones: [...pregunta.opciones, ''] })}>
              Agregar opción
            </button>
          )}
        </div>
      )}

      <div>
        <label htmlFor={`${id}-explicacion`} className={ETIQUETA}>Explicación (opcional)</label>
        <textarea id={`${id}-explicacion`} className={CAMPO} value={pregunta.explicacion} maxLength={2000}
          onChange={(e) => cambiar({ explicacion: e.target.value })} />
      </div>

      <label className="flex items-start gap-2 text-sm text-tinta">
        <input type="checkbox" className="mt-1" checked={pregunta.mostrar_correcta !== false}
          onChange={(e) => cambiar({ mostrar_correcta: e.target.checked })} />
        <span>
          Al terminar, mostrarle al alumno si acertó, cuál era la respuesta correcta y la explicación
          <span className="block text-xs text-tinta-media">Si no, esta pregunta sólo cuenta para el puntaje.</span>
        </span>
      </label>

      {alQuitar && (
        <button type="button" className="text-sm font-semibold text-red-700 hover:underline" onClick={alQuitar}>
          Quitar la pregunta {numero}
        </button>
      )}
    </fieldset>
  );
}

/** Alta o edición de una placa o de la evaluación de la lección. */
function FormularioDeCuestionario({ leccion, cuestionario, alGuardar, alCerrar }) {
  const esLeccionDeEvaluacion = leccion.tipo === 'evaluacion';
  const [f, setF] = useState(() => formularioDe(cuestionario, esLeccionDeEvaluacion));
  const [error, setError] = useState(null);
  const [ocupado, setOcupado] = useState(false);
  const evaluacion = esLeccionDeEvaluacion || f.tipo === 'evaluacion';
  const cambiar = (cambios) => setF((x) => ({ ...x, ...cambios }));

  const guardar = async (e) => {
    e.preventDefault();
    const [cuerpo, problema] = cuerpoDelFormulario(f, esLeccionDeEvaluacion);

    if (problema) {
      setError(problema);

      return;
    }

    setError(null);
    setOcupado(true);

    try {
      const r = cuestionario
        ? await api('cursos/admin/cuestionarios.php', { method: 'PUT', query: { id: cuestionario.id }, body: cuerpo })
        : await api('cursos/admin/cuestionarios.php', { method: 'POST', body: { leccion_id: leccion.id, ...cuerpo } });
      alGuardar(r.cuestionarios);
    } catch (err) {
      setError(err.message);
      setOcupado(false);
    }
  };

  const nombre = esLeccionDeEvaluacion ? 'evaluación' : 'placa';

  return (
    <form onSubmit={guardar} className="space-y-4 rounded-2xl border border-borde-fuerte bg-white p-5"
      aria-label={cuestionario ? `Editar ${nombre}` : `Nueva ${nombre}`}>
      {!esLeccionDeEvaluacion && (
        <div className="grid gap-4 sm:grid-cols-2">
          <div>
            <label htmlFor="placa-tipo" className={ETIQUETA}>Tipo de placa</label>
            <select id="placa-tipo" className={CAMPO} value={f.tipo} onChange={(e) => cambiar({ tipo: e.target.value })}>
              <option value="pregunta">Pregunta (contesta y sigue)</option>
              <option value="evaluacion">Evaluación obligatoria (hay que aprobarla)</option>
            </select>
          </div>
          <div>
            <label htmlFor="placa-momento" className={ETIQUETA}>¿En qué momento del video?</label>
            <input id="placa-momento" className={CAMPO} placeholder="3:20" value={f.momento} disabled={f.alFinal}
              onChange={(e) => cambiar({ momento: e.target.value })} />
            <label className="mt-2 flex items-center gap-2 text-sm text-tinta">
              <input type="checkbox" checked={f.alFinal} onChange={(e) => cambiar({ alFinal: e.target.checked })} />
              Al final del video
            </label>
          </div>
        </div>
      )}

      {evaluacion && (
        <div className="grid gap-4 sm:grid-cols-3">
          <div className="sm:col-span-3">
            <label htmlFor="evaluacion-titulo" className={ETIQUETA}>Título (opcional)</label>
            <input id="evaluacion-titulo" className={CAMPO} value={f.titulo} maxLength={200} placeholder="Parcial 1"
              onChange={(e) => cambiar({ titulo: e.target.value })} />
          </div>
          <div>
            <label htmlFor="evaluacion-minimo" className={ETIQUETA}>Mínimo para aprobar (%)</label>
            <input id="evaluacion-minimo" type="number" min="0" max="100" className={CAMPO} value={f.minimo}
              onChange={(e) => cambiar({ minimo: e.target.value })} />
          </div>
          <div>
            <label htmlFor="evaluacion-reintentos" className={ETIQUETA}>Reintentos (además del primero)</label>
            <input id="evaluacion-reintentos" type="number" min="0" max="100" className={CAMPO} value={f.reintentos}
              disabled={f.ilimitados} onChange={(e) => cambiar({ reintentos: e.target.value })} />
          </div>
          <label className="flex items-end gap-2 pb-2 text-sm text-tinta">
            <input type="checkbox" checked={f.ilimitados} onChange={(e) => cambiar({ ilimitados: e.target.checked })} />
            Reintentos ilimitados
          </label>
        </div>
      )}

      {(evaluacion ? f.preguntas : f.preguntas.slice(0, 1)).map((p, i) => (
        <EditorDeUnaPregunta
          // eslint-disable-next-line react/no-array-index-key
          key={i}
          pregunta={p}
          numero={i + 1}
          alCambiar={(nueva) => cambiar({ preguntas: f.preguntas.map((x, j) => (j === i ? nueva : x)) })}
          alQuitar={evaluacion && f.preguntas.length > 1 ? () => cambiar({ preguntas: f.preguntas.filter((_, j) => j !== i) }) : null}
        />
      ))}

      {evaluacion && f.preguntas.length < 50 && (
        <button type="button" className={BOTON_SECUNDARIO} onClick={() => cambiar({ preguntas: [...f.preguntas, preguntaNueva()] })}>
          <Plus className="w-4 h-4" aria-hidden="true" />
          Agregar pregunta
        </button>
      )}

      {evaluacion && (
        <p className="text-xs text-tinta-media">
          Quien no la apruebe no puede seguir con las lecciones que vienen después. Si se queda sin intentos, lo vas a ver
          en la lista de alumnos y le podés habilitar más.
        </p>
      )}

      {error && <p role="alert" className="text-sm font-semibold text-red-700">{error}</p>}

      <div className="flex gap-2">
        <button type="submit" className={BOTON} disabled={ocupado}>Guardar {nombre}</button>
        <button type="button" className={BOTON_SECUNDARIO} onClick={alCerrar}>Cancelar</button>
      </div>
    </form>
  );
}

/**
 * Las placas sobre el video de una lección (preguntas y evaluaciones en un
 * minuto o al final), o la evaluación de una lección de tipo evaluación.
 * Se arman con la lección ya guardada.
 */
function EditorDePreguntas({ leccion }) {
  const [lista, setLista] = useState(null);
  const [editando, setEditando] = useState(null); // id, o 'nuevo'
  const [error, setError] = useState(null);
  const [borrando, setBorrando] = useState(null);
  const esLeccionDeEvaluacion = leccion.tipo === 'evaluacion';

  useEffect(() => {
    api('cursos/admin/cuestionarios.php', { query: { leccion_id: leccion.id } })
      .then((r) => setLista(r.cuestionarios))
      .catch((e) => setError(e.message));
  }, [leccion.id]);

  const alGuardar = (cuestionarios) => {
    setLista(cuestionarios);
    setEditando(null);
  };

  const borrar = async (id) => {
    setError(null);

    try {
      setLista((await api('cursos/admin/cuestionarios.php', { method: 'DELETE', query: { id } })).cuestionarios);
    } catch (e) {
      setError(e.message);
    } finally {
      setBorrando(null);
    }
  };

  const titulo = esLeccionDeEvaluacion ? 'Preguntas de la evaluación' : 'Placas sobre el video';

  return (
    <section aria-label={titulo} className="space-y-3 rounded-2xl border border-borde bg-papel-hueso p-5">
      <header>
        <h4 className="font-semibold text-tinta">{titulo}</h4>
        <p className="text-sm text-tinta-media">
          {esLeccionDeEvaluacion
            ? 'Varias preguntas, un mínimo para aprobar y los reintentos que quieras dar.'
            : 'En el minuto que elijas el video se pausa y aparece la pregunta encima. No se puede adelantar sin contestarla.'}
        </p>
      </header>

      {error && <p role="alert" className="text-sm font-semibold text-red-700">{error}</p>}
      {lista === null && !error && <p className="text-sm text-tinta-media">Cargando…</p>}

      {lista && lista.length > 0 && (
        <ul className="divide-y divide-borde rounded-xl border border-borde bg-white">
          {lista.map((c) => (
            <li key={c.id} className="px-4 py-3">
              <div className="flex items-center gap-2 text-sm">
                {c.tipo === 'evaluacion'
                  ? <ClipboardCheck className="w-4 h-4 text-tinta-suave" aria-hidden="true" />
                  : <HelpCircle className="w-4 h-4 text-tinta-suave" aria-hidden="true" />}
                {!esLeccionDeEvaluacion && <span className="font-semibold tabular-nums text-tinta">{momento(c.segundo)}</span>}
                <span className="flex-1 text-tinta">
                  {c.tipo === 'evaluacion'
                    ? `${c.titulo || 'Evaluación'} · ${c.preguntas.length} ${c.preguntas.length === 1 ? 'pregunta' : 'preguntas'} · ${c.minimo_aprobacion}% · ${c.reintentos === null ? 'reintentos ilimitados' : `${c.reintentos} ${c.reintentos === 1 ? 'reintento' : 'reintentos'}`}`
                    : c.preguntas[0] && c.preguntas[0].enunciado}
                </span>
                <button type="button" className={BOTON_ICONO} aria-label={esLeccionDeEvaluacion ? 'Editar la evaluación' : `Editar la placa de ${momento(c.segundo)}`}
                  onClick={() => setEditando(c.id)}>
                  <Pencil className="w-4 h-4" aria-hidden="true" />
                </button>
                {borrando === c.id ? (
                  <span className="inline-flex items-center gap-1">
                    <button type="button" className="text-xs font-semibold text-red-700 hover:underline" onClick={() => borrar(c.id)}>Sí, borrar</button>
                    <button type="button" className="text-xs text-tinta-media hover:underline" onClick={() => setBorrando(null)}>No</button>
                  </span>
                ) : (
                  <button type="button" className={BOTON_ICONO} aria-label={esLeccionDeEvaluacion ? 'Borrar la evaluación' : `Borrar la placa de ${momento(c.segundo)}`}
                    onClick={() => setBorrando(c.id)}>
                    <Trash2 className="w-4 h-4" aria-hidden="true" />
                  </button>
                )}
              </div>
              {editando === c.id && (
                <div className="mt-3">
                  <FormularioDeCuestionario leccion={leccion} cuestionario={c} alGuardar={alGuardar} alCerrar={() => setEditando(null)} />
                </div>
              )}
            </li>
          ))}
        </ul>
      )}

      {lista && (editando === 'nuevo' ? (
        <FormularioDeCuestionario leccion={leccion} cuestionario={null} alGuardar={alGuardar} alCerrar={() => setEditando(null)} />
      ) : (!esLeccionDeEvaluacion || lista.length === 0) && (
        <button type="button" className={BOTON_SECUNDARIO} onClick={() => setEditando('nuevo')}>
          <Plus className="w-4 h-4" aria-hidden="true" />
          {esLeccionDeEvaluacion ? 'Armar la evaluación' : 'Agregar placa'}
        </button>
      ))}
    </section>
  );
}

export default EditorDePreguntas;
