<?php
// Foto del medicamento: valida el archivo, lo vuelve a generar con GD (descarta cualquier contenido incrustado)
// y guarda una imagen principal y una miniatura en uploads/medicamentos/.
class MedicamentoImagen
{
    public const CARPETA = 'uploads/medicamentos';
    public const MAX_BYTES = 8 * 1024 * 1024;
    public const MAX_PIXELES = 25000000;
    public const LADO_PRINCIPAL = 800;
    public const LADO_MINIATURA = 160;

    private const TIPOS = ['image/jpeg' => IMAGETYPE_JPEG, 'image/png' => IMAGETYPE_PNG, 'image/webp' => IMAGETYPE_WEBP];

    /** Ruta de la miniatura a partir de la ruta de la imagen principal (ID_hash.webp -> ID_hash_t.webp). */
    public static function rutaMiniatura(string $ruta): string
    {
        return preg_replace('/(\.[a-z0-9]+)$/i', '_t$1', $ruta) ?? $ruta;
    }

    /** Solo se administran rutas generadas por este modulo (evita borrar archivos ajenos si la BD trae otra cosa). */
    public static function rutaValida(?string $ruta): bool
    {
        return is_string($ruta) && preg_match('#^' . preg_quote(self::CARPETA, '#') . '/\d+_[a-f0-9]{16}\.(webp|jpg)$#', $ruta) === 1;
    }

    /**
     * Procesa un archivo subido y devuelve la ruta relativa de la imagen principal.
     * @throws InvalidArgumentException si el archivo no es una imagen aceptable; RuntimeException si falla el guardado.
     */
    public static function guardar(string $tmpPath, int $medicamentoId, string $raiz): string
    {
        if (!function_exists('imagecreatefromstring')) {
            throw new RuntimeException('El servidor no tiene la extension GD para procesar imagenes.');
        }
        $tamano = @filesize($tmpPath);
        if ($tamano === false || $tamano <= 0) {
            throw new InvalidArgumentException('Archivo vacio o ilegible.');
        }
        if ($tamano > self::MAX_BYTES) {
            throw new InvalidArgumentException('La imagen es demasiado grande (maximo 8 MB).');
        }
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmpPath);
        if (!isset(self::TIPOS[$mime])) {
            throw new InvalidArgumentException('Formato no permitido. Use JPG, PNG o WebP.');
        }
        $info = @getimagesize($tmpPath);
        if ($info === false || $info[2] !== self::TIPOS[$mime] || $info[0] < 1 || $info[1] < 1) {
            throw new InvalidArgumentException('El archivo no es una imagen valida.');
        }
        if ($info[0] * $info[1] > self::MAX_PIXELES) {
            throw new InvalidArgumentException('La imagen tiene demasiados pixeles. Reduzcala antes de subirla.');
        }

        $datos = @file_get_contents($tmpPath);
        $origen = $datos === false ? false : @imagecreatefromstring($datos);
        unset($datos);
        if (!$origen) {
            throw new InvalidArgumentException('No se pudo leer la imagen.');
        }
        if ($mime === 'image/jpeg') {
            $origen = self::corregirOrientacion($origen, $tmpPath);
        }

        $usaWebp = function_exists('imagewebp');
        $ext = $usaWebp ? 'webp' : 'jpg';
        $nombre = $medicamentoId . '_' . bin2hex(random_bytes(8));
        $carpeta = rtrim($raiz, '/\\') . '/' . self::CARPETA;
        self::prepararCarpeta($carpeta);

        $principal = self::reducir($origen, self::LADO_PRINCIPAL, false);
        $miniatura = self::reducir($origen, self::LADO_MINIATURA, true);
        imagedestroy($origen);

        $archivoPrincipal = $carpeta . '/' . $nombre . '.' . $ext;
        $archivoMiniatura = $carpeta . '/' . $nombre . '_t.' . $ext;
        try {
            $ok = self::escribir($principal, $archivoPrincipal, $usaWebp, 82)
                && self::escribir($miniatura, $archivoMiniatura, $usaWebp, 80);
        } finally {
            imagedestroy($principal);
            imagedestroy($miniatura);
        }
        if (!$ok) {
            @unlink($archivoPrincipal);
            @unlink($archivoMiniatura);
            throw new RuntimeException('No se pudo guardar la imagen.');
        }
        return self::CARPETA . '/' . $nombre . '.' . $ext;
    }

    public static function eliminarArchivos(?string $ruta, string $raiz): void
    {
        if (!self::rutaValida($ruta)) {
            return;
        }
        $base = rtrim($raiz, '/\\') . '/';
        @unlink($base . $ruta);
        @unlink($base . self::rutaMiniatura($ruta));
    }

    private static function prepararCarpeta(string $carpeta): void
    {
        if (!is_dir($carpeta) && !@mkdir($carpeta, 0755, true) && !is_dir($carpeta)) {
            throw new RuntimeException('No se pudo crear la carpeta de imagenes.');
        }
        $htaccess = $carpeta . '/.htaccess';
        if (!file_exists($htaccess)) {
            @file_put_contents($htaccess, "Options -Indexes\n<FilesMatch \"\\.(php|phtml|phar|pl|py|cgi)\$\">\n    Require all denied\n</FilesMatch>\n");
        }
    }

    private static function corregirOrientacion($img, string $archivo)
    {
        if (!function_exists('exif_read_data')) {
            return $img;
        }
        $exif = @exif_read_data($archivo);
        $orientacion = (int)($exif['Orientation'] ?? 1);
        $angulos = [3 => 180, 6 => -90, 8 => 90];
        if (isset($angulos[$orientacion])) {
            $rotada = imagerotate($img, $angulos[$orientacion], 0);
            if ($rotada) {
                imagedestroy($img);
                return $rotada;
            }
        }
        return $img;
    }

    /** Reduce manteniendo proporcion (sin ampliar). Fondo blanco para PNG/WebP transparentes; la miniatura es cuadrada. */
    private static function reducir($origen, int $lado, bool $cuadrada)
    {
        $w = imagesx($origen);
        $h = imagesy($origen);
        if ($cuadrada) {
            $lienzo = imagecreatetruecolor($lado, $lado);
            imagefill($lienzo, 0, 0, imagecolorallocate($lienzo, 255, 255, 255));
            $escala = min($lado / $w, $lado / $h);
            $nw = max(1, (int)round($w * $escala));
            $nh = max(1, (int)round($h * $escala));
            imagecopyresampled($lienzo, $origen, (int)(($lado - $nw) / 2), (int)(($lado - $nh) / 2), 0, 0, $nw, $nh, $w, $h);
            return $lienzo;
        }
        $escala = min(1, $lado / max($w, $h));
        $nw = max(1, (int)round($w * $escala));
        $nh = max(1, (int)round($h * $escala));
        $lienzo = imagecreatetruecolor($nw, $nh);
        imagefill($lienzo, 0, 0, imagecolorallocate($lienzo, 255, 255, 255));
        imagecopyresampled($lienzo, $origen, 0, 0, 0, 0, $nw, $nh, $w, $h);
        return $lienzo;
    }

    private static function escribir($img, string $archivo, bool $webp, int $calidad): bool
    {
        return $webp ? @imagewebp($img, $archivo, $calidad) : @imagejpeg($img, $archivo, $calidad);
    }
}
