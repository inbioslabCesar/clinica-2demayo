<?php
// Logos para los PDF generados con mPDF.
//
// mPDF dibuja los SVG sin aplicar <mask> ni <filter>. Muchos logos exportados desde editores (Canva y similares) son un SVG que solo
// contiene dos imágenes PNG: la imagen a color y otra en blanco y negro que se usa como máscara de transparencia. mPDF ignora la
// máscara y la imagen a color se dibuja con su fondo negro (el logo "sale con fondo negro" en el PDF).
// Aquí se aplica la máscara a mano y se entrega un PNG normal sobre fondo blanco. Los demás logos no se tocan.

class LogoParaPdf {
    /**
     * Si $src (data URI, ruta file:// o ruta de archivo) es un SVG con máscara, devuelve un data URI PNG listo para mPDF;
     * en cualquier otro caso devuelve $src sin cambios.
     * @param string $src      valor que se iba a poner en <img src="...">
     * @param string $baseDir  carpeta contra la que se resuelven las rutas relativas
     */
    public static function paraPdf(string $src, string $baseDir = ''): string {
        $svg = self::leerSvg($src, $baseDir);
        if ($svg === null) return $src;
        $png = self::svgConMascaraAPng($svg);
        return $png === null ? $src : 'data:image/png;base64,' . base64_encode($png);
    }

    /** Contenido del SVG al que apunta $src, o null si no es un SVG legible. */
    private static function leerSvg(string $src, string $baseDir): ?string {
        $src = trim($src);
        if ($src === '' || preg_match('/^https?:\/\//i', $src)) return null;

        if (preg_match('/^data:image\/svg\+xml(;base64)?,(.*)$/is', $src, $m)) {
            $datos = $m[1] !== '' ? base64_decode($m[2], true) : rawurldecode($m[2]);
            return is_string($datos) && $datos !== '' ? $datos : null;
        }
        if (stripos($src, 'data:') === 0) return null;

        $ruta = $src;
        if (stripos($ruta, 'file://') === 0) {
            $ruta = preg_replace('#^file:///?(?=[A-Za-z]:)#i', '', $ruta);   // file:///C:/x -> C:/x
            $ruta = preg_replace('#^file://#i', '', $ruta);                   // file:///var/x -> /var/x
        } elseif ($baseDir !== '' && !preg_match('#^([A-Za-z]:[\\\\/]|/)#', $ruta)) {
            $ruta = rtrim($baseDir, '/\\') . '/' . ltrim($ruta, '/\\');
        }
        $ruta = rawurldecode(preg_replace('/[?#].*$/', '', $ruta));
        if (strtolower(pathinfo($ruta, PATHINFO_EXTENSION)) !== 'svg' || !is_file($ruta) || !is_readable($ruta)) return null;
        if (filesize($ruta) > 5 * 1024 * 1024) return null;
        $datos = @file_get_contents($ruta);
        return is_string($datos) && $datos !== '' ? $datos : null;
    }

    /**
     * Aplica la máscara de luminancia del SVG (imagen dentro de <mask>) a la imagen a color y la deja sobre fondo blanco.
     * @return string|null bytes PNG, o null si el SVG no tiene esa estructura (entonces no se toca)
     */
    public static function svgConMascaraAPng(string $svg, int $anchoMax = 400): ?string {
        if (!function_exists('imagecreatefromstring') || stripos($svg, '<mask') === false) return null;
        if (!preg_match('/<mask\b[^>]*>(.*?)<\/mask>/is', $svg, $mm)) return null;
        $dentro = self::imagenesEmbebidas($mm[1]);
        $fuera = self::imagenesEmbebidas(str_replace($mm[0], '', $svg));
        if (count($dentro) !== 1 || count($fuera) !== 1) return null;

        $mascara = @imagecreatefromstring($dentro[0]);
        $color = @imagecreatefromstring($fuera[0]);
        if (!$mascara || !$color) return null;
        $w = imagesx($color); $h = imagesy($color);
        if ($w <= 0 || $h <= 0 || imagesx($mascara) !== $w || imagesy($mascara) !== $h) return null;

        // Se reduce antes de recorrer píxeles: un logo no necesita más que eso en un PDF.
        if ($w > $anchoMax) {
            $nuevoAlto = max(1, (int)round($h * $anchoMax / $w));
            $mascara = imagescale($mascara, $anchoMax, $nuevoAlto, IMG_BILINEAR_FIXED);
            $color = imagescale($color, $anchoMax, $nuevoAlto, IMG_BILINEAR_FIXED);
            if (!$mascara || !$color) return null;
            $w = $anchoMax; $h = $nuevoAlto;
        }

        $salida = imagecreatetruecolor($w, $h);
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $m = imagecolorat($mascara, $x, $y);
                // Opacidad = luminancia de la máscara (así lo define el filtro del SVG).
                $a = (0.2126 * (($m >> 16) & 0xFF) + 0.7152 * (($m >> 8) & 0xFF) + 0.0722 * ($m & 0xFF)) / 255;
                $c = imagecolorat($color, $x, $y);
                $a *= 1 - (($c >> 24) & 0x7F) / 127;   // transparencia propia de la imagen a color
                $r = (int)round(255 + ((($c >> 16) & 0xFF) - 255) * $a);
                $g = (int)round(255 + ((($c >> 8) & 0xFF) - 255) * $a);
                $b = (int)round(255 + (($c & 0xFF) - 255) * $a);
                imagesetpixel($salida, $x, $y, ($r << 16) | ($g << 8) | $b);
            }
        }
        ob_start();
        imagepng($salida);
        $png = ob_get_clean();
        return is_string($png) && $png !== '' ? $png : null;
    }

    /** @return array<int,string> bytes de las imágenes PNG/JPEG embebidas en base64 dentro del fragmento */
    private static function imagenesEmbebidas(string $fragmento): array {
        $out = [];
        if (preg_match_all('/href\s*=\s*"data:image\/(?:png|jpe?g);base64,([A-Za-z0-9+\/=\s]+)"/i', $fragmento, $m)) {
            foreach ($m[1] as $b64) {
                $bin = base64_decode(preg_replace('/\s+/', '', $b64), true);
                if (is_string($bin) && $bin !== '') $out[] = $bin;
            }
        }
        return $out;
    }
}
