<?php
// Registro de accesos a los datos clínicos de hospitalización: quién abrió qué y cuándo (NTS 139-MINSA/2018: acceso solo de personal autorizado,
// trazabilidad de los datos). Se registra una vez cada 10 minutos por usuario, paciente hospitalizado y tipo de dato, para no llenar la tabla.
// El registro es un apoyo de auditoría: si falla, no se impide la atención (se deja constancia en el log del servidor).

final class HospitalizacionAccesos {
    public static function asegurarEsquema(\mysqli $conn): bool {
        return (bool)@$conn->query("CREATE TABLE IF NOT EXISTS hospitalizacion_accesos (
            id BIGINT NOT NULL AUTO_INCREMENT,
            hospitalizacion_id INT NOT NULL,
            usuario_id INT NULL,
            rol VARCHAR(20) NOT NULL,
            nombre VARCHAR(120) NULL,
            accion VARCHAR(30) NOT NULL,
            fecha_hora DATETIME NOT NULL,
            ip VARCHAR(45) NULL,
            PRIMARY KEY (id),
            KEY idx_hosp_acc (hospitalizacion_id, fecha_hora),
            KEY idx_hosp_acc_dedupe (hospitalizacion_id, usuario_id, rol, accion, fecha_hora)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    /** @param array{id?:int,nombre?:string,rol?:string} $actor */
    public static function registrar(\mysqli $conn, int $hospId, string $accion, array $actor, ?string $ip = null): void {
        if ($hospId <= 0) { return; }
        try {
            $uid = (int)($actor['id'] ?? 0);
            $rol = mb_substr((string)($actor['rol'] ?? ''), 0, 20);
            $accion = mb_substr($accion, 0, 30);
            $desde = date('Y-m-d H:i:s', time() - 600);
            $st = $conn->prepare('SELECT 1 FROM hospitalizacion_accesos WHERE hospitalizacion_id = ? AND usuario_id = ? AND rol = ? AND accion = ? AND fecha_hora >= ? LIMIT 1');
            $st->bind_param('iisss', $hospId, $uid, $rol, $accion, $desde);
            $st->execute();
            if ($st->get_result()->num_rows > 0) { return; }
            $nom = mb_substr((string)($actor['nombre'] ?? ''), 0, 120);
            $ahora = date('Y-m-d H:i:s');
            $ip = $ip !== null ? mb_substr($ip, 0, 45) : null;
            $ins = $conn->prepare('INSERT INTO hospitalizacion_accesos (hospitalizacion_id, usuario_id, rol, nombre, accion, fecha_hora, ip) VALUES (?,?,?,?,?,?,?)');
            $ins->bind_param('iisssss', $hospId, $uid, $rol, $nom, $accion, $ahora, $ip);
            $ins->execute();
        } catch (\Throwable $e) {
            error_log('HospitalizacionAccesos: ' . $e->getMessage());
        }
    }

    public static function lista(\mysqli $conn, int $hospId, int $limite = 100): array {
        $limite = max(1, min(300, $limite));
        return $conn->query("SELECT id, usuario_id, rol, nombre, accion, fecha_hora, ip FROM hospitalizacion_accesos WHERE hospitalizacion_id = $hospId ORDER BY fecha_hora DESC, id DESC LIMIT $limite")->fetch_all(MYSQLI_ASSOC);
    }
}
