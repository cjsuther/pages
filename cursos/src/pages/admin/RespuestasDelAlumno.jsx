import React, { useEffect, useRef, useState } from 'react';
import { ArrowLeft, CheckCircle2, XCircle } from 'lucide-react';
import { api } from '../../api/cliente';
import { momento } from '../../video/placas';
import { BOTON_SECUNDARIO } from './estilos';

/** "2026-12-10 14:05:33" → "10/12/2026 14:05" */
export function fechaYHora(valor) {
  if (!valor) {
    return '';
  }

  const [dia, hora = ''] = String(valor).split(' ');
  const [a, m, d] = dia.split('-');

  return `${d}/${m}/${a}${hora ? ` ${hora.slice(0, 5)}` : ''}`;
}

/** Cómo se lee una respuesta: el texto de la opción, o verdadero / falso. */
export function textoDeRespuesta(pregunta, valor) {
  if (valor === null || valor === undefined) {
    return 'Sin respuesta';
  }

  if (pregunta.tipo === 'verdadero_falso' || typeof valor === 'boolean') {
    return valor ? 'Verdadero' : 'Falso';
  }

  const opciones = pregunta.opciones || [];
  const i = Number(valor);

  return opciones[i] !== undefined ? opciones[i] : `Opción ${i + 1}`;
}

/** Dónde está el cuestionario: en qué lección y, si es una placa, en qué momento del video. */
function dondeEsta(c) {
  const enElVideo = c.segundo === null || c.segundo === undefined ? 'al final' : `en ${momento(c.segundo)}`;

  if (c.tipo === 'pregunta') {
    return `Pregunta del video, ${enElVideo} · ${c.leccion_titulo}`;
  }

  // Una evaluación con momento, o del final de un video; la de una lección de evaluación no tiene.
  return c.segundo !== null && c.segundo !== undefined
    ? `Evaluación en el video, ${enElVideo} · ${c.leccion_titulo}`
    : `Evaluación · ${c.leccion_titulo}`;
}

function Pregunta({ r, numero }) {
  const Icono = r.acerto ? CheckCircle2 : XCircle;

  return (
    <li className="space-y-1 py-3">
      <p className="flex items-start gap-2 font-medium text-tinta break-words">
        <Icono className={`mt-0.5 w-4 h-4 shrink-0 ${r.acerto ? 'text-verde-oscuro' : 'text-red-700'}`} aria-hidden="true" />
        <span className="min-w-0">
          <span className="sr-only">{r.acerto ? 'Bien. ' : 'Mal. '}</span>
          {numero}. {r.modificada ? 'Esta pregunta se cambió después: no tenemos su texto.' : r.enunciado}
        </span>
      </p>
      <dl className="ml-6 grid grid-cols-[auto_minmax(0,1fr)] gap-x-3 gap-y-0.5 text-sm">
        <dt className="text-tinta-media">Eligió</dt>
        <dd className="break-words text-tinta">{textoDeRespuesta(r, r.respuesta)}</dd>
        {!r.modificada && r.respuesta_correcta !== null && r.respuesta_correcta !== undefined && (
          <>
            <dt className="text-tinta-media">Correcta</dt>
            <dd className="break-words text-tinta">{textoDeRespuesta(r, r.respuesta_correcta)}</dd>
          </>
        )}
        <dt className="text-tinta-media">Resultado</dt>
        <dd className={r.acerto ? 'font-semibold text-verde-oscuro' : 'font-semibold text-red-700'}>{r.acerto ? 'Acertó' : 'No acertó'}</dd>
      </dl>
    </li>
  );
}

function Intento({ intento, esPregunta, abierto }) {
  let resultado;

  if (esPregunta) {
    resultado = intento.aprobado ? 'Acertó' : 'No acertó';
  } else {
    resultado = `${intento.puntaje} % · ${intento.aprobado ? 'Aprobado' : 'No aprobado'}`;
  }

  return (
    <details open={abierto} className="group rounded-xl border border-borde">
      <summary className="flex flex-wrap items-center gap-x-3 gap-y-1 min-h-[44px] px-4 py-2 cursor-pointer text-sm">
        <span className="font-semibold text-tinta">Intento {intento.numero}</span>
        <span className="text-tinta-media">{fechaYHora(intento.fecha)}</span>
        <span className={`font-semibold ${intento.aprobado ? 'text-verde-oscuro' : 'text-red-700'}`}>{resultado}</span>
        {!esPregunta && <span className="text-tinta-media">({intento.correctas} de {intento.total} bien)</span>}
      </summary>
      <ol className="divide-y divide-borde px-4">
        {intento.respuestas.map((r, i) => <Pregunta key={`${r.pregunta_id}-${i}`} r={r} numero={i + 1} />)}
      </ol>
    </details>
  );
}

/**
 * Lo que contestó un alumno en cada pregunta del video y evaluación del
 * curso: intento por intento, y en cada uno, pregunta por pregunta.
 */
function RespuestasDelAlumno({ curso, alumno, alVolver }) {
  const [cuestionarios, setCuestionarios] = useState(null);
  const [error, setError] = useState(null);
  const titulo = useRef(null);

  useEffect(() => {
    let activo = true;
    setCuestionarios(null);
    setError(null);

    api('cursos/admin/respuestas.php', { query: { course_id: curso.id, user_id: alumno.user_id } })
      .then((r) => { if (activo) setCuestionarios(r.cuestionarios); })
      .catch((e) => { if (activo) setError(e.message); });

    return () => { activo = false; };
  }, [curso.id, alumno.user_id]);

  // Al abrir, el foco va al título: para el teclado y los lectores de pantalla.
  useEffect(() => {
    if (titulo.current) {
      titulo.current.focus();
    }
  }, [alumno.user_id]);

  const nombre = alumno.nombre || alumno.email;

  return (
    <section aria-labelledby="respuestas-titulo" className="space-y-5">
      <button type="button" className={`${BOTON_SECUNDARIO} w-full sm:w-auto`} onClick={alVolver}>
        <ArrowLeft className="w-4 h-4" aria-hidden="true" />
        Volver a la lista
      </button>
      <header>
        <h2 id="respuestas-titulo" ref={titulo} tabIndex={-1} className="text-xl font-bold text-tinta break-words focus:outline-none">
          Respuestas de {nombre}
        </h2>
        {alumno.nombre && <p className="text-sm text-tinta-suave break-words">{alumno.email}</p>}
      </header>

      {error && <p role="alert" className="text-sm font-semibold text-red-700">{error}</p>}
      {!error && cuestionarios === null && <p className="text-sm text-tinta-media">Cargando…</p>}
      {cuestionarios && cuestionarios.length === 0 && (
        <p className="text-sm text-tinta-media">Este curso no tiene preguntas ni evaluaciones.</p>
      )}

      {cuestionarios && cuestionarios.map((c) => {
        const esPregunta = c.tipo === 'pregunta';

        return (
          <section key={c.cuestionario_id} aria-label={c.titulo || c.leccion_titulo} className="space-y-3 rounded-2xl border border-borde p-4 sm:p-5">
            <div>
              <h3 className="font-semibold text-tinta break-words">{c.titulo || c.leccion_titulo}</h3>
              <p className="text-xs text-tinta-media break-words">{dondeEsta(c)}</p>
            </div>
            {c.intentos.length === 0 ? (
              <p className="text-sm text-tinta-media">Todavía no la contestó.</p>
            ) : (
              <div className="space-y-2">
                {c.intentos.map((intento, i) => (
                  <Intento
                    key={intento.numero}
                    intento={intento}
                    esPregunta={esPregunta}
                    abierto={i === c.intentos.length - 1}
                  />
                ))}
              </div>
            )}
          </section>
        );
      })}
    </section>
  );
}

export default RespuestasDelAlumno;
