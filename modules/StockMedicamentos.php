<?php

/**
 * Stock de medicamentos por lote (FEFO: primero en vencer, primero en salir).
 *
 * - medicamentos.stock es la suma de los lotes VENDIBLES (activos, con stock y no vencidos); lo mantiene esta clase.
 * - medicamentos.fecha_vencimiento es la del lote vendible que vence antes (si no queda ninguno, la del lote vencido mas antiguo).
 * - Todas las cantidades son UNIDADES. Los movimientos guardan de que lote salieron/entraron en movimientos_medicamento_lotes
 *   (cantidad negativa = salida, positiva = entrada o devolucion).
 * - Si la clinica aun no tiene las tablas de lotes, o el medicamento no tiene lotes, se usa el stock simple de siempre:
 *   los llamadores no necesitan distinguir.
 * - Acepta mysqli o PDO: debe usarse con la misma conexion y transaccion del llamador.
 */
final class StockMedicamentos
{
    public const ESTADOS_LOTE = ['activo', 'cuarentena', 'baja'];
    public const SIN_LOTE = 'SIN LOTE';

    private const VENDIBLE = "l.estado = 'activo' AND l.cantidad_actual > 0 AND (l.fecha_vencimiento IS NULL OR l.fecha_vencimiento >= CURDATE())";
    private const ORDEN_FEFO = 'l.fecha_vencimiento IS NULL, l.fecha_vencimiento, l.id';

    /** @var array<int, bool> */
    private static array $habilitado = [];

    /* ───────── Acceso a la BD (mysqli o PDO) ───────── */

    private static function tipos(array $p): string
    {
        $t = '';
        foreach ($p as $v) {
            $t .= is_int($v) ? 'i' : (is_float($v) ? 'd' : 's');
        }
        return $t;
    }

    /** @return array<int, array<string, mixed>> */
    private static function q($conn, string $sql, array $p = []): array
    {
        $p = array_values($p);
        if ($conn instanceof PDO) {
            $st = $conn->prepare($sql);
            $st->execute($p);
            return $st->fetchAll(PDO::FETCH_ASSOC);
        }
        $st = $conn->prepare($sql);
        if (!$st) {
            throw new Exception('Error de base de datos: ' . $conn->error);
        }
        if ($p) {
            $st->bind_param(self::tipos($p), ...$p);
        }
        $st->execute();
        $res = $st->get_result();
        $rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
        $st->close();
        return $rows;
    }

    /** @return array{afectadas:int, id:int} */
    private static function x($conn, string $sql, array $p = []): array
    {
        $p = array_values($p);
        if ($conn instanceof PDO) {
            $st = $conn->prepare($sql);
            $st->execute($p);
            return ['afectadas' => $st->rowCount(), 'id' => (int)$conn->lastInsertId()];
        }
        $st = $conn->prepare($sql);
        if (!$st) {
            throw new Exception('Error de base de datos: ' . $conn->error);
        }
        if ($p) {
            $st->bind_param(self::tipos($p), ...$p);
        }
        $st->execute();
        $r = ['afectadas' => (int)$st->affected_rows, 'id' => (int)$st->insert_id];
        $st->close();
        return $r;
    }

    /* ───────── Estado de la funcionalidad ───────── */

    public static function habilitado($conn): bool
    {
        $k = spl_object_id($conn);
        if (!isset(self::$habilitado[$k])) {
            $r = self::q($conn, "SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('medicamentos_lotes', 'movimientos_medicamento_lotes')");
            self::$habilitado[$k] = (int)($r[0]['n'] ?? 0) === 2;
        }
        return self::$habilitado[$k];
    }

    public static function olvidarCache(): void
    {
        self::$habilitado = [];
    }

    public static function tieneLotes($conn, int $medId): bool
    {
        if (!self::habilitado($conn)) {
            return false;
        }
        $r = self::q($conn, 'SELECT 1 AS ok FROM medicamentos_lotes WHERE medicamento_id = ? LIMIT 1', [$medId]);
        return !empty($r);
    }

    /* ───────── Consultas ───────── */

    public static function stockVendible($conn, int $medId): int
    {
        if (!self::tieneLotes($conn, $medId)) {
            $r = self::q($conn, 'SELECT stock FROM medicamentos WHERE id = ?', [$medId]);
            return max(0, (int)($r[0]['stock'] ?? 0));
        }
        $r = self::q($conn, 'SELECT COALESCE(SUM(l.cantidad_actual), 0) AS n FROM medicamentos_lotes l WHERE l.medicamento_id = ? AND ' . self::VENDIBLE, [$medId]);
        return (int)($r[0]['n'] ?? 0);
    }

    /** Lotes del medicamento con su situacion calculada (vendible, dias para vencer). */
    public static function lotesDe($conn, int $medId): array
    {
        if (!self::habilitado($conn)) {
            return [];
        }
        $rows = self::q(
            $conn,
            "SELECT l.*, DATEDIFF(l.fecha_vencimiento, CURDATE()) AS dias_para_vencer,
                    (" . self::VENDIBLE . ") AS vendible
             FROM medicamentos_lotes l WHERE l.medicamento_id = ?
             ORDER BY (l.estado = 'baja'), " . self::ORDEN_FEFO,
            [$medId]
        );
        foreach ($rows as &$r) {
            $r['id'] = (int)$r['id'];
            $r['medicamento_id'] = (int)$r['medicamento_id'];
            $r['cantidad_inicial'] = (int)$r['cantidad_inicial'];
            $r['cantidad_actual'] = (int)$r['cantidad_actual'];
            $r['vendible'] = (bool)$r['vendible'];
            $r['dias_para_vencer'] = $r['dias_para_vencer'] === null ? null : (int)$r['dias_para_vencer'];
            $r['vencido'] = $r['dias_para_vencer'] !== null && $r['dias_para_vencer'] < 0;
        }
        unset($r);
        return $rows;
    }

    /* ───────── Sincronizacion de la columna medicamentos.stock ───────── */

    public static function sincronizar($conn, int $medId): void
    {
        if (!self::tieneLotes($conn, $medId)) {
            return;
        }
        $v = self::q($conn, 'SELECT COALESCE(SUM(l.cantidad_actual), 0) AS stock, MIN(l.fecha_vencimiento) AS prox FROM medicamentos_lotes l WHERE l.medicamento_id = ? AND ' . self::VENDIBLE, [$medId]);
        $stock = (int)($v[0]['stock'] ?? 0);
        $prox = $v[0]['prox'] ?? null;
        $conservar = false;
        if ($stock <= 0) {
            // Sin lotes vendibles: se muestra el vencimiento mas antiguo de lo que haya en lotes activos con stock (los vencidos).
            $o = self::q($conn, "SELECT MIN(l.fecha_vencimiento) AS prox FROM medicamentos_lotes l WHERE l.medicamento_id = ? AND l.estado = 'activo' AND l.cantidad_actual > 0", [$medId]);
            $prox = $o[0]['prox'] ?? null;
            $conservar = $prox === null;
        }
        // Con stock vendible la fecha es la del lote que vence antes (NULL si ninguno tiene fecha).
        self::x($conn, 'UPDATE medicamentos SET stock = ?, fecha_vencimiento = ' . ($conservar ? 'fecha_vencimiento' : '?') . ' WHERE id = ?', $conservar ? [$stock, $medId] : [$stock, $prox, $medId]);
    }

    /** Recalcula el stock de los medicamentos con lotes cuyo total vendible cambio con el paso del tiempo (lotes que vencieron). */
    public static function sincronizarVencidos($conn): int
    {
        if (!self::habilitado($conn)) {
            return 0;
        }
        $ids = self::q(
            $conn,
            "SELECT m.id FROM medicamentos m
             WHERE EXISTS (SELECT 1 FROM medicamentos_lotes x WHERE x.medicamento_id = m.id)
               AND m.stock <> (SELECT COALESCE(SUM(l.cantidad_actual), 0) FROM medicamentos_lotes l WHERE l.medicamento_id = m.id AND " . self::VENDIBLE . ')'
        );
        foreach ($ids as $r) {
            self::sincronizar($conn, (int)$r['id']);
        }
        return count($ids);
    }

    /* ───────── Movimientos de stock ───────── */

    /** Registra de que lotes salio (cantidad < 0) o entro (cantidad > 0) un movimiento. @param array<int, array{lote_id:int, cantidad:int}> $asig */
    public static function vincular($conn, int $movimientoId, array $asig): void
    {
        if ($movimientoId <= 0 || !self::habilitado($conn)) {
            return;
        }
        foreach ($asig as $a) {
            if ((int)$a['cantidad'] === 0) {
                continue;
            }
            self::x($conn, 'INSERT INTO movimientos_medicamento_lotes (movimiento_id, lote_id, cantidad) VALUES (?, ?, ?)', [$movimientoId, (int)$a['lote_id'], (int)$a['cantidad']]);
        }
    }

    /**
     * Descuenta unidades por FEFO. Lanza Exception si no alcanza el stock vendible.
     *
     * @return array<int, array{lote_id:int, cantidad:int}> cantidades NEGATIVAS (vacio si el medicamento no usa lotes)
     */
    public static function salida($conn, int $medId, int $unidades): array
    {
        if ($unidades <= 0) {
            return [];
        }
        if (!self::tieneLotes($conn, $medId)) {
            $r = self::x($conn, 'UPDATE medicamentos SET stock = stock - ? WHERE id = ? AND stock >= ?', [$unidades, $medId, $unidades]);
            if ($r['afectadas'] <= 0) {
                $m = self::q($conn, 'SELECT nombre, stock FROM medicamentos WHERE id = ?', [$medId]);
                throw new Exception('Stock insuficiente para ' . ($m[0]['nombre'] ?? ('ID ' . $medId)) . '. Disponible: ' . (int)($m[0]['stock'] ?? 0) . ', solicitado: ' . $unidades);
            }
            return [];
        }

        $lotes = self::q(
            $conn,
            'SELECT l.id, l.cantidad_actual FROM medicamentos_lotes l WHERE l.medicamento_id = ? AND ' . self::VENDIBLE . ' ORDER BY ' . self::ORDEN_FEFO . ' FOR UPDATE',
            [$medId]
        );
        $disponible = 0;
        foreach ($lotes as $l) {
            $disponible += (int)$l['cantidad_actual'];
        }
        if ($disponible < $unidades) {
            $m = self::q($conn, 'SELECT nombre FROM medicamentos WHERE id = ?', [$medId]);
            $v = self::q($conn, "SELECT COALESCE(SUM(l.cantidad_actual), 0) AS n FROM medicamentos_lotes l WHERE l.medicamento_id = ? AND l.estado = 'activo' AND l.fecha_vencimiento < CURDATE()", [$medId]);
            $vencidas = (int)($v[0]['n'] ?? 0);
            throw new Exception(
                'Stock insuficiente para ' . ($m[0]['nombre'] ?? ('ID ' . $medId)) . '. Disponible: ' . $disponible . ', solicitado: ' . $unidades
                . ($vencidas > 0 ? '. Hay ' . $vencidas . ' unidad(es) vencida(s) que no se pueden vender' : '')
            );
        }

        $asig = [];
        $faltan = $unidades;
        foreach ($lotes as $l) {
            if ($faltan <= 0) {
                break;
            }
            $toma = min($faltan, (int)$l['cantidad_actual']);
            $r = self::x($conn, 'UPDATE medicamentos_lotes SET cantidad_actual = cantidad_actual - ?, updated_at = NOW() WHERE id = ? AND cantidad_actual >= ?', [$toma, (int)$l['id'], $toma]);
            if ($r['afectadas'] <= 0) {
                throw new Exception('No se pudo descontar el lote ' . (int)$l['id'] . ' (stock cambiado por otra operacion)');
            }
            $asig[] = ['lote_id' => (int)$l['id'], 'cantidad' => -$toma];
            $faltan -= $toma;
        }
        self::sincronizar($conn, $medId);
        return $asig;
    }

    /** Un medicamento con stock "simple" y sin lotes (aun no migrado) pasa a tener un lote SIN LOTE con ese stock, para no perderlo al sumar lotes. */
    public static function adoptarStockSimple($conn, int $medId): void
    {
        if (!self::habilitado($conn) || self::tieneLotes($conn, $medId)) {
            return;
        }
        self::x(
            $conn,
            "INSERT INTO medicamentos_lotes (medicamento_id, lote_codigo, fecha_vencimiento, cantidad_inicial, cantidad_actual, estado, observaciones, created_at)
             SELECT m.id, ?, CASE WHEN m.fecha_vencimiento IS NULL OR m.fecha_vencimiento < '1000-01-01' THEN NULL ELSE m.fecha_vencimiento END, m.stock, m.stock, 'activo', 'Stock inicial migrado; regularizar el codigo de lote', NOW()
             FROM medicamentos m WHERE m.id = ? AND m.stock > 0",
            [self::SIN_LOTE, $medId]
        );
    }

    /**
     * Ingresa unidades a un lote (lo crea si no existe; si existe el mismo codigo y vencimiento, suma).
     *
     * @param array{lote_codigo?:string, fecha_vencimiento?:?string, usuario_id?:int, observaciones?:string} $o
     * @return array<int, array{lote_id:int, cantidad:int}> cantidades POSITIVAS (vacio si no se usan lotes)
     */
    public static function entrada($conn, int $medId, int $unidades, array $o = []): array
    {
        if ($unidades <= 0) {
            return [];
        }
        $fecha = isset($o['fecha_vencimiento']) && trim((string)$o['fecha_vencimiento']) !== '' ? substr(trim((string)$o['fecha_vencimiento']), 0, 10) : null;
        if (!self::habilitado($conn)) {
            self::x($conn, 'UPDATE medicamentos SET stock = stock + ?, fecha_vencimiento = COALESCE(?, fecha_vencimiento) WHERE id = ?', [$unidades, $fecha, $medId]);
            return [];
        }
        $codigo = trim((string)($o['lote_codigo'] ?? ''));
        if ($codigo === '') {
            $codigo = self::SIN_LOTE;
        }
        $codigo = mb_substr($codigo, 0, 80, 'UTF-8');
        self::adoptarStockSimple($conn, $medId);

        $ex = self::q(
            $conn,
            "SELECT id FROM medicamentos_lotes WHERE medicamento_id = ? AND lote_codigo = ? AND fecha_vencimiento <=> ? AND estado <> 'baja' ORDER BY id DESC LIMIT 1 FOR UPDATE",
            [$medId, $codigo, $fecha]
        );
        if ($ex) {
            $loteId = (int)$ex[0]['id'];
            self::x($conn, 'UPDATE medicamentos_lotes SET cantidad_inicial = cantidad_inicial + ?, cantidad_actual = cantidad_actual + ?, updated_at = NOW() WHERE id = ?', [$unidades, $unidades, $loteId]);
        } else {
            $r = self::x(
                $conn,
                "INSERT INTO medicamentos_lotes (medicamento_id, lote_codigo, fecha_vencimiento, cantidad_inicial, cantidad_actual, estado, observaciones, creado_por, created_at) VALUES (?, ?, ?, ?, ?, 'activo', ?, ?, NOW())",
                [$medId, $codigo, $fecha, $unidades, $unidades, isset($o['observaciones']) ? mb_substr((string)$o['observaciones'], 0, 255, 'UTF-8') : null, isset($o['usuario_id']) ? (int)$o['usuario_id'] : null]
            );
            $loteId = $r['id'];
        }
        self::sincronizar($conn, $medId);
        return [['lote_id' => $loteId, 'cantidad' => $unidades]];
    }

    /**
     * Devuelve unidades al stock. Con $obsLike busca los movimientos de salida originales (por su observacion) y repone
     * en los mismos lotes; lo que no se pueda ubicar va al lote vendible que vence antes (o a "SIN LOTE").
     *
     * @return array<int, array{lote_id:int, cantidad:int}> cantidades POSITIVAS (vacio si el medicamento no usa lotes)
     */
    public static function devolucion($conn, int $medId, int $unidades, ?string $obsLike = null): array
    {
        if ($unidades <= 0) {
            return [];
        }
        if (!self::tieneLotes($conn, $medId)) {
            self::x($conn, 'UPDATE medicamentos SET stock = stock + ? WHERE id = ?', [$unidades, $medId]);
            return [];
        }

        $asig = [];
        $restante = $unidades;

        if ($obsLike !== null && $obsLike !== '') {
            $origen = self::q(
                $conn,
                "SELECT ml.lote_id, SUM(-ml.cantidad) AS n
                 FROM movimientos_medicamento mm JOIN movimientos_medicamento_lotes ml ON ml.movimiento_id = mm.id
                 WHERE mm.medicamento_id = ? AND mm.observaciones LIKE ? AND ml.cantidad < 0
                 GROUP BY ml.lote_id ORDER BY MIN(ml.id)",
                [$medId, $obsLike]
            );
            foreach ($origen as $o) {
                if ($restante <= 0) {
                    break;
                }
                $lote = self::q($conn, "SELECT id FROM medicamentos_lotes WHERE id = ? AND estado <> 'baja' FOR UPDATE", [(int)$o['lote_id']]);
                if (!$lote) {
                    continue;
                }
                $n = min($restante, (int)$o['n']);
                self::x($conn, 'UPDATE medicamentos_lotes SET cantidad_actual = cantidad_actual + ?, updated_at = NOW() WHERE id = ?', [$n, (int)$o['lote_id']]);
                $asig[] = ['lote_id' => (int)$o['lote_id'], 'cantidad' => $n];
                $restante -= $n;
            }
        }

        if ($restante > 0) {
            $dest = self::q(
                $conn,
                "SELECT l.id FROM medicamentos_lotes l WHERE l.medicamento_id = ? AND l.estado = 'activo' AND (l.fecha_vencimiento IS NULL OR l.fecha_vencimiento >= CURDATE())
                 ORDER BY " . self::ORDEN_FEFO . ' LIMIT 1 FOR UPDATE',
                [$medId]
            );
            if ($dest) {
                $loteId = (int)$dest[0]['id'];
                self::x($conn, 'UPDATE medicamentos_lotes SET cantidad_actual = cantidad_actual + ?, updated_at = NOW() WHERE id = ?', [$restante, $loteId]);
                $asig[] = ['lote_id' => $loteId, 'cantidad' => $restante];
            } else {
                $asig = array_merge($asig, self::entrada($conn, $medId, $restante, ['lote_codigo' => self::SIN_LOTE, 'observaciones' => 'Devolucion sin lote de origen']));
            }
        }
        self::sincronizar($conn, $medId);
        return $asig;
    }

    /**
     * Revierte un movimiento ya registrado (p. ej. al borrarlo del historial). Usa los lotes con los que se vinculo;
     * un movimiento antiguo sin lotes se revierte por FEFO o como devolucion.
     */
    public static function revertirMovimiento($conn, int $movimientoId, int $medId, int $cantidad, bool $eraEntrada): void
    {
        if (self::habilitado($conn) && self::tieneLotes($conn, $medId)) {
            $filas = self::q($conn, 'SELECT id, lote_id, cantidad FROM movimientos_medicamento_lotes WHERE movimiento_id = ?', [$movimientoId]);
            if ($filas) {
                foreach ($filas as $f) {
                    $delta = -(int)$f['cantidad'];
                    $r = self::x($conn, 'UPDATE medicamentos_lotes SET cantidad_actual = cantidad_actual + ?, updated_at = NOW() WHERE id = ? AND cantidad_actual + ? >= 0', [$delta, (int)$f['lote_id'], $delta]);
                    if ($r['afectadas'] <= 0) {
                        throw new Exception('No se puede revertir el movimiento: el lote ya no tiene esas unidades.');
                    }
                }
                self::x($conn, 'DELETE FROM movimientos_medicamento_lotes WHERE movimiento_id = ?', [$movimientoId]);
                self::sincronizar($conn, $medId);
                return;
            }
        }
        if ($eraEntrada) {
            self::salida($conn, $medId, $cantidad);
        } else {
            self::devolucion($conn, $medId, $cantidad);
        }
    }

    /* ───────── Administracion de lotes ───────── */

    /** Corrige codigo, vencimiento u observaciones de un lote (no mueve stock). */
    public static function editarLote($conn, int $loteId, array $d): void
    {
        $l = self::q($conn, 'SELECT medicamento_id FROM medicamentos_lotes WHERE id = ? FOR UPDATE', [$loteId]);
        if (!$l) {
            throw new Exception('Lote no encontrado');
        }
        $codigo = mb_substr(trim((string)($d['lote_codigo'] ?? '')), 0, 80, 'UTF-8');
        if ($codigo === '') {
            throw new Exception('El código de lote es obligatorio');
        }
        $fecha = isset($d['fecha_vencimiento']) && trim((string)$d['fecha_vencimiento']) !== '' ? substr(trim((string)$d['fecha_vencimiento']), 0, 10) : null;
        self::x($conn, 'UPDATE medicamentos_lotes SET lote_codigo = ?, fecha_vencimiento = ?, observaciones = ?, updated_at = NOW() WHERE id = ?', [
            $codigo, $fecha, isset($d['observaciones']) ? mb_substr((string)$d['observaciones'], 0, 255, 'UTF-8') : null, $loteId,
        ]);
        self::sincronizar($conn, (int)$l[0]['medicamento_id']);
    }

    /**
     * Cambia el estado de un lote. cuarentena y activo no tocan las unidades; baja las retira (cantidad_actual pasa a 0).
     *
     * @return array{medicamento_id:int, unidades:int} unidades retiradas (baja) o afectadas
     */
    public static function cambiarEstado($conn, int $loteId, string $estado, string $motivo): array
    {
        if (!in_array($estado, self::ESTADOS_LOTE, true)) {
            throw new Exception('Estado de lote no válido');
        }
        $l = self::q($conn, 'SELECT medicamento_id, cantidad_actual, estado FROM medicamentos_lotes WHERE id = ? FOR UPDATE', [$loteId]);
        if (!$l) {
            throw new Exception('Lote no encontrado');
        }
        if ($l[0]['estado'] === 'baja') {
            throw new Exception('El lote ya fue dado de baja');
        }
        $motivo = mb_substr(trim($motivo), 0, 255, 'UTF-8');
        if ($estado !== 'activo' && $motivo === '') {
            throw new Exception('Indica el motivo');
        }
        $unidades = (int)$l[0]['cantidad_actual'];
        self::x(
            $conn,
            'UPDATE medicamentos_lotes SET estado = ?, motivo_estado = ?, fecha_estado = CURDATE(), cantidad_actual = ?, updated_at = NOW() WHERE id = ?',
            [$estado, $estado === 'activo' ? null : $motivo, $estado === 'baja' ? 0 : $unidades, $loteId]
        );
        self::sincronizar($conn, (int)$l[0]['medicamento_id']);
        return ['medicamento_id' => (int)$l[0]['medicamento_id'], 'unidades' => $unidades];
    }

    /**
     * Ajusta la cantidad de un lote (conteo fisico). Devuelve la diferencia aplicada (positiva o negativa).
     *
     * @return array{medicamento_id:int, delta:int}
     */
    public static function ajustarCantidad($conn, int $loteId, int $nuevaCantidad): array
    {
        if ($nuevaCantidad < 0) {
            throw new Exception('La cantidad no puede ser negativa');
        }
        $l = self::q($conn, 'SELECT medicamento_id, cantidad_actual, estado FROM medicamentos_lotes WHERE id = ? FOR UPDATE', [$loteId]);
        if (!$l) {
            throw new Exception('Lote no encontrado');
        }
        if ($l[0]['estado'] === 'baja') {
            throw new Exception('El lote ya fue dado de baja');
        }
        $delta = $nuevaCantidad - (int)$l[0]['cantidad_actual'];
        self::x($conn, 'UPDATE medicamentos_lotes SET cantidad_actual = ?, updated_at = NOW() WHERE id = ?', [$nuevaCantidad, $loteId]);
        self::sincronizar($conn, (int)$l[0]['medicamento_id']);
        return ['medicamento_id' => (int)$l[0]['medicamento_id'], 'delta' => $delta];
    }

    /* ───────── Alertas de vencimiento ───────── */

    /**
     * Resumen de lotes vencidos y por vencer (solo lotes activos o en cuarentena con unidades).
     *
     * @return array{vencidos:array, por_vencer_30:int, por_vencer_90:int, medicamentos_afectados:int, lotes:array}
     */
    public static function alertas($conn, int $dias = 90, int $limite = 100): array
    {
        $vacio = ['habilitado' => false, 'vencidos' => ['lotes' => 0, 'unidades' => 0], 'por_vencer_30' => 0, 'por_vencer_90' => 0, 'medicamentos_afectados' => 0, 'lotes' => []];
        if (!self::habilitado($conn)) {
            return $vacio;
        }
        $dias = max(1, min(365, $dias));
        $limite = max(1, min(500, $limite));
        $base = "FROM medicamentos_lotes l JOIN medicamentos m ON m.id = l.medicamento_id
                 WHERE l.estado IN ('activo', 'cuarentena') AND l.cantidad_actual > 0 AND l.fecha_vencimiento IS NOT NULL AND m.estado <> 'inactivo'";
        $r = self::q(
            $conn,
            "SELECT
               COALESCE(SUM(l.fecha_vencimiento < CURDATE()), 0) AS venc_lotes,
               COALESCE(SUM(CASE WHEN l.fecha_vencimiento < CURDATE() THEN l.cantidad_actual ELSE 0 END), 0) AS venc_unidades,
               COALESCE(SUM(l.fecha_vencimiento >= CURDATE() AND l.fecha_vencimiento <= DATE_ADD(CURDATE(), INTERVAL 30 DAY)), 0) AS p30,
               COALESCE(SUM(l.fecha_vencimiento >= CURDATE() AND l.fecha_vencimiento <= DATE_ADD(CURDATE(), INTERVAL 90 DAY)), 0) AS p90,
               COUNT(DISTINCT l.medicamento_id) AS meds
             $base AND l.fecha_vencimiento <= DATE_ADD(CURDATE(), INTERVAL 90 DAY)"
        );
        $lotes = self::q(
            $conn,
            "SELECT l.id AS lote_id, l.lote_codigo, l.fecha_vencimiento, l.cantidad_actual, l.estado AS estado_lote,
                    DATEDIFF(l.fecha_vencimiento, CURDATE()) AS dias_para_vencer,
                    m.id AS medicamento_id, m.codigo, m.nombre, m.presentacion, m.unidades_por_caja
             $base AND l.fecha_vencimiento <= DATE_ADD(CURDATE(), INTERVAL $dias DAY)
             ORDER BY l.fecha_vencimiento ASC, m.nombre ASC LIMIT $limite"
        );
        foreach ($lotes as &$l) {
            $l['lote_id'] = (int)$l['lote_id'];
            $l['medicamento_id'] = (int)$l['medicamento_id'];
            $l['cantidad_actual'] = (int)$l['cantidad_actual'];
            $l['unidades_por_caja'] = max(1, (int)$l['unidades_por_caja']);
            $l['dias_para_vencer'] = (int)$l['dias_para_vencer'];
        }
        unset($l);
        $x = $r[0] ?? [];
        return [
            'habilitado' => true,
            'vencidos' => ['lotes' => (int)($x['venc_lotes'] ?? 0), 'unidades' => (int)($x['venc_unidades'] ?? 0)],
            'por_vencer_30' => (int)($x['p30'] ?? 0),
            'por_vencer_90' => (int)($x['p90'] ?? 0),
            'medicamentos_afectados' => (int)($x['meds'] ?? 0),
            'lotes' => $lotes,
        ];
    }
}
