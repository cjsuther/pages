import React from 'react';
import { HelpCircle } from 'lucide-react';

const YOUTUBE_POLITICAS = 'https://developers.google.com/youtube/terms/developer-policies';
const VIMEO_PLANES = 'https://help.vimeo.com/hc/en-us/articles/12425432033937-About-Vimeo-plans';

function Enlace({ href, children }) {
  return (
    <a href={href} target="_blank" rel="noopener noreferrer" className="font-semibold text-verde-oscuro hover:underline">
      {children}
    </a>
  );
}

/**
 * "¿Dónde subo mis videos?": la guía para el creador de
 * docs/ANALISIS-CURSOS.md §6.6, tal cual se acordó (precios y planes
 * consultados el 07/12/2026).
 */
function GuiaDeVideo({ abierta = false }) {
  return (
    <details open={abierta} className="rounded-2xl border border-borde bg-papel-hueso px-4 py-2 sm:px-5 sm:py-3 text-sm text-tinta-media break-words">
      <summary className="flex items-center gap-2 min-h-[44px] cursor-pointer font-semibold text-tinta">
        <HelpCircle className="w-4 h-4" aria-hidden="true" />
        ¿Dónde subo mis videos?
      </summary>

      <div className="mt-2 mb-3 space-y-4">
        <p>
          Rezon no guarda tus videos: los subís a tu propia cuenta de YouTube o Vimeo y acá pegás el link de cada
          clase. Nosotros los mostramos dentro de tu curso y sólo dejamos entrar a quien lo compró. Elegí según lo
          que necesites:
        </p>

        <section>
          <h3 className="font-semibold text-tinta">YouTube, como “no listado” — Gratis</h3>
          <ul className="mt-1 list-disc pl-5 space-y-1">
            <li>El video no aparece en búsquedas, pero <strong>cualquiera que tenga el link lo puede ver y pasárselo a otros</strong>. Rezon no puede evitarlo.</li>
            <li>
              Las reglas de YouTube para sitios que muestran sus videos dicen que <strong>no se puede cobrar por ver un
              video de YouTube dentro de otra página</strong> (<Enlace href={YOUTUBE_POLITICAS}>políticas para desarrolladores de YouTube, §III.F.3</Enlace>).
              Por eso <strong>usalo para cursos gratis o para las clases de muestra</strong>, no para las clases de un curso pago.
            </li>
            <li>Cómo: al subirlo, en “Visibilidad”, elegí <strong>No listado</strong> y dejá activada la opción de permitir que se inserte en otros sitios.</li>
          </ul>
        </section>

        <section>
          <h3 className="font-semibold text-tinta">Vimeo gratis (Free) — Gratis</h3>
          <ul className="mt-1 list-disc pl-5 space-y-1">
            <li>Tenés <strong>3 GB</strong> para videos privados o para mostrar en otras páginas, y <strong>1 TB por mes</strong> de reproducción (más o menos 900 horas de video vistas por mes entre todos tus alumnos).</li>
            <li><strong>No permite elegir en qué sitios se puede ver</strong> tu video: igual que en YouTube, quien consiga el link lo puede ver.</li>
            <li>Si Vimeo permite usarlo para un curso que se vende: <strong>no lo pudimos confirmar</strong>. Revisá las condiciones de Vimeo antes de usarlo para un curso pago.</li>
            <li>(<Enlace href={VIMEO_PLANES}>Planes de Vimeo</Enlace>, consultado el 07/12/2026.)</li>
          </ul>
        </section>

        <section>
          <h3 className="font-semibold text-tinta">Vimeo Core o superior — recomendado para cursos pagos</h3>
          <ul className="mt-1 list-disc pl-5 space-y-1">
            <li>Te deja decir que <strong>tu video sólo se vea dentro de cursos.rezon.ar</strong>: si alguien copia el link y lo abre en otro lado, no se reproduce.</li>
            <li>Precios con pago anual (Vimeo, 28/10/2026): Creator USD 9 por mes (no tiene esta opción), <strong>Core USD 24,50 por mes</strong> (500 GB, 2 TB por mes de reproducción), Professional USD 71 por mes (7 TB, 2 TB por mes). Pagando mes a mes, el precio no lo pudimos confirmar.</li>
          </ul>
          <p className="mt-2 font-semibold text-tinta">Cómo dejar tu video sólo para Rezon:</p>
          <ol className="mt-1 list-decimal pl-5 space-y-1">
            <li>Entrá a tu <strong>Biblioteca</strong> en Vimeo, abrí el video y tocá <strong>Compartir</strong>.</li>
            <li>En <strong>Privacidad</strong>, fijate que esté activado <strong>“Embeddable”</strong> (que se pueda insertar).</li>
            <li>Abajo, entrá a <strong>Insertar (Embed)</strong>.</li>
            <li>En <strong>“¿Dónde se puede insertar?”</strong> elegí <strong>Dominios específicos</strong> y escribí <code>cursos.rezon.ar</code>; tocá <strong>+</strong>. Se guarda solo.</li>
            <li>Volvé acá y pegá el link del video. Si en la vista previa se reproduce, está todo bien.</li>
          </ol>
        </section>

        <section>
          <h3 className="font-semibold text-tinta">Para tener en cuenta, uses lo que uses</h3>
          <ul className="mt-1 list-disc pl-5 space-y-1">
            <li><strong>No borres ni hagas privado</strong> un video que está en un curso: tus alumnos dejan de verlo. Si pasa, te avisamos por mail.</li>
            <li>Si cambiás la privacidad o los dominios permitidos en Vimeo, volvé a abrir la lección acá para comprobar que se sigue viendo.</li>
            <li>Ningún servicio evita que alguien grabe la pantalla.</li>
          </ul>
        </section>
      </div>
    </details>
  );
}

export default GuiaDeVideo;
