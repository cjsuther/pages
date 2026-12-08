<?php

/**
 * El editor de cursos, para quien administra la página creadora.
 *
 * Se autentica con el JWT de rezon.ar (como el resto del panel), no con el
 * token de cursos: un token de cursos.rezon.ar nunca puede tocar contenido
 * ni plata. Quién puede editar lo dice PageAccess::canManage sobre la página
 * del curso; un curso de otra página responde 404, igual que uno que no
 * existe, para no confirmar qué ids existen.
 *
 * Cualquier página puede crear cursos (decisión de Cristian, 07/12/2026).
 */
class CursosAdminHandler
{
    const NO_ENCONTRADO = 'Curso no encontrado';

    // ---------------------------------------------------------------- cursos

    /**
     * GET ?page_id=  los cursos de la página
     * GET ?id=       un curso con su temario completo
     * POST           crear {page_id, titulo, precio?, group_id?, descripcion?,
     *                portada_url?, slug?, acceso_dias?, cargos_al_comprador?}
     * PUT ?id=       editar (los mismos campos, todos opcionales)
     */
    public static function cursos($db, Request $req)
    {
        if (!$req->user) {
            return Response::unauthorized();
        }

        if ($req->method === 'GET') {
            if ($req->param('id') !== null) {
                $curso = self::cursoEditable($db, $req, $req->param('id'));

                return $curso === null ? Response::notFound(self::NO_ENCONTRADO) : Response::ok(self::conTemario($db, $curso));
            }

            $pageId = (int) $req->param('page_id');

            if (!$pageId || !PageAccess::canManage($db, $pageId, $req->userId())) {
                return Response::notFound('Página no encontrada');
            }

            return Response::ok(['cursos' => Cursos::deLaPagina($db, $pageId)]);
        }

        if ($req->method === 'POST') {
            return self::crear($db, $req);
        }

        if ($req->method === 'PUT') {
            $curso = self::cursoEditable($db, $req, $req->param('id'));

            if ($curso === null) {
                return Response::notFound(self::NO_ENCONTRADO);
            }

            list($datos, $error) = Cursos::datosDelCurso($req->body, true);

            if ($error !== null) {
                return Response::error(400, $error);
            }

            $error = Cursos::actualizar($db, $curso, $datos);

            if ($error !== null) {
                return Response::error(409, $error);
            }

            return Response::ok(self::conTemario($db, Cursos::porId($db, $curso['id'])));
        }

        return Response::methodNotAllowed();
    }

    private static function crear($db, Request $req)
    {
        $pageId = (int) $req->input('page_id');

        if (!$pageId || !PageAccess::canManage($db, $pageId, $req->userId())) {
            return Response::notFound('Página no encontrada');
        }

        list($datos, $error) = Cursos::datosDelCurso($req->body);

        if ($error !== null) {
            return Response::error(400, $error);
        }

        $resultado = Cursos::crear($db, $pageId, $datos, $req->input('group_id'));

        if (is_string($resultado)) {
            return Response::error(409, $resultado);
        }

        return Response::created(self::conTemario($db, Cursos::porId($db, $resultado)));
    }

    /**
     * POST {id, estado: publicado|borrador|archivado, precio?, group_id?}
     *
     * Publicar pide al menos una lección. Pasar a borrador o archivado saca
     * el curso de la venta; quien ya lo compró sigue entrando.
     */
    public static function publicar($db, Request $req)
    {
        if ($req->method !== 'POST') {
            return Response::methodNotAllowed();
        }

        if (!$req->user) {
            return Response::unauthorized();
        }

        $curso = self::cursoEditable($db, $req, $req->input('id'));

        if ($curso === null) {
            return Response::notFound(self::NO_ENCONTRADO);
        }

        $estado = $req->input('estado', 'publicado');

        if (!in_array($estado, Cursos::ESTADOS, true)) {
            return Response::error(400, 'El estado tiene que ser publicado, borrador o archivado.');
        }

        if ($estado === 'publicado') {
            $precio = null;

            if ($req->has('precio')) {
                $precio = ProductosDigitales::precio($req->input('precio'));

                if ($precio === null) {
                    return Response::error(400, 'El precio tiene que ser un número igual o mayor que 0.');
                }
            }

            $error = Cursos::publicar($db, $curso, $req->input('group_id'), $precio);

            if ($error !== null) {
                return Response::error(409, $error);
            }
        } else {
            Cursos::cambiarEstado($db, $curso['id'], $estado);
        }

        return Response::ok(self::conTemario($db, Cursos::porId($db, $curso['id'])));
    }

    // --------------------------------------------------------------- módulos

    /**
     * POST {course_id, titulo, orden?}   PUT ?id= {titulo?, orden?}   DELETE ?id=
     */
    public static function modulos($db, Request $req)
    {
        if (!$req->user) {
            return Response::unauthorized();
        }

        if ($req->method === 'POST') {
            $curso = self::cursoEditable($db, $req, $req->input('course_id'));

            if ($curso === null) {
                return Response::notFound(self::NO_ENCONTRADO);
            }

            list($datos, $error) = Cursos::datosDelModulo($req->body);

            if ($error !== null) {
                return Response::error(400, $error);
            }

            $id = Cursos::crearModulo($db, $curso['id'], $datos);

            return Response::created(['id' => $id] + self::conTemario($db, $curso));
        }

        if ($req->method !== 'PUT' && $req->method !== 'DELETE') {
            return Response::methodNotAllowed();
        }

        $modulo = Cursos::modulo($db, $req->param('id'));

        if ($modulo === null || !self::puedeEditar($db, $req, $modulo['page_id'])) {
            return Response::notFound('Módulo no encontrado');
        }

        if ($req->method === 'DELETE') {
            Cursos::borrarModulo($db, $modulo['id']);
        } else {
            list($datos, $error) = Cursos::datosDelModulo($req->body, true);

            if ($error !== null) {
                return Response::error(400, $error);
            }

            Cursos::editarModulo($db, $modulo['id'], $datos);
        }

        return Response::ok(self::conTemario($db, Cursos::porId($db, $modulo['course_id'])));
    }

    // ------------------------------------------------------------- lecciones

    /**
     * POST {module_id, titulo, tipo?, contenido?, orden?, vista_previa?,
     *       duracion_seg?, video?: {proveedor, id, hash?, url?} | null}
     * PUT ?id= {los mismos, opcionales; module_id para moverla de módulo}
     * DELETE ?id=
     */
    public static function lecciones($db, Request $req)
    {
        if (!$req->user) {
            return Response::unauthorized();
        }

        if ($req->method === 'POST') {
            $modulo = Cursos::modulo($db, $req->input('module_id'));

            if ($modulo === null || !self::puedeEditar($db, $req, $modulo['page_id'])) {
                return Response::notFound('Módulo no encontrado');
            }

            list($datos, $error) = Cursos::datosDeLaLeccion($req->body);

            if ($error !== null) {
                return Response::error(400, $error);
            }

            $id = Cursos::crearLeccion($db, $modulo['id'], $datos);

            return Response::created(['id' => $id] + self::conTemario($db, Cursos::porId($db, $modulo['course_id'])));
        }

        if ($req->method !== 'PUT' && $req->method !== 'DELETE') {
            return Response::methodNotAllowed();
        }

        $leccion = Cursos::leccion($db, $req->param('id'));

        if ($leccion === null || !self::puedeEditar($db, $req, $leccion['page_id'])) {
            return Response::notFound('Lección no encontrada');
        }

        if ($req->method === 'DELETE') {
            Cursos::borrarLeccion($db, $leccion['id']);

            return Response::ok(self::conTemario($db, Cursos::porId($db, $leccion['course_id'])));
        }

        list($datos, $error) = Cursos::datosDeLaLeccion($req->body, $leccion);

        if ($error !== null) {
            return Response::error(400, $error);
        }

        if ($req->has('module_id')) {
            $destino = Cursos::modulo($db, $req->input('module_id'));

            // Sólo a otro módulo del mismo curso.
            if ($destino === null || (int) $destino['course_id'] !== (int) $leccion['course_id']) {
                return Response::error(400, 'Ese módulo no es de este curso.');
            }

            $db->prepare('UPDATE course_lessons SET module_id = ? WHERE id = ?')->execute([(int) $destino['id'], (int) $leccion['id']]);
        }

        Cursos::editarLeccion($db, $leccion['id'], $datos);

        return Response::ok(self::conTemario($db, Cursos::porId($db, $leccion['course_id'])));
    }

    // ----------------------------------------------------------- devolución

    /**
     * POST {codigo, confirmacion?}: devuelve la compra de un curso (lo que le
     * llegó al creador) y quita el acceso. Sin confirmacion sólo calcula el
     * monto para mostrarlo.
     */
    public static function devolver($db, Request $req, $http = null)
    {
        if ($req->method !== 'POST') {
            return Response::methodNotAllowed();
        }

        if (!$req->user) {
            return Response::unauthorized();
        }

        $codigo = $req->input('codigo');
        $orden = is_string($codigo) ? OrdenesDeProductos::orden($db, $codigo) : null;

        if ($orden === null || empty($orden['pagina_id']) || !self::puedeEditar($db, $req, $orden['pagina_id'])) {
            return Response::notFound('No encontramos esa compra');
        }

        $confirmacion = $req->input('confirmacion');

        if ($confirmacion !== null && !is_numeric($confirmacion)) {
            return Response::error(400, 'La confirmación tiene que ser el monto a devolver.');
        }

        $r = DevolucionesDeCursos::devolver($db, $orden['codigo'], $confirmacion === null ? null : round((float) $confirmacion, 2),
            $req->userId(), $http);
        $status = $r['status'];
        unset($r['status']);

        if (!$r['ok']) {
            return Response::json($status, ['error' => $r['error']] + $r);
        }

        return Response::json($status, $r + ['intentos' => DevolucionesDeCursos::intentos($db, $orden['id'])]);
    }

    // ------------------------------------------------------------- internos

    private static function puedeEditar($db, Request $req, $pageId)
    {
        return $pageId !== null && PageAccess::canManage($db, (int) $pageId, $req->userId());
    }

    /** El curso si existe y quien llama administra su página; si no, null. */
    private static function cursoEditable($db, Request $req, $id)
    {
        if (!is_numeric($id)) {
            return null;
        }

        $curso = Cursos::porId($db, (int) $id);

        return $curso !== null && self::puedeEditar($db, $req, $curso['page_id']) ? $curso : null;
    }

    private static function conTemario($db, array $curso)
    {
        $modulos = array_map(function ($m) {
            $m['lecciones'] = array_map([Cursos::class, 'leccionParaElCreador'], $m['lecciones']);

            return $m;
        }, Cursos::temario($db, $curso['id']));

        return ['curso' => Cursos::conPrecio($db, $curso['id']), 'modulos' => $modulos];
    }
}
