import React from 'react';
import { Link } from 'react-router';
import { GraduationCap, PlayCircle, ShieldCheck, Wallet } from 'lucide-react';
import { useTitulo } from '../hooks/useTitulo';
import { REZON_URL } from '../config';

const PUNTOS = [
  {
    icono: PlayCircle,
    titulo: 'Clases en video',
    texto: 'Cada creador sube sus clases a su propia cuenta de YouTube o Vimeo y las arma en módulos y lecciones.',
  },
  {
    icono: Wallet,
    titulo: 'Se compran en Rezon',
    texto: 'Con Mercado Pago, igual que las entradas y los productos de cualquier página.',
  },
  {
    icono: ShieldCheck,
    titulo: 'Con tu misma cuenta',
    texto: 'Entrás con la cuenta de rezon.ar y retomás cada curso donde lo dejaste.',
  },
];

function Inicio() {
  useTitulo(null);

  return (
    <div className="space-y-14">
      <section className="text-center max-w-2xl mx-auto">
        <div className="inline-flex items-center justify-center w-14 h-14 rounded-2xl bg-verde-claro text-verde-oscuro mb-6">
          <GraduationCap className="w-7 h-7" aria-hidden="true" />
        </div>
        <h1 className="text-3xl sm:text-5xl font-bold tracking-tight text-tinta">
          Cursos de Rezon.ar
        </h1>
        <p className="mt-5 text-lg text-tinta-media">
          Cursos online de artistas, productoras y espacios culturales.
        </p>
        <Link
          to="/mis-cursos"
          className="mt-8 inline-block rounded-full bg-verde text-verde-tinta font-semibold px-6 py-3 hover:brightness-95 transition"
        >
          Ir a mis cursos
        </Link>
      </section>

      <section aria-label="Cómo van a funcionar" className="grid gap-5 sm:grid-cols-3">
        {PUNTOS.map(({ icono: Icono, titulo, texto }) => (
          <article key={titulo} className="rounded-2xl border border-borde bg-papel-hueso p-6">
            <Icono className="w-6 h-6 text-verde-oscuro" aria-hidden="true" />
            <h2 className="mt-4 font-semibold text-tinta">{titulo}</h2>
            <p className="mt-2 text-sm text-tinta-media">{texto}</p>
          </article>
        ))}
      </section>

      <p className="text-center text-sm text-tinta-media">
        ¿Das cursos?{' '}
        <Link to="/admin" className="font-semibold text-verde-oscuro hover:underline">Armá el tuyo</Link>.
        {' '}Mientras tanto, mirá la agenda en{' '}
        <a href={REZON_URL} className="font-semibold text-verde-oscuro hover:underline">rezon.ar</a>.
      </p>
    </div>
  );
}

export default Inicio;
