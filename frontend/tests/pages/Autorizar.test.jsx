import React from 'react';
import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { screen, fireEvent, waitFor } from '@testing-library/react';
import { renderConProviders, crearAuth } from '../helpers/render';
import Autorizar from '../../src/pages/Autorizar';

const PEDIDO_CURSOS =
  '/oauth/authorize?client_id=cursos&redirect_uri=https%3A%2F%2Fcursos.rezon.ar%2Fauth%2Fvuelta'
  + '&response_type=code&code_challenge=abc&code_challenge_method=S256&scope=cursos&state=xyz';

const PEDIDO_MCP =
  '/oauth/authorize?client_id=abc123&redirect_uri=https%3A%2F%2Fclaude.ai%2Fcallback'
  + '&response_type=code&code_challenge=abc&code_challenge_method=S256&state=xyz';

const DE_LA_CASA = { aplicacion: 'Rezon.ar Cursos', scope: 'cursos', de_la_casa: true, permiso: 'Ver tus cursos' };
const MCP = { aplicacion: 'Claude', scope: 'eventos', de_la_casa: false, permiso: 'Crear y administrar los eventos' };

/** Contesta revisar y aprobar; guarda lo que se pidió. */
function servidor({ revisar, aprobar = { status: 200, body: { redirect_to: 'https://cursos.rezon.ar/auth/vuelta?code=c&state=xyz' } } }) {
  const llamadas = [];
  global.fetch = vi.fn((url, opciones = {}) => {
    llamadas.push({ url, opciones });
    const { status = 200, body } = url.includes('aprobar.php') ? aprobar : { body: revisar };
    return Promise.resolve({ ok: status < 300, status, json: () => Promise.resolve(body) });
  });
  return llamadas;
}

const aprobaciones = (llamadas) => llamadas.filter((l) => l.url.includes('oauth/aprobar.php'));

describe('Autorizar', () => {
  let locationOriginal;

  beforeEach(() => {
    // La vuelta es a otro sitio: se reemplaza location para poder leerla.
    locationOriginal = window.location;
    delete window.location;
    window.location = { ...locationOriginal, href: locationOriginal.href, pathname: '/oauth/authorize', search: '' };
  });

  afterEach(() => {
    window.location = locationOriginal;
    sessionStorage.clear();
  });

  it('con sesión, una aplicación de la casa entra sola, sin pantalla de consentimiento', async () => {
    const llamadas = servidor({ revisar: DE_LA_CASA });
    renderConProviders(<Autorizar />, { auth: crearAuth({ token: 'jwt-de-ana' }), route: PEDIDO_CURSOS });

    await waitFor(() => expect(window.location.href).toBe('https://cursos.rezon.ar/auth/vuelta?code=c&state=xyz'));

    const [aprobar] = aprobaciones(llamadas);
    expect(aprobar.opciones.headers.Authorization).toBe('Bearer jwt-de-ana');
    expect(JSON.parse(aprobar.opciones.body)).toMatchObject({ client_id: 'cursos', scope: 'cursos', state: 'xyz' });
    expect(screen.queryByRole('button', { name: 'Autorizar' })).not.toBeInTheDocument();
  });

  it('sin sesión, una aplicación de la casa pide entrar y no autoriza nada', async () => {
    const llamadas = servidor({ revisar: DE_LA_CASA });
    renderConProviders(<Autorizar />, { route: PEDIDO_CURSOS });

    expect(await screen.findByText('Entrá con tu cuenta')).toBeInTheDocument();
    expect(screen.getByText('Rezon.ar Cursos')).toBeInTheDocument();
    expect(aprobaciones(llamadas)).toHaveLength(0);
  });

  it('con la sesión vencida, la de la casa vuelve a pedir entrar', async () => {
    servidor({ revisar: DE_LA_CASA, aprobar: { status: 401, body: { error: 'Unauthorized' } } });
    const { auth } = renderConProviders(<Autorizar />, { auth: crearAuth({ token: 'jwt-vencido' }), route: PEDIDO_CURSOS });

    await waitFor(() => expect(auth.logout).toHaveBeenCalled());
  });

  it('si el servidor rechaza el pedido de la casa, lo explica', async () => {
    servidor({ revisar: DE_LA_CASA, aprobar: { status: 400, body: { error: 'El recurso pedido no corresponde a ese permiso' } } });
    renderConProviders(<Autorizar />, { auth: crearAuth({ token: 'jwt-de-ana' }), route: PEDIDO_CURSOS });

    expect(await screen.findByRole('alert')).toHaveTextContent('El recurso pedido no corresponde');
  });

  it('una aplicación de afuera sigue pidiendo consentimiento y no autoriza sola', async () => {
    const llamadas = servidor({
      revisar: MCP,
      aprobar: { status: 200, body: { redirect_to: 'https://claude.ai/callback?code=c&state=xyz' } },
    });
    renderConProviders(<Autorizar />, { auth: crearAuth({ token: 'jwt-de-ana' }), route: PEDIDO_MCP });

    const boton = await screen.findByRole('button', { name: 'Autorizar' });
    expect(screen.getByText('Claude quiere administrar tus eventos')).toBeInTheDocument();
    expect(aprobaciones(llamadas)).toHaveLength(0);

    fireEvent.click(boton);

    await waitFor(() => expect(window.location.href).toBe('https://claude.ai/callback?code=c&state=xyz'));
    expect(aprobaciones(llamadas)).toHaveLength(1);
  });
});
