-- Salud ocupacional · vigencia de las evaluaciones y registro de avisos (WhatsApp).
-- Solo ADITIVO e idempotente. Registra cada aviso enviado para no repetirlo y para saber quién avisó y cuándo.
-- Ejecutar en la BD ocupacional. Hacer respaldo antes de aplicar en producción.
CREATE TABLE IF NOT EXISTS ocupacional_avisos (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  orden_id INT UNSIGNED NOT NULL,
  trabajador_id BIGINT UNSIGNED NOT NULL,
  empresa_id BIGINT UNSIGNED NOT NULL,
  tipo ENUM('vencimiento') NOT NULL DEFAULT 'vencimiento',
  canal ENUM('whatsapp') NOT NULL DEFAULT 'whatsapp',
  destino VARCHAR(30) NOT NULL DEFAULT '',
  mensaje TEXT NULL,
  created_by INT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_ocup_aviso_trabajador (trabajador_id, created_at),
  KEY idx_ocup_aviso_orden (orden_id),
  KEY idx_ocup_aviso_empresa (empresa_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
