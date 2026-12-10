import React, { useState } from 'react';
import { AlertTriangle, PlayCircle } from 'lucide-react';
import { api } from '../../api/cliente';
import PruebaDeVideo from '../../components/PruebaDeVideo';
import EditorDePreguntas from './EditorDePreguntas';
import GuiaDeVideo from '../../components/GuiaDeVideo';
import { mismoVideo } from '../../video/videos';
import { BOTON, BOTON_SECUNDARIO, CAMPO, CASILLA, CASILLA_INPUT, ETIQUETA } from './estilos';

/** El link para mostrar de un video guardado sin el link original. */
export function linkDe(video) {
  if (!video) {
    return '';
  }

  if (video.url) {
    return video.url;
  }

  return video.proveedor === 'youtube'
    ? `https://youtu.be/${video.id}`
    : `https://vimeo.com/${video.id}${video.hash ? `/${video.hash}` : ''}`;
}

const ETIQUETA_DEL_TEXTO = {
  video: 'Notas debajo del video (opcional)',
  texto: 'Texto de la lección',
  evaluacion: 'Instrucciones antes de las preguntas (opcional)',
};

function buscarLeccion(modulos, id) {
  for (const m of modulos || []) {
    const l = m.lecciones.find((x) => x.id === id);

    if (l) {
      return l;
    }
  }

  return null;
}

/**
 * Alta o edición de una lección: título, tipo (video o texto), el link del
 * video con su prueba en el mismo editor (§6.4), vista previa gratuita y el
 * texto.
 *
 * La prueba del reproductor se anota en la lección (probar-video.php) cuando
 * el video probado es el que quedó guardado.
 */
function EditorDeLeccion({ curso, moduloId, leccion, alGuardar, alCerrar }) {
  const [titulo, setTitulo] = useState(leccion ? leccion.titulo : '');
  const [tipo, setTipo] = useState(leccion && ['texto', 'evaluacion'].includes(leccion.tipo) ? leccion.tipo : 'video');
  const [link, setLink] = useState(leccion ? linkDe(leccion.video) : '');
  const [contenido, setContenido] = useState(leccion && leccion.contenido ? leccion.contenido : '');
  const [vistaPrevia, setVistaPrevia] = useState(leccion ? leccion.vista_previa : false);
  const [previa, setPrevia] = useState(leccion && leccion.video ? leccion.video : null);
  const [aviso, setAviso] = useState(leccion && leccion.video ? leccion.video.mensaje : null);
  const [prueba, setPrueba] = useState(null);
  const [error, setError] = useState(null);
  const [ocupado, setOcupado] = useState(false);

  const guardado = leccion ? leccion.video : null;

  const anotarPrueba = (leccionId, video, resultado) => api('cursos/admin/probar-video.php', {
    method: 'POST',
    body: {
      leccion_id: leccionId,
      video_id: video.id,
      ok: resultado.ok,
      motivo: resultado.motivo,
      duracion_seg: resultado.duracion,
    },
  });

  const alProbar = async (resultado) => {
    if (leccion && mismoVideo(previa, guardado)) {
      try {
        alGuardar(await anotarPrueba(leccion.id, previa, resultado), false);
      } catch (e) {
        setError(e.message);
      }

      return;
    }

    setPrueba({ video: previa, resultado });
  };

  const probarLink = async () => {
    setError(null);
    setAviso(null);
    setOcupado(true);

    try {
      const { video, verificacion } = await api('cursos/admin/verificar-video.php', { method: 'POST', body: { url: link } });
      setPrevia(video);
      setPrueba(null);
      setAviso(verificacion.mensaje);
    } catch (e) {
      setPrevia(null);
      setError(e.message);
    } finally {
      setOcupado(false);
    }
  };

  const guardar = async (e) => {
    e.preventDefault();
    setError(null);
    setOcupado(true);

    const cuerpo = {
      titulo,
      tipo,
      contenido,
      vista_previa: vistaPrevia,
      video: tipo === 'video' && link.trim() ? link.trim() : null,
    };

    try {
      let r = leccion
        ? await api('cursos/admin/lecciones.php', { method: 'PUT', query: { id: leccion.id }, body: cuerpo })
        : await api('cursos/admin/lecciones.php', { method: 'POST', body: { module_id: moduloId, ...cuerpo } });

      const id = leccion ? leccion.id : r.id;
      const quedo = buscarLeccion(r.modulos, id);

      if (prueba && quedo && quedo.video && mismoVideo(prueba.video, quedo.video)) {
        r = await anotarPrueba(id, quedo.video, prueba.resultado);
      }

      // Una lección nueva de video o de evaluación queda abierta para sumarle las preguntas.
      alGuardar(r, true, !leccion && (tipo === 'video' || tipo === 'evaluacion') ? id : null);
    } catch (err) {
      setError(err.message);
      setOcupado(false);
    }
  };

  const advertirYouTube = tipo === 'video' && previa && previa.proveedor === 'youtube' && Number(curso.precio) > 0 && !vistaPrevia;

  // Las placas y las preguntas de la evaluación se arman con la lección ya guardada con ese tipo.
  const conPreguntas = tipo === 'video' || tipo === 'evaluacion';
  const preguntasListas = conPreguntas && leccion && leccion.tipo === tipo;

  return (
    <div className="space-y-4">
      <form onSubmit={guardar} className="space-y-4 rounded-2xl border border-borde-fuerte bg-white p-3 sm:p-5" aria-label={leccion ? `Editar ${leccion.titulo}` : 'Nueva lección'}>
        <div className="grid gap-4 sm:grid-cols-3">
          <div className="sm:col-span-2">
            <label htmlFor="leccion-titulo" className={ETIQUETA}>Título de la lección</label>
            <input id="leccion-titulo" className={CAMPO} value={titulo} maxLength={200} required onChange={(e) => setTitulo(e.target.value)} />
          </div>
          <div>
            <label htmlFor="leccion-tipo" className={ETIQUETA}>Tipo</label>
            <select id="leccion-tipo" className={CAMPO} value={tipo} onChange={(e) => setTipo(e.target.value)}>
              <option value="video">Video</option>
              <option value="texto">Texto</option>
              <option value="evaluacion">Evaluación</option>
            </select>
          </div>
        </div>

        {tipo === 'video' && (
          <div className="space-y-3">
            <label htmlFor="leccion-link" className={ETIQUETA}>Link del video (YouTube o Vimeo)</label>
            <div className="flex flex-col sm:flex-row gap-2">
              <input
                id="leccion-link"
                className={CAMPO}
                value={link}
                placeholder="https://vimeo.com/123456789/abcdef1234"
                onChange={(e) => setLink(e.target.value)}
              />
              <button type="button" className={`${BOTON_SECUNDARIO} shrink-0`} onClick={probarLink} disabled={ocupado || !link.trim()}>
                <PlayCircle className="w-4 h-4" aria-hidden="true" />
                Probar
              </button>
            </div>

            {aviso && (
              <p role="alert" className="flex items-start gap-2 text-sm text-red-700 break-words">
                <AlertTriangle className="w-4 h-4 mt-0.5 shrink-0" aria-hidden="true" />
                {aviso}
              </p>
            )}

            {previa && <PruebaDeVideo key={`${previa.proveedor}-${previa.id}-${previa.hash || ''}`} video={previa} alResultado={alProbar} />}

            {advertirYouTube && (
              <p className="rounded-xl bg-amber-50 border border-amber-200 p-3 text-sm text-amber-900">
                Ojo: YouTube no permite cobrar por ver sus videos dentro de otra página. Si este curso es pago, la
                responsabilidad sobre esas reglas es tuya: te recomendamos Vimeo, o usar YouTube sólo para las clases de muestra.
              </p>
            )}

            <GuiaDeVideo />
          </div>
        )}

        <div>
          <label htmlFor="leccion-contenido" className={ETIQUETA}>{ETIQUETA_DEL_TEXTO[tipo]}</label>
          <textarea id="leccion-contenido" className={`${CAMPO} min-h-[8rem]`} value={contenido} onChange={(e) => setContenido(e.target.value)} />
        </div>

        <label className={CASILLA}>
          <input type="checkbox" className={CASILLA_INPUT} checked={vistaPrevia} onChange={(e) => setVistaPrevia(e.target.checked)} />
          Vista previa gratuita: la puede ver cualquiera, aunque no haya comprado el curso
        </label>

        {error && <p role="alert" className="text-sm font-semibold text-red-700">{error}</p>}

        <div className="flex flex-wrap gap-2">
          <button type="submit" className={BOTON} disabled={ocupado || !titulo.trim()}>Guardar lección</button>
          <button type="button" className={BOTON_SECUNDARIO} onClick={alCerrar}>Cancelar</button>
        </div>

        {conPreguntas && !preguntasListas && (
          <p className="text-sm text-tinta-media">
            {tipo === 'evaluacion'
              ? 'Al guardar la lección vas a poder armar las preguntas de la evaluación.'
              : 'Al guardar la lección vas a poder agregarle preguntas sobre el video.'}
          </p>
        )}
      </form>

      {preguntasListas && <EditorDePreguntas leccion={leccion} />}
    </div>
  );
}

export default EditorDeLeccion;
