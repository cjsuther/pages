import React from 'react';
import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { render, screen, waitFor, fireEvent } from '@testing-library/react';
// Los dos links para compartir tienen sus propios tests: acá sólo estorbarían,
// porque cada uno pide su estado al servidor y correrían la cuenta de llamadas
// de todo lo demás.
vi.mock('../../src/components/LinkDeVenta', () => ({ default: () => null }));
vi.mock('../../src/components/LinkDePuerta', () => ({ default: () => null }));

import PanelVentas, { nombreDelArchivo } from '../../src/components/PanelVentas';

const VENTA = {
  id: 1,
  codigo: 'ABC123DEF456',
  nombre: 'Ana Gómez',
  email: 'ana@example.com',
  telefono: '1122334455',
  cantidad: 2,
  total: '3000.00',
  moneda: 'ARS',
  estado: 'pagada',
};

function respuestaDe(cuerpo, ok = true) {
  return Promise.resolve({ ok, json: () => Promise.resolve(cuerpo) });
}

async function montar({ ordenes = [], resumen = {}, capacidad = 100, ok = true, devoluciones = false } = {}) {
  global.fetch.mockReturnValueOnce(
    respuestaDe(
      ok
        ? { ordenes, resumen: { vendidas: 0, reservadas: 0, recaudado: 0, ...resumen }, capacidad, devoluciones }
        : { error: 'No podés ver las ventas de este evento' },
      ok
    )
  );

  const vista = render(<PanelVentas linkId={100} apiUrl="https://api.test/api" token="tok" />);
  await waitFor(() => expect(screen.queryByText('Cargando ventas...')).not.toBeInTheDocument());

  return vista;
}

describe('PanelVentas', () => {
  beforeEach(() => {
    global.fetch = vi.fn();
  });

  afterEach(() => {
    vi.restoreAllMocks();
  });

  describe('invitados', () => {
    const INVITADO = { ...VENTA, id: 2, codigo: 'FEDCBA654321', nombre: 'Invitada Vip', email: '', telefono: '', total: '0.00', invitado: true };

    it('los marca como invitados y no ofrece modificarlos', async () => {
      await montar({ ordenes: [INVITADO], resumen: { invitados: 2 } });

      expect(screen.getByText('Invitado')).toBeInTheDocument();
      expect(screen.queryByRole('button', { name: 'Modificar' })).not.toBeInTheDocument();
    });

    it('cuenta los lugares de invitados aparte de lo vendido', async () => {
      await montar({ ordenes: [VENTA, INVITADO], resumen: { vendidas: 2, invitados: 3 }, capacidad: 10 });

      expect(screen.getByText('INVITADOS')).toBeInTheDocument();
      expect(screen.getByText('3')).toBeInTheDocument();
      expect(screen.getByText('2/10')).toBeInTheDocument();
    });

    it('sin invitados no aparece el dato', async () => {
      await montar({ ordenes: [VENTA], resumen: { vendidas: 2 } });

      expect(screen.queryByText('INVITADOS')).not.toBeInTheDocument();
    });
  });

  describe('resumen', () => {
    it('muestra vendidas sobre la capacidad', async () => {
      await montar({ resumen: { vendidas: 45 }, capacidad: 100 });

      expect(screen.getByText('45/100')).toBeInTheDocument();
    });

    it('muestra lo recaudado', async () => {
      await montar({ resumen: { recaudado: 67500, comision: 6750, neto: 60750 } });

      // Hay varias tarjetas con importes: se busca dentro de la que corresponde.
      const tarjeta = screen.getByText('RECAUDADO').closest('div');

      expect(tarjeta).toHaveTextContent('67.500');
    });

    /** Lo reservado no está cobrado todavía: no puede sumarse a lo vendido. */
    it('muestra aparte lo que se está reservando', async () => {
      await montar({ resumen: { vendidas: 45, reservadas: 3 } });

      expect(screen.getByText('RESERVANDO')).toBeInTheDocument();
      expect(screen.getByText('3')).toBeInTheDocument();
    });
  });


    /**
     * Es el número con el que el dueño hace sus cuentas: lo recaudado no es lo
     * que le entra si hay comisión de por medio.
     */
    it('muestra lo que le queda después de la comisión', async () => {
      await montar({ resumen: { recaudado: 10000, comision: 1000, neto: 9000 } });

      expect(screen.getByText('TE QUEDA')).toBeInTheDocument();
      expect(screen.getByText(/9\.000/)).toBeInTheDocument();
    });

    /**
     * Las dos comisiones con su nombre. La de Mercado Pago sale del mismo total
     * y es la más grande de las dos: sin nombrarla, la resta no cierra y parece
     * que faltara plata.
     */
    it('detalla las dos comisiones que se descontaron', async () => {
      await montar({
        resumen: {
          recaudado: 10000, comision: 1000, comision_cobrada: 1000,
          comision_mercadopago: 400, neto: 8600,
        },
      });

      expect(screen.getByText(/1\.000 de Rezonar y .*400 de Mercado Pago/)).toBeInTheDocument();
    });

    /**
     * Si Mercado Pago ignoró el split, el desglose tiene que decir lo que pasó
     * —Rezonar no se llevó nada— y no lo que pedimos que pasara.
     */
    it('muestra lo cobrado y no lo pedido', async () => {
      await montar({
        resumen: {
          recaudado: 10000, comision: 1000, comision_cobrada: 0,
          comision_mercadopago: 400, neto: 9600,
        },
      });

      const detalle = screen.getByText(/^menos /);
      expect(detalle).toHaveTextContent('menos $ 400 de Mercado Pago');
      expect(detalle).not.toHaveTextContent('Rezonar');
    });

    /** Con comisiones a cargo de quien compra: lo que pagaron contra lo que vale lo vendido. */
    it('separa lo que valían las entradas de las comisiones que pagaron los compradores', async () => {
      await montar({
        resumen: {
          recaudado: 3557.96, cargos_al_comprador: 557.96, precio_entradas: 3000,
          comision: 300, comision_cobrada: 300, comision_mercadopago: 257.96, neto: 3000,
        },
      });

      expect(screen.getByText(/3\.000 en entradas y .*557,96 de comisiones que pagaron quienes compraron/)).toBeInTheDocument();
    });

    it('sin comisiones a cargo de quien compra, lo recaudado no se explica', async () => {
      await montar({ resumen: { recaudado: 10000, neto: 10000 } });

      expect(screen.queryByText(/de comisiones que pagaron/)).not.toBeInTheDocument();
    });

    it('sin comisiones no muestra el detalle', async () => {
      await montar({
        resumen: { recaudado: 10000, comision: 0, comision_mercadopago: 0, neto: 10000 },
      });

      expect(screen.queryByText(/menos /)).not.toBeInTheDocument();
    });

  describe('listado', () => {
    it('avisa cuando todavía no hay ventas', async () => {
      await montar({ ordenes: [] });

      expect(screen.getByText(/Todavía no hay ventas/)).toBeInTheDocument();
    });

    it('muestra cada compra con su comprador', async () => {
      await montar({ ordenes: [VENTA] });

      expect(screen.getByText('Ana Gómez')).toBeInTheDocument();
      expect(screen.getByText('ABC123DEF456')).toBeInTheDocument();
    });

    /** El dueño necesita poder contactar a quien compró. */
    it('el email abre el cliente de correo', async () => {
      await montar({ ordenes: [VENTA] });

      expect(screen.getByRole('link', { name: 'ana@example.com' }))
        .toHaveAttribute('href', 'mailto:ana@example.com');
    });

    /**
     * Es por donde se le escribe en la práctica: avisar de un cambio de horario
     * se hace por WhatsApp, no llamando.
     */
    it('el teléfono abre WhatsApp, no el marcador', async () => {
      await montar({ ordenes: [VENTA] });

      const enlace = screen.getByRole('link', { name: /WhatsApp a Ana Gómez/ });

      expect(enlace).toHaveAttribute('href', 'https://wa.me/5491122334455');
      expect(enlace).toHaveAttribute('target', '_blank');
    });

    it('sigue mostrando el número tal como lo escribió el comprador', async () => {
      await montar({ ordenes: [{ ...VENTA, telefono: '011 15 2233-4455' }] });

      expect(screen.getByText('011 15 2233-4455')).toBeInTheDocument();
    });

    it('normaliza el 0 y el 15 para armar el link', async () => {
      await montar({ ordenes: [{ ...VENTA, telefono: '011 15 2233-4455' }] });

      expect(screen.getByRole('link', { name: /WhatsApp/ }))
        .toHaveAttribute('href', 'https://wa.me/5491122334455');
    });

    it('respeta el país si el comprador lo puso', async () => {
      await montar({ ordenes: [{ ...VENTA, telefono: '+34 612 345 678' }] });

      expect(screen.getByRole('link', { name: /WhatsApp/ }))
        .toHaveAttribute('href', 'https://wa.me/34612345678');
    });

    /** Mejor dejarlo como texto que mandar al dueño a un número equivocado. */
    it('un número que no se puede interpretar queda como texto', async () => {
      await montar({ ordenes: [{ ...VENTA, telefono: '1234' }] });

      expect(screen.getByText('1234')).toBeInTheDocument();
      expect(screen.queryByRole('link', { name: /WhatsApp/ })).not.toBeInTheDocument();
    });

    it('una compra con comisiones dice cuánto fueron las entradas y cuánto las comisiones', async () => {
      await montar({
        ordenes: [{ ...VENTA, total: '3557.96', cargo_mercadopago: '257.96', cargo_plataforma: '300.00' }],
      });

      expect(screen.getByText(/entradas .*3\.000 \+ comisiones .*557,96/)).toBeInTheDocument();
    });

    it('una compra sin comisiones no muestra ese detalle', async () => {
      await montar({ ordenes: [{ ...VENTA, cargo_mercadopago: '0.00', cargo_plataforma: '0.00' }] });

      expect(screen.queryByText(/\+ comisiones/)).not.toBeInTheDocument();
    });

    it('muestra la cantidad y el total', async () => {
      await montar({ ordenes: [VENTA] });

      expect(screen.getByText('2')).toBeInTheDocument();
      expect(screen.getByText(/3\.000/)).toBeInTheDocument();
    });

    it('traduce el estado a algo legible', async () => {
      await montar({ ordenes: [VENTA] });

      expect(screen.getByText('Pagada')).toBeInTheDocument();
    });

    it('distingue una reserva vencida de una pagada', async () => {
      await montar({
        ordenes: [
          { ...VENTA, id: 1, estado: 'pagada' },
          { ...VENTA, id: 2, codigo: 'XYZ', nombre: 'Luis Paz', estado: 'vencida' },
        ],
      });

      expect(screen.getByText('Pagada')).toBeInTheDocument();
      expect(screen.getByText('Vencida')).toBeInTheDocument();
    });
  });

  describe('exportar', () => {
    it('el botón aparece sólo si hay ventas', async () => {
      await montar({ ordenes: [] });

      expect(screen.queryByText('Exportar Excel')).not.toBeInTheDocument();
    });

    it('aparece cuando hay ventas', async () => {
      await montar({ ordenes: [VENTA] });

      expect(screen.getByText('Exportar Excel')).toBeInTheDocument();
    });

    /**
     * Era un CSV y Excel en español lo abría todo en una columna. El archivo
     * lleva el nombre del evento porque se bajan varios y después se mezclan.
     */
    it('pide el archivo de Excel del evento', async () => {
      await montar({ ordenes: [VENTA] });

      global.fetch.mockReturnValueOnce(Promise.resolve({
        ok: true,
        blob: () => Promise.resolve(new Blob(['x'])),
      }));
      global.URL.createObjectURL = vi.fn(() => 'blob:x');
      global.URL.revokeObjectURL = vi.fn();

      fireEvent.click(screen.getByText('Exportar Excel'));

      await waitFor(() => expect(global.fetch).toHaveBeenCalledTimes(2));
      expect(global.fetch.mock.calls[1][0]).toContain('formato=excel');
    });

    it('el archivo se llama como el evento', () => {
      expect(nombreDelArchivo('Fiesta de fin de año', 7)).toBe('ventas-fiesta-de-fin-de-ano.xlsx');
      expect(nombreDelArchivo('', 7)).toBe('ventas-evento-7.xlsx');
    });
  });

  describe('cuando algo sale mal', () => {
    it('muestra el motivo que da el servidor', async () => {
      await montar({ ok: false });

      expect(screen.getByText(/No podés ver las ventas/)).toBeInTheDocument();
    });

    it('la sesión viaja en la cabecera', async () => {
      await montar({ ordenes: [] });

      expect(global.fetch.mock.calls[0][1].headers.Authorization).toBe('Bearer tok');
    });
  });

  describe('cancelar una compra', () => {
    const abrirElCartel = async () => {
      fireEvent.click(screen.getByText('Cancelar'));
      await screen.findByText('¿Cancelar esta compra?');
    };

    it('ofrece cancelar las compras vigentes', async () => {
      await montar({ ordenes: [VENTA] });

      expect(screen.getByText('Cancelar')).toBeInTheDocument();
    });

    /**
     * Una vencida ya no ocupa lugar y una rechazada nunca lo ocupó: cancelarlas
     * no cambiaría nada y sólo agregaría un botón que no hace lo que promete.
     */
    it.each(['vencida', 'rechazada', 'cancelada'])('no ofrece cancelar una %s', async (estado) => {
      await montar({ ordenes: [{ ...VENTA, estado }] });

      expect(screen.queryByText('Cancelar')).not.toBeInTheDocument();
    });

    /** Devuelve lugares al cupo y no se deshace: se pregunta antes. */
    it('pregunta antes de cancelar', async () => {
      await montar({ ordenes: [VENTA] });

      fireEvent.click(screen.getByText('Cancelar'));

      expect(await screen.findByText('¿Cancelar esta compra?')).toBeInTheDocument();
      expect(global.fetch).toHaveBeenCalledTimes(1, 'todavía no pidió nada al servidor');
    });

    it('volver atrás no cancela nada', async () => {
      await montar({ ordenes: [VENTA] });
      await abrirElCartel();

      fireEvent.click(screen.getByText('Volver'));

      await waitFor(() =>
        expect(screen.queryByText('¿Cancelar esta compra?')).not.toBeInTheDocument()
      );
      expect(global.fetch).toHaveBeenCalledTimes(1);
    });

    it('confirmar manda el código de la compra', async () => {
      await montar({ ordenes: [VENTA] });
      await abrirElCartel();

      global.fetch.mockReturnValueOnce(
        respuestaDe({ cancelada: true, ventas: { ordenes: [], resumen: {}, capacidad: 100 } })
      );
      fireEvent.click(screen.getByText('Cancelar la compra'));

      await waitFor(() => expect(global.fetch).toHaveBeenCalledTimes(2));

      const [url, opciones] = global.fetch.mock.calls[1];

      expect(url).toContain('/entradas/cancelar.php');
      expect(opciones.method).toBe('POST');
      expect(JSON.parse(opciones.body)).toEqual({ codigo: 'ABC123DEF456' });
    });

    /** El servidor contesta con las ventas ya actualizadas: no se repide. */
    it('el listado se actualiza sin volver a pedir las ventas', async () => {
      await montar({ ordenes: [VENTA] });
      await abrirElCartel();

      global.fetch.mockReturnValueOnce(
        respuestaDe({
          cancelada: true,
          ventas: {
            ordenes: [{ ...VENTA, estado: 'cancelada' }],
            resumen: { vendidas: 0, reservadas: 0, recaudado: 0 },
            capacidad: 100,
          },
        })
      );
      fireEvent.click(screen.getByText('Cancelar la compra'));

      await waitFor(() => expect(screen.queryByText('Cancelar')).not.toBeInTheDocument());
      expect(global.fetch).toHaveBeenCalledTimes(2);
    });

    /** Una cancelación fallida no puede llevarse puesto el listado de ventas. */
    it('un rechazo del servidor se explica sin tirar abajo el listado', async () => {
      await montar({ ordenes: [VENTA] });
      await abrirElCartel();

      global.fetch.mockReturnValueOnce(
        respuestaDe({ error: 'ya estaba cancelada' }, false)
      );
      fireEvent.click(screen.getByText('Cancelar la compra'));

      expect(await screen.findByText('ya estaba cancelada')).toBeInTheDocument();
      expect(screen.getByText('Ana Gómez')).toBeInTheDocument();
      expect(screen.getByText('¿Cancelar esta compra?')).toBeInTheDocument();
    });
  });

  describe('cuándo y cuánto se acredita', () => {
    const conAcreditacion = (resumen) => ({
      ordenes: [VENTA],
      resumen: { vendidas: 2, reservadas: 0, recaudado: 3000, ...resumen },
    });

    it('no muestra nada si Mercado Pago no dio ningún dato', async () => {
      await montar({ ordenes: [VENTA] });

      expect(screen.queryByText(/Por acreditarse/)).not.toBeInTheDocument();
    });

    it('separa lo disponible de lo que falta acreditarse', async () => {
      await montar(conAcreditacion({ acreditado: 2400, por_acreditar: 1200 }));

      expect(screen.getByText(/Ya disponible/)).toBeInTheDocument();
      expect(screen.getByText(/Por acreditarse/)).toBeInTheDocument();
    });

    it('dice desde cuándo va a estar disponible', async () => {
      await montar(conAcreditacion({
        acreditado: 0, por_acreditar: 1200, proxima_acreditacion: '2026-09-16 10:30:00',
      }));

      expect(screen.getByText(/desde el 16\/09\/2026/)).toBeInTheDocument();
    });

    /** El plazo lo fija la cuenta de Mercado Pago, no Rezonar. */
    it('aclara de dónde sale el número y dónde se cambia el plazo', async () => {
      await montar(conAcreditacion({ acreditado: 2400, por_acreditar: 0 }));

      expect(screen.getByText(/Costos y plazos/)).toBeInTheDocument();
    });

    /** Un total que parece completo sin estarlo engaña más que ayudar. */
    it('avisa cuántas ventas no tienen el dato', async () => {
      await montar(conAcreditacion({ acreditado: 2400, por_acreditar: 0, ventas_sin_dato: 3 }));

      expect(screen.getByText(/3 ventas sin este dato/)).toBeInTheDocument();
    });

    it('muestra por venta cuánto queda y cuándo', async () => {
      await montar({
        ordenes: [{ ...VENTA, mp_neto: '2400.00', acreditacion_en: '2026-09-16 10:30:00' }],
      });

      expect(screen.getByText(/te quedan .* el 16\/09\/2026/)).toBeInTheDocument();
    });

    it('una venta sin el dato no muestra una línea vacía', async () => {
      await montar({ ordenes: [{ ...VENTA, mp_neto: null, acreditacion_en: null }] });

      expect(screen.queryByText(/te quedan/)).not.toBeInTheDocument();
    });
  });

  describe('orden de las columnas', () => {
    /** Es lo primero que se mira: si la compra vale o no. */
    it('el estado va primero', async () => {
      await montar({ ordenes: [VENTA] });

      const encabezados = screen.getAllByRole('columnheader').map((th) => th.textContent.trim());

      expect(encabezados[0]).toBe('Estado');
    });

    it('cada fila arranca por el estado', async () => {
      await montar({ ordenes: [VENTA] });

      const celdas = screen.getAllByRole('cell');

      expect(celdas[0]).toHaveTextContent('Pagada');
    });
  });

  describe('modificar', () => {
    it('ofrece modificar sólo las compras confirmadas', async () => {
      await montar({ ordenes: [VENTA, { ...VENTA, id: 2, codigo: 'PEND', nombre: 'Beto', estado: 'reservada' }] });

      expect(screen.getAllByRole('button', { name: 'Modificar' })).toHaveLength(1);
    });

    it('marca las compras modificadas', async () => {
      await montar({ ordenes: [{ ...VENTA, modificada_en: '2026-11-02 10:00:00' }] });

      expect(screen.getByText('modificada el 02/11/2026')).toBeInTheDocument();
    });

    async function modificarYGuardar(mail) {
      await montar({ ordenes: [VENTA] });
      global.fetch.mockReturnValueOnce(respuestaDe({
        orden: { ...VENTA, ingresadas: 0, lugares: [], items: [] }, disponibles: 10, plano: null, ocupados: [], tipos: null,
      }));

      fireEvent.click(screen.getByRole('button', { name: 'Modificar' }));
      await screen.findByRole('button', { name: 'Más Entradas' });

      global.fetch.mockReturnValueOnce(respuestaDe({
        modificada: true,
        mail,
        ventas: { ordenes: [{ ...VENTA, cantidad: 3 }], resumen: { vendidas: 3, reservadas: 0, recaudado: 3000 }, capacidad: 100 },
      }));
      fireEvent.click(screen.getByRole('button', { name: 'Más Entradas' }));
      fireEvent.click(screen.getByRole('button', { name: 'Guardar y avisar' }));
    }

    it('al guardar actualiza el listado y avisa que salió el mail', async () => {
      await modificarYGuardar({ enviado: true });

      expect(await screen.findByRole('status')).toHaveTextContent('Le mandamos un mail con la entrada actualizada');
      expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
      expect(screen.getByText('3/100')).toBeInTheDocument();
    });

    it('si el mail falló lo dice, para que se avise por otro medio', async () => {
      await modificarYGuardar({ enviado: false, motivo: 'SMTP caído' });

      expect(await screen.findByRole('status')).toHaveTextContent('no pudimos mandarle el mail (SMTP caído)');
    });
  });
  describe('devoluciones', () => {
    const PAGA = { ...VENTA, total: '10000.00', mp_neto: '9368.81', devuelto: 0 };

    it('con la plataforma apagada no se ofrece devolver', async () => {
      await montar({ ordenes: [PAGA], devoluciones: false });

      expect(screen.queryByRole('button', { name: 'Devolver' })).not.toBeInTheDocument();
    });

    it('se ofrece devolver una venta pagada, no un invitado ni una reserva gratis', async () => {
      await montar({
        devoluciones: true,
        ordenes: [
          PAGA,
          { ...VENTA, id: 2, codigo: 'INVITADO1234', total: '0.00', invitado: true },
          { ...VENTA, id: 3, codigo: 'GRATIS123456', total: '0.00' },
        ],
      });

      expect(screen.getAllByRole('button', { name: 'Devolver' })).toHaveLength(1);
    });

    it('muestra el último intento que no se pudo hacer, con su fecha', async () => {
      await montar({
        devoluciones: true,
        ordenes: [{
          ...PAGA,
          devolucion_error: 'No hay saldo suficiente en la cuenta de Mercado Pago del organizador para hacer la devolución.',
          devolucion_error_en: '2026-11-26 14:05:00',
        }],
      });

      expect(screen.getByRole('note')).toHaveTextContent(
        'Devolución no realizada: No hay saldo suficiente en la cuenta de Mercado Pago del organizador para hacer la devolución. (26/11 14:05)'
      );
    });

    it('una compra devuelta muestra lo devuelto y lo que le queda al organizador', async () => {
      await montar({
        devoluciones: true,
        ordenes: [{ ...PAGA, cantidad: 2, total: '20000.00', mp_neto: '18737.62', devuelto: 9368.81, devuelta_en: '2026-11-26 10:00:00' }],
        resumen: { recaudado: 20000, devuelto: 9368.81, neto: 9368.81 },
      });

      expect(screen.getByText(/devuelto \$\s?9\.368,81 el 26\/11\/2026/)).toBeInTheDocument();
      expect(screen.getByText(/te quedan \$\s?9\.368,81/)).toBeInTheDocument();
      expect(screen.getByText(/se devolvieron \$\s?9\.368,81/)).toBeInTheDocument();
    });

    it('una cancelada con devoluciones deja ver el historial', async () => {
      await montar({
        devoluciones: true,
        ordenes: [{ ...PAGA, estado: 'cancelada', devuelto: 9368.81 }],
      });

      expect(screen.getByRole('button', { name: 'Devoluciones' })).toBeInTheDocument();
    });

    it('al devolver actualiza las ventas y avisa', async () => {
      await montar({ devoluciones: true, ordenes: [PAGA] });

      global.fetch.mockReturnValueOnce(respuestaDe({
        orden: { ...PAGA, cantidad: 2, ingresadas: 0, lugares: [], items: [] },
        desglose: { cobrado: 10000, comision_plataforma: 100, comision_mercadopago: 531.19, neto: 9368.81, devuelto: 0, devolvible: 9368.81 },
        por_entrada: { forma: 'cantidad', cantidad: 2 },
        aviso: null,
        intentos: [],
      }));
      fireEvent.click(screen.getByRole('button', { name: 'Devolver' }));
      await waitFor(() => expect(screen.getByRole('dialog')).toBeInTheDocument());

      global.fetch.mockReturnValueOnce(respuestaDe({ ok: true, simulada: true, monto: 9368.81, modo: 'completa' }));
      fireEvent.click(screen.getByRole('button', { name: 'Calcular devolución' }));
      await waitFor(() => expect(screen.getByRole('button', { name: /Devolver \$/ })).toBeInTheDocument());

      global.fetch.mockReturnValueOnce(respuestaDe({
        ok: true, estado: 'aprobada', monto: 9368.81, mail: { enviado: true },
        ventas: { ordenes: [{ ...PAGA, estado: 'cancelada', devuelto: 9368.81 }], resumen: { vendidas: 0, recaudado: 10000, devuelto: 9368.81, neto: 0 } },
      }));
      fireEvent.click(screen.getByRole('button', { name: /Devolver \$/ }));

      await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
      expect(screen.getByRole('status')).toHaveTextContent('Le devolviste');
      expect(screen.getByRole('status')).toHaveTextContent('Le mandamos un mail');
      expect(screen.getByText('Cancelada')).toBeInTheDocument();
    });
  });

  /**
   * Un evento borrado: sus compras siguen y se ven en sólo lectura. Se pide
   * por el registro, sin link; lo que depende del evento vivo no aparece.
   */
  describe('evento eliminado', () => {
    const PAGA = { ...VENTA, total: '10000.00', mp_neto: '9368.81', devuelto: 0 };
    const RESERVA = { ...VENTA, id: 2, codigo: 'RESERVA12345', estado: 'reservada' };

    async function montarEliminado({ ordenes = [PAGA, RESERVA], puedeDevolver = true, devoluciones = true } = {}) {
      global.fetch.mockReturnValueOnce(respuestaDe({
        ordenes,
        resumen: { vendidas: 2, reservadas: 0, recaudado: 10000, neto: 9368.81, devuelto: 0, comision_cobrada: 100, comision_mercadopago: 531.19 },
        capacidad: 0,
        devoluciones,
        eliminado: true,
        puede_devolver: puedeDevolver,
        evento: { record_id: 40, titulo: 'Noche Borrada' },
      }));

      render(<PanelVentas recordId={40} apiUrl="https://api.test/api" token="tok" nombreEvento="Noche Borrada" />);
      await waitFor(() => expect(screen.queryByText('Cargando ventas...')).not.toBeInTheDocument());
    }

    it('pide las ventas por el registro', async () => {
      await montarEliminado();

      expect(global.fetch.mock.calls[0][0]).toBe('https://api.test/api/entradas/ventas.php?record_id=40');
    });

    it('muestra las compras, los compradores y los totales', async () => {
      await montarEliminado();

      expect(screen.getAllByText('Ana Gómez').length).toBeGreaterThan(0);
      expect(screen.getAllByText('ana@example.com').length).toBeGreaterThan(0);
      expect(screen.getByText('RECAUDADO')).toBeInTheDocument();
      expect(screen.getByText('TE QUEDA')).toBeInTheDocument();
    });

    it('avisa que es de sólo lectura y por qué', async () => {
      await montarEliminado();

      const nota = screen.getByRole('note');
      expect(nota).toHaveTextContent('Este evento fue eliminado');
      expect(nota).toHaveTextContent('sólo lectura');
      expect(nota).toHaveTextContent('Las devoluciones siguen funcionando');
    });

    it('no ofrece modificar ni cancelar compras', async () => {
      await montarEliminado();

      expect(screen.queryByRole('button', { name: 'Modificar' })).not.toBeInTheDocument();
      expect(screen.queryByRole('button', { name: 'Cancelar' })).not.toBeInTheDocument();
    });

    it('sí ofrece devolver una compra pagada', async () => {
      await montarEliminado();

      expect(screen.getAllByRole('button', { name: 'Devolver' })).toHaveLength(1);
    });

    it('a una página que sólo colaboró no le ofrece devolver', async () => {
      await montarEliminado({ puedeDevolver: false });

      expect(screen.queryByRole('button', { name: 'Devolver' })).not.toBeInTheDocument();
      expect(screen.getByRole('note')).toHaveTextContent('la página que organizó el evento');
    });

    it('el Excel se pide por el registro', async () => {
      await montarEliminado();
      global.URL.createObjectURL = vi.fn(() => 'blob:x');
      global.URL.revokeObjectURL = vi.fn();
      global.fetch.mockReturnValueOnce(Promise.resolve({ ok: true, blob: () => Promise.resolve(new Blob(['x'])) }));

      fireEvent.click(screen.getByRole('button', { name: /Exportar Excel/ }));

      await waitFor(() => expect(global.fetch).toHaveBeenCalledTimes(2));
      expect(global.fetch.mock.calls[1][0]).toContain('ventas.php?record_id=40&formato=excel&evento=Noche%20Borrada');
    });
  });
});