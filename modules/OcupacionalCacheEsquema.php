<?php
// Existencia de tablas/columnas con caché entre peticiones.
// Antes cada request ejecutaba decenas de SHOW TABLES / SHOW COLUMNS / information_schema (lento en hosting compartido).
// Los "existe" se recuerdan por TTL largo (una tabla o columna aplicada no desaparece); los "no existe" por TTL corto,
// para que una migración recién aplicada se detecte en pocos minutos. Si el caché en disco falla, se consulta la BD normalmente.
class OcupacionalCacheEsquema {
    private const TTL_EXISTE = 21600; // 6 h
    private const TTL_NO_EXISTE = 300; // 5 min

    private static array $memo = [];
    private static array $dbPorConexion = [];
    private static array $archivos = [];
    private static array $sucios = [];
    private static bool $shutdownRegistrado = false;

    public static function tablaExiste($conn, string $tabla): bool {
        $tabla = trim($tabla);
        if (!self::identificadorSeguro($tabla)) {
            return false;
        }
        return self::resolver($conn, 't:' . $tabla, function () use ($conn, $tabla) {
            $like = $conn->real_escape_string(addcslashes($tabla, '_%'));
            try {
                $res = $conn->query("SHOW TABLES LIKE '{$like}'");
                if ($res instanceof mysqli_result) {
                    $existe = $res->num_rows > 0;
                    $res->free();
                    return $existe;
                }
            } catch (Throwable $e) {
                // SHOW bloqueado: se usa information_schema.
            }
            return self::consultaInformationSchema(
                $conn,
                'SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1',
                's',
                [$tabla]
            );
        });
    }

    public static function columnaExiste($conn, string $tabla, string $columna): bool {
        $tabla = trim($tabla);
        $columna = trim($columna);
        if (!self::identificadorSeguro($tabla) || !self::identificadorSeguro($columna)) {
            return false;
        }
        return self::resolver($conn, 'c:' . $tabla . '.' . $columna, function () use ($conn, $tabla, $columna) {
            $like = $conn->real_escape_string(addcslashes($columna, '_%'));
            try {
                $res = $conn->query("SHOW COLUMNS FROM `{$tabla}` LIKE '{$like}'");
                if ($res instanceof mysqli_result) {
                    $existe = $res->num_rows > 0;
                    $res->free();
                    return $existe;
                }
            } catch (Throwable $e) {
                // Tabla inexistente o SHOW bloqueado: se usa information_schema.
            }
            return self::consultaInformationSchema(
                $conn,
                'SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ? LIMIT 1',
                'ss',
                [$tabla, $columna]
            );
        });
    }

    private static function identificadorSeguro(string $valor): bool {
        return $valor !== '' && preg_match('/^[A-Za-z0-9_]+$/', $valor) === 1;
    }

    private static function consultaInformationSchema($conn, string $sql, string $tipos, array $params): bool {
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param($tipos, ...$params);
        $stmt->execute();
        $existe = (bool) $stmt->get_result()->fetch_row();
        $stmt->close();
        return $existe;
    }

    private static function resolver($conn, string $clave, callable $consulta): bool {
        $id = spl_object_id($conn);
        $memoKey = $id . '|' . $clave;
        if (isset(self::$memo[$memoKey])) {
            return self::$memo[$memoKey];
        }

        $archivo = self::archivoPara($conn, $id);
        $ahora = time();
        if ($archivo !== null) {
            $entrada = self::$archivos[$archivo]['datos'][$clave] ?? null;
            if (is_array($entrada) && isset($entrada[0], $entrada[1])) {
                $ttl = $entrada[0] ? self::TTL_EXISTE : self::TTL_NO_EXISTE;
                if (($ahora - (int) $entrada[1]) < $ttl) {
                    return self::$memo[$memoKey] = (bool) $entrada[0];
                }
            }
        }

        $existe = (bool) $consulta();
        if ($archivo !== null) {
            self::$archivos[$archivo]['datos'][$clave] = [$existe ? 1 : 0, $ahora];
            self::$sucios[$archivo] = true;
            self::registrarShutdown();
        }
        return self::$memo[$memoKey] = $existe;
    }

    private static function archivoPara($conn, int $id): ?string {
        if (!array_key_exists($id, self::$dbPorConexion)) {
            $nombre = null;
            $res = @$conn->query('SELECT DATABASE() AS db');
            if ($res instanceof mysqli_result) {
                $row = $res->fetch_assoc();
                $res->free();
                $nombre = isset($row['db']) ? (string) $row['db'] : null;
            }
            $archivo = null;
            if ($nombre !== null && $nombre !== '') {
                $dir = rtrim((string) sys_get_temp_dir(), '/\\');
                if ($dir !== '' && is_dir($dir) && is_writable($dir)) {
                    $archivo = $dir . DIRECTORY_SEPARATOR . 'ocup_esquema_' . md5((string) ($conn->host_info ?? '') . '|' . $nombre) . '.json';
                }
            }
            self::$dbPorConexion[$id] = $archivo;
            if ($archivo !== null && !isset(self::$archivos[$archivo])) {
                $datos = [];
                $raw = @file_get_contents($archivo);
                if (is_string($raw) && $raw !== '') {
                    $decoded = json_decode($raw, true);
                    if (is_array($decoded)) {
                        $datos = $decoded;
                    }
                }
                self::$archivos[$archivo] = ['datos' => $datos];
            }
        }
        return self::$dbPorConexion[$id];
    }

    private static function registrarShutdown(): void {
        if (self::$shutdownRegistrado) {
            return;
        }
        self::$shutdownRegistrado = true;
        register_shutdown_function(function () {
            foreach (self::$sucios as $archivo => $_) {
                $json = json_encode(self::$archivos[$archivo]['datos']);
                if ($json === false) {
                    continue;
                }
                $tmp = $archivo . '.' . getmypid() . '.tmp';
                if (@file_put_contents($tmp, $json) !== false) {
                    if (!@rename($tmp, $archivo)) {
                        @unlink($tmp);
                    }
                }
            }
        });
    }
}
