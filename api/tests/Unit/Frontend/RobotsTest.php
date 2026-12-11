<?php

namespace Tests\Unit\Frontend;

use PHPUnit\Framework\TestCase;

/**
 * frontend/public/robots.txt (docs/INDEXACION.md).
 *
 * Interpreta el archivo como lo hace un crawler que sigue RFC 9309 —el grupo
 * de su User-agent, la regla más larga gana, Allow gana en empate, * y $— y
 * controla que lo público quede abierto, lo privado cerrado y que ninguna ruta
 * nueva de App.jsx quede abierta sin que nadie lo decida.
 */
class RobotsTest extends TestCase
{
    /** Los que tienen que estar nombrados uno por uno. */
    const BOTS = [
        'GPTBot', 'OAI-SearchBot', 'ChatGPT-User', 'ClaudeBot', 'Claude-User', 'Claude-SearchBot',
        'anthropic-ai', 'Google-Extended', 'Googlebot', 'Bingbot', 'PerplexityBot', 'Applebot-Extended',
    ];

    /** Rutas de App.jsx que son públicas a propósito. Una nueva que no esté acá tiene que ir cerrada en robots.txt. */
    const RUTAS_PUBLICAS = ['/', '/artistas', '/asistentes', '/precios', '/evento/:id', '/producto/:id', '/:slug'];

    private static function texto()
    {
        return file_get_contents(dirname(__DIR__, 4) . '/frontend/public/robots.txt');
    }

    /** Grupos: [['agentes' => [...], 'reglas' => [['allow'|'disallow', patrón], ...]], ...] */
    private static function grupos()
    {
        $grupos = [];
        $actual = null;
        $leyendoAgentes = false;

        foreach (preg_split('/\R/', self::texto()) as $linea) {
            $linea = trim(preg_replace('/#.*/', '', $linea));
            if ($linea === '' || strpos($linea, ':') === false) {
                continue;
            }
            list($campo, $valor) = array_map('trim', explode(':', $linea, 2));
            $campo = strtolower($campo);

            if ($campo === 'user-agent') {
                if (!$leyendoAgentes) {
                    $grupos[] = ['agentes' => [], 'reglas' => []];
                    $actual = count($grupos) - 1;
                    $leyendoAgentes = true;
                }
                $grupos[$actual]['agentes'][] = strtolower($valor);
            } elseif ($campo === 'allow' || $campo === 'disallow') {
                $leyendoAgentes = false;
                if ($actual !== null && $valor !== '') {
                    $grupos[$actual]['reglas'][] = [$campo, $valor];
                }
            }
        }

        return $grupos;
    }

    private static function reglasPara($bot)
    {
        $comodin = null;

        foreach (self::grupos() as $grupo) {
            if (in_array(strtolower($bot), $grupo['agentes'], true)) {
                return $grupo['reglas'];
            }
            if (in_array('*', $grupo['agentes'], true)) {
                $comodin = $grupo['reglas'];
            }
        }

        return $comodin === null ? [] : $comodin;
    }

    private static function puede($bot, $ruta)
    {
        $mejor = null;

        foreach (self::reglasPara($bot) as list($tipo, $patron)) {
            $exacto = substr($patron, -1) === '$';
            $regex = '#^' . str_replace('\*', '.*', preg_quote($exacto ? substr($patron, 0, -1) : $patron, '#')) . ($exacto ? '$' : '') . '#';

            if (preg_match($regex, $ruta)) {
                $largo = strlen($patron);
                if ($mejor === null || $largo > $mejor[1] || ($largo === $mejor[1] && $tipo === 'allow')) {
                    $mejor = [$tipo, $largo];
                }
            }
        }

        return $mejor === null || $mejor[0] === 'allow';
    }

    public function testCadaBotEstaNombradoExplicitamente()
    {
        $nombrados = [];
        foreach (self::grupos() as $grupo) {
            $nombrados = array_merge($nombrados, $grupo['agentes']);
        }

        foreach (self::BOTS as $bot) {
            $this->assertContains(strtolower($bot), $nombrados, "$bot no está en robots.txt");
        }
    }

    public function testDeclaraElSitemap()
    {
        $this->assertMatchesRegularExpression('/^Sitemap: https:\/\/rezon\.ar\/sitemap\.xml$/m', self::texto());
    }

    public function testLoPublicoEstaAbiertoParaTodos()
    {
        $publicas = ['/', '/la-sala', '/evento/123', '/producto/45', '/artistas', '/precios',
            '/sitemap.xml', '/llms.txt', '/llms-full.txt', '/api/uploads/afiche.jpg',
            // Una página cuyo nombre empieza como una pantalla privada.
            '/login-de-amigos', '/ventas-de-garage', '/pagesito', '/compras', '/puertas-abiertas'];

        foreach (array_merge(self::BOTS, ['UnBotCualquiera']) as $bot) {
            foreach ($publicas as $ruta) {
                $this->assertTrue(self::puede($bot, $ruta), "$bot no puede leer $ruta");
            }
        }
    }

    public function testLoPrivadoEstaCerradoParaTodos()
    {
        $privadas = ['/login', '/login?next=/pages', '/register', '/pages', '/my-pages', '/comisiones',
            '/page/12', '/page/12/item/4', '/entrada/ABC123', '/compra/XYZ', '/descarga', '/baja-de-mails',
            '/puerta', '/venta', '/venta/' . str_repeat('a', 32), '/oauth/authorize', '/subir/token',
            '/mcp', '/api/pages/index.php', '/api/public/ficha.php?slug=x', '/index.php'];

        foreach (array_merge(self::BOTS, ['UnBotCualquiera']) as $bot) {
            foreach ($privadas as $ruta) {
                $this->assertFalse(self::puede($bot, $ruta), "$bot puede leer $ruta");
            }
        }
    }

    /** Una ruta nueva en App.jsx tiene que decidir si es pública o cerrarse acá. */
    public function testCadaRutaPrivadaDeLaAplicacionEstaCerrada()
    {
        $app = file_get_contents(dirname(__DIR__, 4) . '/frontend/src/App.jsx');
        preg_match_all('/<Route\s+path="([^"]+)"/', $app, $m);

        $this->assertNotEmpty($m[1]);

        foreach (array_unique($m[1]) as $ruta) {
            if (in_array($ruta, self::RUTAS_PUBLICAS, true)) {
                continue;
            }
            $ejemplo = preg_replace('/:[a-zA-Z]+/', 'x1', $ruta);
            $this->assertFalse(self::puede('GPTBot', $ejemplo), "La ruta $ruta de App.jsx está abierta en robots.txt");
        }
    }
}
