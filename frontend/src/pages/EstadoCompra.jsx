import React, { useState, useEffect, useRef } from 'react';
import { useParams, Link } from 'react-router';
import { Helmet } from 'react-helmet-async';
import { Check, Clock, X, Loader2, Mail, MapPin, CalendarClock, Handshake } from 'lucide-react';
import BotonDescarga from '../components/BotonDescarga';
import PuntoDeRetiro from '../components/PuntoDeRetiro';
import Sugerencias from '../components/Sugerencias';
import { formatearPrecio } from '../utils/entradas';
import { DIAS, FRANJAS, NOMBRES_DE_FORMAS, describirClaves, tokenDeDescarga } from '../utils/productos';
import { nombreDelEstado, describirEntrega } from '../utils/pedidos';
import { evento } from '../utils/metaPixel';

/**
 * Lo que dice arriba un pedido de un físico pagado, según por dónde va (#44).
 * Ingresado usa el de "pagada".
 */
const ENCABEZADOS_DEL_PEDIDO = {
  con_fecha: { titulo: 'Tu pedido tiene fecha de entrega', detalle: 'Te avisamos por mail si cambia.' },
  enviado: { titulo: 'Tu pedido está en camino', detalle: 'Te mandamos por mail los datos del envío.' },
  entregado: { titulo: '¡Tu pedido fue entregado!', detalle: 'Que lo disfrutes.' },
  cancelado: { titulo: 'Tu pedido se canceló', detalle: 'Te mandamos el motivo por mail.' },
};

/** Los de un pedido que se retira (#53). */
const ENCABEZADOS_DEL_RETIRO = {
  con_fecha: { titulo: 'Tu pedido tiene fecha de retiro', detalle: 'Te avisamos por mail si cambia.' },
  enviado: { titulo: 'Tu pedido está listo para retirar', detalle: 'Ya podés pasar a buscarlo.' },
  entregado: { titulo: '¡Retiraste tu pedido!', detalle: 'Que lo disfrutes.' },
};

/**
 * Pantalla a la que vuelve el comprador de un producto digital desde Mercado
 * Pago: /compra/:codigo. La hermana de EstadoOrden.
 *
 * El servidor concilia con Mercado Pago al consultarla, y mientras siga
 * pendiente se vuelve a preguntar sola un rato.
 *
 * Para descargar ahí mismo hace falta el token, que nunca va en la URL: se
 * guardó en este navegador antes de salir a pagar. Si no está —se pagó desde
 * otro dispositivo— el link llega por mail igual.
 *
 * Un pedido de un físico (#43) no tiene descarga: muestra el detalle, la
 * dirección (la calle llega recortada de la API), los horarios y el estado
 * del pedido con su línea de tiempo (#44).
 */
function EstadoCompra({ apiUrl }) {
  const { codigo } = useParams();
  const [orden, setOrden] = useState(null);
  const [cargando, setCargando] = useState(true);
  const [error, setError] = useState(null);
  const [intentos, setIntentos] = useState(0);
  const token = useRef(tokenDeDescarga(codigo)).current;

  useEffect(() => {
    let vigente = true;

    const consultar = async () => {
      try {
        const r = await fetch(`${apiUrl}/public/orden-producto.php?codigo=${encodeURIComponent(codigo)}`);
        const cuerpo = await r.json();

        if (!vigente) return;

        if (!r.ok) {
          setError(cuerpo.error || 'No encontramos esa compra');
          return;
        }

        setOrden(cuerpo.orden);
      } catch (e) {
        if (vigente) setError('No pudimos conectarnos');
      } finally {
        if (vigente) setCargando(false);
      }
    };

    consultar();

    return () => { vigente = false; };
  }, [apiUrl, codigo, intentos]);

  // La compra, en el pixel de quien vendió, una sola vez por orden.
  const yaRegistrada = useRef(false);

  useEffect(() => {
    if (!orden || orden.estado !== 'pagada' || yaRegistrada.current) {
      return;
    }

    yaRegistrada.current = true;

    evento(orden.meta_pixel_id, 'Purchase', {
      content_type: 'product',
      content_name: orden.producto,
      num_items: orden.cantidad || 1,
      value: orden.total,
      currency: orden.moneda,
    });
  }, [orden]);

  useEffect(() => {
    if (!orden || orden.estado !== 'pendiente' || intentos >= 10) {
      return undefined;
    }

    const id = setTimeout(() => setIntentos((n) => n + 1), 3000);

    return () => clearTimeout(id);
  }, [orden, intentos]);

  if (cargando && !orden) {
    return (
      <Marco>
        <Loader2 className="w-8 h-8 animate-spin text-tinta-suave mx-auto" />
        <span className="sr-only">Cargando…</span>
      </Marco>
    );
  }

  if (error) {
    return (
      <Marco>
        <X className="w-12 h-12 text-red-700 mx-auto mb-4" />
        <h1 className="text-2xl font-bold text-tinta mb-2">No encontramos tu compra</h1>
        <p className="text-tinta-suave">{error}</p>
      </Marco>
    );
  }

  const fisico = orden.tipo === 'fisico';
  const curso = orden.tipo === 'curso';

  const estados = {
    pagada: {
      icono: <Check className="w-8 h-8 text-tinta" />,
      fondo: 'bg-verde',
      titulo: fisico ? '¡Recibimos tu pedido!' : '¡Listo!',
      detalle: fisico ? 'Tu pago está aprobado. Te mandamos el detalle por mail.' : 'Tu pago está aprobado.',
    },
    pendiente: {
      icono: <Clock className="w-8 h-8 text-tinta" />,
      fondo: 'bg-amber-600',
      titulo: 'Estamos confirmando tu pago',
      detalle: 'Mercado Pago todavía no nos confirmó la operación. Puede tardar unos segundos.',
    },
    vencida: {
      icono: <Clock className="w-8 h-8 text-tinta" />,
      fondo: 'bg-papel-hueso',
      titulo: 'La compra no se completó',
      detalle: fisico
        ? 'No recibimos el pago a tiempo. Si pagaste, te va a llegar el detalle por mail apenas se confirme.'
        : 'No recibimos el pago a tiempo. Si pagaste, te va a llegar el link por mail apenas se confirme.',
    },
    rechazada: {
      icono: <X className="w-8 h-8 text-tinta" />,
      fondo: 'bg-red-700',
      titulo: 'El pago fue rechazado',
      detalle: 'Mercado Pago no aprobó la operación. Podés intentar de nuevo con otro medio de pago.',
    },
    cancelada: {
      icono: <X className="w-8 h-8 text-tinta" />,
      fondo: 'bg-papel-hueso',
      titulo: 'La compra se canceló',
      detalle: 'No llegó a completarse. Podés volver a intentarlo.',
    },
  };

  const encabezadoDelPedido = fisico && orden.estado === 'pagada' && (
    (orden.forma_entrega === 'retiro' && ENCABEZADOS_DEL_RETIRO[orden.estado_pedido])
    || ENCABEZADOS_DEL_PEDIDO[orden.estado_pedido]
  );
  const estado = encabezadoDelPedido
    ? {
      ...estados.pagada,
      ...encabezadoDelPedido,
      ...(orden.estado_pedido === 'cancelado'
        ? { icono: <X className="w-8 h-8 text-tinta" />, fondo: 'bg-papel-hueso' }
        : {}),
    }
    : estados[orden.estado] || estados.pendiente;

  return (
    <Marco>
      <div className={`w-16 h-16 rounded-full flex items-center justify-center mx-auto mb-6 ${estado.fondo}`}>
        {estado.icono}
      </div>

      <h1 className="text-3xl font-bold text-tinta mb-2">{estado.titulo}</h1>
      <p className="text-tinta-suave mb-8">{estado.detalle}</p>

      {fisico ? <Pedido orden={orden} /> : (
        <div className="border border-borde bg-white p-6 text-left mb-6">
          <p className="text-xs text-tinta-suave tracking-wide mb-1">Producto</p>
          <p className="text-tinta font-bold mb-4">{orden.producto}</p>

          <div className="border-t border-borde pt-4 flex justify-between text-sm">
            <span className="text-tinta-suave">Compra {orden.codigo}</span>
            {orden.total > 0 && (
              <span className="text-tinta font-bold">{formatearPrecio(orden.total, orden.moneda)}</span>
            )}
          </div>
        </div>
      )}

      {orden.estado === 'pagada' && curso && orden.curso_url && (
        <div className="mb-6">
          <a href={orden.curso_url} className="inline-block bg-tinta text-white px-6 py-3 font-bold">
            Entrar al curso
          </a>
        </div>
      )}

      {orden.estado === 'pagada' && !fisico && !curso && (
        token
          ? <div className="mb-6"><BotonDescarga apiUrl={apiUrl} token={token} /></div>
          : (
            <p className="flex items-center justify-center gap-2 text-tinta mb-6">
              <Mail className="w-5 h-5 shrink-0" />
              Te mandamos el link de descarga a tu email.
            </p>
          )
      )}

      {orden.url_slug && (
        <Link to={`/${orden.url_slug}`} className="text-tinta-media hover:text-tinta text-sm">
          ← Volver a {orden.pagina}
        </Link>
      )}

      {/* Acaba de comprar: es el momento de mostrarle qué más hay. */}
      {orden.estado === 'pagada' && orden.link_id && (
        <Sugerencias tipo="producto" id={orden.link_id} apiUrl={apiUrl} className="mt-10 text-tinta" />
      )}
    </Marco>
  );
}

/**
 * El detalle de un pedido de un físico: lo comprado, la entrega y el estado.
 * La entrega según la forma (#53): con envío, la dirección de quien compró
 * (recortada por la API); con retiro, el punto entero con su mapa.
 */
function Pedido({ orden }) {
  const forma = orden.forma_entrega || 'envio';
  const envio = forma === 'envio' ? orden.envio : null;
  const horarios = orden.horarios;

  return (
    <div className="border border-borde bg-white p-6 text-left mb-6 text-sm">
      <p className="text-xs text-tinta-suave tracking-wide mb-1">Producto</p>
      <p className="text-tinta font-bold text-base">{orden.producto}</p>
      {orden.opciones && <p className="text-tinta-media">{orden.opciones}</p>}

      <dl className="border-t border-borde mt-4 pt-4 space-y-1">
        <div className="flex justify-between">
          <dt className="text-tinta-suave">{formatearPrecio(orden.precio_unitario, orden.moneda)} × {orden.cantidad}</dt>
          <dd>{formatearPrecio(orden.precio_unitario * orden.cantidad, orden.moneda)}</dd>
        </div>
        {forma === 'envio' && (
          <div className="flex justify-between">
            <dt className="text-tinta-suave">Envío</dt>
            <dd>{orden.costo_envio > 0 ? formatearPrecio(orden.costo_envio, orden.moneda) : 'Incluido'}</dd>
          </div>
        )}
        <div className="flex justify-between font-bold">
          <dt>Total</dt>
          <dd>{orden.total > 0 ? formatearPrecio(orden.total, orden.moneda) : 'Gratis'}</dd>
        </div>
      </dl>

      <div className="border-t border-borde mt-4 pt-4">
        <p className="text-xs text-tinta-suave tracking-wide mb-1">Forma de entrega</p>
        <p className="font-semibold text-tinta">{NOMBRES_DE_FORMAS[forma]}</p>
        {forma === 'retiro' && <PuntoDeRetiro retiro={orden.retiro} className="text-tinta mt-2" />}
        {forma === 'coordinar' && (
          <p className="flex items-start gap-2 text-tinta mt-2">
            <Handshake className="w-4 h-4 shrink-0 mt-0.5" aria-hidden="true" />
            <span>Quien vende te contacta para coordinar la entrega.</span>
          </p>
        )}
      </div>

      {envio && (
        <div className="border-t border-borde mt-4 pt-4">
          <p className="text-xs text-tinta-suave tracking-wide mb-1">Entrega</p>
          <p className="flex items-start gap-2 text-tinta">
            <MapPin className="w-4 h-4 shrink-0 mt-0.5" aria-hidden="true" />
            <span>
              {envio.calle}
              <span className="block text-tinta-media">
                {envio.localidad}, {envio.provincia} ({envio.codigo_postal})
              </span>
            </span>
          </p>
          {horarios && (
            <p className="flex items-start gap-2 text-tinta mt-2">
              <CalendarClock className="w-4 h-4 shrink-0 mt-0.5" aria-hidden="true" />
              <span>
                {describirClaves(horarios.dias, DIAS)} · {describirClaves(horarios.franjas, FRANJAS)}
                {horarios.comentario && <span className="block text-tinta-media">{horarios.comentario}</span>}
              </span>
            </p>
          )}
        </div>
      )}

      <div className="border-t border-borde mt-4 pt-4 flex justify-between">
        <span className="text-tinta-suave">Pedido {orden.codigo}</span>
        {orden.estado_pedido && (
          <span className="font-bold text-tinta">
            Estado: {nombreDelEstado(orden.estado_pedido, forma)}
          </span>
        )}
      </div>

      {orden.linea_de_tiempo && orden.linea_de_tiempo.length > 0 && <LineaDeTiempo orden={orden} />}
    </div>
  );
}

/** "30/10". */
const diaYMes = (momento) => {
  const [, mes, dia] = String(momento || '').slice(0, 10).split('-');
  return dia ? `${dia}/${mes}` : '';
};

/**
 * Los pasos del pedido (#44): los que ya pasaron con su fecha, el actual
 * marcado y los que faltan en gris. Con fecha de entrega dice cuándo, y
 * Enviado quién lo lleva.
 */
function LineaDeTiempo({ orden }) {
  const pasos = orden.linea_de_tiempo;
  const actual = pasos.findIndex((p) => p.estado === orden.estado_pedido);

  const extra = (paso) => {
    if (paso.estado === 'con_fecha' && orden.entrega_fecha) {
      return describirEntrega(orden.entrega_fecha, orden.entrega_franja);
    }
    if (paso.estado === 'enviado' && orden.envio_empresa && paso.fecha) return `Lo lleva ${orden.envio_empresa}`;
    return null;
  };

  return (
    <ol aria-label="Seguimiento del pedido" className="border-t border-borde mt-4 pt-4 space-y-3">
      {pasos.map((paso, i) => {
        const hecho = i <= actual && (paso.fecha || i === actual);
        const esActual = i === actual;

        return (
          <li
            key={paso.estado}
            aria-current={esActual ? 'step' : undefined}
            className={`flex items-start gap-3 ${hecho ? 'text-tinta' : 'text-tinta-suave'}`}
          >
            <span
              className={`mt-0.5 w-5 h-5 rounded-full flex items-center justify-center shrink-0 border ${
                hecho
                  ? paso.estado === 'cancelado' ? 'bg-red-700 border-red-700' : 'bg-verde border-verde'
                  : 'bg-white border-borde-fuerte'
              }`}
            >
              {hecho && (paso.estado === 'cancelado'
                ? <X className="w-3 h-3 text-white" aria-hidden="true" />
                : <Check className="w-3 h-3 text-tinta" aria-hidden="true" />)}
            </span>
            <span className="flex-1">
              <span className={esActual ? 'font-bold' : ''}>{paso.etiqueta}</span>
              {paso.fecha && <span className="text-tinta-suave"> · {diaYMes(paso.fecha)}</span>}
              {extra(paso) && <span className="block text-tinta-media">{extra(paso)}</span>}
            </span>
          </li>
        );
      })}
    </ol>
  );
}

function Marco({ children }) {
  return (
    <div className="min-h-screen bg-white flex items-center justify-center p-6">
      <Helmet>
        <title>Tu compra</title>
        <meta name="robots" content="noindex, nofollow" />
      </Helmet>
      <div className="max-w-md w-full text-center">{children}</div>
    </div>
  );
}

export default EstadoCompra;
