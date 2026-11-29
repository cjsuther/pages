import React, { useState, useContext } from 'react';
import { createPortal } from 'react-dom';
import { Ticket, ExternalLink } from 'lucide-react';
import { AuthContext } from '../App';
import ComprarEntradas from './ComprarEntradas';
import { textoDeAccion, formatearPrecio, conVariosPrecios, linkDelEvento, textoDelLink } from '../utils/entradas';
import { textoSobre } from '../utils/colores';
import { trackEvent } from '../utils/analytics';

/** El anillo de foco de los botones de compra: se tiene que ver sobre cualquier fondo. */
const FOCO = 'focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-current';

/**
 * Botón de compra o reserva de un evento.
 *
 * Cuando el evento vende entradas, reemplaza al link que el dueño haya cargado:
 * la venta interna es la acción principal y dos botones compitiendo confunden.
 *
 * Devuelve null si el evento no vende entradas, para que las plantillas puedan
 * escribir `<BotonEntradas /> || <a href={url}>` sin condicionales anidados.
 *
 * `compacto` es la versión de las tarjetas de un listado: sin el precio —la
 * tarjeta ya lo muestra— y a lo ancho de la tarjeta. Abre el mismo selector
 * que en el detalle. `origen` sólo dice desde dónde se abrió, para medirlo.
 */
function BotonEntradas({ evento, color = '#3B82F6', pixelId = null, compacto = false, origen = 'detalle' }) {
  const { apiUrl } = useContext(AuthContext);
  const [comprando, setComprando] = useState(false);

  const entradas = evento && evento.entradas;

  if (!entradas || !entradas.activo) {
    return null;
  }

  const texto = textoDeAccion(entradas);

  if (entradas.agotado) {
    if (compacto) {
      return <Estado>Agotado</Estado>;
    }

    return (
      <div className="mt-4">
        <span className="inline-block px-6 py-3 rounded-lg font-bold bg-papel-hueso text-tinta-suave cursor-not-allowed">
          AGOTADO
        </span>
      </div>
    );
  }

  // El selector va al body: una tarjeta con transform (las que se levantan al
  // pasar el mouse) o con overflow-hidden recortaba un modal fijo puesto
  // adentro suyo.
  const selector = comprando && createPortal(
    <ComprarEntradas
      pixelId={pixelId}
      evento={evento}
      entradas={entradas}
      apiUrl={apiUrl}
      color={color}
      onCerrar={() => setComprando(false)}
    />,
    document.body
  );

  const boton = (
    <button
      type="button"
      onClick={(e) => {
        e.stopPropagation();
        trackEvent.event('abrir_compra_entradas', { event_id: evento.id, origen });
        setComprando(true);
      }}
      className={compacto
        ? `w-full inline-flex items-center justify-center gap-1.5 px-3 py-2.5 min-h-[44px] rounded-lg text-xs sm:text-sm font-bold leading-tight text-center hover:opacity-90 transition ${FOCO}`
        : `inline-flex items-center gap-2 px-6 py-3 rounded-lg font-bold hover:opacity-90 transition ${FOCO}`}
      /* El fondo lo elegimos nosotros —es el color de acento de la página—
         así que el color de la etiqueta también nos toca elegirlo: fijarlo
         en blanco lo hacía desaparecer sobre un acento claro. */
      style={{ backgroundColor: color, color: textoSobre(color) }}
    >
      <Ticket className="w-4 h-4 shrink-0" aria-hidden="true" />
      {texto}
    </button>
  );

  if (compacto) {
    return (
      <>
        {boton}
        {entradas.disponibles <= 10 && (
          <p className="text-xs mt-1 opacity-70 text-center">
            Quedan {entradas.disponibles} {entradas.disponibles === 1 ? 'entrada' : 'entradas'}
          </p>
        )}
        {selector}
      </>
    );
  }

  return (
    <div className="mt-4">
      {boton}

      {/* Con varios precios se anuncia el más barato de los que cobran. */}
      {!entradas.es_gratis && (
        <p className="text-sm mt-2 opacity-70">
          {conVariosPrecios(entradas)
            ? `Desde ${formatearPrecio(entradas.precio, entradas.moneda)}`
            : `${formatearPrecio(entradas.precio, entradas.moneda)} por entrada`}
        </p>
      )}

      {entradas.disponibles <= 10 && (
        <p className="text-sm mt-1 opacity-70">
          Quedan {entradas.disponibles} {entradas.disponibles === 1 ? 'entrada' : 'entradas'}
        </p>
      )}

      {selector}
    </div>
  );
}

/** true si el evento vende entradas y por lo tanto el link no se muestra. */
export function vendeEntradas(evento) {
  return !!(evento && evento.entradas && evento.entradas.activo);
}

/**
 * El link que el organizador cargó en el evento —la ticketera de afuera, o
 * una página propia—, como botón. Se abre en otra pestaña y se mide igual en
 * la ficha y en la tarjeta. Sin un link http(s) no dibuja nada.
 */
export function LinkDelEvento({ evento, className = '', style, origen = 'detalle', children }) {
  const href = linkDelEvento(evento);

  if (!href) {
    return null;
  }

  const texto = textoDelLink(evento);

  return (
    <a
      href={href}
      target="_blank"
      rel="noopener noreferrer"
      onClick={(e) => {
        e.stopPropagation();
        trackEvent.clickLink(href, texto);
        trackEvent.event('abrir_link_evento', { event_id: evento.id, origen });
      }}
      className={`${className} ${FOCO}`}
      style={style}
    >
      {children}
      {texto}
    </a>
  );
}

/**
 * La acción de un evento en la tarjeta de un listado, para no tener que
 * entrar al detalle: comprar o reservar si vende por acá, el link cargado si
 * no, o el estado (agotado, finalizado) si ya no se puede hacer nada. Sin
 * ninguna de esas cosas no ocupa lugar.
 *
 * Es la misma regla que la ficha —la venta interna tapa al link— y el mismo
 * selector de compra. Los clicks de adentro no llegan a la tarjeta: la
 * tarjeta abre el detalle, y el selector de entradas se abre encima.
 */
export function AccionDeEvento({ evento, color = '#3B82F6', pixelId = null, className = '' }) {
  if (!evento) {
    return null;
  }

  let contenido = null;

  // La API ya no lista lo que pasó, pero una página abierta desde ayer sí
  // puede tenerlo: un evento vencido no se vende.
  if (evento.event_due && Number(evento.event_due) !== 0) {
    contenido = <Estado>Finalizado</Estado>;
  } else if (vendeEntradas(evento)) {
    contenido = <BotonEntradas evento={evento} color={color} pixelId={pixelId} compacto origen="tarjeta" />;
  } else if (linkDelEvento(evento)) {
    contenido = (
      <LinkDelEvento
        evento={evento}
        origen="tarjeta"
        className="w-full inline-flex items-center justify-center gap-1.5 px-3 py-2.5 min-h-[44px] rounded-lg text-xs sm:text-sm font-bold leading-tight text-center hover:opacity-90 transition"
        style={{ backgroundColor: color, color: textoSobre(color) }}
      >
        <ExternalLink className="w-4 h-4 shrink-0" aria-hidden="true" />
      </LinkDelEvento>
    );
  }

  if (!contenido) {
    return null;
  }

  return (
    // Corta los clicks y las teclas acá —también los del selector, que React
    // hace subir por el árbol aunque esté en otro lado del documento— para
    // que la tarjeta no abra el detalle por debajo.
    <div
      className={className}
      onClick={(e) => e.stopPropagation()}
      onKeyDown={(e) => e.stopPropagation()}
    >
      {contenido}
    </div>
  );
}

function Estado({ children }) {
  return (
    <span className="block w-full px-3 py-2.5 rounded-lg text-xs sm:text-sm font-bold text-center bg-papel-hueso text-tinta-suave">
      {children}
    </span>
  );
}

export default BotonEntradas;
