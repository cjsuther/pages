<?php

namespace Tests\Unit\Lib;

use PageAccess;
use Plataforma;
use Tests\Support\FakePdo;
use PHPUnit\Framework\TestCase;

/**
 * PageAccess decide quién puede modificar qué. Los tests fijan dos cosas:
 * que la respuesta sea booleana estricta (los handlers hacen `if (!...)`) y
 * que los parámetros lleguen a la consulta en el orden correcto — un orden
 * invertido dejaría pasar autorizaciones ajenas sin fallar ningún otro test.
 */
class PageAccessTest extends TestCase
{
    /** @var FakePdo */
    private $db;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = new FakePdo();
        Plataforma::olvidar();
    }

    protected function tearDown(): void
    {
        Plataforma::olvidar();
        parent::tearDown();
    }

    /** El usuario de la petición administra la plataforma. */
    private function esLaPlataforma()
    {
        $this->db->onSelect('SELECT email FROM users', [['plataforma@test']]);
    }

    // ------------------------------------------------------------- canManage

    public function testCanManageEsTrueSiLaConsultaDevuelveFila()
    {
        $this->db->onSelect('FROM pages p WHERE p.id = ?', [['1' => 1]]);

        $this->assertTrue(PageAccess::canManage($this->db, 10, 5));
    }

    public function testCanManageEsFalseSiNoHayFila()
    {
        $this->assertFalse(PageAccess::canManage($this->db, 10, 5));
    }

    public function testCanManageDevuelveBooleanoNoLaFila()
    {
        $this->db->onSelect('FROM pages p WHERE p.id = ?', [['1' => 1]]);

        $this->assertIsBool(PageAccess::canManage($this->db, 10, 5));
    }

    public function testCanManagePasaPageIdYDosVecesElUserId()
    {
        PageAccess::canManage($this->db, 10, 5);

        // La consulta compara p.user_id = ? y pa.user_id = ?: el userId va dos veces.
        $this->assertSame([10, 5, 5], $this->db->paramsFor('FROM pages p WHERE p.id = ?'));
    }

    public function testCanManageExigeAdminAceptado()
    {
        PageAccess::canManage($this->db, 10, 5);

        $sql = $this->db->callsFor('FROM pages p WHERE p.id = ?')[0]['sql'];

        $this->assertStringContainsString('status = "accepted"', $sql);
    }

    // -------------------------------------------------------------- isOwner

    public function testIsOwnerEsTrueSiLaPaginaEsDelUsuario()
    {
        $this->db->onSelect('FROM pages WHERE id = ? AND user_id = ?', [['1' => 1]]);

        $this->assertTrue(PageAccess::isOwner($this->db, 10, 5));
    }

    public function testIsOwnerEsFalseSiNoLoEs()
    {
        $this->assertFalse(PageAccess::isOwner($this->db, 10, 5));
    }

    public function testIsOwnerPasaPageIdYUserId()
    {
        PageAccess::isOwner($this->db, 10, 5);

        $this->assertSame([10, 5], $this->db->paramsFor('FROM pages WHERE id = ? AND user_id = ?'));
    }

    public function testIsOwnerNoConsultaLaTablaDeAdministradores()
    {
        PageAccess::isOwner($this->db, 10, 5);

        $sql = $this->db->callsFor('FROM pages WHERE id = ?')[0]['sql'];

        // Borrar la página y gestionar admins son acciones exclusivas del dueño:
        // si isOwner considerara a los admins, un admin podría expulsar al dueño.
        $this->assertStringNotContainsString('page_admins', $sql);
    }

    // -------------------------------------------------------- canManageGroup

    public function testCanManageGroupEsTrueSiLaConsultaDevuelveFila()
    {
        $this->db->onSelect('FROM link_groups lg', [['1' => 1]]);

        $this->assertTrue(PageAccess::canManageGroup($this->db, 20, 5));
    }

    public function testCanManageGroupEsFalseSiNoHayFila()
    {
        $this->assertFalse(PageAccess::canManageGroup($this->db, 20, 5));
    }

    public function testCanManageGroupPasaGroupIdYDosVecesElUserId()
    {
        PageAccess::canManageGroup($this->db, 20, 5);

        $this->assertSame([20, 5, 5], $this->db->paramsFor('FROM link_groups lg'));
    }

    public function testCanManageGroupResuelveLaPaginaPorJoin()
    {
        PageAccess::canManageGroup($this->db, 20, 5);

        $sql = $this->db->callsFor('FROM link_groups lg')[0]['sql'];

        $this->assertStringContainsString('JOIN pages p ON lg.page_id = p.id', $sql);
    }

    // --------------------------------------------------------- canManageLink

    public function testCanManageLinkEsTrueSiLaConsultaDevuelveFila()
    {
        $this->db->onSelect('FROM links l', [['1' => 1]]);

        $this->assertTrue(PageAccess::canManageLink($this->db, 30, 5));
    }

    public function testCanManageLinkEsFalseSiNoHayFila()
    {
        $this->assertFalse(PageAccess::canManageLink($this->db, 30, 5));
    }

    public function testCanManageLinkPasaLinkIdYDosVecesElUserId()
    {
        PageAccess::canManageLink($this->db, 30, 5);

        $this->assertSame([30, 5, 5], $this->db->paramsFor('FROM links l'));
    }

    public function testCanManageLinkSubeLaCadenaHastaLaPagina()
    {
        PageAccess::canManageLink($this->db, 30, 5);

        $sql = $this->db->callsFor('FROM links l')[0]['sql'];

        $this->assertStringContainsString('JOIN link_groups lg ON l.group_id = lg.id', $sql);
        $this->assertStringContainsString('JOIN pages p ON lg.page_id = p.id', $sql);
    }

    // ------------------------------------------------------- canManageRecord

    /**
     * Un evento borrado ya no tiene link: quién lo ve sale de
     * event_record_pages, la organizadora y las colaboradoras del momento.
     */
    public function testCanManageRecordMiraLasPaginasDelRegistro()
    {
        $this->db->onSelect('FROM event_record_pages rp', [['1' => 1]]);

        $this->assertTrue(PageAccess::canManageRecord($this->db, 40, 5));
        $this->assertSame([40, 5, 5], $this->db->paramsFor('FROM event_record_pages rp'));

        $sql = $this->db->callsFor('FROM event_record_pages rp')[0]['sql'];
        $this->assertStringContainsString('JOIN pages p ON p.id = rp.page_id', $sql);
        $this->assertStringContainsString("pa.status = \"accepted\"", $sql);
        $this->assertStringNotContainsString("rp.rol = 'organizador'", $sql, 'ver: también las colaboradoras');
    }

    public function testCanManageRecordEsFalseSiNoHayFila()
    {
        $this->assertFalse(PageAccess::canManageRecord($this->db, 40, 5));
    }

    /** Devolver plata es de quien cobró: sólo la organizadora. */
    public function testCanManageRecordPuedeExigirLaOrganizadora()
    {
        PageAccess::canManageRecord($this->db, 40, 5, true);

        $sql = $this->db->callsFor('FROM event_record_pages rp')[0]['sql'];
        $this->assertStringContainsString("rp.rol = 'organizador'", $sql);
    }

    public function testParaLaPlataformaAlcanzaConQueElRegistroExista()
    {
        $this->esLaPlataforma();
        $this->db->onSelect('FROM event_records WHERE id', [['1' => 1]]);

        $this->assertTrue(PageAccess::canManageRecord($this->db, 40, 9, true));
        $this->assertFalse($this->db->ran('FROM event_record_pages'));
    }

    // ------------------------------------------------------------- transversal

    /**
     * Ninguna comprobación de permisos debe escribir en la base.
     *
     * @dataProvider metodosDeLectura
     */
    public function testLasComprobacionesNoEscriben($metodo)
    {
        PageAccess::$metodo($this->db, 1, 2);

        foreach ($this->db->log() as $entry) {
            $this->assertStringStartsWith('SELECT', trim($entry['sql']));
        }
    }

    public function metodosDeLectura()
    {
        return [
            ['canManage'],
            ['isOwner'],
            ['isOwnerOrAdmin'],
            ['canManageGroup'],
            ['canManageLink'],
        ];
    }

    // ------------------------------------------------------------- plataforma

    /**
     * Quien administra la plataforma edita cualquier página: es el acceso de
     * soporte. Sin esto habría que pedirle la contraseña al dueño o que lo
     * invite como administrador de cada página, una por una.
     */
    public function testLaPlataformaPuedeAdministrarUnaPaginaAjena()
    {
        $this->esLaPlataforma();
        $this->db->onSelect('SELECT 1 FROM pages WHERE id = ? LIMIT 1', [[1]]);

        $this->assertTrue(PageAccess::canManage($this->db, 10, 5));
    }

    /** Ni siquiera la plataforma administra una página que no existe. */
    public function testLaPlataformaNoAdministraUnaPaginaInexistente()
    {
        $this->esLaPlataforma();

        $this->assertFalse(PageAccess::canManage($this->db, 999, 5));
    }

    public function testLaPlataformaPuedeAdministrarGruposYLinksAjenos()
    {
        $this->esLaPlataforma();
        $this->db->onSelect('FROM link_groups WHERE id = ?', [[1]]);
        $this->db->onSelect('FROM links WHERE id = ?', [[1]]);

        $this->assertTrue(PageAccess::canManageGroup($this->db, 3, 5));
        $this->assertTrue(PageAccess::canManageLink($this->db, 4, 5));
    }

    /**
     * El límite del acceso de soporte: la plataforma edita, pero no es dueña.
     * Borrar la página y repartir sus administradores siguen siendo del dueño
     * real, así que nadie pierde el control de lo suyo.
     */
    public function testLaPlataformaNoEsDuena()
    {
        $this->esLaPlataforma();

        $this->assertFalse(PageAccess::isOwner($this->db, 10, 5));
    }

    // -------------------------------------------------------- isOwnerOrAdmin

    public function testIsOwnerOrAdminEsTrueParaDuenoOAdministradorAceptado()
    {
        $this->db->onSelect('FROM pages p WHERE p.id = ?', [['1' => 1]]);

        $this->assertTrue(PageAccess::isOwnerOrAdmin($this->db, 10, 5));
        $this->assertSame([10, 5, 5], $this->db->paramsFor('FROM pages p WHERE p.id = ?'));
        $this->assertStringContainsString('pa.status = "accepted"', $this->db->callsFor('FROM pages p')[0]['sql']);
    }

    public function testIsOwnerOrAdminEsFalseSiNoHayFila()
    {
        $this->assertFalse(PageAccess::isOwnerOrAdmin($this->db, 10, 5));
    }

    /**
     * Lo que es una decisión de la página —aceptar de antemano lo que mande
     * otra— no lo toma el acceso de soporte.
     */
    public function testIsOwnerOrAdminNoContemplaLaPlataforma()
    {
        $this->esLaPlataforma();
        $this->db->onSelect('SELECT 1 FROM pages WHERE id = ? LIMIT 1', [[1]]);

        $this->assertFalse(PageAccess::isOwnerOrAdmin($this->db, 10, 5));
        $this->assertFalse($this->db->ran('SELECT email FROM users'));
    }

    /** Un usuario cualquiera sigue necesitando ser dueño o administrador. */
    public function testUnUsuarioComunNoHeredaElAccesoDeLaPlataforma()
    {
        $this->db->onSelect('SELECT email FROM users', [['alguien@test']]);

        $this->assertFalse(PageAccess::canManage($this->db, 10, 5));
    }
}
