<?php

/**
 * Un servicio de video donde el creador sube sus clases (docs/ANALISIS-CURSOS.md §6.2).
 *
 * Rezon no guarda el video ni HTML del proveedor: de cada lección guarda el
 * servicio, el id normalizado y, en Vimeo, el hash de los links no listados.
 * El iframe lo arma el frontend con esos datos y un host de una lista fija,
 * así que un link pegado nunca puede meter código en cursos.rezon.ar.
 *
 * Sumar un servicio es una clase más que implemente esto, registrada en
 * Videos::PROVEEDORES, y su host en la CSP de cursos-publico/.htaccess.
 */
interface ProveedorDeVideo
{
    /** 'youtube', 'vimeo'… lo que se guarda en course_lessons.video_proveedor. */
    public function nombre();

    /** Si el host (ya en minúsculas, sin "www.") es de este servicio. */
    public function reconoceHost($host);

    /**
     * El id (y el hash, si hay) de un link de este servicio.
     *
     * @param string $host  en minúsculas, sin "www."
     * @param string $path  sin barras repetidas
     * @param array  $query el query string ya separado
     * @return array{id: string, hash: string|null}
     * @throws VideoInvalido con un mensaje para mostrarle al creador
     */
    public function normalizar($host, $path, array $query);

    /** Si un id (y su hash) tienen la forma de este servicio. */
    public function idValido($id, $hash = null);

    /** El link público del video, el que se le pasa a oEmbed. */
    public function urlCanonica($id, $hash = null);

    /** El endpoint de oEmbed del servicio para ese video. */
    public function urlOEmbed($id, $hash = null);

    /** Cabeceras extra para pedir el oEmbed (Vimeo mira el Referer). */
    public function cabecerasOEmbed();

    /**
     * Qué significa una respuesta de error de oEmbed para este servicio.
     *
     * @return array{rota: bool, error: string} rota = el video no se va a
     *         poder ver en cursos.rezon.ar; false = no se puede saber desde
     *         el servidor (lo confirma el reproductor).
     */
    public function interpretarError($status);
}
