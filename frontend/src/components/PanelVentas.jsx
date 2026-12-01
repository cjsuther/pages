import React, { useState, useEffect } from 'react';
import { Download, RefreshCw, Lock } from 'lucide-react';
import { formatearPrecio, etiquetaDeEstado, colorDeEstado } from '../utils/entradas';
import { urlDeWhatsApp } from '../utils/telefono';
import { IconoDeMarca } from './IconosRedes';
import { resumirLugares } from '../utils/plano';
import { resumirTipos } from '../utils/tiposDeEntrada';
import LinkDeVenta from './LinkDeVenta';
import LinkDePuerta from './LinkDePuerta';
import ModificarCompra from './ModificarCompra';
import DevolverCompra, { fechaYHora } from './DevolverCompra';

/**
 * Estados desde los que una compra se puede dar de baja.
 *
 * Una vencida ya no ocupa lugar y una rechazada nunca lo ocupó: cancelarlas no
 * cambiaría nada y sólo agregaría un botón que no hace lo que promete.
 */
const CANCELABLES = ['pagada', 'reservada'];

export const sePuedeCancelar = (estado) => CANCELABLES.includes(estado);

/**
 * Sólo las confirmadas —pagadas, o reservas sin costo, que se guardan como
 * pagadas— se modifican: una que espera el pago cobraría lo de antes.
 */
export const sePuedeModificar = (estado) => estado === 'pagada';

/**
 * A quién se le puede devolver plata: una venta pagada que costó algo. Un
 * invitado o una reserva gratis no tienen pago que devolver.
 */
export const sePuedeDevolver = (o) => o.estado === 'pagada' && !o.invitado && Number(o.total) > 0;

/** Una compra con devoluciones (hechas o intentadas) muestra su historial. */
const tieneDevoluciones = (o) => Number(o.devuelto) > 0 || Boolean(o.devolucion_error);

/** "ventas-fiesta-de-fin-de-ano.xlsx", o el id del evento si no hay nombre. */
export function nombreDelArchivo(nombreEvento, linkId) {
  const limpio = String(nombreEvento || '')
    .toLowerCase()
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-+|-+$/g, '')
    .slice(0, 60);

  return `ventas-${limpio || `evento-${linkId}`}.xlsx`;
}

/**
 * Listado de ventas de un evento, dentro del modal de edición.
 *
 * Muestra los datos de contacto de los compradores, así que el servidor sólo lo
 * responde a quien administra la página.
 *
 * Con recordId en vez de linkId son las ventas de un evento que se borró: se
 * ven igual —compras, totales, Excel, devoluciones— pero en sólo lectura. Lo
 * que necesita el evento vivo (modificar o cancelar compras, la puerta, el
 * link de la venta) no aparece.
 */
function PanelVentas({ linkId, recordId, apiUrl, token, nombreEvento = '' }) {
  const eliminado = Boolean(recordId);
  const consulta = eliminado ? `record_id=${recordId}` : `link_id=${linkId}`;
  const [datos, setDatos] = useState(null);
  const [cargando, setCargando] = useState(true);
  const [error, setError] = useState(null);
  const [porCancelar, setPorCancelar] = useState(null);
  const [cancelando, setCancelando] = useState(false);
  const [errorCancelacion, setErrorCancelacion] = useState(null);
  const [porModificar, setPorModificar] = useState(null);
  const [avisoModificacion, setAvisoModificacion] = useState(null);
  const [porDevolver, setPorDevolver] = useState(null);

  /** El servidor contesta con las ventas ya actualizadas y cómo le fue al mail. */
  const alModificar = (cuerpo) => {
    setDatos(cuerpo.ventas);
    setAvisoModificacion(
      cuerpo.mail && cuerpo.mail.enviado
        ? { ok: true, texto: `Compra de ${porModificar.nombre} modificada. Le mandamos un mail con la entrada actualizada.` }
        : {
            ok: false,
            texto: `Compra de ${porModificar.nombre} modificada, pero no pudimos mandarle el mail${
              cuerpo.mail && cuerpo.mail.motivo ? ` (${cuerpo.mail.motivo})` : ''
            }. Avisale por otro medio.`,
          }
    );
    setPorModificar(null);
  };

  /** Devuelta o en verificación: el servidor manda las ventas ya actualizadas. */
  const alDevolver = (cuerpo) => {
    if (cuerpo.ventas) setDatos((previos) => ({ ...previos, ...cuerpo.ventas }));

    if (cuerpo.estado === 'incierta') {
      setAvisoModificacion({ ok: false, texto: cuerpo.mensaje });
    } else {
      const mail = cuerpo.mail && cuerpo.mail.enviado
        ? 'Le mandamos un mail avisándole.'
        : 'No pudimos mandarle el mail: avisale por otro medio.';
      const entradas = cuerpo.entradas_error ? ` ${cuerpo.entradas_error}` : '';

      setAvisoModificacion({
        ok: !cuerpo.entradas_error,
        texto: `Le devolviste ${formatearPrecio(cuerpo.monto)} a ${cuerpo.nombre} por Mercado Pago. ${mail}${entradas}`,
      });
    }
    setPorDevolver(null);
  };

  const cargar = async () => {
    setCargando(true);
    setError(null);

    try {
      const r = await fetch(`${apiUrl}/entradas/ventas.php?${consulta}`, {
        headers: { Authorization: `Bearer ${token}` },
      });
      const cuerpo = await r.json();

      if (!r.ok) {
        setError(cuerpo.error || 'No pudimos cargar las ventas');
        return;
      }

      setDatos(cuerpo);
    } catch (e) {
      setError('No pudimos conectarnos al servidor');
    } finally {
      setCargando(false);
    }
  };

  useEffect(() => {
    cargar();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [linkId, recordId]);

  const exportar = async () => {
    // La descarga necesita la cabecera de sesión, así que no puede ser un
    // enlace directo: se trae el archivo y se descarga desde memoria.
    const r = await fetch(
      `${apiUrl}/entradas/ventas.php?${consulta}&formato=excel&evento=${encodeURIComponent(nombreEvento)}`,
      { headers: { Authorization: `Bearer ${token}` } }
    );

    if (!r.ok) {
      setError('No pudimos generar el archivo');
      return;
    }

    const blob = await r.blob();
    const url = URL.createObjectURL(blob);
    const enlace = document.createElement('a');

    enlace.href = url;
    // El servidor manda el nombre en la cabecera, pero una descarga desde
    // memoria no la mira: se repite acá para que el archivo no se llame como
    // una cadena de números.
    enlace.download = nombreDelArchivo(nombreEvento, eliminado ? `eliminado-${recordId}` : linkId);
    document.body.appendChild(enlace);
    enlace.click();
    document.body.removeChild(enlace);
    URL.revokeObjectURL(url);
  };

  /**
   * Cancelar devuelve los lugares al cupo y no se deshace desde acá, así que
   * se pregunta antes. El servidor contesta con las ventas ya actualizadas:
   * volver a pedirlas mostraría un cupo viejo por un instante.
   */
  const confirmarCancelacion = async () => {
    setCancelando(true);
    // Aparte del error de carga: ése reemplaza el panel entero, y una
    // cancelación fallida no puede llevarse puesto el listado de ventas.
    setErrorCancelacion(null);

    try {
      const r = await fetch(`${apiUrl}/entradas/cancelar.php`, {
        method: 'POST',
        headers: { Authorization: `Bearer ${token}`, 'Content-Type': 'application/json' },
        body: JSON.stringify({ codigo: porCancelar.codigo }),
      });
      const cuerpo = await r.json();

      if (!r.ok) {
        setErrorCancelacion(cuerpo.error || 'No pudimos cancelar la compra');
        return;
      }

      setDatos(cuerpo.ventas);
      setPorCancelar(null);
    } catch (e) {
      setErrorCancelacion('No pudimos conectarnos al servidor');
    } finally {
      setCancelando(false);
    }
  };

  if (cargando) {
    return <p className="text-tinta-suave py-6">Cargando ventas...</p>;
  }

  if (error) {
    return <p className="text-sm text-red-700 bg-red-50 border border-red-200 px-4 py-3">{error}</p>;
  }

  const { ordenes = [], resumen = {}, capacidad = 0 } = datos || {};
  // Devolver sale de la cuenta de quien organizó: una página que sólo
  // colaboró en un evento borrado ve sus compras, pero no devuelve.
  const puedeDevolver = Boolean(datos && datos.devoluciones) && !(datos && datos.puede_devolver === false);

  return (
    <div className="space-y-6">
      <div className="grid grid-cols-2 md:grid-cols-4 gap-3">
        <Dato etiqueta="VENDIDAS" valor={capacidad ? `${resumen.vendidas}/${capacidad}` : resumen.vendidas} />
        <Dato etiqueta="RESERVANDO" valor={resumen.reservadas} />
        {/* Ocupan lugar pero no son ventas: van aparte, sin plata. */}
        {resumen.invitados > 0 && (
          <Dato etiqueta="INVITADOS" valor={resumen.invitados} detalle="sin costo, no suman a lo recaudado" />
        )}
        {resumen.ingresadas > 0 && (
          <Dato etiqueta="ENTRARON" valor={`${resumen.ingresadas}/${resumen.vendidas}`} />
        )}
        {/* Si el evento sumó las comisiones al precio, lo recaudado es lo que
            pagaron quienes compraron: se separa lo que valían las entradas de
            lo que se les sumó, que no es del organizador. */}
        <Dato
          etiqueta="RECAUDADO"
          valor={formatearPrecio(resumen.recaudado)}
          detalle={[
            resumen.cargos_al_comprador > 0
              ? `${formatearPrecio(resumen.precio_entradas)} en entradas y ${formatearPrecio(resumen.cargos_al_comprador)} de comisiones que pagaron quienes compraron`
              : null,
            resumen.devuelto > 0 ? `se devolvieron ${formatearPrecio(resumen.devuelto)}` : null,
          ].filter(Boolean).join('; ') || null}
        />
        {/* Lo que efectivamente entra a la cuenta. Es el número con el que el
            dueño pone precios, así que tiene que estar descontado todo: antes
            restaba sólo la comisión de Rezonar e ignoraba la de Mercado Pago,
            que sale del mismo total y es la más grande de las dos. */}
        <Dato
          etiqueta="TE QUEDA"
          valor={formatearPrecio(resumen.neto !== undefined ? resumen.neto : resumen.recaudado)}
          detalle={detalleDeDescuentos(resumen)}
        />
      </div>

      {/* Sólo pasa si alguien pagó después de que venciera su reserva y otro
          ya había tomado el lugar: el pago se acredita igual, y hay que
          reubicar a uno de los dos antes del día del evento. */}
      {resumen.lugares_en_conflicto && resumen.lugares_en_conflicto.length > 0 && (
        <p role="alert" className="text-sm text-red-700 bg-red-50 border border-red-200 px-4 py-3">
          Hay lugares vendidos dos veces: {resumirLugares(resumen.lugares_en_conflicto)}.
          Pasó porque alguien pagó con la reserva vencida. Escribile a uno de los dos
          para ofrecerle otro lugar.
        </p>
      )}

      {/* Los dos links que se le pasan a alguien sin cuenta: el que muestra
          cómo viene la venta y el de la puerta. Van juntos y acá, con las
          ventas, porque se reparten en el mismo momento —cuando se arma el
          show— y porque es lo que se está mirando. Un evento borrado no
          tiene ni venta ni puerta. */}
      {eliminado ? (
        <div role="note" className="flex gap-3 text-sm text-tinta-media bg-papel-hueso border border-borde px-4 py-3">
          <Lock className="w-4 h-4 mt-0.5 shrink-0 text-tinta-suave" aria-hidden="true" />
          <p>
            Este evento fue eliminado: sus ventas se ven en sólo lectura. Ya no se pueden
            modificar ni cancelar compras, ni usar la puerta, el cupo o el plano.
            {puedeDevolver
              ? ' Las devoluciones siguen funcionando, porque el pago sigue en Mercado Pago (sólo la compra completa).'
              : datos.devoluciones
                ? ' Las devoluciones las hace la página que organizó el evento.'
                : ''}
          </p>
        </div>
      ) : (
        <div className="grid gap-6 lg:grid-cols-2">
          <LinkDeVenta linkId={linkId} apiUrl={apiUrl} token={token} />
          <LinkDePuerta linkId={linkId} apiUrl={apiUrl} token={token} />
        </div>
      )}

      {resumen.por_tipo && resumen.por_tipo.length > 0 && (
        <div className="border border-borde bg-white p-4">
          <p className="text-xs font-bold text-tinta-suave tracking-wide mb-2">VENDIDAS POR TIPO</p>
          <ul className="text-sm space-y-1">
            {resumen.por_tipo.map((t) => (
              <li key={t.tipo} className="flex justify-between gap-4">
                <span className="text-tinta">
                  {t.vendidas} {t.nombre}
                  {t.personas_por_unidad > 1 && ` (${t.personas} ${t.personas === 1 ? 'persona' : 'personas'})`}
                </span>
                <span className="text-tinta-media">{formatearPrecio(t.recaudado)}</span>
              </li>
            ))}
          </ul>
        </div>
      )}

      <ComisionDeLaPlataforma resumen={resumen} />

      <Acreditacion resumen={resumen} />

      <div className="flex items-center gap-3">
        <button
          type="button"
          onClick={cargar}
          className="text-sm text-tinta-media hover:text-tinta flex items-center gap-2"
        >
          <RefreshCw className="w-4 h-4" />
          Actualizar
        </button>

        {ordenes.length > 0 && (
          <button
            type="button"
            onClick={exportar}
            className="text-sm text-tinta-media hover:text-tinta flex items-center gap-2"
          >
            <Download className="w-4 h-4" />
            Exportar Excel
          </button>
        )}
      </div>

      {avisoModificacion && (
        <p
          role="status"
          className={`text-sm px-3 py-2 mb-4 border ${
            avisoModificacion.ok
              ? 'text-verde-oscuro bg-white border-borde'
              : 'text-amber-800 bg-amber-50 border-amber-200'
          }`}
        >
          {avisoModificacion.texto}
        </p>
      )}

      {ordenes.length === 0 ? (
        <p className="text-tinta-suave text-sm border border-borde bg-white p-6">
          Todavía no hay ventas para este evento.
        </p>
      ) : (
        <div className="overflow-x-auto border border-borde">
          <table className="w-full text-sm">
            <thead>
              <tr className="bg-papel-hueso text-tinta-suave text-left">
                <th className="px-3 py-2 font-bold">Estado</th>
                <th className="px-3 py-2 font-bold">Nombre</th>
                <th className="px-3 py-2 font-bold">Contacto</th>
                <th className="px-3 py-2 font-bold text-right">Cant.</th>
                <th className="px-3 py-2 font-bold text-right">Total</th>
                <th className="px-3 py-2"><span className="sr-only">Acciones</span></th>
              </tr>
            </thead>
            <tbody>
              {ordenes.map((o) => (
                <tr key={o.id} className="border-t border-borde">
                  <td className="px-3 py-2 whitespace-nowrap">
                    <span className={`text-xs px-2 py-0.5 rounded ${colorDeEstado(o.estado)}`}>
                      {etiquetaDeEstado(o.estado)}
                    </span>
                    {o.invitado && (
                      <span className="block mt-1 text-xs px-2 py-0.5 rounded bg-verde-claro text-verde-oscuro w-fit">
                        Invitado
                      </span>
                    )}
                  </td>
                  <td className="px-3 py-2 text-tinta">
                    {o.nombre}
                    <span className="block text-xs text-tinta-suave font-mono">{o.codigo}</span>
                    {o.modificada_en && (
                      <span className="block text-xs text-tinta-suave">modificada el {fechaCorta(o.modificada_en)}</span>
                    )}
                    {o.devolucion_error && (
                      <span role="note" className="block text-xs text-red-700">
                        Devolución no realizada: {o.devolucion_error}
                        {o.devolucion_error_en && ` (${fechaYHora(o.devolucion_error_en)})`}
                      </span>
                    )}
                    {o.lugares && o.lugares.length > 0 && (
                      <span
                        className={`block text-xs ${
                          o.lugares_en_conflicto && o.lugares_en_conflicto.length > 0
                            ? 'text-red-700 font-bold'
                            : 'text-tinta-media'
                        }`}
                      >
                        {resumirLugares(o.lugares)}
                      </span>
                    )}
                    {o.items && o.items.length > 0 && (
                      <span className="block text-xs text-tinta-media">{resumirTipos(o.items)}</span>
                    )}
                  </td>
                  <td className="px-3 py-2 text-tinta-media">
                    {o.email && <a href={`mailto:${o.email}`} className="hover:text-tinta block">{o.email}</a>}
                    <Telefono numero={o.telefono} nombre={o.nombre} />
                  </td>
                  <td className="px-3 py-2 text-tinta text-right">
                    {o.cantidad}
                    {o.estado === 'pagada' && o.ingresadas > 0 && (
                      <span className="block text-xs text-verde-oscuro whitespace-nowrap">
                        {o.ingresadas >= o.cantidad ? 'entró' : `entraron ${o.ingresadas}`}
                      </span>
                    )}
                  </td>
                  <td className="px-3 py-2 text-tinta text-right whitespace-nowrap">
                    {formatearPrecio(o.total, o.moneda)}
                    {cargosDeLaOrden(o) > 0 && (
                      <span className="block text-xs text-tinta-suave">
                        entradas {formatearPrecio(o.total - cargosDeLaOrden(o), o.moneda)}
                        {' + '}comisiones {formatearPrecio(cargosDeLaOrden(o), o.moneda)}
                      </span>
                    )}
                    {Number(o.devuelto) > 0 && (
                      <span className="block text-xs text-tinta-media">
                        devuelto {formatearPrecio(o.devuelto, o.moneda)}
                        {fechaCorta(o.devuelta_en) && ` el ${fechaCorta(o.devuelta_en)}`}
                      </span>
                    )}
                    {o.mp_neto !== null && o.mp_neto !== undefined && (
                      <span className="block text-xs text-tinta-suave">
                        te quedan {formatearPrecio(Number(o.mp_neto) - (Number(o.devuelto) || 0), o.moneda)}
                        {fechaCorta(o.acreditacion_en) && ` el ${fechaCorta(o.acreditacion_en)}`}
                      </span>
                    )}
                  </td>
                  <td className="px-3 py-2 text-right whitespace-nowrap">
                    {!eliminado && sePuedeModificar(o.estado) && !o.invitado && (
                      <button
                        type="button"
                        onClick={() => {
                          setAvisoModificacion(null);
                          setPorModificar(o);
                        }}
                        className="text-xs text-tinta-suave hover:text-tinta transition mr-3"
                      >
                        Modificar
                      </button>
                    )}
                    {puedeDevolver && (sePuedeDevolver(o) || tieneDevoluciones(o)) && (
                      <button
                        type="button"
                        onClick={() => {
                          setAvisoModificacion(null);
                          setPorDevolver(o);
                        }}
                        className="text-xs text-tinta-suave hover:text-tinta transition mr-3"
                      >
                        {sePuedeDevolver(o) ? 'Devolver' : 'Devoluciones'}
                      </button>
                    )}
                    {!eliminado && sePuedeCancelar(o.estado) && (
                      <button
                        type="button"
                        onClick={() => setPorCancelar(o)}
                        className="text-xs text-tinta-suave hover:text-red-700 transition"
                      >
                        Cancelar
                      </button>
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}

      {porModificar && (
        <ModificarCompra
          codigo={porModificar.codigo}
          apiUrl={apiUrl}
          token={token}
          onCerrar={() => setPorModificar(null)}
          onModificada={alModificar}
        />
      )}

      {porDevolver && (
        <DevolverCompra
          codigo={porDevolver.codigo}
          apiUrl={apiUrl}
          token={token}
          onCerrar={() => setPorDevolver(null)}
          onDevuelta={alDevolver}
        />
      )}

      {porCancelar && (
        <div className="fixed inset-0 bg-white bg-opacity-80 z-50 flex items-center justify-center p-4">
          <div className="bg-white border border-borde-fuerte rounded-lg p-6 max-w-sm w-full">
            <h4 className="text-tinta font-bold text-lg mb-2">¿Cancelar esta compra?</h4>
            <p className="text-sm text-tinta-media mb-1">
              {porCancelar.cantidad}{' '}
              {porCancelar.cantidad === 1 ? 'entrada' : 'entradas'} de {porCancelar.nombre}.
            </p>
            <p className="text-sm text-tinta-suave mb-6">
              Los lugares vuelven a estar disponibles y la compra queda registrada como cancelada.
            </p>

            {errorCancelacion && (
              <p role="alert" className="text-sm text-red-700 bg-red-50 border border-red-200 px-3 py-2 mb-4">
                {errorCancelacion}
              </p>
            )}

            <div className="flex gap-3 justify-end">
              <button
                type="button"
                onClick={() => {
                  setPorCancelar(null);
                  setErrorCancelacion(null);
                }}
                disabled={cancelando}
                className="px-4 py-2 text-sm text-tinta-media hover:text-tinta transition"
              >
                Volver
              </button>
              <button
                type="button"
                onClick={confirmarCancelacion}
                disabled={cancelando}
                className="px-4 py-2 text-sm font-bold bg-red-600 text-white rounded hover:bg-red-500 transition disabled:opacity-50"
              >
                {cancelando ? 'Cancelando...' : 'Cancelar la compra'}
              </button>
            </div>
          </div>
        </div>
      )}
    </div>
  );
}

/** Fecha corta, o null si no hay dato. Mercado Pago la manda con hora. */
export function fechaCorta(momento) {
  if (!momento) return null;

  const [anio, mes, dia] = String(momento).slice(0, 10).split('-');

  return dia ? `${dia}/${mes}/${anio}` : null;
}

/**
 * Cuándo y cuánto entra la plata, según Mercado Pago.
 *
 * "Te queda" es una cuenta nuestra: el total menos nuestra comisión. Esto es
 * otra cosa —lo que Mercado Pago dice que va a depositar, ya descontada
 * también la suya— y por eso puede no coincidir. El plazo lo fija cada
 * vendedor en su cuenta de Mercado Pago, no Rezonar: con tarjeta de crédito
 * puede ser un mes, con dinero en cuenta el mismo día.
 */
export /**
 * Lo que la plataforma pidió de comisión contra lo que Mercado Pago cobró.
 *
 * Mandar el marketplace_fee es pedir; que se cobre depende de que la cuenta
 * esté conectada por OAuth desde nuestra aplicación. Cuando no lo está, Mercado
 * Pago ignora el pedido sin devolver ningún error: la venta se cobra igual y la
 * comisión no entra. Sin esto, esa diferencia no se ve en ninguna parte.
 *
 * Sólo aparece cuando hay algo raro que decir: si lo pedido y lo cobrado
 * coinciden, no hace falta ocupar la pantalla para confirmarlo.
 */
function ComisionDeLaPlataforma({ resumen }) {
  const pedida = resumen.comision || 0;
  const cobrada = resumen.comision_cobrada;
  const sinDato = resumen.comision_sin_dato || 0;

  if (pedida <= 0 || cobrada === undefined || cobrada === null) return null;

  const falta = Math.round((pedida - cobrada) * 100) / 100;

  // Menos de un peso es redondeo, no un problema.
  if (falta < 1) return null;

  return (
    <div className="px-4 py-3 rounded-xl border border-amber-200 bg-amber-50 text-sm text-amber-900">
      <p>
        <strong className="font-semibold">
          De {formatearPrecio(pedida)} de comisión, Mercado Pago cobró {formatearPrecio(cobrada)}.
        </strong>{' '}
        Suele pasar cuando la cuenta de cobro no quedó conectada desde Rezonar: la venta se
        hace igual, pero el reparto no.
      </p>
      {sinDato > 0 && (
        <p className="mt-1 text-amber-800">
          Hay {sinDato} {sinDato === 1 ? 'venta' : 'ventas'} de las que todavía no tenemos el
          desglose; el número puede cambiar.
        </p>
      )}
    </div>
  );
}

function Acreditacion({ resumen }) {
  const porAcreditar = resumen.por_acreditar || 0;
  const acreditado = resumen.acreditado || 0;
  const sinDato = resumen.ventas_sin_dato || 0;

  if (porAcreditar === 0 && acreditado === 0 && sinDato === 0) {
    return null;
  }

  const proxima = fechaCorta(resumen.proxima_acreditacion);

  return (
    <div className="border border-borde bg-white p-4 text-sm">
      <div className="flex flex-wrap items-baseline gap-x-6 gap-y-2">
        <span className="text-tinta-suave">
          Ya disponible <strong className="text-tinta">{formatearPrecio(acreditado)}</strong>
        </span>

        {porAcreditar > 0 && (
          <span className="text-tinta-suave">
            Por acreditarse <strong className="text-tinta">{formatearPrecio(porAcreditar)}</strong>
            {proxima && <span className="text-tinta-suave"> · desde el {proxima}</span>}
          </span>
        )}
      </div>

      <p className="text-xs text-tinta-suave mt-2">
        Según Mercado Pago, ya descontada su comisión. El plazo lo elegís en tu cuenta
        de Mercado Pago, en Costos y plazos.
        {sinDato > 0 && ` (${sinDato} ${sinDato === 1 ? 'venta' : 'ventas'} sin este dato: son anteriores a que lo empezáramos a guardar.)`}
      </p>
    </div>
  );
}

/**
 * Teléfono del comprador, como link directo a WhatsApp.
 *
 * Es por donde se le escribe en la práctica: avisar de un cambio de horario o
 * confirmar una reserva se hace por ahí, no llamando.
 *
 * Si el número está tan mal escrito que no se puede armar un WhatsApp
 * confiable, se deja como texto en vez de mandar a un número equivocado.
 */
function Telefono({ numero, nombre }) {
  const url = urlDeWhatsApp(numero);

  if (!url) {
    return <span className="block text-xs" title="No se pudo interpretar el número">{numero}</span>;
  }

  return (
    <a
      href={url}
      target="_blank"
      rel="noopener noreferrer"
      aria-label={`Escribirle por WhatsApp a ${nombre}`}
      className="hover:text-verde-oscuro flex items-center gap-1 text-xs transition"
    >
      <IconoDeMarca red="whatsapp" className="w-3.5 h-3.5 shrink-0" />
      {numero}
    </a>
  );
}

/**
 * Qué se descontó del recaudado, con cada comisión por su nombre.
 *
 * Las dos juntas explican la diferencia entre lo que entró y lo que queda. Sin
 * nombrarlas, la resta no cierra y parece que faltara plata.
 */
function detalleDeDescuentos(resumen) {
  const partes = [];

  // Lo cobrado y no lo pedido: acá va lo que pasó. Si Mercado Pago ignoró el
  // split, esta línea tiene que decir que Rezonar no se llevó nada, y el aviso
  // de más abajo es el que explica la diferencia.
  const nuestra = resumen.comision_cobrada !== undefined
    ? resumen.comision_cobrada
    : resumen.comision;

  if (nuestra > 0) {
    partes.push(`${formatearPrecio(nuestra)} de Rezonar`);
  }

  if (resumen.comision_mercadopago > 0) {
    partes.push(`${formatearPrecio(resumen.comision_mercadopago)} de Mercado Pago`);
  }

  return partes.length ? `menos ${partes.join(' y ')}` : null;
}

/** Lo que se le sumó a quien compró por las comisiones (0 si no se sumó nada). */
function cargosDeLaOrden(o) {
  return Math.round(((Number(o.cargo_mercadopago) || 0) + (Number(o.cargo_plataforma) || 0)) * 100) / 100;
}

function Dato({ etiqueta, valor, detalle }) {
  return (
    <div className="border border-borde bg-white p-4">
      <p className="text-xs text-tinta-suave tracking-wide mb-1">{etiqueta}</p>
      <p className="text-xl font-bold text-tinta">{valor}</p>
      {detalle && <p className="text-xs text-tinta-suave mt-1">{detalle}</p>}
    </div>
  );
}

export default PanelVentas;
