import React from 'react';
import { describe, it, expect, beforeEach, vi } from 'vitest';
import { render, screen, fireEvent, waitFor } from '@testing-library/react';
import ComprarProducto from '../../src/components/ComprarProducto';
import { DESTINO } from '../../src/pages/Login';
import { mockFetch, llamadaA, cuerpoDe, tokenDe } from '../helpers/api';

/**
 * Comprar un curso: es de una cuenta, así que sin sesión se ofrece entrar
 * (y volver), y con sesión el pedido va con el token de rezon.ar y sin
 * pedir el email.
 */

const API = 'https://api.test/api';

const curso = (overrides = {}) => ({ id: 700, text: 'Guitarra desde cero', precio: 10000, tipo: 'curso', ...overrides });

const montar = (producto = curso()) => render(
  <ComprarProducto producto={producto} apiUrl={API} onCerrar={vi.fn()} />
);

describe('Comprar un curso', () => {
  beforeEach(() => {
    delete window.location;
    window.location = { href: '', pathname: '/la-sala' };
    window.localStorage.clear();
    window.sessionStorage.clear();
  });

  // Se vuelve a la página del producto con la compra abierta, aunque se haya
  // empezado en la página del organizador: así se sigue directo al pago.
  it('sin sesión pide entrar y anota a dónde volver', () => {
    const { llamadas } = mockFetch({});
    montar();

    expect(screen.queryByLabelText('NOMBRE Y APELLIDO')).not.toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: /Iniciar sesión/ }));

    expect(window.sessionStorage.getItem(DESTINO)).toBe('/producto/700?comprar=1');
    expect(window.location.href).toBe('/login');
    expect(llamadas).toHaveLength(0);
  });

  it('con sesión compra con el token de la cuenta y sin pedir el email', async () => {
    window.localStorage.setItem('token', 'jwt-de-ana');
    const { llamadas } = mockFetch({
      'comprar-producto.php': { status: 201, body: { codigo: 'abc123', url: 'https://mp.test/pagar', total: 10000 } },
    });
    montar();

    expect(screen.queryByLabelText('EMAIL')).not.toBeInTheDocument();
    fireEvent.change(screen.getByLabelText('NOMBRE Y APELLIDO'), { target: { value: 'Ana Gómez' } });
    fireEvent.submit(screen.getByLabelText('NOMBRE Y APELLIDO').closest('form'));

    await waitFor(() => expect(window.location.href).toBe('https://mp.test/pagar'));
    const llamada = llamadaA(llamadas, 'comprar-producto.php');
    expect(tokenDe(llamada)).toBe('Bearer jwt-de-ana');
    expect(cuerpoDe(llamada)).toMatchObject({ link_id: 700, nombre: 'Ana Gómez', email: '' });
  });

  it('un curso gratis queda listo y lleva al curso', async () => {
    window.localStorage.setItem('token', 'jwt-de-ana');
    mockFetch({
      'comprar-producto.php': {
        status: 201,
        body: { codigo: 'abc123', estado: 'pagada', url: null, curso_url: 'https://cursos.rezon.ar/c/guitarra' },
      },
    });
    montar(curso({ precio: 0 }));

    fireEvent.change(screen.getByLabelText('NOMBRE Y APELLIDO'), { target: { value: 'Ana' } });
    fireEvent.click(screen.getByRole('button', { name: 'EMPEZAR EL CURSO' }));

    expect(await screen.findByText('Ya tenés el curso')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Entrar al curso' })).toHaveAttribute('href', 'https://cursos.rezon.ar/c/guitarra');
  });

  it('si ya lo tiene, muestra lo que dice la API', async () => {
    window.localStorage.setItem('token', 'jwt-de-ana');
    mockFetch({
      'comprar-producto.php': { status: 409, body: { error: 'Ya tenés este curso: entrá desde cursos.rezon.ar.' } },
    });
    montar();

    fireEvent.change(screen.getByLabelText('NOMBRE Y APELLIDO'), { target: { value: 'Ana' } });
    fireEvent.click(screen.getByRole('button', { name: 'IR A PAGAR' }));

    expect(await screen.findByRole('alert')).toHaveTextContent('Ya tenés este curso');
  });
});
