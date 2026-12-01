<?php

/**
 * Lo que no puede salir nunca en una respuesta pública (sin sesión): mails,
 * teléfonos, ids y nombres de usuarios, contraseñas, tokens.
 *
 * Las consultas de los endpoints públicos ya no piden estos datos; esto es la
 * segunda red. Varias consultas traen `p.*` o `SELECT *` de pages, y una
 * columna nueva en esa tabla saldría sola a la calle sin que nadie lo note,
 * como pasó con el mail de cada organizador en los eventos recientes.
 *
 * Lo que una página publica a propósito (sus redes, aunque una sea un mail o
 * un WhatsApp) viaja como valor y no como clave, así que no se toca.
 */
class DatosPersonales
{
    /**
     * Claves que se borran, a cualquier profundidad. Es una lista cerrada y
     * no una expresión: así se sabe exactamente qué se saca y no se lleva
     * puesto un campo legítimo que casualmente contenga "mail".
     */
    const CLAVES = [
        'email', 'owner_email', 'email_contacto', 'duena_email',
        'telefono', 'phone',
        'user_id', 'owner_id', 'owner_name',
        'password', 'token', 'oauth_id', 'oauth_provider',
        'location_latitude', 'location_longitude', 'user_latitude', 'user_longitude',
    ];

    /**
     * Los datos sin ninguna de las CLAVES, en todos los niveles.
     *
     * @param mixed $datos
     * @return mixed
     */
    public static function quitar($datos)
    {
        if (!is_array($datos)) {
            return $datos;
        }

        foreach ($datos as $clave => $valor) {
            if (is_string($clave) && in_array(strtolower($clave), self::CLAVES, true)) {
                unset($datos[$clave]);
                continue;
            }

            $datos[$clave] = self::quitar($valor);
        }

        return $datos;
    }
}
