-- Lotes de medicamentos: un mismo medicamento puede tener varios lotes, cada uno con su vencimiento y cantidad.
--   medicamentos_lotes:             un lote por (medicamento, codigo de lote, vencimiento). Cantidades en UNIDADES.
--   movimientos_medicamento_lotes:  de que lote(s) salio o entro cada movimiento (trazabilidad y devoluciones al lote de origen).
-- medicamentos.stock pasa a ser la suma de los lotes vendibles (activos y no vencidos); lo mantiene el sistema.
-- Estados del lote: activo (vendible), cuarentena (no vendible, reversible), baja (retirado; no vuelve).
-- Idempotente (CREATE TABLE IF NOT EXISTS). Aplicar en la BD clinica de cada instancia, y despues 009_data_lotes_iniciales.sql.
-- IMPORTANTE (no viaja en el build). Equivale al actualizador de esquema (db/esquema_referencia/esquema_referencia.json).

CREATE TABLE IF NOT EXISTS medicamentos_lotes (
  id INT AUTO_INCREMENT PRIMARY KEY,
  medicamento_id INT NOT NULL,
  lote_codigo VARCHAR(80) NOT NULL,
  fecha_vencimiento DATE NULL,
  cantidad_inicial INT NOT NULL DEFAULT 0,
  cantidad_actual INT NOT NULL DEFAULT 0,
  estado ENUM('activo','cuarentena','baja') NOT NULL DEFAULT 'activo',
  motivo_estado VARCHAR(255) NULL,
  fecha_estado DATE NULL,
  observaciones VARCHAR(255) NULL,
  creado_por INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL,
  INDEX idx_med_lotes_med_estado_venc (medicamento_id, estado, fecha_vencimiento, id),
  INDEX idx_med_lotes_venc_estado (fecha_vencimiento, estado, cantidad_actual),
  CONSTRAINT fk_med_lotes_medicamento FOREIGN KEY (medicamento_id) REFERENCES medicamentos (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS movimientos_medicamento_lotes (
  id INT AUTO_INCREMENT PRIMARY KEY,
  movimiento_id INT NOT NULL,
  lote_id INT NOT NULL,
  cantidad INT NOT NULL COMMENT 'Negativa = salida del lote; positiva = entrada o devolucion al lote',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_mml_movimiento (movimiento_id),
  INDEX idx_mml_lote (lote_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
