<?php

/**
 * Mails de cursos para el creador. Usa el marco y el Mailer de los mails de
 * productos (CorreoProductos), así se ven igual que el resto.
 */
class CorreoCursos
{
    /**
     * "Hay lecciones de tu curso que no se pueden ver": una lista por curso,
     * con el motivo y el link al editor de cada curso.
     *
     * @param array $destino   como VideosDeCursos::destinatario
     * @param array $lecciones con id, titulo, video_error, course_id, curso_titulo
     * @return array{ok: bool, error: string|null}
     */
    public static function leccionesRotas(array $destino, array $lecciones, $mailer = null)
    {
        $e = function ($valor) { return htmlspecialchars((string) $valor, ENT_QUOTES, 'UTF-8'); };
        $porCurso = [];

        foreach ($lecciones as $l) {
            $porCurso[(int) $l['course_id']]['titulo'] = $l['curso_titulo'];
            $porCurso[(int) $l['course_id']]['lecciones'][] = $l;
        }

        $html = '<p style="margin:0 0 16px;color:#444444;font-size:15px">Hola ' . $e($destino['nombre'])
            . ', tus alumnos no pueden ver el video de estas lecciones:</p>';
        $texto = ['Hola ' . $destino['nombre'] . ', tus alumnos no pueden ver el video de estas lecciones:', ''];

        foreach ($porCurso as $cursoId => $curso) {
            $editor = Cursos::urlDelEditor($cursoId);
            $html .= '<p style="margin:16px 0 4px;color:#000000;font-size:15px;font-weight:700">' . $e($curso['titulo']) . '</p><ul style="margin:0;padding-left:20px;color:#444444;font-size:14px">';
            $texto[] = mb_strtoupper((string) $curso['titulo']);

            foreach ($curso['lecciones'] as $l) {
                $motivo = Videos::mensaje($l['video_error']);
                $motivo = $motivo === null ? Videos::MOTIVOS['reproductor'] : $motivo;
                $html .= '<li style="margin:0 0 4px">' . $e($l['titulo']) . ': ' . $e($motivo) . '</li>';
                $texto[] = '- ' . $l['titulo'] . ': ' . $motivo;
            }

            $html .= '</ul><p style="margin:8px 0 0"><a href="' . $e($editor) . '" style="color:#000000;font-weight:700">Abrir el editor del curso</a></p>';
            $texto[] = 'Editor: ' . $editor;
            $texto[] = '';
        }

        $html .= '<p style="margin:24px 0 0;color:#444444;font-size:14px">Revisá en tu cuenta de YouTube o Vimeo que el video exista, '
            . 'que no sea privado y que permita insertarse en cursos.rezon.ar. Después abrí la lección en el editor: '
            . 'si la vista previa se reproduce, la lección vuelve a verse sola.</p>';
        $texto[] = 'Revisá en tu cuenta de YouTube o Vimeo que el video exista, que no sea privado y que permita insertarse en cursos.rezon.ar. '
            . 'Después abrí la lección en el editor: si la vista previa se reproduce, la lección vuelve a verse sola.';

        $cantidad = count($lecciones);
        $mailer = $mailer === null ? new Mailer() : $mailer;

        return $mailer->enviar([
            'para'       => $destino['email'],
            'paraNombre' => $destino['nombre'],
            'asunto'     => $cantidad === 1
                ? 'Una lección de tu curso no se puede ver'
                : $cantidad . ' lecciones de tus cursos no se pueden ver',
            'html'       => CorreoProductos::marcoHtml('TUS CURSOS', $destino['pagina'], $html),
            'texto'      => implode("\n", $texto),
        ]);
    }
}
