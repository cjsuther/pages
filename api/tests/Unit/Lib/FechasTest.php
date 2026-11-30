<?php

namespace Tests\Unit\Lib;

use Fechas;
use PHPUnit\Framework\TestCase;

class FechasTest extends TestCase
{
    public function testDevuelveLaFechaEnFormatoDeLaBase()
    {
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', Fechas::hoy());
    }

    public function testDuranteElDiaCoincideConLaFechaUtc()
    {
        // 15:00 UTC son las 12:00 en Argentina: mismo día.
        $this->assertSame('2026-08-16', Fechas::hoy('2026-08-16 15:00:00'));
    }

    /**
     * Es la franja que rompía: a las 22:00 UTC en Argentina son las 19:00 del
     * mismo día, pero a las 00:30 UTC ya es el día siguiente para el servidor
     * mientras en Argentina siguen siendo las 21:30 del día anterior.
     */
    public function testALasNueveDeLaNocheArgentinaTodaviaEsElMismoDia()
    {
        $this->assertSame('2026-08-16', Fechas::hoy('2026-08-17 00:30:00'));
    }

    public function testAMediaNocheArgentinaReciénCambiaElDia()
    {
        // 03:00 UTC = 00:00 en Argentina.
        $this->assertSame('2026-08-17', Fechas::hoy('2026-08-17 03:00:00'));
    }

    public function testUnMinutoAntesDeMedianocheArgentinaSigueSiendoElDiaAnterior()
    {
        $this->assertSame('2026-08-16', Fechas::hoy('2026-08-17 02:59:00'));
    }

    public function testCambiaDeMesCorrectamente()
    {
        $this->assertSame('2026-08-31', Fechas::hoy('2026-09-01 02:00:00'));
    }

    public function testCambiaDeAnoCorrectamente()
    {
        $this->assertSame('2026-12-31', Fechas::hoy('2027-01-01 02:00:00'));
    }

    /** Argentina no tiene horario de verano: el desfase es siempre -3. */
    public function testElDesfaseEsElMismoEnVeranoYEnInvierno()
    {
        $this->assertSame('2026-01-15', Fechas::hoy('2026-01-16 02:00:00'));
        $this->assertSame('2026-07-15', Fechas::hoy('2026-07-16 02:00:00'));
    }

    public function testAhoraEstaEnLaHoraDeArgentina()
    {
        $ahora = Fechas::ahora('2026-12-01 01:30:00');

        $this->assertSame('2026-11-30 22:30', $ahora->format('Y-m-d H:i'));
        $this->assertSame('11', $ahora->format('n'), 'a las 22:30 del 30 sigue siendo noviembre');
    }

    public function testAhoraSinArgumentoEsLaFechaDeHoy()
    {
        $this->assertSame(Fechas::hoy(), Fechas::ahora()->format('Y-m-d'));
    }

    public function testRelativaCuentaDesdeLaFechaDeArgentina()
    {
        // 01:30 UTC del 17 son las 22:30 del 16 en Argentina.
        $this->assertSame('2026-08-16', Fechas::relativa(0, '2026-08-17 01:30:00'));
        $this->assertSame('2026-08-15', Fechas::relativa(-1, '2026-08-17 01:30:00'));
        $this->assertSame('2026-09-15', Fechas::relativa(30, '2026-08-17 01:30:00'));
    }

    public function testSumarDiasCruzaMesYAnio()
    {
        $this->assertSame('2027-01-01', Fechas::sumarDias('2026-12-31', 1));
        $this->assertSame('2026-02-28', Fechas::sumarDias('2026-03-01', -1));
    }

    public function testDiaDeLeeElMomentoEnLaZonaDelServidor()
    {
        $this->conZona('UTC', function () {
            $this->assertSame('2026-08-16', Fechas::diaDe('2026-08-17 01:30:00'), 'una venta de las 22:30 es de ese día');
            $this->assertSame('2026-08-17', Fechas::diaDe('2026-08-17 03:00:00'));
        });

        $this->conZona('Etc/GMT-13', function () {
            $this->assertSame('2026-08-16', Fechas::diaDe('2026-08-17 14:30:00'));
        });
    }

    public function testInicioDelDiaEsLaMedianocheArgentinaEnLaZonaDelServidor()
    {
        $this->conZona('UTC', function () {
            $this->assertSame('2026-08-16 03:00:00', Fechas::inicioDelDia('2026-08-16'));
        });

        $this->conZona('Etc/GMT+7', function () {
            $this->assertSame('2026-08-15 20:00:00', Fechas::inicioDelDia('2026-08-16'));
        });
    }

    private function conZona($zona, callable $prueba)
    {
        $anterior = date_default_timezone_get();
        date_default_timezone_set($zona);

        try {
            $prueba();
        } finally {
            date_default_timezone_set($anterior);
        }
    }
}
