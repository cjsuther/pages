import React, { useCallback, useEffect, useState } from 'react';
import { Link, useParams } from 'react-router';
import { PlayCircle, ShoppingBag } from 'lucide-react';
import { api } from '../api/cliente';
import { useTitulo } from '../hooks/useTitulo';
import { pesos } from './admin/estilos';
import BarraDeProgreso from '../components/alumno/BarraDeProgreso';
import Temario, { dondeSeguir, enOrden } from '../components/alumno/Temario';
import Texto from '../components/alumno/Texto';
import MaterialesDelAlumno from '../components/alumno/MaterialesDelAlumno';
import NoEncontrada from './NoEncontrada';
import { FranjaDeVistaPrevia, esVistaPreviaDelCreador } from '../components/VistaPrevia';
import { fecha } from './MisCursos';

/** El botón para comprar el curso en rezon.ar (la página del producto). */
export function BotonDeCompra({ compra }) {
  if (!compra) {
    return null;
  }

  return (
    <a
      href={compra.url}
      className="inline-flex w-full sm:w-auto items-center justify-center gap-2 min-h-[44px] text-center bg-tinta text-white font-semibold px-6 py-3 rounded-full hover:bg-verde-oscuro transition-colors"
    >
      <ShoppingBag className="w-5 h-5" aria-hidden="true" />
      {compra.precio > 0 ? `Comprar el curso · ${pesos(compra.precio)}` : 'Conseguir el curso gratis'}
    </a>
  );
}

/**
 * Carga un curso por su dirección. `datos` queda en null mientras carga;
 * `noExiste` es true si la API dice 404. `recargar()` lo vuelve a pedir sin
 * sacarlo de la pantalla (por ejemplo, al aprobar una evaluación, para
 * desbloquear lo que sigue).
 */
export function useCurso(slug) {
  const [datos, setDatos] = useState(null);
  const [error, setError] = useState(null);
  const [noExiste, setNoExiste] = useState(false);
  const [vuelta, setVuelta] = useState(0);
  const recargar = useCallback(() => setVuelta((v) => v + 1), []);

  useEffect(() => {
    let activo = true;
    setError(null);
    setNoExiste(false);

    if (vuelta === 0) {
      setDatos(null);
    }

    api('cursos/curso.php', { query: { slug } })
      .then((r) => { if (activo) setDatos(r); })
      .catch((e) => {
        if (!activo) return;
        if (e.status === 404) setNoExiste(true);
        else setError(e.message);
      });

    return () => { activo = false; };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [slug, vuelta]);

  return { datos, setDatos, error, noExiste, recargar };
}

/** /c/:slug: el curso, el temario y, según el acceso, seguir o comprarlo. */
function Curso() {
  const { slug } = useParams();
  const { datos, error, noExiste } = useCurso(slug);
  useTitulo(datos ? datos.curso.titulo : null);

  if (noExiste) {
    return <NoEncontrada />;
  }

  if (error) {
    return <p role="alert" className="text-red-700">{error}</p>;
  }

  if (!datos) {
    return <p className="text-tinta-media">Cargando…</p>;
  }

  const { curso, acceso, creador, modulos, materiales, compra } = datos;
  const conAcceso = Boolean(acceso) || creador;
  const lecciones = enOrden(modulos);
  const siguiente = dondeSeguir(modulos, conAcceso);
  const vistaPrevia = esVistaPreviaDelCreador(datos);
  const empezado = lecciones.some((l) => l.completada || l.segundos_vistos > 0);

  return (
    <div className="grid gap-8 lg:gap-10 lg:grid-cols-[1fr_20rem]">
      {vistaPrevia && <div className="lg:col-span-2"><FranjaDeVistaPrevia curso={curso} /></div>}
      <div className="space-y-8 min-w-0">
        {curso.portada_url && (
          <img src={curso.portada_url} alt="" className="w-full aspect-video object-cover rounded-2xl bg-papel-hueso" />
        )}

        <header className="space-y-4">
          {creador && !acceso && !vistaPrevia && (
            <p className="inline-block text-xs font-semibold text-verde-oscuro bg-verde-claro px-3 py-1 rounded-full">
              Lo ves como creador
            </p>
          )}
          <h1 className="text-2xl sm:text-4xl font-bold tracking-tight text-tinta break-words">{curso.titulo}</h1>
          <Texto contenido={curso.descripcion} className="text-tinta-media" />
        </header>

        <div className="flex flex-wrap items-center gap-4">
          {siguiente && (conAcceso || !compra) && (
            <Link
              to={`/c/${curso.slug}/leccion/${siguiente.id}`}
              className="inline-flex w-full sm:w-auto items-center justify-center gap-2 min-h-[44px] text-center bg-tinta text-white font-semibold px-6 py-3 rounded-full hover:bg-verde-oscuro transition-colors"
            >
              <PlayCircle className="w-5 h-5" aria-hidden="true" />
              {conAcceso ? (empezado ? 'Seguir el curso' : 'Empezar el curso') : 'Ver la vista previa'}
            </Link>
          )}
          {!conAcceso && <BotonDeCompra compra={compra} />}
          {!conAcceso && siguiente && compra && (
            <Link to={`/c/${curso.slug}/leccion/${siguiente.id}`} className="inline-flex items-center min-h-[44px] font-semibold text-verde-oscuro hover:underline">
              Ver la vista previa
            </Link>
          )}
        </div>

        {datos.bloqueo && (
          <p className="rounded-2xl bg-papel-hueso p-4 text-sm text-tinta">
            Para seguir con el curso, primero aprobá{' '}
            <Link to={`/c/${curso.slug}/leccion/${datos.bloqueo.leccion_id}`} className="font-semibold text-verde-oscuro hover:underline">
              «{datos.bloqueo.titulo}»
            </Link>.
          </p>
        )}

        {!conAcceso && !compra && (
          <p className="text-sm text-tinta-media">Este curso no está a la venta en este momento.</p>
        )}

        <MaterialesDelAlumno materiales={materiales} titulo="Materiales del curso" />
      </div>

      <aside className="space-y-6 min-w-0">
        {acceso && !vistaPrevia && (
          <div className="rounded-2xl border border-borde p-4 sm:p-5 space-y-3">
            <BarraDeProgreso
              completadas={lecciones.filter((l) => l.completada).length}
              lecciones={lecciones.length}
            />
            <p className="text-xs text-tinta-media">
              {acceso.vence_en ? `Tu acceso vence el ${fecha(acceso.vence_en)}.` : 'Acceso para siempre.'}
            </p>
          </div>
        )}
        <Temario slug={curso.slug} modulos={modulos} conAcceso={conAcceso} />
      </aside>
    </div>
  );
}

export default Curso;
