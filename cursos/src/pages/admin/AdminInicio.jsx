import React, { useEffect, useState } from 'react';
import { Link, useNavigate } from 'react-router';
import { Plus } from 'lucide-react';
import { api } from '../../api/cliente';
import { useTitulo } from '../../hooks/useTitulo';
import { BOTON, CAMPO, ETIQUETA, TARJETA, pesos } from './estilos';

const ESTADOS = { borrador: 'Borrador', publicado: 'Publicado', archivado: 'Archivado' };

/**
 * /admin: las páginas de la persona con sus cursos, y el alta de uno nuevo.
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

  useEffect(() => {
    let activo = true;

    api('cursos/admin/paginas.php')
      .then(async ({ paginas: lista }) => {
        if (!activo) {
          return;
        }

        setPaginas(lista);
        setNuevo((n) => ({ ...n, page_id: lista.length ? String(lista[0].id) : '' }));

        const porPagina = {};
        await Promise.all(lista.map(async (p) => {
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

  return (
    <div className="space-y-10">
      <header>
        <h1 className="text-3xl font-bold text-tinta">Cursos que das</h1>
        <p className="mt-2 text-tinta-media">Armá tus cursos en módulos y lecciones, con los videos de tu cuenta de YouTube o Vimeo.</p>
      </header>

      {error && <p role="alert" className="text-red-700">{error}</p>}

      {paginas.length === 0 && (
        <p className="text-tinta-media">
          Para crear un curso necesitás una página en Rezon.ar. Creala desde tu panel de rezon.ar y volvé.
        </p>
      )}

      {paginas.map((p) => (
        <section key={p.id} aria-labelledby={`pagina-${p.id}`}>
          <h2 id={`pagina-${p.id}`} className="text-lg font-semibold text-tinta">{p.titulo}</h2>
          {cursos[p.id] === undefined && <p className="mt-2 text-sm text-tinta-media">Cargando…</p>}
          {cursos[p.id] && cursos[p.id].length === 0 && (
            <p className="mt-2 text-sm text-tinta-media">Todavía no tiene cursos.</p>
          )}
          {cursos[p.id] && cursos[p.id].length > 0 && (
            <ul className="mt-3 divide-y divide-borde rounded-2xl border border-borde">
              {cursos[p.id].map((c) => (
                <li key={c.id}>
                  <Link to={`/admin/cursos/${c.id}`} className="flex items-center justify-between gap-4 px-5 py-4 hover:bg-papel-hueso">
                    <span className="font-semibold text-tinta">{c.titulo}</span>
                    <span className="text-sm text-tinta-media">
                      {ESTADOS[c.estado] || c.estado} · {c.precio ? pesos(c.precio) : 'Gratis'}
                    </span>
                  </Link>
                </li>
              ))}
            </ul>
          )}
        </section>
      ))}

      {paginas.length > 0 && (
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
          <button type="submit" className={BOTON} disabled={creando || !nuevo.titulo.trim()}>
            <Plus className="w-4 h-4" aria-hidden="true" />
            Crear curso
          </button>
        </form>
      )}
    </div>
  );
}

export default AdminInicio;
