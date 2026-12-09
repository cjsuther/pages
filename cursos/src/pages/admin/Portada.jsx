import React, { useRef, useState } from 'react';
import { ImageUp, Trash2 } from 'lucide-react';
import { api } from '../../api/cliente';
import { BOTON_SECUNDARIO, TARJETA } from './estilos';

// Los mismos topes que el backend (CursosAdminHandler::portada). La portada
// es también la imagen del link en el linktree y la vista previa al
// compartirlo, por eso el tope de un afiche de evento.
export const MAX_BYTES_PORTADA = 600 * 1024;
const TIPOS = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

export function motivoParaNoSubirPortada(archivo) {
  if (!archivo) {
    return 'Elegí una imagen.';
  }

  if (!TIPOS.includes(archivo.type)) {
    return 'La portada tiene que ser una imagen JPG, PNG, GIF o WebP.';
  }

  if (archivo.size > MAX_BYTES_PORTADA) {
    return 'La portada puede pesar hasta 600 KB. Achicala o guardala como JPG y probá de nuevo.';
  }

  if (archivo.size === 0) {
    return 'La imagen está vacía.';
  }

  return null;
}

/**
 * La portada del curso. Se sube siempre a rezon.ar: no se aceptan links a
 * imágenes de otros sitios (decisión de Cristian, 09/12/2026).
 */
function Portada({ curso, alActualizar }) {
  const [estado, setEstado] = useState(null);
  const entrada = useRef(null);
  const ocupado = Boolean(estado && estado.ocupado);

  const pedir = async (opciones, mensaje) => {
    setEstado({ ocupado: true });

    try {
      alActualizar(await api('cursos/admin/portada.php', { query: { course_id: curso.id }, ...opciones }));
      setEstado({ mensaje });
    } catch (err) {
      setEstado({ error: err.message });
    } finally {
      if (entrada.current) {
        entrada.current.value = '';
      }
    }
  };

  const subir = (e) => {
    const archivo = e.target.files ? e.target.files[0] : null;
    const motivo = motivoParaNoSubirPortada(archivo);

    if (motivo) {
      setEstado({ error: motivo });
      e.target.value = '';
      return;
    }

    const datos = new FormData();
    datos.append('imagen', archivo);
    pedir({ method: 'POST', archivo: datos }, 'Portada guardada.');
  };

  const sacar = () => pedir({ method: 'DELETE' }, 'Portada quitada.');

  return (
    <section className={`${TARJETA} space-y-4`} aria-label="Portada del curso">
      <div>
        <h2 className="text-sm font-semibold text-tinta">Portada</h2>
        <p className="mt-1 text-sm text-tinta-media">
          JPG, PNG, GIF o WebP de hasta 600 KB. Se ve en la página del curso y al compartirlo.
        </p>
      </div>

      {curso.portada_url ? (
        <img src={curso.portada_url} alt="Portada actual" className="w-full max-w-sm aspect-video object-cover rounded-xl bg-papel-hueso" />
      ) : (
        <p className="text-sm text-tinta-media">Todavía no tiene portada.</p>
      )}

      <div className="flex flex-wrap items-center gap-3">
        <label className={`${BOTON_SECUNDARIO} cursor-pointer ${ocupado ? 'pointer-events-none opacity-50' : ''}`}>
          <ImageUp className="w-4 h-4" aria-hidden="true" />
          {curso.portada_url ? 'Cambiar portada' : 'Subir portada'}
          <input
            ref={entrada}
            type="file"
            accept={TIPOS.join(',')}
            className="sr-only"
            disabled={ocupado}
            onChange={subir}
          />
        </label>
        {curso.portada_url && (
          <button type="button" className={BOTON_SECUNDARIO} onClick={sacar} disabled={ocupado}>
            <Trash2 className="w-4 h-4" aria-hidden="true" />
            Sacar portada
          </button>
        )}
        {ocupado && <span className="text-sm text-tinta-media">Guardando…</span>}
        {estado && estado.mensaje && <span role="status" className="text-sm text-verde-oscuro">{estado.mensaje}</span>}
        {estado && estado.error && <span role="alert" className="text-sm font-semibold text-red-700">{estado.error}</span>}
      </div>
    </section>
  );
}

export default Portada;
