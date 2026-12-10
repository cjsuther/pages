import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Link, Navigate, useNavigate, useParams } from 'react-router';
import { ArrowLeft, ArrowRight, CheckCircle2, Lock } from 'lucide-react';
import { api } from '../api/cliente';
import { useTitulo } from '../hooks/useTitulo';
import Reproductor from '../components/alumno/Reproductor';
import Cuestionario from '../components/alumno/Cuestionario';
import Temario, { enOrden, puedeAbrir } from '../components/alumno/Temario';
import Texto from '../components/alumno/Texto';
import MaterialesDelAlumno from '../components/alumno/MaterialesDelAlumno';
import { crearSeguimiento, desdeDonde } from '../video/seguimiento';
import { resuelta } from '../video/placas';
import NoEncontrada from './NoEncontrada';
import { BotonDeCompra, useCurso } from './Curso';
import { LINK_SUELTO } from './admin/estilos';
import { FranjaDeVistaPrevia, esVistaPreviaDelCreador, motivoSinProgreso } from '../components/VistaPrevia';

/** Marca una lección como completada en el temario que ya está en pantalla. */
function conCompletada(datos, leccionId) {
  return {
    ...datos,
    modulos: datos.modulos.map((m) => ({
      ...m,
      lecciones: m.lecciones.map((l) => (l.id === leccionId ? { ...l, completada: true } : l)),
    })),
  };
}

/**
 * El avance de la lección: lo mide sólo quien tiene el curso (la vista
 * previa y el creador no dejan progreso). Se guarda al salir de la lección,
 * al cerrar la pestaña o al pasarla a segundo plano.
 */
function useSeguimiento(leccion, mide, alCompletar) {
  const completar = useRef(alCompletar);
  completar.current = alCompletar;
  const leccionId = leccion ? leccion.id : null;

  const seguimiento = useMemo(() => {
    if (!leccion || !mide) {
      return null;
    }

    return crearSeguimiento({
      enviar: (datos) => api('cursos/progreso.php', { method: 'POST', body: { leccion_id: leccion.id, ...datos } }),
      inicial: leccion.segundos_vistos,
      completada: leccion.completada,
      duracion: leccion.duracion_seg,
      alCompletar: () => completar.current(leccion.id),
    });
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [leccionId, mide]);

  useEffect(() => {
    if (!seguimiento) {
      return undefined;
    }

    const guardar = () => { seguimiento.guardar(); };
    const alOcultar = () => {
      if (document.visibilityState === 'hidden') {
        guardar();
      }
    };

    window.addEventListener('pagehide', guardar);
    document.addEventListener('visibilitychange', alOcultar);

    return () => {
      window.removeEventListener('pagehide', guardar);
      document.removeEventListener('visibilitychange', alOcultar);
      guardar();
    };
  }, [seguimiento]);

  return seguimiento;
}

/** /c/:slug/leccion/:id: el video o el texto, los materiales y el temario al costado. */
function Leccion() {
  const { slug, id } = useParams();
  const navigate = useNavigate();
  const { datos, setDatos, error: errorDelCurso, noExiste, recargar } = useCurso(slug);
  const [leccion, setLeccion] = useState(null);
  const [problema, setProblema] = useState(null); // { status, mensaje }
  const avisado = useRef(false);

  useEffect(() => {
    let activo = true;
    setLeccion(null);
    setProblema(null);
    avisado.current = false;

    api('cursos/leccion.php', { query: { id } })
      .then((r) => { if (activo) setLeccion(r.leccion); })
      .catch((e) => {
        if (activo) {
          setProblema({ status: e.status, mensaje: e.message, bloqueo: e.cuerpo && e.cuerpo.bloqueo ? e.cuerpo.bloqueo : null });
        }
      });

    return () => { activo = false; };
  }, [id]);

  useTitulo(leccion ? leccion.titulo : (datos ? datos.curso.titulo : null));

  const marcarCompletada = useCallback((leccionId) => {
    setDatos((d) => (d ? conCompletada(d, leccionId) : d));
    setLeccion((l) => (l && l.id === leccionId ? { ...l, completada: true } : l));
  }, [setDatos]);

  // En vista previa (el creador, con el curso sin publicar) no se mide nada,
  // aunque también tenga acceso: la API tampoco lo guardaría.
  const vistaPrevia = esVistaPreviaDelCreador(datos);
  const mide = Boolean(datos && datos.acceso) && !vistaPrevia;
  const seguimiento = useSeguimiento(leccion, mide, marcarCompletada);

  /**
   * El alumno contestó una placa o la evaluación de la lección. Si la API
   * completó la lección, se marca; si resolvió lo último pendiente de un
   * video ya visto, se vuelve a pedir completarla. Al aprobar una
   * evaluación se recarga el temario: se desbloquea lo que sigue.
   */
  const alResolver = useCallback((r, cuestionario) => {
    if (!leccion) {
      return;
    }

    if (r.leccion_completada) {
      marcarCompletada(leccion.id);

      if (seguimiento) {
        seguimiento.completadaPorLaApi();
      }
    } else if (seguimiento && r.estado && r.estado.resuelto) {
      seguimiento.reintentar();
    }

    if (cuestionario.tipo === 'evaluacion' && r.aprobado && r.guardado !== false) {
      recargar();
    }
  }, [leccion, seguimiento, marcarCompletada, recargar]);

  const avisarRoto = useCallback((motivo) => {
    if (avisado.current || !leccion || !leccion.video) {
      return;
    }

    avisado.current = true;
    api('cursos/video-roto.php', {
      method: 'POST',
      body: { leccion_id: leccion.id, video_id: leccion.video.id, motivo },
    }).catch(() => {
      // Si no llega, lo encuentra la revisión diaria.
    });
  }, [leccion]);

  if (noExiste || (problema && problema.status === 404)) {
    return <NoEncontrada />;
  }

  if (errorDelCurso || (problema && problema.status !== 403)) {
    return <p role="alert" className="text-red-700">{errorDelCurso || problema.mensaje}</p>;
  }

  if (!datos || (!leccion && !problema)) {
    return <p className="text-tinta-media">Cargando…</p>;
  }

  // Un link con la lección de otro curso: se corrige la dirección.
  if (leccion && leccion.curso_slug && leccion.curso_slug !== slug) {
    return <Navigate to={`/c/${leccion.curso_slug}/leccion/${leccion.id}`} replace />;
  }

  const { curso, acceso, creador, modulos, compra } = datos;
  const sinProgreso = motivoSinProgreso(datos);
  const conAcceso = Boolean(acceso) || creador;
  const lecciones = enOrden(modulos);
  const indice = lecciones.findIndex((l) => String(l.id) === String(id));
  const anterior = indice > 0 ? lecciones[indice - 1] : null;
  const siguiente = indice >= 0 && indice < lecciones.length - 1 ? lecciones[indice + 1] : null;
  // Una lección de video que se quedó sin video: sus preguntas, abajo, para no trabar al alumno.
  const sinVideo = leccion && leccion.tipo === 'video' && !leccion.video
    ? (leccion.cuestionarios || []).filter((c) => !resuelta(c)) : [];
  // La evaluación de una lección de tipo evaluación (una sola, sin segundo).
  const evaluacion = leccion && leccion.tipo === 'evaluacion' && leccion.cuestionarios && leccion.cuestionarios.length
    ? leccion.cuestionarios[0] : null;

  return (
    <div className="grid grid-cols-1 gap-8 lg:gap-10 lg:grid-cols-[minmax(0,1fr)_20rem]">
      {sinProgreso && <div className="lg:col-span-2"><FranjaDeVistaPrevia curso={curso} motivo={sinProgreso} /></div>}
      <div className="space-y-6 min-w-0">
        <Link to={`/c/${curso.slug}`} className={`${LINK_SUELTO} max-w-full text-tinta-media hover:text-verde-oscuro`}>
          <ArrowLeft className="w-4 h-4 shrink-0" aria-hidden="true" />
          <span className="truncate">{curso.titulo}</span>
        </Link>

        {problema && problema.status === 403 ? (
          <div className="rounded-2xl border border-borde bg-papel-hueso p-6 sm:p-8 text-center space-y-4">
            <Lock className="w-8 h-8 mx-auto text-tinta-media" aria-hidden="true" />
            <p className="font-semibold text-tinta">{problema.mensaje}</p>
            {problema.bloqueo ? (
              <Link
                to={`/c/${curso.slug}/leccion/${problema.bloqueo.leccion_id}`}
                className="inline-flex items-center gap-2 bg-tinta text-white font-semibold px-6 py-3 rounded-full hover:bg-verde-oscuro"
              >
                Ir a la evaluación
              </Link>
            ) : <BotonDeCompra compra={compra} />}
          </div>
        ) : (
          <>
            {leccion.tipo === 'video' && leccion.video && (
              <Reproductor
                key={leccion.id}
                video={leccion.video}
                titulo={leccion.titulo}
                inicio={desdeDonde(leccion.segundos_vistos, leccion.duracion_seg, leccion.completada)}
                cuestionarios={leccion.cuestionarios || []}
                // Salvo que el curso lo permita, no se adelanta lo que no se vio (una vez completada, sí).
                sinAdelantar={!leccion.permitir_adelantar && !leccion.completada}
                vistoHasta={leccion.segundos_vistos}
                alProgreso={seguimiento ? (s, d) => seguimiento.posicion(s, d) : undefined}
                alPausa={seguimiento ? (s) => seguimiento.pausa(s) : undefined}
                alFin={seguimiento ? () => seguimiento.fin() : undefined}
                alError={avisarRoto}
                alResolver={alResolver}
              />
            )}

            {leccion.tipo === 'video' && !leccion.video && sinVideo.length > 0 && (
              <div className="space-y-6 rounded-2xl border border-borde bg-white p-5 sm:p-8">
                {sinVideo.map((c) => (
                  <Cuestionario key={c.id} cuestionario={c} alResultado={(r) => alResolver(r, c)} />
                ))}
              </div>
            )}

            {leccion.tipo === 'evaluacion' && evaluacion && (
              <div className="rounded-2xl border border-borde bg-white p-5 sm:p-8">
                <Cuestionario
                  key={evaluacion.id}
                  cuestionario={{ ...evaluacion, titulo: evaluacion.titulo || leccion.titulo }}
                  alResultado={(r) => alResolver(r, evaluacion)}
                  alSeguir={siguiente && !siguiente.bloqueada ? () => navigate(`/c/${curso.slug}/leccion/${siguiente.id}`) : undefined}
                  textoSeguir="Seguir con la próxima lección"
                />
              </div>
            )}

            <header className="flex flex-wrap items-start justify-between gap-4">
              <h1 className="min-w-0 text-2xl sm:text-3xl font-bold text-tinta break-words">{leccion.titulo}</h1>
              {mide && leccion.completada && (
                <p className="inline-flex items-center gap-1.5 text-sm font-semibold text-verde-oscuro">
                  <CheckCircle2 className="w-4 h-4" aria-hidden="true" />
                  Completada
                </p>
              )}
            </header>

            <Texto contenido={leccion.contenido} />

            {mide && !leccion.completada && leccion.tipo !== 'video' && !evaluacion && (
              <button
                type="button"
                onClick={() => seguimiento && seguimiento.fin()}
                className="inline-flex w-full sm:w-auto items-center justify-center gap-2 min-h-[44px] border border-borde-fuerte text-tinta text-sm font-semibold px-5 py-2.5 rounded-full hover:border-tinta"
              >
                <CheckCircle2 className="w-4 h-4" aria-hidden="true" />
                Marcar como completada
              </button>
            )}

            <MaterialesDelAlumno materiales={leccion.materiales} titulo="Materiales de esta lección" />

            {!conAcceso && compra && (
              <div className="rounded-2xl border border-borde p-4 sm:p-5 flex flex-wrap items-center justify-between gap-4">
                <p className="text-sm text-tinta">Esta es una clase de muestra. Para ver el curso completo:</p>
                <BotonDeCompra compra={compra} />
              </div>
            )}
          </>
        )}

        <nav aria-label="Lecciones" className="flex justify-between gap-4 pt-4 border-t border-borde">
          {anterior && puedeAbrir(anterior, conAcceso) ? (
            <Link to={`/c/${curso.slug}/leccion/${anterior.id}`} className={`${LINK_SUELTO} px-1 text-tinta hover:text-verde-oscuro`}>
              <ArrowLeft className="w-4 h-4" aria-hidden="true" />
              Anterior
            </Link>
          ) : <span />}
          {siguiente && puedeAbrir(siguiente, conAcceso) ? (
            <Link to={`/c/${curso.slug}/leccion/${siguiente.id}`} className={`${LINK_SUELTO} px-1 text-tinta hover:text-verde-oscuro`}>
              Siguiente
              <ArrowRight className="w-4 h-4" aria-hidden="true" />
            </Link>
          ) : <span />}
        </nav>
      </div>

      <aside className="min-w-0">
        <Temario slug={curso.slug} modulos={modulos} conAcceso={conAcceso} actual={leccion ? leccion.id : null} />
      </aside>
    </div>
  );
}

export default Leccion;
