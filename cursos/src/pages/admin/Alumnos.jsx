import React, { useEffect, useState } from 'react';
import { useSearchParams } from 'react-router';
import { ClipboardList, FileSpreadsheet } from 'lucide-react';
import { api } from '../../api/cliente';
import { descargar } from './Materiales';
import { BOTON_SECUNDARIO } from './estilos';
import RespuestasDelAlumno from './RespuestasDelAlumno';

const ESTADOS = { vigente: 'Vigente', vencido: 'Vencido', revocado: 'Revocado' };
const ORIGENES = { compra: 'Compra', gratis: 'Gratis', regalo: 'Regalo', manual: 'Manual' };

function fecha(valor) {
  if (!valor) {
    return null;
  }

  const [dia] = String(valor).split(' ');
  const [a, m, d] = dia.split('-');

  return `${d}/${m}/${a}`;
}

/** Cómo le fue en una evaluación: aprobada, sin hacer, no aprobada o sin intentos. */
function ResultadoDeEvaluacion({ evaluacion, alHabilitar }) {
  const intentos = evaluacion.permitidos === null
    ? `${evaluacion.intentos} ${evaluacion.intentos === 1 ? 'intento' : 'intentos'}`
    : `${evaluacion.intentos} de ${evaluacion.permitidos} intentos`;
  let estado;
  let color;

  if (evaluacion.aprobado) {
    estado = `Aprobada · ${evaluacion.mejor_puntaje}%`;
    color = 'text-verde-oscuro bg-verde-claro';
  } else if (evaluacion.bloqueado) {
    estado = `Sin intentos · ${evaluacion.mejor_puntaje}%`;
    color = 'text-red-700 bg-red-50';
  } else if (evaluacion.intentos > 0) {
    estado = `No aprobada · ${evaluacion.mejor_puntaje}%`;
    color = 'text-amber-900 bg-amber-50';
  } else {
    estado = 'Sin hacer';
    color = 'text-tinta-media bg-papel-hueso';
  }

  return (
    <li className="space-y-1">
      <span className="block text-xs text-tinta-media">{evaluacion.titulo}</span>
      <span className={`inline-block text-xs font-semibold px-2 py-0.5 rounded-full ${color}`}>{estado}</span>
      {evaluacion.intentos > 0 && <span className="ml-2 text-xs text-tinta-suave">{intentos}</span>}
      {evaluacion.bloqueado && (
        <button type="button" className="block min-h-[44px] text-xs font-semibold text-verde-oscuro hover:underline" onClick={alHabilitar}>
          Habilitar un intento más
        </button>
      )}
    </li>
  );
}

/**
 * Quiénes tienen (o tuvieron) el curso, con su avance y sus evaluaciones, y
 * el Excel. Desde cada uno se abre el detalle de lo que contestó; el alumno
 * abierto va en la dirección (&alumno=), como la solapa, para poder volver.
 */
function Alumnos({ curso }) {
  const [alumnos, setAlumnos] = useState(null);
  const [error, setError] = useState(null);
  const [params, setParams] = useSearchParams();
  const elegidoId = params.get('alumno');

  const verRespuestas = (alumno) => {
    const nuevos = new URLSearchParams(params);

    if (alumno) {
      nuevos.set('alumno', String(alumno.user_id));
    } else {
      nuevos.delete('alumno');
    }

    setParams(nuevos);
  };

  useEffect(() => {
    api('cursos/admin/alumnos.php', { query: { course_id: curso.id } })
      .then((r) => setAlumnos(r.alumnos))
      .catch((e) => setError(e.message));
  }, [curso.id]);

  /** Le da un intento más en una evaluación y actualiza la fila (todas las del mismo alumno). */
  const habilitar = async (alumno, evaluacion) => {
    setError(null);

    try {
      const { estado } = await api('cursos/admin/intentos.php', {
        method: 'POST',
        body: { cuestionario_id: evaluacion.cuestionario_id, user_id: alumno.user_id, cantidad: 1 },
      });
      setAlumnos((lista) => lista.map((a) => (a.user_id !== alumno.user_id ? a : {
        ...a,
        evaluaciones: a.evaluaciones.map((e) => (e.cuestionario_id === evaluacion.cuestionario_id ? { ...e, ...estado } : e)),
      })));
    } catch (e) {
      setError(e.message);
    }
  };

  const exportar = () => descargar('cursos/admin/alumnos.php', { course_id: curso.id, formato: 'excel' }, `alumnos-${curso.slug}.xlsx`)
    .catch((e) => setError(e.message));

  if (error && alumnos === null) {
    return <p role="alert" className="text-sm font-semibold text-red-700">{error}</p>;
  }

  if (alumnos === null) {
    return <p className="text-sm text-tinta-media">Cargando…</p>;
  }

  if (alumnos.length === 0) {
    return <p className="text-sm text-tinta-media">Todavía nadie tiene este curso.</p>;
  }

  const elegido = elegidoId ? alumnos.find((a) => String(a.user_id) === elegidoId) : null;

  if (elegido) {
    return <RespuestasDelAlumno curso={curso} alumno={elegido} alVolver={() => verRespuestas(null)} />;
  }

  const conEvaluaciones = alumnos.some((a) => (a.evaluaciones && a.evaluaciones.length) || (a.preguntas && a.preguntas.total));
  // En el celular cada fila es una tarjeta y cada dato lleva su rótulo
  // (data-rotulo); desde sm es una tabla común.
  const celda = 'flex justify-between gap-4 py-0.5 sm:table-cell sm:px-4 sm:py-2 '
    + 'before:content-[attr(data-rotulo)] before:font-semibold before:text-tinta-media sm:before:content-none';

  return (
    <div className="space-y-4">
      {error && <p role="alert" className="text-sm font-semibold text-red-700">{error}</p>}
      <div className="flex flex-wrap items-center justify-between gap-3">
        <p className="text-sm text-tinta-media">
          {alumnos.filter((a) => a.estado === 'vigente').length} con acceso vigente de {alumnos.length}.
        </p>
        <button type="button" className={BOTON_SECUNDARIO} onClick={exportar}>
          <FileSpreadsheet className="w-4 h-4" aria-hidden="true" />
          Bajar Excel
        </button>
      </div>

      <div className="rounded-2xl border border-borde sm:overflow-x-auto">
        <table className="block sm:table w-full text-sm">
          <thead className="hidden sm:table-header-group bg-papel-hueso text-left text-tinta-media">
            <tr>
              <th className="px-4 py-2 font-semibold">Alumno</th>
              <th className="px-4 py-2 font-semibold">Estado</th>
              <th className="px-4 py-2 font-semibold">Desde</th>
              <th className="px-4 py-2 font-semibold">Hasta</th>
              <th className="px-4 py-2 font-semibold">Avance</th>
              {conEvaluaciones && <th className="px-4 py-2 font-semibold">Evaluaciones</th>}
            </tr>
          </thead>
          <tbody className="block sm:table-row-group divide-y divide-borde">
            {alumnos.map((a) => (
              <tr key={a.id} className="block sm:table-row px-4 py-3 sm:p-0">
                <td className="block pb-1 sm:table-cell sm:px-4 sm:py-2 min-w-0 break-words">
                  <span className="block font-semibold text-tinta">{a.nombre || a.email}</span>
                  <span className="block text-tinta-suave">{a.email}</span>
                </td>
                <td className={celda} data-rotulo="Estado">{ESTADOS[a.estado] || a.estado} · {ORIGENES[a.origen] || a.origen}</td>
                <td className={celda} data-rotulo="Desde">{fecha(a.otorgado_en)}</td>
                <td className={celda} data-rotulo="Hasta">{a.vence_en ? fecha(a.vence_en) : 'De por vida'}</td>
                <td className={celda} data-rotulo="Avance">{a.completadas} de {a.lecciones}</td>
                {conEvaluaciones && (
                  // En el celular el rótulo va arriba: la lista de evaluaciones no entra al costado.
                  <td data-rotulo="Evaluaciones"
                    className="block pt-2 sm:table-cell sm:px-4 sm:py-2 sm:align-top before:block before:mb-1 before:content-[attr(data-rotulo)] before:font-semibold before:text-tinta-media sm:before:content-none">
                    <ul className="space-y-2">
                      {(a.evaluaciones || []).map((e) => (
                        <ResultadoDeEvaluacion key={e.cuestionario_id} evaluacion={e} alHabilitar={() => habilitar(a, e)} />
                      ))}
                    </ul>
                    {a.preguntas && a.preguntas.total > 0 && (
                      <p className="mt-2 text-xs text-tinta-media">
                        Preguntas del video: {a.preguntas.respondidas} de {a.preguntas.total} contestadas, {a.preguntas.acertadas} bien
                      </p>
                    )}
                    <button
                      type="button"
                      className="mt-1 inline-flex items-center gap-1.5 min-h-[44px] text-xs font-semibold text-verde-oscuro hover:underline"
                      onClick={() => verRespuestas(a)}
                    >
                      <ClipboardList className="w-4 h-4" aria-hidden="true" />
                      Ver respuestas<span className="sr-only"> de {a.nombre || a.email}</span>
                    </button>
                  </td>
                )}
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </div>
  );
}

export default Alumnos;
