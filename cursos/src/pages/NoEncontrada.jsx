import React from 'react';
import { Link } from 'react-router';
import { SearchX } from 'lucide-react';
import { useTitulo } from '../hooks/useTitulo';

function NoEncontrada() {
  useTitulo('Página no encontrada');

  return (
    <section className="text-center max-w-xl mx-auto py-10">
      <SearchX className="w-10 h-10 mx-auto text-tinta-suave" aria-hidden="true" />
      <p className="mt-6 text-sm font-semibold text-verde-oscuro">Error 404</p>
      <h1 className="mt-2 text-2xl sm:text-3xl font-bold text-tinta">
        No encontramos esta página
      </h1>
      <p className="mt-4 text-tinta-media">
        Puede que el link esté mal escrito o que el curso ya no exista.
      </p>
      <Link
        to="/"
        className="mt-8 inline-block rounded-full bg-verde text-verde-tinta font-semibold px-6 py-3 hover:brightness-95 transition"
      >
        Volver al inicio
      </Link>
    </section>
  );
}

export default NoEncontrada;
