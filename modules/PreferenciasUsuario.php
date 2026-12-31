<?php

/**
 * Preferencias de pantalla por usuario guardadas en el servidor (para que sigan al usuario aunque cambie de equipo o navegador).
 * Solo se aceptan claves conocidas con valores permitidos. Tabla `usuario_preferencias` creada sola.
 */
class PreferenciasUsuario
{
    /** clave => valores permitidos */
    public const PERMITIDAS = [
        'mesa_modo' => ['asistente', 'lista'], // Mesa de atención: asistente paso a paso o lista rápida
    ];

    public static function valida(string $clave, string $valor): bool
    {
        return isset(self::PERMITIDAS[$clave]) && in_array($valor, self::PERMITIDAS[$clave], true);
    }

    public static function asegurarEsquema(mysqli $conn): void
    {
        $conn->query(
            "CREATE TABLE IF NOT EXISTS usuario_preferencias (
                usuario_id INT NOT NULL,
                clave VARCHAR(60) NOT NULL,
                valor VARCHAR(120) NOT NULL,
                actualizado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (usuario_id, clave)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
    }

    /** @return array<string,string> solo claves permitidas */
    public static function leer(mysqli $conn, int $usuarioId): array
    {
        if ($usuarioId <= 0) return [];
        self::asegurarEsquema($conn);
        $st = $conn->prepare('SELECT clave, valor FROM usuario_preferencias WHERE usuario_id = ?');
        $st->bind_param('i', $usuarioId);
        $st->execute();
        $res = $st->get_result();
        $out = [];
        while ($fila = $res->fetch_assoc()) {
            if (self::valida((string)$fila['clave'], (string)$fila['valor'])) {
                $out[(string)$fila['clave']] = (string)$fila['valor'];
            }
        }
        $st->close();
        return $out;
    }

    public static function guardar(mysqli $conn, int $usuarioId, string $clave, string $valor): bool
    {
        if ($usuarioId <= 0 || !self::valida($clave, $valor)) return false;
        self::asegurarEsquema($conn);
        $st = $conn->prepare('INSERT INTO usuario_preferencias (usuario_id, clave, valor) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE valor = VALUES(valor)');
        $st->bind_param('iss', $usuarioId, $clave, $valor);
        $ok = $st->execute();
        $st->close();
        return $ok;
    }
}
