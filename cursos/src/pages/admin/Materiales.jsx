import React, { useEffect, useRef, useState } from 'react';
import { Download, Trash2, Upload } from 'lucide-react';
import { api } from '../../api/cliente';
import { BOTON, BOTON_ICONO, CAMPO, ETIQUETA } from './estilos';

// Los mismos topes que el backend (MaterialesDeCursos): se avisan antes de
// subir para no hacer esperar a nadie por un archivo que se va a rechazar.
export const MAX_BYTES = 20 * 1024 * 1024;
const EXTENSIONES_DE_VIDEO = /\.(mp4|m4v|mov|qt|avi|wmv|mkv|webm|flv|f4v|mpe?g|mpe|m2v|m2ts|mts|ts|vob|3gp|3g2|ogv|asf|rmvb|rm|divx|mxf)$/i;

export function motivoParaNoSubir(archivo) {
  if (!archivo) {
    return 'Elegí un archivo.';
  }

  if (EXTENSIONES_DE_VIDEO.test(archivo.name) || (archivo.type || '').startsWith('video/')) {
    return 'Los videos no se suben como material: subilos a tu cuenta de YouTube o Vimeo y pegá el link en una lección.';
  }

  if (archivo.size > MAX_BYTES) {
    return 'El archivo pesa más de 20 MB, que es el máximo para un material.';
  }

  if (archivo.size === 0) {
    return 'El archivo está vacío.';
  }

  return null;
}

export function tamano(bytes) {
  if (bytes >= 1024 * 1024) {
    return `${(bytes / (1024 * 1024)).toLocaleString('es-AR', { maximumFractionDigits: 1 })} MB`;
  }

  return `${Math.max(1, Math.round(bytes / 1024))} KB`;
}

/** Bajar un archivo que pide el token (no sirve un <a href> común). */
export async function descargar(ruta, query, nombre) {
  const blob = await api(ruta, { query, crudo: true });
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = nombre;
  document.body.appendChild(a);
  a.click();
  a.remove();
  URL.revokeObjectURL(url);
}

/** Materiales descargables del curso (PDF, partituras…), con tope de tamaño y sin videos. */
function Materiales({ curso, modulos }) {
  const [materiales, setMateriales] = useState(null);
  const [leccionId, setLeccionId] = useState('');
  const [error, setError] = useState(null);
  const [subiendo, setSubiendo] = useState(false);
  const entrada = useRef(null);

  useEffect(() => {
    api('cursos/admin/materiales.php', { query: { course_id: curso.id } })
      .then((r) => setMateriales(r.materiales))
      .catch((e) => setError(e.message));
  }, [curso.id]);

  const lecciones = modulos.flatMap((m) => m.lecciones.map((l) => ({ ...l, modulo: m.titulo })));
  const nombreDeLeccion = (id) => {
    const l = lecciones.find((x) => x.id === id);

    return l ? l.titulo : 'Lección borrada';
  };

  const subir = async (e) => {
    e.preventDefault();
    setError(null);
    const archivo = entrada.current && entrada.current.files ? entrada.current.files[0] : null;
    const motivo = motivoParaNoSubir(archivo);

    if (motivo) {
      setError(motivo);
      return;
    }

    const datos = new FormData();
    datos.append('archivo', archivo);
    setSubiendo(true);

    try {
      const r = await api('cursos/admin/materiales.php', {
        method: 'POST',
        query: { course_id: curso.id, leccion_id: leccionId },
        archivo: datos,
      });
      setMateriales(r.materiales);
      entrada.current.value = '';
    } catch (err) {
      setError(err.message);
    } finally {
      setSubiendo(false);
    }
  };

  const borrar = async (id) => {
    setError(null);

    try {
      setMateriales((await api('cursos/admin/materiales.php', { method: 'DELETE', query: { id } })).materiales);
    } catch (e) {
      setError(e.message);
    }
  };

  const bajar = (m) => descargar('cursos/material.php', { id: m.id }, m.nombre).catch((e) => setError(e.message));

  return (
    <div className="space-y-6">
      <p className="text-sm text-tinta-media">
        PDFs, partituras, planillas… hasta 20 MB cada uno. Sólo los bajan quienes tienen el curso.
        Los videos van en tu cuenta de YouTube o Vimeo.
      </p>

      {error && <p role="alert" className="text-sm font-semibold text-red-700">{error}</p>}

      {materiales === null && !error && <p className="text-sm text-tinta-media">Cargando…</p>}
      {materiales && materiales.length === 0 && <p className="text-sm text-tinta-media">Todavía no hay materiales.</p>}
      {materiales && materiales.length > 0 && (
        <ul className="divide-y divide-borde rounded-2xl border border-borde">
          {materiales.map((m) => (
            <li key={m.id} className="flex items-center gap-1 sm:gap-3 pl-3 pr-1 sm:px-5 py-2 sm:py-3 text-sm">
              <span className="flex-1 min-w-0 break-words">
                <span className="font-semibold text-tinta">{m.nombre}</span>
                <span className="ml-2 text-tinta-suave whitespace-nowrap">{tamano(m.bytes)}</span>
                <span className="ml-2 text-tinta-suave">· {m.leccion_id ? nombreDeLeccion(m.leccion_id) : 'Todo el curso'}</span>
              </span>
              <button type="button" className={BOTON_ICONO} aria-label={`Bajar ${m.nombre}`} onClick={() => bajar(m)}>
                <Download className="w-4 h-4" aria-hidden="true" />
              </button>
              <button type="button" className={BOTON_ICONO} aria-label={`Borrar ${m.nombre}`} onClick={() => borrar(m.id)}>
                <Trash2 className="w-4 h-4" aria-hidden="true" />
              </button>
            </li>
          ))}
        </ul>
      )}

      <form onSubmit={subir} className="space-y-3" aria-label="Subir material">
        <div className="grid gap-3 sm:grid-cols-2">
          <div>
            <label htmlFor="material-archivo" className={ETIQUETA}>Archivo</label>
            <input id="material-archivo" ref={entrada} type="file" className="block w-full min-h-[44px] text-sm file:mr-3 file:min-h-[44px] file:rounded-full file:border file:border-borde-fuerte file:bg-white file:px-4 file:font-semibold file:text-tinta" />
          </div>
          <div>
            <label htmlFor="material-leccion" className={ETIQUETA}>¿De qué lección?</label>
            <select id="material-leccion" className={CAMPO} value={leccionId} onChange={(e) => setLeccionId(e.target.value)}>
              <option value="">Todo el curso</option>
              {lecciones.map((l) => <option key={l.id} value={l.id}>{l.modulo} · {l.titulo}</option>)}
            </select>
          </div>
        </div>
        <button type="submit" className={BOTON} disabled={subiendo}>
          <Upload className="w-4 h-4" aria-hidden="true" />
          {subiendo ? 'Subiendo…' : 'Subir material'}
        </button>
      </form>
    </div>
  );
}

export default Materiales;
