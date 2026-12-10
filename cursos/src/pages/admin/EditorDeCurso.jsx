import React, { useEffect, useRef, useState } from 'react';
import { Link, useParams, useSearchParams } from 'react-router';
import { ArrowLeft, EyeOff, Upload } from 'lucide-react';
import { api } from '../../api/cliente';
import { useTitulo } from '../../hooks/useTitulo';
import Temario from './Temario';
import Materiales from './Materiales';
import Alumnos from './Alumnos';
import Portada from './Portada';
import { BotonDeVistaPrevia } from '../../components/VistaPrevia';
import { BOTON, BOTON_SECUNDARIO, CAMPO, CASILLA, CASILLA_INPUT, ETIQUETA, LINK_SUELTO, TARJETA } from './estilos';

const ESTADOS = { borrador: 'Borrador', publicado: 'Publicado', archivado: 'Archivado' };
// Las solapas del editor. La activa va en la dirección (?solapa=contenido):
// al recargar, al volver de la vista previa o con el botón Atrás, se vuelve
// a la misma. Sin solapa (o con una que no existe), Contenido: es lo que más
// se toca.
export const SOLAPAS = [
  ['informacion', 'Información'],
  ['contenido', 'Contenido'],
  ['material', 'Material'],
  ['alumnos', 'Alumnos'],
];
const POR_DEFECTO = 'contenido';

function solapaValida(valor) {
  return SOLAPAS.some(([clave]) => clave === valor) ? valor : POR_DEFECTO;
}

/**
 * La fila de solapas. En el celular no entran las cuatro a lo ancho: la fila
 * se desliza de costado y la activa queda a la vista. Con el teclado, las
 * flechas pasan de una a otra (el patrón de pestañas de ARIA).
 */
function Solapas({ activa, alElegir }) {
  const botones = useRef({});

  useEffect(() => {
    const el = botones.current[activa];

    if (el && typeof el.scrollIntoView === 'function') {
      el.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    }
  }, [activa]);

  const conTeclado = (e) => {
    const i = SOLAPAS.findIndex(([clave]) => clave === activa);
    let j = null;

    if (e.key === 'ArrowRight') j = (i + 1) % SOLAPAS.length;
    if (e.key === 'ArrowLeft') j = (i - 1 + SOLAPAS.length) % SOLAPAS.length;
    if (e.key === 'Home') j = 0;
    if (e.key === 'End') j = SOLAPAS.length - 1;

    if (j !== null) {
      e.preventDefault();
      const clave = SOLAPAS[j][0];
      alElegir(clave);
      const el = botones.current[clave];

      if (el) {
        el.focus();
      }
    }
  };

  return (
    <div
      role="tablist"
      aria-label="Partes del curso"
      onKeyDown={conTeclado}
      className="-mx-4 px-4 sm:mx-0 sm:px-0 flex gap-1 sm:gap-2 border-b border-borde overflow-x-auto overscroll-x-contain snap-x [scrollbar-width:none] [&::-webkit-scrollbar]:hidden"
    >
      {SOLAPAS.map(([clave, nombre]) => {
        const elegida = activa === clave;

        return (
          <button
            key={clave}
            ref={(el) => { botones.current[clave] = el; }}
            id={`solapa-${clave}`}
            type="button"
            role="tab"
            aria-selected={elegida}
            aria-controls={`panel-${clave}`}
            tabIndex={elegida ? 0 : -1}
            onClick={() => alElegir(clave)}
            className={`shrink-0 snap-start min-h-[44px] min-w-[44px] px-4 py-2 text-sm font-semibold whitespace-nowrap border-b-2 -mb-px ${elegida ? 'border-tinta text-tinta' : 'border-transparent text-tinta-media hover:text-tinta'}`}
          >
            {nombre}
          </button>
        );
      })}
    </div>
  );
}

function datosDelFormulario(curso) {
  return {
    titulo: curso.titulo || '',
    descripcion: curso.descripcion || '',
    precio: curso.precio === null || curso.precio === undefined ? '' : String(curso.precio),
    acceso_dias: curso.acceso_dias === null || curso.acceso_dias === undefined ? '' : String(curso.acceso_dias),
    cargos_al_comprador: Boolean(curso.cargos_al_comprador),
    permitir_adelantar: Boolean(curso.permitir_adelantar),
  };
}

/** Título, descripción, precio, duración del acceso y quién paga las comisiones. */
function DatosDelCurso({ curso, alActualizar }) {
  const [datos, setDatos] = useState(() => datosDelFormulario(curso));
  const [estado, setEstado] = useState(null);

  const guardar = async (e) => {
    e.preventDefault();
    setEstado({ guardando: true });

    try {
      alActualizar(await api('cursos/admin/cursos.php', { method: 'PUT', query: { id: curso.id }, body: datos }));
      setEstado({ mensaje: 'Guardado.' });
    } catch (err) {
      setEstado({ error: err.message });
    }
  };

  const cambiar = (campo) => (e) => setDatos({ ...datos, [campo]: e.target.type === 'checkbox' ? e.target.checked : e.target.value });

  return (
    <form onSubmit={guardar} className={`${TARJETA} space-y-4`} aria-label="Datos del curso">
      <div>
        <label htmlFor="curso-titulo" className={ETIQUETA}>Título</label>
        <input id="curso-titulo" className={CAMPO} value={datos.titulo} maxLength={200} required onChange={cambiar('titulo')} />
      </div>
      <div>
        <label htmlFor="curso-descripcion" className={ETIQUETA}>Descripción</label>
        <textarea id="curso-descripcion" className={`${CAMPO} min-h-[6rem]`} value={datos.descripcion} onChange={cambiar('descripcion')} />
      </div>
      <div className="grid gap-4 sm:grid-cols-2">
        <div>
          <label htmlFor="curso-precio" className={ETIQUETA}>Precio (vacío = gratis)</label>
          <input id="curso-precio" className={CAMPO} inputMode="decimal" value={datos.precio} onChange={cambiar('precio')} />
        </div>
        <div>
          <label htmlFor="curso-acceso" className={ETIQUETA}>Días de acceso (vacío = para siempre)</label>
          <input id="curso-acceso" className={CAMPO} inputMode="numeric" value={datos.acceso_dias} onChange={cambiar('acceso_dias')} />
        </div>
      </div>
      <label className={CASILLA}>
        <input type="checkbox" className={CASILLA_INPUT} checked={datos.cargos_al_comprador} onChange={cambiar('cargos_al_comprador')} />
        Las comisiones (Mercado Pago y Rezon.ar) las paga quien compra
      </label>
      <div>
        <label className={CASILLA}>
          <input type="checkbox" className={CASILLA_INPUT} checked={datos.permitir_adelantar} onChange={cambiar('permitir_adelantar')} />
          Dejar que los alumnos adelanten los videos
        </label>
        <p className="mt-1 text-xs text-tinta-media">
          Si no lo tildás, en las lecciones que todavía no completaron pueden volver atrás pero no saltar lo que no vieron.
        </p>
      </div>
      <div className="flex flex-wrap items-center gap-3">
        <button type="submit" className={BOTON} disabled={Boolean(estado && estado.guardando)}>Guardar datos</button>
        {estado && estado.mensaje && <span role="status" className="text-sm text-verde-oscuro">{estado.mensaje}</span>}
        {estado && estado.error && <span role="alert" className="text-sm font-semibold text-red-700">{estado.error}</span>}
      </div>
    </form>
  );
}

/** Publicar o despublicar, con lo que significa cada cosa. */
function Publicacion({ curso, alActualizar }) {
  const [error, setError] = useState(null);
  const publicado = curso.estado === 'publicado';

  const cambiarEstado = async (estado) => {
    setError(null);

    try {
      alActualizar(await api('cursos/admin/publicar.php', { method: 'POST', body: { id: curso.id, estado } }));
    } catch (e) {
      setError(e.message);
    }
  };

  return (
    <section aria-label="Publicación" className={`${TARJETA} space-y-3`}>
      <h2 className="text-base font-semibold text-tinta">Publicación</h2>
      <p className="text-sm text-tinta-media">
        {publicado ? (
          <>Está publicado en <span className="break-all">{curso.url}</span>. Al despublicarlo deja de venderse; quienes ya lo tienen siguen entrando.</>
        ) : 'Todavía no está a la venta: sólo lo ves vos, en la vista previa.'}
      </p>
      {publicado ? (
        <button type="button" className={`${BOTON_SECUNDARIO} w-full sm:w-auto`} onClick={() => cambiarEstado('borrador')}>
          <EyeOff className="w-4 h-4" aria-hidden="true" />
          Despublicar
        </button>
      ) : (
        <button type="button" className={`${BOTON} w-full sm:w-auto`} onClick={() => cambiarEstado('publicado')}>
          <Upload className="w-4 h-4" aria-hidden="true" />
          Publicar
        </button>
      )}
      {error && <p role="alert" className="font-semibold text-red-700">{error}</p>}
    </section>
  );
}

/** /admin/cursos/:id — el editor de un curso, en solapas. */
function EditorDeCurso() {
  const { id } = useParams();
  const [params, setParams] = useSearchParams();
  const [datos, setDatos] = useState(null);
  const [error, setError] = useState(null);
  const solapa = solapaValida(params.get('solapa'));
  useTitulo(datos ? `Editar ${datos.curso.titulo}` : 'Editar curso');

  useEffect(() => {
    api('cursos/admin/cursos.php', { query: { id } })
      .then((r) => setDatos({ curso: r.curso, modulos: r.modulos }))
      .catch((e) => setError(e.message));
  }, [id]);

  const actualizar = (r) => setDatos({ curso: r.curso, modulos: r.modulos });

  const elegir = (clave) => {
    if (clave === solapa) {
      return;
    }

    const nuevos = new URLSearchParams(params);
    nuevos.set('solapa', clave);
    setParams(nuevos);
  };

  if (error) {
    return (
      <div className="space-y-4">
        <p role="alert" className="font-semibold text-red-700">{error}</p>
        <Link to="/admin" className={`${LINK_SUELTO} text-verde-oscuro hover:underline`}>Volver a mis cursos</Link>
      </div>
    );
  }

  if (!datos) {
    return <p className="text-tinta-media">Cargando el curso…</p>;
  }

  const { curso, modulos } = datos;

  return (
    <div className="space-y-6 sm:space-y-8">
      <Link to="/admin" className={`${LINK_SUELTO} text-tinta-media hover:text-verde-oscuro`}>
        <ArrowLeft className="w-4 h-4" aria-hidden="true" />
        Cursos que das
      </Link>

      <header className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div className="min-w-0">
          <h1 className="text-2xl sm:text-3xl font-bold text-tinta break-words">{curso.titulo}</h1>
          <p className="mt-1 text-sm text-tinta-media">{ESTADOS[curso.estado] || curso.estado}</p>
        </div>
        <BotonDeVistaPrevia slug={curso.slug} className="w-full sm:w-auto shrink-0" />
      </header>

      <div>
        <Solapas activa={solapa} alElegir={elegir} />
        <div role="tabpanel" id={`panel-${solapa}`} aria-labelledby={`solapa-${solapa}`} className="pt-6">
          {solapa === 'informacion' && (
            <div className="space-y-6">
              <Publicacion curso={curso} alActualizar={actualizar} />
              <DatosDelCurso key={curso.id} curso={curso} alActualizar={actualizar} />
              <Portada curso={curso} alActualizar={actualizar} />
            </div>
          )}
          {solapa === 'contenido' && <Temario curso={curso} modulos={modulos} alActualizar={actualizar} />}
          {solapa === 'material' && <Materiales curso={curso} modulos={modulos} />}
          {solapa === 'alumnos' && <Alumnos curso={curso} />}
        </div>
      </div>
    </div>
  );
}

export default EditorDeCurso;
