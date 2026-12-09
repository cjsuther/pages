<?php

namespace Tests\Support;

use FileStorage;

/**
 * FileStorage en memoria para las subidas de imágenes.
 *
 * A diferencia de FakeDisco, el tipo de imagen no se inventa: imageInfo()
 * mira de verdad los bytes guardados (getimagesizefromstring), así que el
 * test ejercita la misma validación que producción sin tocar el disco.
 */
class FakeDiscoDeImagenes extends FileStorage
{
    /** @var string|false Lo que devuelve leer() para el archivo subido. */
    public $subido;

    /** @var array ruta temporal => bytes */
    public $temporales = [];

    /** @var array destino => bytes */
    public $guardados = [];

    /** @var string[] */
    public $borrados = [];

    public function __construct($subido = null)
    {
        $this->subido = $subido === null ? self::png() : $subido;
    }

    /** Un PNG chico y entero. */
    public static function png()
    {
        $imagen = imagecreatetruecolor(8, 8);
        ob_start();
        imagepng($imagen);

        return ob_get_clean();
    }

    public function leer($ruta)
    {
        return isset($this->temporales[$ruta]) ? $this->temporales[$ruta] : $this->subido;
    }

    public function guardarTemporal($contenido)
    {
        $ruta = '/tmp/fake-' . count($this->temporales);
        $this->temporales[$ruta] = $contenido;

        return $ruta;
    }

    public function imageInfo($path)
    {
        $bytes = isset($this->temporales[$path]) ? $this->temporales[$path] : '';

        return $bytes === '' ? false : @getimagesizefromstring($bytes);
    }

    public function ensureDir($dir)
    {
    }

    public function mover($origen, $destino)
    {
        $this->guardados[$destino] = $this->temporales[$origen];
        unset($this->temporales[$origen]);

        return true;
    }

    public function borrar($ruta)
    {
        $this->borrados[] = $ruta;
        unset($this->temporales[$ruta]);
    }
}
