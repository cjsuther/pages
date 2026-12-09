import React, { useEffect, useState } from 'react';
import { FileSpreadsheet } from 'lucide-react';
import { api } from '../../api/cliente';
import { descargar } from './Materiales';
import { BOTON_SECUNDARIO } from './estilos';

const ESTADOS = { vigente: 'Vigente', vencido: 'Vencido', revocado: 'Revocado' };
const ORIGENES = { compra: 'Compra', gratis: 'Gratis', regalo: 'Regalo', manual: 'Manual' };

function fecha(valor) {
  if (!valor) {
    return null;
  }

  const [dia] = String(valor).split(' ');
  const [a, m, d] = dia.split('-');

  return `${d}/${m}/${a}`;
}

/** Quiénes tienen (o tuvieron) el curso, con su avance, y el Excel. */
function Alumnos({ curso }) {
  const [alumnos, setAlumnos] = useState(null);
  const [error, setError] = useState(null);

  useEffect(() => {
    api('cursos/admin/alumnos.php', { query: { course_id: curso.id } })
      .then((r) => setAlumnos(r.alumnos))
      .catch((e) => setError(e.message));
  }, [curso.id]);

  const exportar = () => descargar('cursos/admin/alumnos.php', { course_id: curso.id, formato: 'excel' }, `alumnos-${curso.slug}.xlsx`)
    .catch((e) => setError(e.message));

  if (error) {
    return <p role="alert" className="text-sm font-semibold text-red-700">{error}</p>;
  }

  if (alumnos === null) {
    return <p className="text-sm text-tinta-media">Cargando…</p>;
  }

  if (alumnos.length === 0) {
    return <p className="text-sm text-tinta-media">Todavía nadie tiene este curso.</p>;
  }

  return (
    <div className="space-y-4">
      <div className="flex items-center justify-between gap-4">
        <p className="text-sm text-tinta-media">
          {alumnos.filter((a) => a.estado === 'vigente').length} con acceso vigente de {alumnos.length}.
        </p>
        <button type="button" className={BOTON_SECUNDARIO} onClick={exportar}>
          <FileSpreadsheet className="w-4 h-4" aria-hidden="true" />
          Bajar Excel
        </button>
      </div>

      <div className="overflow-x-auto rounded-2xl border border-borde">
        <table className="w-full text-sm">
          <thead className="bg-papel-hueso text-left text-tinta-media">
            <tr>
              <th className="px-4 py-2 font-semibold">Alumno</th>
              <th className="px-4 py-2 font-semibold">Estado</th>
              <th className="px-4 py-2 font-semibold">Desde</th>
              <th className="px-4 py-2 font-semibold">Hasta</th>
              <th className="px-4 py-2 font-semibold">Avance</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-borde">
            {alumnos.map((a) => (
              <tr key={a.id}>
                <td className="px-4 py-2">
                  <span className="block font-semibold text-tinta">{a.nombre || a.email}</span>
                  <span className="block text-tinta-suave">{a.email}</span>
                </td>
                <td className="px-4 py-2">{ESTADOS[a.estado] || a.estado} · {ORIGENES[a.origen] || a.origen}</td>
                <td className="px-4 py-2">{fecha(a.otorgado_en)}</td>
                <td className="px-4 py-2">{a.vence_en ? fecha(a.vence_en) : 'De por vida'}</td>
                <td className="px-4 py-2">{a.completadas} de {a.lecciones}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </div>
  );
}

export default Alumnos;
