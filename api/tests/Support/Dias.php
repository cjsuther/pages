<?php

namespace Tests\Support;

use DateTime;
use Fechas;

/**
 * Fechas relativas a "hoy" para armar datos de prueba.
 *
 * El código decide qué ya pasó con Fechas::hoy() (Argentina), pero PHP corre
 * en UTC: entre las 21 y las 24 de Argentina, date('Y-m-d') ya es mañana. Un
 * test que arma "ayer" o "hoy" con date() falla justo en esa franja.
 *
 * Para ver si un test aguanta la noche sin esperarla, correr la suite con PHP
 * (y la base descartable, que la sigue) en una zona donde ya es el día
 * siguiente: php -d date.timezone=Etc/GMT-13 vendor/bin/phpunit
 */
class Dias
{
    /**
     * Fecha de Argentina corrida $dias días (negativo = hacia atrás), en Y-m-d.
     *
     * @param int $dias
     * @return string
     */
    public static function relativo($dias)
    {
        $dia = new DateTime(Fechas::hoy());
        $dia->modify(sprintf('%+d days', $dias));

        return $dia->format('Y-m-d');
    }
}
