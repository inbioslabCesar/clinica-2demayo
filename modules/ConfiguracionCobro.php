<?php
/**
 * Ajustes del cobro por clinica (se editan en Configuracion):
 *  - ticket_modo: que pasa con el comprobante al cobrar.
 *      siempre   -> se imprime solo, sin preguntar (clinicas con etiquetera)
 *      preguntar -> ventana con "Imprimir" y "Listo" iguales
 *      principal -> la ventana de siempre, con "Imprimir" como boton principal (valor por defecto = comportamiento actual)
 *      nunca     -> no se ofrece imprimir (clinicas sin etiquetera); se reimprime desde Atenciones
 *  - metodo_defecto: metodo de pago marcado al abrir el cobro: efectivo | ultimo (el ultimo usado por ese usuario) | ninguno
 *  - metodos_visibles: metodos de pago que se muestran como botones.
 * Tabla propia de una sola fila (no toca la tabla de configuracion general). Autocreada.
 */
final class ConfiguracionCobro {
    public const TICKET_MODOS = ['siempre', 'preguntar', 'principal', 'nunca'];
    public const METODOS = ['efectivo', 'tarjeta', 'transferencia', 'yape', 'plin'];
    public const DEFECTOS = ['efectivo', 'ultimo', 'ninguno'];

    public static function porDefecto(): array {
        return ['ticket_modo' => 'principal', 'metodo_defecto' => 'efectivo', 'metodos_visibles' => self::METODOS];
    }

    public static function asegurarEsquema(mysqli $conn): bool {
        static $ok = null;
        if ($ok !== null) {
            return $ok;
        }
        $ok = (bool)@$conn->query("CREATE TABLE IF NOT EXISTS configuracion_cobro (
            id TINYINT NOT NULL PRIMARY KEY,
            ticket_modo VARCHAR(12) NOT NULL DEFAULT 'principal',
            metodo_defecto VARCHAR(10) NOT NULL DEFAULT 'efectivo',
            metodos_visibles VARCHAR(120) NOT NULL DEFAULT 'efectivo,tarjeta,transferencia,yape,plin',
            updated_by INT NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        return $ok;
    }

    /** Normaliza lo recibido: valores desconocidos vuelven al defecto y siempre queda al menos un metodo visible. */
    public static function normalizar(array $c): array {
        $def = self::porDefecto();
        $modo = strtolower(trim((string)($c['ticket_modo'] ?? '')));
        $defecto = strtolower(trim((string)($c['metodo_defecto'] ?? '')));
        $visibles = $c['metodos_visibles'] ?? $def['metodos_visibles'];
        if (is_string($visibles)) {
            $visibles = explode(',', $visibles);
        }
        $visibles = array_values(array_unique(array_filter(array_map(fn($m) => strtolower(trim((string)$m)), (array)$visibles), fn($m) => in_array($m, self::METODOS, true))));
        // Orden fijo (el de METODOS) para que siempre se vean igual
        $visibles = array_values(array_filter(self::METODOS, fn($m) => in_array($m, $visibles, true)));
        if (!$visibles) {
            $visibles = self::METODOS;
        }
        if (!in_array($modo, self::TICKET_MODOS, true)) {
            $modo = $def['ticket_modo'];
        }
        if (!in_array($defecto, self::DEFECTOS, true)) {
            $defecto = $def['metodo_defecto'];
        }
        // Si el efectivo por defecto no esta entre los visibles, se pasa a "ninguno" (se elige con un clic)
        if ($defecto === 'efectivo' && !in_array('efectivo', $visibles, true)) {
            $defecto = 'ninguno';
        }
        return ['ticket_modo' => $modo, 'metodo_defecto' => $defecto, 'metodos_visibles' => $visibles];
    }

    public static function obtener(mysqli $conn): array {
        $cfg = self::porDefecto();
        if (!self::asegurarEsquema($conn)) {
            return $cfg;
        }
        $r = $conn->query('SELECT ticket_modo, metodo_defecto, metodos_visibles FROM configuracion_cobro WHERE id = 1');
        if ($r && ($row = $r->fetch_assoc())) {
            $cfg = self::normalizar($row);
        }
        return $cfg;
    }

    public static function guardar(mysqli $conn, array $nuevo, int $usuarioId): array {
        $c = self::normalizar($nuevo);
        if (!self::asegurarEsquema($conn)) {
            return $c;
        }
        $visibles = implode(',', $c['metodos_visibles']);
        $uid = $usuarioId > 0 ? $usuarioId : null;
        $st = $conn->prepare('INSERT INTO configuracion_cobro (id, ticket_modo, metodo_defecto, metodos_visibles, updated_by) VALUES (1, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE ticket_modo = VALUES(ticket_modo), metodo_defecto = VALUES(metodo_defecto), metodos_visibles = VALUES(metodos_visibles), updated_by = VALUES(updated_by)');
        if ($st) {
            $st->bind_param('sssi', $c['ticket_modo'], $c['metodo_defecto'], $visibles, $uid);
            $st->execute();
            $st->close();
        }
        return $c;
    }
}
