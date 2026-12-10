import React from 'react';
import { fireEvent, render, screen, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import App from '../src/App';
import { conSesion, reiniciar, simularApi } from './ayudantes';

beforeEach(reiniciar);

function abrir(ruta) {
  return render(
    <MemoryRouter initialEntries={[ruta]}>
      <App />
    </MemoryRouter>
  );
}

const SIN_PAGINAS = { 'GET cursos/admin/paginas.php': { body: { paginas: [] } } };
const SIN_CURSOS = { 'GET cursos/mis-cursos.php': { body: { cursos: [] } } };

/** El botón del menú del celular (en jsdom no hay media queries: se ve siempre). */
const botonDelMenu = () => screen.getByRole('button', { name: /menú/ });

describe('el menú en el celular', () => {
  it('arranca cerrado y se abre con el botón', async () => {
    conSesion();
    simularApi(SIN_CURSOS);
    abrir('/mis-cursos');
    await screen.findByRole('heading', { name: 'Mis cursos' });

    const boton = botonDelMenu();
    expect(boton).toHaveAccessibleName('Abrir menú');
    expect(boton).toHaveAttribute('aria-expanded', 'false');
    expect(screen.queryByRole('navigation', { name: 'Menú' })).not.toBeInTheDocument();

    fireEvent.click(boton);

    expect(boton).toHaveAccessibleName('Cerrar menú');
    expect(boton).toHaveAttribute('aria-expanded', 'true');
    const menu = screen.getByRole('navigation', { name: 'Menú' });
    expect(boton).toHaveAttribute('aria-controls', menu.id);
    expect(within(menu).getAllByRole('listitem').map((li) => li.textContent))
      .toEqual(['Mis cursos', 'Administrar cursos', 'Salir', 'Ir a rezon.ar']);
    expect(within(menu).getByRole('link', { name: 'Administrar cursos' })).toHaveAttribute('href', '/admin');
    expect(within(menu).getByRole('link', { name: 'Mis cursos' })).toHaveAttribute('href', '/mis-cursos');
  });

  it('lleva al editor de cursos y se cierra al llegar', async () => {
    conSesion();
    simularApi({ ...SIN_CURSOS, ...SIN_PAGINAS });
    abrir('/mis-cursos');
    await screen.findByRole('heading', { name: 'Mis cursos' });

    fireEvent.click(botonDelMenu());
    fireEvent.click(within(screen.getByRole('navigation', { name: 'Menú' })).getByRole('link', { name: 'Administrar cursos' }));

    expect(await screen.findByRole('heading', { level: 1, name: 'Cursos que das' })).toBeInTheDocument();
    expect(screen.queryByRole('navigation', { name: 'Menú' })).not.toBeInTheDocument();
    expect(botonDelMenu()).toHaveAttribute('aria-expanded', 'false');
  });

  it('se cierra con el mismo botón y con Escape', async () => {
    conSesion();
    simularApi(SIN_CURSOS);
    abrir('/mis-cursos');
    await screen.findByRole('heading', { name: 'Mis cursos' });

    fireEvent.click(botonDelMenu());
    fireEvent.click(botonDelMenu());
    expect(screen.queryByRole('navigation', { name: 'Menú' })).not.toBeInTheDocument();

    fireEvent.click(botonDelMenu());
    fireEvent.keyDown(document, { key: 'Enter' });
    expect(screen.getByRole('navigation', { name: 'Menú' })).toBeInTheDocument();
    fireEvent.keyDown(document, { key: 'Escape' });
    expect(screen.queryByRole('navigation', { name: 'Menú' })).not.toBeInTheDocument();
  });

  it('salir desde el menú cierra la sesión y el menú', async () => {
    conSesion();
    const pedidos = simularApi(SIN_CURSOS);
    abrir('/mis-cursos');
    await screen.findByRole('heading', { name: 'Mis cursos' });

    fireEvent.click(botonDelMenu());
    fireEvent.click(within(screen.getByRole('navigation', { name: 'Menú' })).getByRole('button', { name: 'Salir' }));

    expect(await screen.findByRole('button', { name: 'Entrar con Rezon.ar' })).toBeInTheDocument();
    expect(screen.queryByRole('navigation', { name: 'Menú' })).not.toBeInTheDocument();
    expect(pedidos.some((p) => p.clave === 'POST oauth/revocar.php')).toBe(true);
  });

  it('sin sesión sólo ofrece volver a rezon.ar', () => {
    abrir('/');

    fireEvent.click(botonDelMenu());
    const menu = screen.getByRole('navigation', { name: 'Menú' });

    expect(within(menu).getAllByRole('listitem')).toHaveLength(1);
    expect(within(menu).getByRole('link', { name: 'Ir a rezon.ar' })).toHaveAttribute('href', 'https://rezon.ar');
  });

  it('el botón y el menú son sólo para pantallas angostas; la barra ancha, desde md', async () => {
    conSesion();
    simularApi(SIN_CURSOS);
    abrir('/mis-cursos');
    await screen.findByRole('heading', { name: 'Mis cursos' });

    // La barra ancha tiene los mismos destinos, incluido el editor.
    const barra = screen.getByRole('navigation', { name: 'Principal' });
    expect(within(barra).getByRole('link', { name: 'Administrar cursos' })).toHaveAttribute('href', '/admin');
    expect(barra).toHaveClass('hidden', 'md:block');
    expect(botonDelMenu()).toHaveClass('md:hidden', 'w-11', 'h-11');

    fireEvent.click(botonDelMenu());
    expect(screen.getByRole('navigation', { name: 'Menú' })).toHaveClass('md:hidden');
  });
});
