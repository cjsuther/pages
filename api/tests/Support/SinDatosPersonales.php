<?php

namespace Tests\Support;

/**
 * Afirmación para las respuestas de los endpoints públicos: ninguna clave, a
 * ninguna profundidad, puede tener pinta de dato personal.
 *
 * Es más amplia que DatosPersonales::CLAVES a propósito: aquélla es la lista
 * exacta que se borra en producción; ésta es una red por nombre, para que una
 * columna nueva como `telefono_contacto` o `mail_de_la_duena` haga fallar un
 * test aunque nadie se acuerde de sumarla a la lista.
 */
trait SinDatosPersonales
{
    /** Partes de nombre de clave que delatan un dato personal. */
    private static $patronDeClavePersonal = '/e-?mail|correo|phone|tel[eé]fono|whatsapp|celular|user_?id|owner|due[nñ]|password|contrase|token|oauth|dni|documento|location_|user_lat|user_lon/i';

    /**
     * @param mixed    $cuerpo  el body de la respuesta
     * @param string[] $valores valores sembrados en la base que no pueden
     *                          aparecer en ningún lado (mails, teléfonos)
     */
    protected function assertSinDatosPersonales($cuerpo, array $valores = [])
    {
        $encontradas = [];
        self::clavesPersonales($cuerpo, '', $encontradas);

        $this->assertSame([], $encontradas, 'La respuesta pública trae claves con datos personales');

        $json = json_encode($cuerpo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        foreach ($valores as $valor) {
            $this->assertStringNotContainsString($valor, $json, "La respuesta pública trae \"$valor\"");
        }
    }

    private static function clavesPersonales($datos, $camino, array &$encontradas)
    {
        if (!is_array($datos)) {
            return;
        }

        foreach ($datos as $clave => $valor) {
            $aca = $camino === '' ? (string) $clave : $camino . '.' . $clave;

            if (is_string($clave) && preg_match(self::$patronDeClavePersonal, $clave)) {
                $encontradas[] = $aca;
            }

            self::clavesPersonales($valor, $aca, $encontradas);
        }
    }
}
