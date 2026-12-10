import React, { useId, useState } from 'react';
import { CheckCircle2, Lock, RotateCcw, XCircle } from 'lucide-react';
import { api } from '../../api/cliente';

const VERDADERO_FALSO = [[true, 'Verdadero'], [false, 'Falso']];

/** El texto de la respuesta correcta de una pregunta. */
function textoDeLaCorrecta(pregunta, correcta) {
  if (pregunta.tipo === 'verdadero_falso') {
    return correcta ? 'Verdadero' : 'Falso';
  }

  return pregunta.opciones && pregunta.opciones[correcta] !== undefined ? pregunta.opciones[correcta] : String(correcta);
}

function intentosQueQuedan(estado) {
  if (!estado || estado.restantes === null || estado.restantes === undefined) {
    return null;
  }

  return estado.restantes === 1 ? 'Te queda 1 intento.' : `Te quedan ${estado.restantes} intentos.`;
}

/** Una pregunta con sus opciones (radios). */
function Pregunta({ pregunta, numero, valor, alElegir, deshabilitada, resultado }) {
  const nombre = useId();
  const opciones = pregunta.tipo === 'verdadero_falso'
    ? VERDADERO_FALSO
    : (pregunta.opciones || []).map((texto, i) => [i, texto]);

  return (
    <fieldset className="space-y-2">
      <legend className="mb-1 font-semibold text-tinta break-words">
        {numero ? `${numero}. ` : ''}{pregunta.enunciado}
      </legend>
      {opciones.map(([v, texto]) => (
        <label key={String(v)} className="flex min-h-[44px] cursor-pointer items-center gap-3 rounded-xl border border-borde px-3 py-2 text-sm text-tinta has-[:checked]:border-tinta has-[:checked]:bg-papel-hueso">
          <input
            className="h-5 w-5 shrink-0"
            type="radio"
            name={nombre}
            checked={valor === v}
            disabled={deshabilitada}
            onChange={() => alElegir(v)}
          />
          {texto}
        </label>
      ))}
      {resultado && (
        <div className={`rounded-xl p-3 text-sm ${resultado.correcta ? 'bg-verde-claro text-verde-oscuro' : 'bg-red-50 text-red-800'}`}>
          <p className="flex items-center gap-1.5 font-semibold">
            {resultado.correcta
              ? <CheckCircle2 className="w-4 h-4" aria-hidden="true" />
              : <XCircle className="w-4 h-4" aria-hidden="true" />}
            {resultado.correcta ? '¡Correcto!' : `No. La respuesta correcta es: ${textoDeLaCorrecta(pregunta, resultado.respuesta_correcta)}`}
          </p>
          {resultado.explicacion && <p className="mt-1 text-tinta">{resultado.explicacion}</p>}
        </div>
      )}
    </fieldset>
  );
}

/**
 * Una pregunta o una evaluación para contestar. La corrige la API
 * (cursos/responder.php): acá nunca está la respuesta correcta antes de
 * contestar.
 *
 * @param cuestionario  como lo da cursos/leccion.php (preguntas sin la correcta, estado)
 * @param alResultado   (respuesta de la API) => void, después de cada intento
 * @param alSeguir      si está, el botón para seguir cuando ya está resuelto
 * @param alRepasar     si está, el botón para volver a ver el video cuando no aprobó
 */
function Cuestionario({ cuestionario, alResultado, alSeguir, textoSeguir = 'Seguir viendo', alRepasar }) {
  const idTitulo = useId();
  const [respuestas, setRespuestas] = useState({});
  const [resultado, setResultado] = useState(null);
  const [estado, setEstado] = useState(cuestionario.estado || null);
  const [error, setError] = useState(null);
  const [enviando, setEnviando] = useState(false);

  const esEvaluacion = cuestionario.tipo === 'evaluacion';
  const preguntas = cuestionario.preguntas || [];
  const completas = preguntas.every((p) => respuestas[p.id] !== undefined);
  const resueltoAntes = !resultado && estado && estado.resuelto;
  const bloqueado = Boolean(estado && estado.bloqueado);
  const titulo = cuestionario.titulo || (esEvaluacion ? 'Evaluación' : 'Pregunta');

  const enviar = async (e) => {
    e.preventDefault();
    setError(null);
    setEnviando(true);

    try {
      const r = await api('cursos/responder.php', {
        method: 'POST',
        body: { cuestionario_id: cuestionario.id, respuestas },
      });
      setResultado(r);
      setEstado(r.estado);

      if (alResultado) {
        alResultado(r);
      }
    } catch (err) {
      // 409: ya estaba resuelta (otra pestaña); 403: sin intentos.
      if (err.cuerpo && err.cuerpo.estado) {
        setEstado(err.cuerpo.estado);

        if (alResultado && err.cuerpo.estado.resuelto) {
          alResultado({ estado: err.cuerpo.estado, aprobado: err.cuerpo.estado.aprobado, leccion_completada: false });
        }
      }

      setError(err.message);
    } finally {
      setEnviando(false);
    }
  };

  const reintentar = () => {
    setResultado(null);
    setRespuestas({});
    setError(null);
  };

  const detallePorId = {};
  ((resultado && resultado.detalle) || []).forEach((d) => { detallePorId[d.pregunta_id] = d; });
  // Quien prueba su propio curso no guarda nada: sigue de largo.
  const prueba = Boolean(resultado && resultado.guardado === false);
  const resuelto = Boolean((resultado && resultado.estado && resultado.estado.resuelto) || resueltoAntes || prueba);
  const puedeReintentar = esEvaluacion && resultado && !resultado.aprobado && !bloqueado;

  return (
    <section aria-labelledby={idTitulo} className="space-y-4 min-w-0 break-words">
      <header className="space-y-1">
        <h2 id={idTitulo} className="text-lg font-bold text-tinta">{titulo}</h2>
        {esEvaluacion && (
          <p className="text-sm text-tinta-media">
            Para aprobar necesitás {cuestionario.minimo_aprobacion}% de respuestas correctas.
            {' '}{estado && estado.permitidos === null ? 'Podés intentarlo las veces que quieras.' : intentosQueQuedan(estado)}
          </p>
        )}
      </header>

      {resueltoAntes && (
        <p className="flex items-center gap-1.5 font-semibold text-verde-oscuro">
          <CheckCircle2 className="w-5 h-5" aria-hidden="true" />
          {esEvaluacion
            ? `Ya aprobaste esta evaluación${estado.mejor_puntaje !== null ? ` (${estado.mejor_puntaje}%)` : ''}.`
            : 'Ya contestaste esta pregunta.'}
        </p>
      )}

      {!resueltoAntes && !(bloqueado && !resultado) && (
        <form onSubmit={enviar} className="space-y-5">
          {preguntas.map((p, i) => (
            <Pregunta
              key={p.id}
              pregunta={p}
              numero={preguntas.length > 1 ? i + 1 : null}
              valor={respuestas[p.id]}
              alElegir={(v) => setRespuestas((r) => ({ ...r, [p.id]: v }))}
              deshabilitada={Boolean(resultado) || enviando}
              resultado={detallePorId[p.id]}
            />
          ))}

          {!resultado && (
            <button
              type="submit"
              disabled={!completas || enviando}
              className="inline-flex items-center gap-2 bg-tinta text-white text-sm font-semibold min-h-[44px] px-5 py-2.5 rounded-full hover:bg-verde-oscuro disabled:opacity-50"
            >
              {esEvaluacion ? 'Entregar' : 'Responder'}
            </button>
          )}
        </form>
      )}

      {resultado && !esEvaluacion && preguntas.length > 0 && !detallePorId[preguntas[0].id] && (
        // La pregunta no muestra la correcta: sólo si acertó (es su puntaje).
        <p role="status" className="font-semibold text-tinta">
          {resultado.aprobado ? '¡Correcto!' : 'No es la respuesta correcta.'}
        </p>
      )}

      {resultado && esEvaluacion && (
        <div role="status" className={`rounded-2xl p-4 ${resultado.aprobado ? 'bg-verde-claro' : 'bg-papel-hueso'}`}>
          <p className="font-semibold text-tinta">
            {resultado.aprobado ? '¡Aprobaste!' : 'Esta vez no alcanzó.'}
            {' '}Acertaste {resultado.correctas} de {resultado.total} ({resultado.puntaje}%).
          </p>
          {!resultado.aprobado && !bloqueado && (
            <p className="text-sm text-tinta-media">
              {estado && estado.permitidos === null ? 'Podés volver a intentarlo.' : intentosQueQuedan(estado)}
            </p>
          )}
        </div>
      )}

      {resultado && resultado.guardado === false && (
        <p className="text-xs text-tinta-media">Estás probando tu curso: esta respuesta no se guarda.</p>
      )}

      {bloqueado && (
        <p role="alert" className="flex items-start gap-2 rounded-2xl bg-red-50 p-4 text-sm text-red-800">
          <Lock className="w-4 h-4 mt-0.5 shrink-0" aria-hidden="true" />
          Usaste todos tus intentos. Para volver a intentarlo, escribile a quien dicta el curso: puede habilitarte más.
        </p>
      )}

      {error && !bloqueado && <p role="alert" className="text-sm font-semibold text-red-700">{error}</p>}

      <div className="flex flex-wrap gap-2">
        {puedeReintentar && (
          <button type="button" onClick={reintentar}
            className="inline-flex items-center gap-2 bg-tinta text-white text-sm font-semibold min-h-[44px] px-5 py-2.5 rounded-full hover:bg-verde-oscuro">
            <RotateCcw className="w-4 h-4" aria-hidden="true" />
            Intentar de nuevo
          </button>
        )}
        {alRepasar && esEvaluacion && !resuelto && (resultado || bloqueado) && (
          <button type="button" onClick={alRepasar}
            className="inline-flex items-center gap-2 border border-borde-fuerte text-tinta text-sm font-semibold min-h-[44px] px-5 py-2.5 rounded-full hover:border-tinta">
            Volver a ver el video
          </button>
        )}
        {alSeguir && resuelto && (
          <button type="button" onClick={() => alSeguir(cuestionario.id)}
            className="inline-flex items-center gap-2 bg-tinta text-white text-sm font-semibold min-h-[44px] px-5 py-2.5 rounded-full hover:bg-verde-oscuro">
            {textoSeguir}
          </button>
        )}
      </div>
    </section>
  );
}

export default Cuestionario;
