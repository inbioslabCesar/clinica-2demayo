<?php
// Foto de perfil (médicos y, más adelante, pacientes): valida el archivo, lo vuelve a generar con GD (descarta cualquier
// contenido incrustado), recorta al centro en cuadrado y guarda una imagen principal y una miniatura en uploads/<carpeta>/.
// Mismo molde que MedicamentoImagen; la carpeta se indica en cada llamada para reutilizarlo.
class FotoPerfil
{
    public const CARPETA_MEDICOS = 'uploads/medicos';
    public const CARPETA_PACIENTES = 'uploads/pacientes'; // privada: solo se sirve por api_paciente_foto.php
    public const MAX_BYTES = 8 * 1024 * 1024;
    public const MAX_PIXELES = 25000000;
    public const LADO_PRINCIPAL = 480;
    public const LADO_MINIATURA = 120;

    private const TIPOS = ['image/jpeg' => IMAGETYPE_JPEG, 'image/png' => IMAGETYPE_PNG, 'image/webp' => IMAGETYPE_WEBP];

    /** Ruta de la miniatura a partir de la ruta de la imagen principal (ID_hash.webp -> ID_hash_t.webp). */
    public static function rutaMiniatura(string $ruta): string
    {
        return preg_replace('/(\.[a-z0-9]+)$/i', '_t$1', $ruta) ?? $ruta;
    }

    /** Solo se administran rutas generadas por este módulo (evita borrar archivos ajenos si la BD trae otra cosa). */
    public static function rutaValida(?string $ruta, string $carpeta = self::CARPETA_MEDICOS): bool
    {
        return is_string($ruta) && preg_match('#^' . preg_quote($carpeta, '#') . '/\d+_[a-f0-9]{16}\.(webp|jpg)$#', $ruta) === 1;
    }

    /**
     * Procesa un archivo subido y devuelve la ruta relativa de la imagen principal.
     * @throws InvalidArgumentException si el archivo no es una imagen aceptable; RuntimeException si falla el guardado.
     */
    public static function guardar(string $tmpPath, int $id, string $raiz, string $carpetaRel = self::CARPETA_MEDICOS, bool $privada = false): string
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
        $nombre = $id . '_' . bin2hex(random_bytes(8));
        $carpeta = rtrim($raiz, '/\\') . '/' . $carpetaRel;
        self::prepararCarpeta($carpeta, $privada);

        $principal = self::recorteCuadrado($origen, self::LADO_PRINCIPAL);
        $miniatura = self::recorteCuadrado($origen, self::LADO_MINIATURA);
        imagedestroy($origen);

        $archivoPrincipal = $carpeta . '/' . $nombre . '.' . $ext;
        $archivoMiniatura = $carpeta . '/' . $nombre . '_t.' . $ext;
        try {
            $ok = self::escribir($principal, $archivoPrincipal, $usaWebp, 84)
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
        return $carpetaRel . '/' . $nombre . '.' . $ext;
    }

    public static function eliminarArchivos(?string $ruta, string $raiz, string $carpetaRel = self::CARPETA_MEDICOS): void
    {
        if (!self::rutaValida($ruta, $carpetaRel)) {
            return;
        }
        $base = rtrim($raiz, '/\\') . '/';
        @unlink($base . $ruta);
        @unlink($base . self::rutaMiniatura($ruta));
    }

    /** Agrega la columna de la foto (VARCHAR 255 NULL) si falta. Devuelve false si no se pudo (p. ej. sin permiso de ALTER). */
    public static function asegurarColumnaMedicos(mysqli $conn): bool
    {
        $res = $conn->query("SHOW COLUMNS FROM medicos LIKE 'foto'");
        if ($res && $res->num_rows > 0) {
            return true;
        }
        try {
            $conn->query('ALTER TABLE medicos ADD COLUMN foto VARCHAR(255) NULL DEFAULT NULL');
        } catch (Throwable $e) {
            error_log('FotoPerfil: no se pudo crear medicos.foto: ' . $e->getMessage());
            return false;
        }
        $res = $conn->query("SHOW COLUMNS FROM medicos LIKE 'foto'");
        return (bool)($res && $res->num_rows > 0);
    }

    /** Agrega las columnas de la foto del paciente y de su consentimiento si faltan. Devuelve false si no se pudo. */
    public static function asegurarColumnasPacientes(mysqli $conn): bool
    {
        $faltan = [
            'foto' => 'VARCHAR(255) NULL DEFAULT NULL',
            'foto_consentimiento_en' => 'DATETIME NULL DEFAULT NULL',
            'foto_consentimiento_por' => 'INT NULL DEFAULT NULL',
        ];
        foreach ($faltan as $col => $def) {
            $res = $conn->query("SHOW COLUMNS FROM pacientes LIKE '" . $conn->real_escape_string($col) . "'");
            if ($res && $res->num_rows > 0) {
                continue;
            }
            try {
                $conn->query("ALTER TABLE pacientes ADD COLUMN $col $def");
            } catch (Throwable $e) {
                error_log('FotoPerfil: no se pudo crear pacientes.' . $col . ': ' . $e->getMessage());
                return false;
            }
        }
        return true;
    }

    private static function prepararCarpeta(string $carpeta, bool $privada = false): void
    {
        if (!is_dir($carpeta) && !@mkdir($carpeta, 0755, true) && !is_dir($carpeta)) {
            throw new RuntimeException('No se pudo crear la carpeta de imagenes.');
        }
        $htaccess = $carpeta . '/.htaccess';
        if (!file_exists($htaccess)) {
            // Carpeta privada (fotos de pacientes): nada se sirve directo; solo el sistema, con sesión, entrega los archivos.
            $reglas = $privada
                ? "Options -Indexes\nRequire all denied\n"
                : "Options -Indexes\n<FilesMatch \"\\.(php|phtml|phar|pl|py|cgi)\$\">\n    Require all denied\n</FilesMatch>\n";
            @file_put_contents($htaccess, $reglas);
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

    /** Recorta el cuadrado central y lo escala a lado x lado (sin ampliar más de la cuenta: si es chica, se escala igual para uniformar). */
    private static function recorteCuadrado($origen, int $lado)
    {
        $w = imagesx($origen);
        $h = imagesy($origen);
        $corte = min($w, $h);
        $x = (int)(($w - $corte) / 2);
        $y = (int)(($h - $corte) / 2);
        $lienzo = imagecreatetruecolor($lado, $lado);
        imagefill($lienzo, 0, 0, imagecolorallocate($lienzo, 255, 255, 255));
        imagecopyresampled($lienzo, $origen, 0, 0, $x, $y, $lado, $lado, $corte, $corte);
        return $lienzo;
    }

    private static function escribir($img, string $archivo, bool $webp, int $calidad): bool
    {
        return $webp ? @imagewebp($img, $archivo, $calidad) : @imagejpeg($img, $archivo, $calidad);
    }
}
