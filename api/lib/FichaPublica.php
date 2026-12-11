<?php

/**
 * Lo público de una página o de un evento, para que lo lean los buscadores y
 * los asistentes de IA (docs/INDEXACION.md).
 *
 * Es un solo lugar a propósito: lo que sale de acá termina en el HTML que
 * arma index.php, en el sitemap y en llms.txt, y todo eso lo puede leer
 * cualquiera. Por eso cada consulta nombra las columnas que trae —nunca
 * `SELECT *`— y ninguna toca usuarios, compras, mails de contacto ni el pixel.
 * Una columna nueva en pages o en links no se publica sola.
 *
 * Qué es público, igual que en la página que dibuja el SPA (PublicHandler):
 * - de una página: título, descripción, imágenes, redes, los grupos de links
 *   y los eventos y productos que muestra;
 * - eventos: los de grupos de tipo 'eventos'; en listados, sólo de hoy en
 *   adelante;
 * - productos: sólo los que están en venta (ProductosDigitales::CONDICION_EN_VENTA:
 *   ni ocultos, ni borrados, ni cursos en borrador).
 */
class FichaPublica
{
    /** Columnas de pages que pueden salir. */
    const COLUMNAS_DE_PAGINA = 'p.id, p.title, p.description, p.url_slug, p.dominio, p.profile_image, p.background_image, p.updated_at';

    /** Columnas de un evento para listarlo (sitemap, llms.txt, ficha de la página). */
    const COLUMNAS_DE_EVENTO = 'l.id, l.text, l.description, l.image_url, l.url, l.event_date, l.event_time,
        l.event_address, l.event_latitude, l.event_longitude, l.updated_at';

    // ---------------------------------------------------------------- página

    /**
     * Una página con lo que muestra, por su slug o por su dominio propio.
     *
     * @return array|null
     */
    public static function pagina($db, $slug, $dominio = null)
    {
        if ($dominio !== null) {
            $stmt = $db->prepare('SELECT ' . self::COLUMNAS_DE_PAGINA . ' FROM pages p WHERE p.dominio = ?');
            $stmt->execute([$dominio]);
        } else {
            $stmt = $db->prepare('SELECT ' . self::COLUMNAS_DE_PAGINA . ' FROM pages p WHERE p.url_slug = ?');
            $stmt->execute([(string) $slug]);
        }

        $pagina = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$pagina) {
            return null;
        }

        $id = (int) $pagina['id'];
        $pagina['redes'] = Redes::deLaPagina($db, $id);
        $pagina['links'] = self::linksDeLaPagina($db, $id);
        $pagina['eventos'] = self::eventosDeLaPagina($db, $id);
        $pagina['productos'] = self::productosDeLaPagina($db, $id);

        return $pagina;
    }

    /** Los links de los grupos de tipo 'links', en el orden de la página. */
    private static function linksDeLaPagina($db, $pageId)
    {
        $stmt = $db->prepare("
            SELECT l.text, l.url, l.description
            FROM links l
            JOIN link_groups lg ON lg.id = l.group_id
            WHERE lg.page_id = ? AND lg.type = 'links'
            ORDER BY lg.position, lg.id, l.position, l.id
        ");
        $stmt->execute([$pageId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Los próximos eventos que muestra la página: los suyos y aquellos en los
     * que colabora (aceptados). De cada uno, la página que lo organiza.
     */
    private static function eventosDeLaPagina($db, $pageId)
    {
        $hoy = Fechas::hoy();

        $stmt = $db->prepare('
            SELECT ' . self::COLUMNAS_DE_EVENTO . ', ' . PrecioDeReferencia::COLUMNA . ', ' . PrecioDeReferencia::VENDE . ',
                   p.title AS pagina_titulo, p.url_slug AS pagina_slug
            FROM links l
            JOIN link_groups lg ON lg.id = l.group_id
            JOIN pages p ON p.id = lg.page_id
            ' . PrecioDeReferencia::JOIN . '
            WHERE lg.page_id = ? AND lg.type = \'eventos\' AND l.event_date >= ?

            UNION

            SELECT ' . self::COLUMNAS_DE_EVENTO . ', ' . PrecioDeReferencia::COLUMNA . ', ' . PrecioDeReferencia::VENDE . ',
                   p.title AS pagina_titulo, p.url_slug AS pagina_slug
            FROM event_collaborations ec
            JOIN link_groups cg ON cg.id = ec.collaborator_group_id
            JOIN links l ON l.id = ec.link_id
            JOIN link_groups lg ON lg.id = l.group_id
            JOIN pages p ON p.id = lg.page_id
            ' . PrecioDeReferencia::JOIN . '
            WHERE cg.page_id = ? AND ec.status = \'accepted\' AND lg.type = \'eventos\' AND l.event_date >= ?

            ORDER BY event_date, event_time, id
        ');
        $stmt->execute([$pageId, $hoy, $pageId, $hoy]);

        return PrecioDeReferencia::completar($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Los productos en venta de la página. */
    private static function productosDeLaPagina($db, $pageId)
    {
        $stmt = $db->prepare("
            SELECT l.id, l.text, l.description, COALESCE(dp.precio, 0) AS precio
            FROM links l
            JOIN link_groups lg ON lg.id = l.group_id
            JOIN digital_products dp ON dp.link_id = l.id
            WHERE lg.page_id = ? AND lg.type = 'productos' AND " . ProductosDigitales::CONDICION_EN_VENTA . "
            ORDER BY lg.position, lg.id, l.position, l.id
        ");
        $stmt->execute([$pageId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // ---------------------------------------------------------------- evento

    /**
     * Un evento por su id, con la página que lo organiza, quiénes colaboran y
     * cómo se consiguen las entradas. Pasados también: su dirección sigue
     * andando y lo que dice sigue siendo público.
     *
     * @return array|null
     */
    public static function evento($db, $id)
    {
        $stmt = $db->prepare('
            SELECT ' . self::COLUMNAS_DE_EVENTO . ', l.url_text, l.event_maps_url, l.precio_desde,
                   p.title AS pagina_titulo, p.url_slug AS pagina_slug,
                   p.profile_image AS pagina_imagen
            FROM links l
            JOIN link_groups lg ON lg.id = l.group_id
            JOIN pages p ON p.id = lg.page_id
            WHERE l.id = ? AND lg.type = \'eventos\'
        ');
        $stmt->execute([(int) $id]);
        $evento = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$evento) {
            return null;
        }

        $stmt = $db->prepare('
            SELECT p.title AS pagina_titulo, p.url_slug AS pagina_slug
            FROM event_collaborations ec
            JOIN pages p ON p.id = ec.collaborator_page_id
            WHERE ec.link_id = ? AND ec.status = \'accepted\'
            ORDER BY ec.id
        ');
        $stmt->execute([(int) $evento['id']]);
        $evento['colaboradores'] = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // De la venta sólo lo que muestra la ficha a cualquiera: si vende por
        // acá, a cuánto y si queda lugar. Nada de cuántas se vendieron.
        $entradas = Entradas::disponibilidad($db, (int) $evento['id']);
        $evento['vende_entradas'] = is_array($entradas);
        $evento['agotado'] = is_array($entradas) && !empty($entradas['agotado']);
        $evento['moneda'] = is_array($entradas) && !empty($entradas['moneda']) ? $entradas['moneda'] : 'ARS';
        $evento['precio_referencia'] = PrecioDeReferencia::deEvento($evento, $entradas);
        unset($evento['precio_desde']);

        return $evento;
    }

    // -------------------------------------------------------------- listados

    /** Cuántas páginas hay (para partir el sitemap). */
    public static function cantidadDePaginas($db)
    {
        return (int) $db->query('SELECT COUNT(*) FROM pages')->fetchColumn();
    }

    /**
     * Todas las páginas, con la fecha del último cambio en ella o en lo que
     * muestra.
     */
    public static function paginas($db, $limite = null, $desde = 0)
    {
        $stmt = $db->prepare('
            SELECT ' . self::COLUMNAS_DE_PAGINA . ',
                   GREATEST(p.updated_at, COALESCE((
                       SELECT MAX(l.updated_at) FROM links l
                       JOIN link_groups lg ON lg.id = l.group_id
                       WHERE lg.page_id = p.id
                   ), p.updated_at)) AS ultimo_cambio
            FROM pages p
            ORDER BY p.id
            ' . self::limite($limite, $desde) . '
        ');
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function cantidadDeEventosProximos($db)
    {
        $stmt = $db->prepare("
            SELECT COUNT(*) FROM links l
            JOIN link_groups lg ON lg.id = l.group_id
            WHERE lg.type = 'eventos' AND l.event_date >= ?
        ");
        $stmt->execute([Fechas::hoy()]);

        return (int) $stmt->fetchColumn();
    }

    /** Los eventos de hoy en adelante de toda la plataforma, del más cercano al más lejano. */
    public static function eventosProximos($db, $limite = null, $desde = 0)
    {
        $stmt = $db->prepare('
            SELECT ' . self::COLUMNAS_DE_EVENTO . ', ' . PrecioDeReferencia::COLUMNA . ',
                   p.id AS pagina_id, p.title AS pagina_titulo, p.url_slug AS pagina_slug
            FROM links l
            JOIN link_groups lg ON lg.id = l.group_id
            JOIN pages p ON p.id = lg.page_id
            ' . PrecioDeReferencia::JOIN . '
            WHERE lg.type = \'eventos\' AND l.event_date >= ?
            ORDER BY l.event_date, l.event_time, l.id
            ' . self::limite($limite, $desde) . '
        ');
        $stmt->execute([Fechas::hoy()]);

        return PrecioDeReferencia::completar($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public static function cantidadDeProductos($db)
    {
        return (int) $db->query("
            SELECT COUNT(*) FROM links l
            JOIN link_groups lg ON lg.id = l.group_id
            JOIN digital_products dp ON dp.link_id = l.id
            WHERE lg.type = 'productos' AND " . ProductosDigitales::CONDICION_EN_VENTA . '
        ')->fetchColumn();
    }

    /** Los productos en venta de toda la plataforma (cursos publicados incluidos). */
    public static function productos($db, $limite = null, $desde = 0)
    {
        $stmt = $db->prepare("
            SELECT l.id, l.text, l.updated_at, COALESCE(dp.precio, 0) AS precio,
                   p.title AS pagina_titulo, p.url_slug AS pagina_slug
            FROM links l
            JOIN link_groups lg ON lg.id = l.group_id
            JOIN pages p ON p.id = lg.page_id
            JOIN digital_products dp ON dp.link_id = l.id
            WHERE lg.type = 'productos' AND " . ProductosDigitales::CONDICION_EN_VENTA . '
            ORDER BY l.id
            ' . self::limite($limite, $desde) . '
        ');
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Las redes de todas las páginas, agrupadas por page_id (para llms-full.txt). */
    public static function redesDeTodas($db)
    {
        $stmt = $db->prepare('SELECT page_id, red, url FROM page_socials ORDER BY page_id, position, id');
        $stmt->execute();

        $redes = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $fila) {
            $redes[(int) $fila['page_id']][] = ['red' => $fila['red'], 'url' => $fila['url']];
        }

        return $redes;
    }

    /** LIMIT con enteros: van pegados al SQL, así que se fuerzan acá. */
    private static function limite($limite, $desde)
    {
        if ($limite === null) {
            return '';
        }

        return 'LIMIT ' . max(0, (int) $limite) . ' OFFSET ' . max(0, (int) $desde);
    }
}
