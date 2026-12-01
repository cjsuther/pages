<?php

namespace Tests\Unit;

use DatosPersonales;
use PHPUnit\Framework\TestCase;

class DatosPersonalesTest extends TestCase
{
    public function testQuitaLasClavesEnTodosLosNiveles()
    {
        $datos = [
            'page' => [
                'title' => 'La Sala', 'user_id' => 9, 'email_contacto' => 'a@b.c',
                'groups' => [['links' => [['text' => 'Show', 'owner_email' => 'a@b.c', 'owner_name' => 'Ana']]]],
            ],
            'followers' => [['email' => 'x@y.z', 'telefono' => '1', 'page_slug' => 'otra']],
        ];

        $this->assertSame([
            'page' => ['title' => 'La Sala', 'groups' => [['links' => [['text' => 'Show']]]]],
            'followers' => [['page_slug' => 'otra']],
        ], DatosPersonales::quitar($datos));
    }

    public function testNoTocaLosValoresNiLasClavesQueSoloSeParecen()
    {
        // Una red de tipo email publicada a propósito viaja como valor.
        $datos = ['socials' => [['red' => 'email', 'url' => 'mailto:hola@sala.test']], 'meta_pixel_id' => '123', 'page_id' => 5];

        $this->assertSame($datos, DatosPersonales::quitar($datos));
    }

    public function testIgnoraMayusculasYDejaPasarEscalares()
    {
        $this->assertSame([], DatosPersonales::quitar(['EMAIL' => 'a@b.c']));
        $this->assertSame('texto', DatosPersonales::quitar('texto'));
        $this->assertNull(DatosPersonales::quitar(null));
    }
}
