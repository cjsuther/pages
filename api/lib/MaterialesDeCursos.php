<?php

/**
 * Materiales descargables de un curso (PDF, partituras, planillas…), por
 * curso o por lección.
 *
 * Se guardan como los productos digitales: en uploads/privado/, con nombre
 * aleatorio, donde no se pueden pedir por URL (el .htaccess de
 * ProductosDigitales lo niega todo), y se bajan siempre por la API, como
 * adjunto binario y sólo con acceso al curso.
 *
 * Los videos NO van acá: viven en la cuenta de YouTube o Vimeo del creador
 * (docs/ANALISIS-CURSOS.md §6). Por eso hay un tope por archivo y por curso,
 * y se rechazan los archivos de video por tipo y por extensión: en el hosting
 * compartido, unos pocos videos llenarían el disco y el ancho de banda de
 * rezon.ar.
 */
class MaterialesDeCursos
{
    /** 20 MB por archivo: alcanza para un PDF pesado, no para una clase en video. */
    const MAX_BYTES = 20971520;

    /** 200 MB por curso, sumando todos sus materiales. */
    const MAX_BYTES_POR_CURSO = 209715200;

    const MAX_POR_CURSO = 100;

    const MENSAJE_EXCESO = 'El archivo pesa más de 20 MB, que es el máximo para un material. Los videos van en tu cuenta de YouTube o Vimeo: pegá el link en una lección.';

    const MENSAJE_VIDEO = 'Los videos no se suben como material: subilos a tu cuenta de YouTube o Vimeo y pegá el link en una lección.';

    /** Extensiones de video (en minúsculas, sin el punto). */
    const EXTENSIONES_DE_VIDEO = [
        'mp4', 'm4v', 'mov', 'qt', 'avi', 'wmv', 'mkv', 'webm', 'flv', 'f4v', 'mpg', 'mpeg', 'mpe', 'm2v',
        'm2ts', 'mts', 'ts', 'vob', '3gp', '3g2', 'ogv', 'asf', 'rm', 'rmvb', 'divx', 'mxf',
    ];

    /** Una ruta relativa nueva, con nombre aleatorio. */
    public static function rutaNueva()
    {
        return 'cursos/' . bin2hex(random_bytes(16));
    }

    /** Si una ruta guardada tiene la forma que genera este código (se mira antes de leer o borrar). */
    public static function rutaValida($relativa)
    {
        return is_string($relativa) && preg_match('#^cursos/[0-9a-f]{32}$#', $relativa) === 1;
    }

    /**
     * Deja la carpeta lista: creada y con su .htaccess (el de privado/ y el
     * de privado/cursos/).
     *
     * @return bool false si quedó alguna carpeta sin proteger
     */
    public static function prepararCarpeta(FileStorage $storage)
    {
        foreach ([ProductosDigitales::raiz(), ProductosDigitales::raiz() . 'cursos/'] as $carpeta) {
            $storage->ensureDir($carpeta);
            $htaccess = $carpeta . '.htaccess';

            if (!$storage->existe($htaccess) && !$storage->escribir($htaccess, ProductosDigitales::HTACCESS)) {
                return false;
            }
        }

        return true;
    }

    /** Si el archivo es un video, por su extensión o por su tipo. */
    public static function esVideo($nombre, $tipo)
    {
        $extension = strtolower((string) pathinfo((string) $nombre, PATHINFO_EXTENSION));

        if (in_array($extension, self::EXTENSIONES_DE_VIDEO, true)) {
            return true;
        }

        return is_string($tipo) && stripos(trim($tipo), 'video/') === 0;
    }

    /** Lo que ya ocupa un curso: [cantidad, bytes]. */
    public static function ocupado($db, $cursoId)
    {
        $stmt = $db->prepare('SELECT COUNT(*) AS cantidad, COALESCE(SUM(archivo_bytes), 0) AS bytes FROM course_materials WHERE course_id = ?');
        $stmt->execute([(int) $cursoId]);
        $fila = $stmt->fetch(PDO::FETCH_ASSOC);

        return [(int) $fila['cantidad'], (int) $fila['bytes']];
    }

    /**
     * Por qué no entra un archivo más en el curso, o null si entra.
     */
    public static function motivoParaRechazar($db, $cursoId, $bytes)
    {
        list($cantidad, $total) = self::ocupado($db, $cursoId);

        if ($cantidad >= self::MAX_POR_CURSO) {
            return 'El curso ya tiene ' . self::MAX_POR_CURSO . ' materiales, que es el máximo. Borrá alguno o juntalos en un ZIP.';
        }

        if ($total + (int) $bytes > self::MAX_BYTES_POR_CURSO) {
            return 'Los materiales del curso no pueden pasar de 200 MB entre todos. Borrá alguno que ya no uses.';
        }

        return null;
    }

    public static function crear($db, $cursoId, $leccionId, $ruta, $nombre, $bytes, $tipo)
    {
        $db->prepare('
            INSERT INTO course_materials (course_id, lesson_id, archivo_ruta, archivo_nombre, archivo_bytes, archivo_tipo)
            VALUES (?, ?, ?, ?, ?, ?)
        ')->execute([(int) $cursoId, $leccionId === null ? null : (int) $leccionId, $ruta, $nombre, (int) $bytes, $tipo]);

        return (int) $db->lastInsertId();
    }

    /** Un material con el curso al que pertenece (page_id, estado), o null. */
    public static function porId($db, $id)
    {
        $stmt = $db->prepare('
            SELECT mat.*, c.page_id, c.estado AS curso_estado
            FROM course_materials mat
            INNER JOIN courses c ON c.id = mat.course_id AND c.borrado_en IS NULL
            WHERE mat.id = ?
        ');
        $stmt->execute([(int) $id]);
        $fila = $stmt->fetch(PDO::FETCH_ASSOC);

        return $fila === false ? null : $fila;
    }

    /** Los materiales de un curso, para mostrar (sin la ruta en disco). */
    public static function delCurso($db, $cursoId)
    {
        $stmt = $db->prepare('
            SELECT id, lesson_id, archivo_nombre, archivo_bytes, archivo_tipo, creado_en
            FROM course_materials WHERE course_id = ? ORDER BY lesson_id IS NOT NULL, lesson_id, id
        ');
        $stmt->execute([(int) $cursoId]);

        return array_map(function ($m) {
            return [
                'id'        => (int) $m['id'],
                'leccion_id' => $m['lesson_id'] === null ? null : (int) $m['lesson_id'],
                'nombre'    => $m['archivo_nombre'],
                'bytes'     => (int) $m['archivo_bytes'],
                'tipo'      => $m['archivo_tipo'],
                'creado_en' => $m['creado_en'],
            ];
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Borra la fila y después el archivo (si la ruta tiene la forma esperada). */
    public static function borrar($db, array $material, FileStorage $storage)
    {
        $db->prepare('DELETE FROM course_materials WHERE id = ?')->execute([(int) $material['id']]);

        if (self::rutaValida($material['archivo_ruta'])) {
            $storage->borrar(ProductosDigitales::rutaEnDisco($material['archivo_ruta']));
        }
    }
}
