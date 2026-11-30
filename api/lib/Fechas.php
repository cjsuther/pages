<?php

/**
 * Qué día es "hoy" para decidir si un evento ya pasó.
 *
 * El servidor corre en UTC, tres horas adelante de Argentina. Usar CURDATE()
 * hace que entre las 21:00 y la medianoche la base ya crea que es el día
 * siguiente, y los eventos de esa misma noche —justo los que la gente está por
 * ir a ver— desaparecen de la página.
 *
 * Argentina no tiene horario de verano, así que el desfase es siempre el mismo.
 */
class Fechas
{
    const ZONA = 'America/Argentina/Buenos_Aires';

    /**
     * Fecha de hoy en Argentina, en formato Y-m-d.
     *
     * @param string|null $ahora Momento a evaluar, para poder testearlo
     */
    public static function hoy($ahora = null)
    {
        $momento = new DateTime($ahora === null ? 'now' : $ahora, new DateTimeZone('UTC'));
        $momento->setTimezone(new DateTimeZone(self::ZONA));

        return $momento->format('Y-m-d');
    }

    /**
     * El momento actual en la hora de Argentina, para sacar el año, el mes o
     * la hora que ve la gente.
     *
     * @param string|null $ahora Momento a evaluar en UTC, para poder testearlo
     * @return DateTime
     */
    public static function ahora($ahora = null)
    {
        $momento = new DateTime($ahora === null ? 'now' : $ahora, new DateTimeZone('UTC'));
        $momento->setTimezone(new DateTimeZone(self::ZONA));

        return $momento;
    }

    /**
     * La fecha de Argentina corrida $dias días (negativo = hacia atrás).
     *
     * @param int         $dias
     * @param string|null $ahora Momento a evaluar en UTC, para poder testearlo
     * @return string Y-m-d
     */
    public static function relativa($dias, $ahora = null)
    {
        return self::sumarDias(self::hoy($ahora), $dias);
    }

    /**
     * Suma (o resta) días a una fecha Y-m-d, sin que intervenga ninguna zona.
     *
     * @param string $dia Y-m-d
     * @param int    $dias
     * @return string Y-m-d
     */
    public static function sumarDias($dia, $dias)
    {
        $fecha = new DateTime($dia, new DateTimeZone('UTC'));
        $fecha->modify(sprintf('%+d days', (int) $dias));

        return $fecha->format('Y-m-d');
    }

    /**
     * El día de Argentina en que cae un momento guardado por la base con
     * NOW(). La base y PHP comparten zona (UTC en producción), así que se lee
     * en la zona de PHP: DATE(columna) en SQL daría el día de esa zona, y una
     * venta de las 22 de Argentina quedaría anotada al día siguiente.
     *
     * @param string $fechaHora Y-m-d H:i:s en la zona del servidor
     * @return string Y-m-d
     */
    public static function diaDe($fechaHora)
    {
        $momento = new DateTime($fechaHora, new DateTimeZone(date_default_timezone_get()));
        $momento->setTimezone(new DateTimeZone(self::ZONA));

        return $momento->format('Y-m-d');
    }

    /**
     * El comienzo de un día de Argentina expresado en la zona del servidor,
     * para comparar contra columnas que la base llenó con NOW().
     *
     * @param string $dia Y-m-d de Argentina
     * @return string Y-m-d H:i:s en la zona del servidor
     */
    public static function inicioDelDia($dia)
    {
        $momento = new DateTime($dia . ' 00:00:00', new DateTimeZone(self::ZONA));
        $momento->setTimezone(new DateTimeZone(date_default_timezone_get()));

        return $momento->format('Y-m-d H:i:s');
    }
}
