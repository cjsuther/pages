import React, { useEffect, useState } from 'react';
import { Link, useParams } from 'react-router';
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
const PESTANAS = [['contenido', 'Contenido'], ['materiales', 'Materiales'], ['alumnos', 'Alumnos']];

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

/** /admin/cursos/:id — el editor de un curso. */
function EditorDeCurso() {
  const { id } = useParams();
  const [datos, setDatos] = useState(null);
  const [error, setError] = useState(null);
  const [errorDeEstado, setErrorDeEstado] = useState(null);
  const [pestana, setPestana] = useState('contenido');
  useTitulo(datos ? `Editar ${datos.curso.titulo}` : 'Editar curso');

  useEffect(() => {
    api('cursos/admin/cursos.php', { query: { id } })
      .then((r) => setDatos({ curso: r.curso, modulos: r.modulos }))
      .catch((e) => setError(e.message));
  }, [id]);

  const actualizar = (r) => setDatos({ curso: r.curso, modulos: r.modulos });

  const cambiarEstado = async (estado) => {
    setErrorDeEstado(null);

    try {
      actualizar(await api('cursos/admin/publicar.php', { method: 'POST', body: { id: datos.curso.id, estado } }));
    } catch (e) {
      setErrorDeEstado(e.message);
    }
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
  const publicado = curso.estado === 'publicado';

  return (
    <div className="space-y-6 sm:space-y-8">
      <Link to="/admin" className={`${LINK_SUELTO} text-tinta-media hover:text-verde-oscuro`}>
        <ArrowLeft className="w-4 h-4" aria-hidden="true" />
        Cursos que das
      </Link>

      <header className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div className="min-w-0">
          <h1 className="text-2xl sm:text-3xl font-bold text-tinta break-words">{curso.titulo}</h1>
          <p className="mt-1 text-sm text-tinta-media">
            {ESTADOS[curso.estado] || curso.estado}
            {publicado && <> · <span className="break-all">{curso.url}</span></>}
          </p>
        </div>
        <div className="flex flex-col sm:flex-row gap-2 sm:gap-3 shrink-0">
          <BotonDeVistaPrevia slug={curso.slug} className="w-full sm:w-auto" />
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
        </div>
      </header>

      {errorDeEstado && <p role="alert" className="font-semibold text-red-700">{errorDeEstado}</p>}
      {publicado && (
        <p className="text-sm text-tinta-media">
          Al despublicarlo deja de venderse; quienes ya lo tienen siguen entrando.
        </p>
      )}

      <DatosDelCurso key={curso.id} curso={curso} alActualizar={actualizar} />
      <Portada curso={curso} alActualizar={actualizar} />

      <div>
        <div role="tablist" aria-label="Partes del curso" className="flex gap-1 sm:gap-2 border-b border-borde overflow-x-auto">
          {PESTANAS.map(([clave, nombre]) => (
            <button
              key={clave}
              type="button"
              role="tab"
              aria-selected={pestana === clave}
              onClick={() => setPestana(clave)}
              className={`shrink-0 min-h-[44px] px-3 sm:px-4 py-2 text-sm font-semibold border-b-2 ${pestana === clave ? 'border-tinta text-tinta' : 'border-transparent text-tinta-media hover:text-tinta'}`}
            >
              {nombre}
            </button>
          ))}
        </div>
        <div role="tabpanel" className="pt-6">
          {pestana === 'contenido' && <Temario curso={curso} modulos={modulos} alActualizar={actualizar} />}
          {pestana === 'materiales' && <Materiales curso={curso} modulos={modulos} />}
          {pestana === 'alumnos' && <Alumnos curso={curso} />}
        </div>
      </div>
    </div>
  );
}

export default EditorDeCurso;
