import React, { useState, useEffect, useRef } from 'react';
import { Search, Loader2, ArrowLeft, Ticket, Trash2 } from 'lucide-react';
import PanelVentas from './PanelVentas';
import { Campo } from './ui';
import { formatearPrecio } from '../utils/entradas';

/**
 * Próximos, pasados, eliminados o todos. Arranca en los próximos: la pantalla
 * se usa para mirar cómo va la venta de lo que viene. Los pasados van del más
 * reciente al más viejo, y se llega hasta el último con "Ver más".
 *
 * Eliminados son los eventos que se borraron después de vender: el evento ya
 * no existe, pero sus compras sí, y se ven en sólo lectura. Todos los incluye.
 *
 * Las claves son las que entiende la API (vigentes / vencidos / eliminados / todos).
 */
export const ESTADOS = [
  { clave: 'vigentes', texto: 'Próximos' },
  { clave: 'vencidos', texto: 'Pasados' },
  { clave: 'eliminados', texto: 'Eliminados' },
  { clave: 'todos', texto: 'Todos' },
];

/** Un evento vivo se nombra por su link; uno borrado, por su registro. */
export const claveDeEvento = (evento) => (evento.eliminado ? `eliminado-${evento.record_id}` : `evento-${evento.id}`);

const CLAVES = ESTADOS.map((e) => e.clave);

/**
 * Las ventas de todos los eventos de una página, sin pasar por el editor.
 *
 * Hasta ahora el único camino a las ventas era abrir el evento en CONTENIDO, y
 * para eso hay que acordarse en qué grupo quedó cargado. Acá se busca por
 * nombre o por fecha y se entra directo.
 *
 * El listado viene de a tandas: una página con cientos de shows vendidos no se
 * pide entera, y antes un tope fijo dejaba afuera a los más viejos sin avisar.
 *
 * El listado es un índice, no un informe: da lo justo para reconocer el show y
 * ver de un vistazo cuánto lleva vendido. El detalle —quién compró, con qué
 * teléfono, cancelar una compra, el Excel— sigue siendo el mismo panel que se
 * ve desde el evento, para que no haya dos pantallas que digan cosas parecidas
 * de maneras distintas.
 */
function BuscadorDeVentas({ pageId, apiUrl, token, estadoInicial }) {
  const [filtros, setFiltros] = useState({
    q: '',
    desde: '',
    hasta: '',
    estado: CLAVES.includes(estadoInicial) ? estadoInicial : 'vigentes',
    conVentas: false,
  });
  const [eventos, setEventos] = useState(null);
  const [total, setTotal] = useState(0);
  const [pagina, setPagina] = useState(1);
  const [hayMas, setHayMas] = useState(false);
  const [cargando, setCargando] = useState(true);
  const [cargandoMas, setCargandoMas] = useState(false);
  const [error, setError] = useState(null);
  const [elegido, setElegido] = useState(null);
  // Cada búsqueda lleva un número: si cambian los filtros mientras llega una
  // tanda, esa respuesta ya no corresponde y se descarta.
  const pedido = useRef(0);

  const pedir = async (numeroDePagina) => {
    const query = new URLSearchParams({ page_id: pageId, pagina: String(numeroDePagina) });

    if (filtros.q) query.set('q', filtros.q);
    if (filtros.desde) query.set('desde', filtros.desde);
    if (filtros.hasta) query.set('hasta', filtros.hasta);
    query.set('estado', filtros.estado);
    if (filtros.conVentas) query.set('con_ventas', '1');

    const r = await fetch(`${apiUrl}/entradas/eventos.php?${query}`, {
      headers: { Authorization: `Bearer ${token}` },
    });
    const cuerpo = await r.json();

    if (!r.ok) throw new Error(cuerpo.error || 'No pudimos buscar los eventos');

    return cuerpo;
  };

  const recibir = (cuerpo, numeroDePagina, anteriores) => {
    const todos = anteriores.concat(cuerpo.eventos || []);

    setEventos(todos);
    setPagina(numeroDePagina);
    setTotal(typeof cuerpo.total === 'number' ? cuerpo.total : todos.length);
    setHayMas(Boolean(cuerpo.hay_mas));
  };

  useEffect(() => {
    const numero = ++pedido.current;

    const buscar = async () => {
      setCargando(true);
      setError(null);

      try {
        const cuerpo = await pedir(1);
        if (numero !== pedido.current) return;
        recibir(cuerpo, 1, []);
      } catch (e) {
        if (numero === pedido.current) setError(e.message || 'No pudimos buscar los eventos');
      } finally {
        if (numero === pedido.current) setCargando(false);
      }
    };

    // Se espera a que la persona termine de escribir en vez de pedir una
    // búsqueda por tecla. Sin esto, escribir un nombre son diez consultas y
    // las respuestas pueden llegar desordenadas.
    const id = setTimeout(buscar, filtros.q ? 300 : 0);

    return () => clearTimeout(id);
  }, [pageId, apiUrl, token, filtros]);

  const verMas = async () => {
    const numero = pedido.current;
    const siguiente = pagina + 1;
    setCargandoMas(true);
    setError(null);

    try {
      const cuerpo = await pedir(siguiente);
      if (numero !== pedido.current) return;
      recibir(cuerpo, siguiente, eventos || []);
    } catch (e) {
      if (numero === pedido.current) setError(e.message || 'No pudimos traer más eventos');
    } finally {
      if (numero === pedido.current) setCargandoMas(false);
    }
  };

  const cambiar = (clave) => (e) => setFiltros({ ...filtros, [clave]: e.target.value });

  if (elegido) {
    return (
      <div>
        <button
          onClick={() => setElegido(null)}
          className="flex items-center gap-2 text-sm text-tinta-suave hover:text-tinta transition mb-6"
        >
          <ArrowLeft className="w-4 h-4" />
          Volver a los eventos
        </button>

        <h3 className="text-xl font-bold mb-1 tracking-tight">{elegido.text}</h3>
        <p className="text-sm text-tinta-suave mb-6 flex items-center gap-2 flex-wrap">
          {fechaLegible(elegido)}
          {elegido.eliminado && <MarcaEliminado />}
        </p>

        {elegido.eliminado ? (
          <PanelVentas recordId={elegido.record_id} apiUrl={apiUrl} token={token} nombreEvento={elegido.text} />
        ) : (
          <PanelVentas linkId={elegido.id} apiUrl={apiUrl} token={token} nombreEvento={elegido.text} />
        )}
      </div>
    );
  }

  const hayFiltros = filtros.q || filtros.desde || filtros.hasta || filtros.conVentas;

  return (
    <div>
      <div className="flex flex-wrap items-center gap-2 mb-4">
        <div className="flex flex-wrap items-center gap-2" role="group" aria-label="Estado de los shows">
          {ESTADOS.map(({ clave, texto }) => (
            <button
              key={clave}
              type="button"
              onClick={() => setFiltros({ ...filtros, estado: clave })}
              aria-pressed={filtros.estado === clave}
              className={`px-4 py-2 rounded-full text-sm font-semibold border transition-colors ${
                filtros.estado === clave
                  ? 'bg-verde text-verde-tinta border-verde'
                  : 'bg-white text-tinta-media border-borde hover:border-borde-fuerte hover:text-tinta'
              }`}
            >
              {texto}
            </button>
          ))}
        </div>

        <label className="flex items-center gap-2 text-sm text-tinta-media ml-2 cursor-pointer">
          <input
            type="checkbox"
            checked={filtros.conVentas}
            onChange={(e) => setFiltros({ ...filtros, conVentas: e.target.checked })}
            className="w-4 h-4 accent-verde"
          />
          Sólo con ventas
        </label>
      </div>

      <div className="grid gap-3 md:grid-cols-[1fr_auto_auto] mb-6">
        <div className="relative">
          <Search className="w-4 h-4 text-tinta-suave absolute left-4 top-1/2 -translate-y-1/2 pointer-events-none" />
          <Campo
            type="search"
            value={filtros.q}
            onChange={cambiar('q')}
            placeholder="Buscar por nombre del evento"
            aria-label="Buscar por nombre del evento"
            className="pl-11"
          />
        </div>

        <label className="flex items-center gap-2 text-xs text-tinta-suave">
          Desde
          <Campo
            type="date"
            value={filtros.desde}
            onChange={cambiar('desde')}
            aria-label="Desde"
            className="!w-auto !px-3"
          />
        </label>

        <label className="flex items-center gap-2 text-xs text-tinta-suave">
          Hasta
          <Campo
            type="date"
            value={filtros.hasta}
            onChange={cambiar('hasta')}
            aria-label="Hasta"
            className="!w-auto !px-3"
          />
        </label>
      </div>

      {error && (
        <p className="text-sm text-red-700 border border-red-200 bg-red-50 p-4 mb-4">{error}</p>
      )}

      {cargando && (
        <p className="flex items-center gap-2 text-tinta-suave py-8">
          <Loader2 className="w-4 h-4 animate-spin" />
          <span>Buscando eventos…</span>
        </p>
      )}

      {!cargando && !error && eventos && eventos.length === 0 && (
        <p className="text-tinta-suave py-8">
          {hayFiltros
            ? 'Ningún evento con entradas coincide con la búsqueda.'
            : filtros.estado === 'vigentes'
              ? 'No hay próximos shows con entradas. Probá con "Pasados" o "Todos".'
              : filtros.estado === 'vencidos'
                ? 'Ningún show pasado tiene entradas cargadas.'
                : filtros.estado === 'eliminados'
                  ? 'No hay eventos eliminados con ventas.'
                  : 'Todavía no hay eventos con entradas en esta página.'}
        </p>
      )}

      {!cargando && eventos && eventos.length > 0 && (
        <>
          <p className="text-xs text-tinta-suave mb-2" aria-live="polite">
            {eventos.length < total
              ? `Mostrando ${eventos.length} de ${total} eventos`
              : `${total} ${total === 1 ? 'evento' : 'eventos'}`}
          </p>

          <ul className="divide-y divide-borde border border-borde">
            {eventos.map((evento) => (
              <li key={claveDeEvento(evento)}>
                <button
                  onClick={() => setElegido(evento)}
                  className="w-full text-left px-5 py-4 hover:bg-papel-hueso transition-colors flex items-center justify-between gap-4 flex-wrap"
                >
                  <span>
                    <span className="block font-bold">{evento.text}</span>
                    <span className="flex items-center gap-2 flex-wrap text-xs text-tinta-suave mt-1">
                      {fechaLegible(evento)}
                      {evento.eliminado && <MarcaEliminado />}
                    </span>
                  </span>

                  <span className="flex items-center gap-4 text-sm">
                    {tieneVentas(evento) ? (
                      <span className="flex items-center gap-2 text-tinta-media">
                        <Ticket className="w-4 h-4 text-tinta-suave" />
                        {vendidasLegibles(evento)}
                      </span>
                    ) : (
                      <span className="text-xs text-tinta-suave">Sin ventas</span>
                    )}
                    {evento.recaudado > 0 && (
                      <span className="text-verde-oscuro font-bold">
                        {formatearPrecio(evento.recaudado)}
                      </span>
                    )}
                  </span>
                </button>
              </li>
            ))}
          </ul>

          {hayMas && (
            <div className="mt-4 flex justify-center">
              <button
                type="button"
                onClick={verMas}
                disabled={cargandoMas}
                className="flex items-center gap-2 px-5 py-2 rounded-full border border-borde text-sm font-semibold text-tinta-media hover:border-borde-fuerte hover:text-tinta disabled:opacity-60"
              >
                {cargandoMas && <Loader2 className="w-4 h-4 animate-spin" />}
                {cargandoMas ? 'Cargando…' : 'Ver más'}
              </button>
            </div>
          )}
        </>
      )}
    </div>
  );
}

/** El evento se borró: sus ventas quedan, en sólo lectura. */
function MarcaEliminado() {
  return (
    <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded bg-papel-hueso border border-borde text-xs font-semibold text-tinta-media">
      <Trash2 className="w-3 h-3" aria-hidden="true" />
      Evento eliminado
    </span>
  );
}

/** ¿Vendió algo? Una compra devuelta entera ya no tiene entradas, pero se cobró. */
export function tieneVentas(evento) {
  return Number(evento.vendidas) > 0 || Number(evento.reservadas) > 0 || Number(evento.recaudado) > 0;
}

/** Fecha y hora del evento como se leen acá. Sin fecha, no se inventa nada. */
export function fechaLegible(evento) {
  if (!evento || !evento.event_date) return 'Sin fecha';

  // Se parte el ISO en vez de pasarlo por Date: `new Date('2026-09-02')` se
  // interpreta como UTC y en Argentina muestra el día anterior.
  const [anio, mes, dia] = evento.event_date.split('-');
  const fecha = `${dia}/${mes}/${anio}`;

  return evento.event_time ? `${fecha}, ${evento.event_time.slice(0, 5)}` : fecha;
}

/**
 * Cuánto se vendió, con el cupo si lo tiene.
 *
 * Las reservadas se nombran aparte y no sumadas: son lugares tomados que
 * todavía pueden caerse, y mezclarlas con las pagadas daría un número de
 * ventas que no es.
 */
export function vendidasLegibles(evento) {
  const vendidas = evento.capacidad
    ? `${evento.vendidas}/${evento.capacidad}`
    : `${evento.vendidas}`;

  return evento.reservadas > 0
    ? `${vendidas} vendidas · ${evento.reservadas} reservadas`
    : `${vendidas} vendidas`;
}

export default BuscadorDeVentas;
