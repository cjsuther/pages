<?php

namespace Tests\Unit\Handlers;

use CarcajadaHandler;
use PublicHandler;
use SugerenciasHandler;
use Tests\Support\HandlerTestCase;
use Tests\Support\SinDatosPersonales;

/**
 * Ningún endpoint público (sin sesión) devuelve datos personales, aunque la
 * consulta los traiga: cada caso arma filas con el mail, el teléfono y el id
 * del dueño, como las traería un `p.*` o un JOIN a users, y afirma que no
 * salen. Que las consultas reales ya no los pidan se prueba contra MariaDB en
 * Tests\Integration\EndpointsPublicosSinDatosPersonalesTest.
 *
 * Los eventos recientes devolvían el mail de cada organizador, y la lista de
 * seguidores el de cada persona que seguía la página.
 */
class EndpointsPublicosSinDatosPersonalesTest extends HandlerTestCase
{
    use SinDatosPersonales;

    const MAIL = 'duena@privado.test';
    const MAIL_CONTACTO = 'contacto@privado.test';
    const TELEFONO = '+5491155550000';

    /** Lo que una consulta descuidada trae del dueño de la página. */
    private function delDueno()
    {
        return [
            'user_id' => 9, 'owner_id' => 9, 'owner_name' => 'Dueña Pérez',
            'owner_email' => self::MAIL, 'email' => self::MAIL, 'email_contacto' => self::MAIL_CONTACTO,
            'telefono' => self::TELEFONO, 'phone' => self::TELEFONO,
            'password' => 'hash', 'oauth_id' => 'google-123',
            'location_latitude' => '-34.6', 'location_longitude' => '-58.4',
        ];
    }

    private function sinDatos($res)
    {
        $this->assertStatus(200, $res);
        $this->assertSinDatosPersonales($res->body, [self::MAIL, self::MAIL_CONTACTO, self::TELEFONO, 'Dueña Pérez']);
    }

    public function testPage()
    {
        $this->db->onSelect('FROM pages WHERE url_slug = ?', [['id' => 5, 'title' => 'La Sala', 'url_slug' => 'la-sala'] + $this->delDueno()]);
        $this->db->onSelect('FROM link_groups WHERE page_id = ?', [
            ['id' => 20, 'type' => 'eventos', 'page_id' => 5],
            ['id' => 21, 'type' => 'links', 'page_id' => 5],
        ]);
        $this->db->onSelect('WHERE group_id = ? AND event_date >= ?', [['id' => 300, 'text' => 'Show'] + $this->delDueno()]);
        $this->db->onSelect('FROM event_collaborations ec JOIN links l', [['id' => 301, 'text' => 'Compartido'] + $this->delDueno()]);
        $this->db->onSelect('FROM links WHERE group_id = ? ORDER BY position', [['id' => 302, 'text' => 'Link'] + $this->delDueno()]);
        $this->db->onSelect('FROM page_followers WHERE page_id = ?', [['count' => 3]]);

        $res = PublicHandler::page($this->db, $this->get(['slug' => 'la-sala']));

        $this->sinDatos($res);
        $this->assertSame('La Sala', $res->body['page']['title']);
        $this->assertSame(3, $res->body['page']['follower_count']);
    }

    public function testEvent()
    {
        $this->db->onSelect("WHERE l.id = ? AND lg.type = 'eventos'", [['id' => 300, 'text' => 'Show', 'page_title' => 'La Sala'] + $this->delDueno()]);

        $this->sinDatos(PublicHandler::event($this->db, $this->get(['id' => '300'])));
    }

    public function testProducto()
    {
        $this->db->onSelect('INNER JOIN digital_products dp ON dp.link_id = l.id', [[
            'id' => 400, 'text' => 'Guía', 'precio' => '2500.00', 'archivo_nombre' => 'guia.pdf',
            'archivo_bytes' => '10', 'page_title' => 'La Sala',
        ] + $this->delDueno()]);

        $this->sinDatos(PublicHandler::producto($this->db, $this->get(['id' => '400'])));
    }

    public function testEvents()
    {
        $this->db->onSelect('l.event_date BETWEEN ? AND ?', [['id' => 1, 'title' => 'Uno'] + $this->delDueno()]);

        $res = PublicHandler::events($this->db, $this->get());

        $this->sinDatos($res);
        $this->assertSame('Uno', $res->body['events'][0]['title']);
    }

    public function testEventsYaNoPideNadaDelDueno()
    {
        PublicHandler::events($this->db, $this->get());

        $sql = $this->db->callsFor('l.event_date BETWEEN ? AND ?')[0]['sql'];
        $this->assertStringNotContainsString('users', $sql);
        $this->assertStringNotContainsString('email', $sql);
    }

    public function testFollowers()
    {
        $this->db->onSelect('SELECT id FROM pages WHERE id = ?', [['id' => 5]]);
        $this->db->onSelect('FROM page_followers pf JOIN users u', [
            ['page_title' => 'Su página', 'page_slug' => 'su-pagina', 'followed_at' => '2026-01-01'] + $this->delDueno(),
        ]);

        $res = PublicHandler::followers($this->db, $this->get(['page_id' => '5']));

        $this->sinDatos($res);
        $this->assertSame(['page_title', 'page_slug', 'followed_at'], array_keys($res->body['followers'][0]));
    }

    public function testFollowersYaNoPideElMailDeCadaSeguidor()
    {
        $this->db->onSelect('SELECT id FROM pages WHERE id = ?', [['id' => 5]]);

        PublicHandler::followers($this->db, $this->get(['page_id' => '5']));

        $sql = $this->db->callsFor('FROM page_followers pf JOIN users u')[0]['sql'];
        $this->assertStringNotContainsString('u.email', $sql);
        $this->assertStringNotContainsString('u.name', $sql);
    }

    public function testRecentPages()
    {
        $this->db->onSelect('as follower_count FROM pages p ORDER BY', [['id' => 1, 'title' => 'Una', 'follower_count' => '3'] + $this->delDueno()]);

        $res = PublicHandler::recentPages($this->db, $this->get());

        $this->sinDatos($res);
        $this->assertSame('Una', $res->body['pages'][0]['title']);
    }

    public function testRecentEvents()
    {
        $this->db->onSelect('FROM links l JOIN link_groups lg', [['id' => 1, 'text' => 'Evento'] + $this->delDueno()]);

        $res = PublicHandler::recentEvents($this->db, $this->get());

        $this->sinDatos($res);
        $this->assertSame('Evento', $res->body['events'][0]['text']);
    }

    public function testRecentEventsYaNoPideNadaDelDueno()
    {
        PublicHandler::recentEvents($this->db, $this->get());

        $sql = $this->db->callsFor('FROM links l JOIN link_groups lg')[0]['sql'];
        $this->assertStringNotContainsString('owner_email', $sql);
        $this->assertStringNotContainsString('JOIN users', $sql);
    }

    public function testSearch()
    {
        $this->db->onSelect('FROM pages p WHERE p.title LIKE ?', [['id' => 1, 'title' => 'Rock'] + $this->delDueno()]);
        $this->db->onSelect('FROM links l JOIN link_groups lg', [['id' => 100, 'title' => 'Recital'] + $this->delDueno()]);

        $res = PublicHandler::search($this->db, $this->get(['q' => 'rock']));

        $this->sinDatos($res);
        $this->assertCount(2, $res->body['results']);
    }

    public function testCostos()
    {
        $this->sinDatos(PublicHandler::costos(null, $this->get()));
    }

    public function testSugerencias()
    {
        $this->db->onSelect('WHERE l.id = ? AND lg.type = ?', [['id' => 100, 'page_id' => 5, 'event_latitude' => null, 'event_longitude' => null]]);
        $this->db->onSelect('ORDER BY l.event_date, l.event_time, l.id LIMIT', [[
            'id' => '101', 'text' => 'Otro show', 'image_url' => null, 'event_date' => '2026-10-24',
            'event_time' => '21:00:00', 'page_title' => 'La Sala',
        ] + $this->delDueno()]);

        $res = SugerenciasHandler::listar($this->db, $this->get(['tipo' => 'evento', 'id' => '100']));

        $this->sinDatos($res);
        $this->assertNotEmpty($res->body['sugerencias']);
    }

    public function testCarcajadaHoy()
    {
        $this->db->onSelect('FROM carcajada_shows s WHERE s.fecha >= ?', [['id' => 7]]);
        $this->db->onSelect('WHERE s.id = ?', [[
            'id' => 7, 'fecha' => '2026-12-01', 'hora' => '21:00:00', 'lugar' => 'El Bar',
            'descripcion' => null, 'notas' => 'notas internas', 'ciclo_id' => 1, 'ciclo' => 'JaJaJaJueves',
        ]]);
        $this->db->onSelect('FROM carcajada_lineup l', [[
            'id' => 1, 'comediante_id' => 3, 'orden' => 1, 'puntaje' => 4, 'personas_traidas' => 2,
            'comentario' => 'privado', 'evaluado_en' => null, 'nombre' => 'Pepa', 'foto_url' => null,
            'instagram' => 'pepa', 'personas_comprometidas' => 3, 'url_slug' => null, 'pagina' => null,
        ] + $this->delDueno()]);

        $res = CarcajadaHandler::hoy($this->db, $this->get());

        $this->sinDatos($res);
    }
}
