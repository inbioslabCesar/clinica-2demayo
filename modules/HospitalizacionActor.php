<?php
// Quién firma un registro clínico de hospitalización: nombre, cargo (rol) y colegiatura, congelados al momento de registrar
// (NTS 139-MINSA/2018: fecha, hora, nombre, firma y colegiatura de quien brinda la atención; trazabilidad de quién registró).
final class HospitalizacionActor {
    /** @return array{id:int,nombre:string,rol:string,colegiatura:string,especialidad:string} */
    public static function resolver(\mysqli $conn, array $usuario, string $rol, int $medicoSesionId): array {
        $a = ['id' => (int)($usuario['id'] ?? 0), 'nombre' => trim((string)($usuario['nombre'] ?? '')), 'rol' => $rol, 'colegiatura' => '', 'especialidad' => ''];
        try {
            if ($rol === 'medico' && $medicoSesionId > 0) {
                $st = $conn->prepare('SELECT nombre, apellido, especialidad, cmp FROM medicos WHERE id = ? LIMIT 1');
                $st->bind_param('i', $medicoSesionId);
                $st->execute();
                if ($m = $st->get_result()->fetch_assoc()) {
                    $a['id'] = $medicoSesionId;
                    $a['nombre'] = trim($m['nombre'] . ' ' . $m['apellido']);
                    $a['especialidad'] = (string)($m['especialidad'] ?? '');
                    $a['colegiatura'] = trim((string)($m['cmp'] ?? '')) !== '' ? 'CMP ' . trim((string)$m['cmp']) : '';
                }
            } elseif ($a['id'] > 0) {
                $st = $conn->prepare('SELECT nombre, colegiatura_tipo, colegiatura_numero FROM usuarios WHERE id = ? LIMIT 1');
                $st->bind_param('i', $a['id']);
                $st->execute();
                if ($u = $st->get_result()->fetch_assoc()) {
                    $a['nombre'] = trim((string)$u['nombre']) ?: $a['nombre'];
                    $num = trim((string)($u['colegiatura_numero'] ?? ''));
                    $a['colegiatura'] = $num !== '' ? trim((string)($u['colegiatura_tipo'] ?? '') . ' ' . $num) : '';
                }
            }
        } catch (\Throwable $e) {
            error_log('HospitalizacionActor: ' . $e->getMessage());
        }
        return $a;
    }
}
