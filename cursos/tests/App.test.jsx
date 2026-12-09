import React from 'react';
import { render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import App from '../src/App';

function abrir(ruta) {
  return render(
    <MemoryRouter initialEntries={[ruta]}>
      <App />
    </MemoryRouter>
  );
}

describe('cursos.rezon.ar', () => {
  it('el inicio presenta los cursos de Rezon.ar', () => {
    abrir('/');

    expect(screen.getByRole('heading', { level: 1, name: 'Cursos de Rezon.ar' })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Ir a mis cursos' })).toHaveAttribute('href', '/mis-cursos');
    expect(document.title).toBe('Cursos de Rezon.ar');
  });

  it('el marco lleva al inicio de cursos y a rezon.ar', () => {
    abrir('/');

    expect(screen.getByRole('link', { name: 'Ir al inicio de Cursos de Rezon.ar' })).toHaveAttribute('href', '/');
    expect(screen.getByRole('link', { name: 'Ir a rezon.ar' })).toHaveAttribute('href', 'https://rezon.ar');
    expect(screen.getByRole('contentinfo')).toHaveTextContent('Soporte');
  });

  it('una ruta que no existe muestra el 404 con el marco', () => {
    abrir('/x/no-existe');

    expect(screen.getByRole('heading', { level: 1, name: 'No encontramos esta página' })).toBeInTheDocument();
    expect(screen.queryByText('Cursos de Rezon.ar', { selector: 'h1' })).not.toBeInTheDocument();
    expect(screen.getByRole('banner')).toBeInTheDocument();
    expect(document.title).toBe('Página no encontrada · Cursos de Rezon.ar');
  });

  it('desde el 404 se vuelve al inicio', () => {
    abrir('/cualquier-cosa');

    expect(screen.getByRole('link', { name: 'Volver al inicio' })).toHaveAttribute('href', '/');
  });
});
