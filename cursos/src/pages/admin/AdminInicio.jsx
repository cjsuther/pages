import React, { useEffect, useState } from 'react';
import { Link, useNavigate } from 'react-router';
import { Plus } from 'lucide-react';
import { api } from '../../api/cliente';
import { useTitulo } from '../../hooks/useTitulo';
import { BotonDeVistaPrevia } from '../../components/VistaPrevia';
import { BOTON, BOTON_SECUNDARIO, CAMPO, ETIQUETA, TARJETA, pesos } from './estilos';

const ESTADOS = { borrador: 'Borrador', publicado: 'Publicado', archivado: 'Archivado' };

/**
 * /admin: los cursos de la persona agrupados por página, con el alta de uno
 * nuevo arriba de todo. Sólo se listan las páginas que ya tienen cursos; el
 * alta deja elegir cualquiera de las que administra (para crear el primero).
 * Cualquier página puede tener cursos (decisión del 07/12/2026).
 */
function AdminInicio() {
  useTitulo('Cursos que das');
  const navigate = useNavigate();
  const [paginas, setPaginas] = useState(null);
  const [cursos, setCursos] = useState({});
  const [error, setError] = useState(null);
  const [nuevo, setNuevo] = useState({ page_id: '', titulo: '', precio: '' });
  const [creando, setCreando] = useState(false);
  const [formAbierto, setFormAbierto] = useState(false);

  useEffect(() => {
    let activo = true;

    api('cursos/admin/paginas.php')
      .then(async ({ paginas: lista }) => {
        if (!activo) {
          return;
        }

        setPaginas(lista);
        setNuevo((n) => ({ ...n, page_id: lista.length ? String(lista[0].id) : '' }));
        // Sin ningún curso todavía, el alta ya aparece abierta.
        setFormAbierto(lista.length > 0 && lista.every((p) => !p.cursos));

        // Las páginas sin cursos no se listan: no hace falta pedirlos.
        const porPagina = {};
        await Promise.all(lista.filter((p) => p.cursos > 0).map(async (p) => {
          porPagina[p.id] = (await api('cursos/admin/cursos.php', { query: { page_id: p.id } })).cursos;
        }));

        if (activo) {
          setCursos(porPagina);
        }
      })
      .catch((e) => activo && setError(e.message));

    return () => { activo = false; };
  }, []);

  const crear = async (e) => {
    e.preventDefault();
    setCreando(true);
    setError(null);

    try {
      const { curso } = await api('cursos/admin/cursos.php', {
        method: 'POST',
        body: { page_id: Number(nuevo.page_id), titulo: nuevo.titulo, precio: nuevo.precio },
      });
      navigate(`/admin/cursos/${curso.id}`);
    } catch (err) {
      setError(err.message);
      setCreando(false);
    }
  };

  if (paginas === null) {
    return error
      ? <p role="alert" className="text-red-700">{error}</p>
      : <p className="text-tinta-media">Cargando tus páginas…</p>;
  }

  // Mientras cargan, se muestran las que dicen tener cursos; después, las que
  // de verdad los tienen.
  const conCursos = paginas.filter((p) => (cursos[p.id] === undefined ? p.cursos > 0 : cursos[p.id].length > 0));

  return (
    <div className="space-y-8 sm:space-y-10">
      <header className="flex flex-wrap items-start justify-between gap-4">
        <div className="min-w-0">
          <h1 className="text-2xl sm:text-3xl font-bold text-tinta">Cursos que das</h1>
          <p className="mt-2 text-tinta-media">Armá tus cursos en módulos y lecciones, con los videos de tu cuenta de YouTube o Vimeo.</p>
        </div>
        {paginas.length > 0 && !formAbierto && (
          <button
            type="button"
            className={`${BOTON} w-full sm:w-auto`}
            onClick={() => setFormAbierto(true)}
          >
            <Plus className="w-4 h-4" aria-hidden="true" />
            Crear nuevo curso
          </button>
        )}
      </header>

      {error && <p role="alert" className="text-red-700">{error}</p>}

      {paginas.length === 0 && (
        <p className="text-tinta-media">
          Para crear un curso necesitás una página en Rezon.ar. Creala desde tu panel de rezon.ar y volvé.
        </p>
      )}

      {paginas.length > 0 && formAbierto && (
        <form onSubmit={crear} className={`${TARJETA} space-y-4`} aria-label="Nuevo curso">
          <h2 className="text-lg font-semibold text-tinta">Nuevo curso</h2>
          {paginas.length > 1 && (
            <div>
              <label htmlFor="nuevo-pagina" className={ETIQUETA}>Página</label>
              <select
                id="nuevo-pagina"
                className={CAMPO}
                value={nuevo.page_id}
                onChange={(e) => setNuevo({ ...nuevo, page_id: e.target.value })}
              >
                {paginas.map((p) => <option key={p.id} value={p.id}>{p.titulo}</option>)}
              </select>
            </div>
          )}
          <div className="grid gap-4 sm:grid-cols-3">
            <div className="sm:col-span-2">
              <label htmlFor="nuevo-titulo" className={ETIQUETA}>Título</label>
              <input
                id="nuevo-titulo"
                className={CAMPO}
                value={nuevo.titulo}
                maxLength={200}
                required
                autoFocus
                onChange={(e) => setNuevo({ ...nuevo, titulo: e.target.value })}
              />
            </div>
            <div>
              <label htmlFor="nuevo-precio" className={ETIQUETA}>Precio (vacío = gratis)</label>
              <input
                id="nuevo-precio"
                className={CAMPO}
                inputMode="decimal"
                value={nuevo.precio}
                onChange={(e) => setNuevo({ ...nuevo, precio: e.target.value })}
              />
            </div>
          </div>
          <div className="flex flex-wrap gap-3">
            <button type="submit" className={BOTON} disabled={creando || !nuevo.titulo.trim()}>
              <Plus className="w-4 h-4" aria-hidden="true" />
              Crear curso
            </button>
            {conCursos.length > 0 && (
              <button type="button" className={BOTON_SECUNDARIO} onClick={() => setFormAbierto(false)}>
                Cancelar
              </button>
            )}
          </div>
        </form>
      )}

      {paginas.length > 0 && conCursos.length === 0 && (
        <p className="text-tinta-media">Todavía no creaste ningún curso.</p>
      )}

      {conCursos.map((p) => (
        <section key={p.id} aria-labelledby={`pagina-${p.id}`}>
          <h2 id={`pagina-${p.id}`} className="text-lg font-semibold text-tinta break-words">{p.titulo}</h2>
          {cursos[p.id] === undefined && <p className="mt-2 text-sm text-tinta-media">Cargando…</p>}
          {cursos[p.id] && (
            <ul className="mt-3 divide-y divide-borde rounded-2xl border border-borde">
              {cursos[p.id].map((c) => (
                <li key={c.id} className="flex flex-col sm:flex-row sm:items-center gap-2 sm:gap-3 pb-3 sm:pb-0 sm:pr-4 hover:bg-papel-hueso">
                  <Link to={`/admin/cursos/${c.id}`} className="flex flex-1 min-w-0 flex-col sm:flex-row sm:items-center justify-between gap-1 sm:gap-4 px-4 sm:px-5 pt-3 sm:py-4 min-h-[44px]">
                    <span className="min-w-0 break-words font-semibold text-tinta">{c.titulo}</span>
                    <span className="shrink-0 text-sm text-tinta-media">
                      {ESTADOS[c.estado] || c.estado} · {c.precio ? pesos(c.precio) : 'Gratis'}
                    </span>
                  </Link>
                  <div className="px-4 sm:px-0">
                    <BotonDeVistaPrevia slug={c.slug} titulo={c.titulo} className="w-full sm:w-auto" />
                  </div>
                </li>
              ))}
            </ul>
          )}
        </section>
      ))}
    </div>
  );
}

export default AdminInicio;
