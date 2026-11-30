-- Protocolos de laboratorio: listas guardadas de examenes que el medico aplica con un clic en la solicitud de laboratorio.
-- Alcance (mismas reglas que receta_protocolos): medico_id con valor = personal; medico_id NULL + especialidad = de esa
-- especialidad; ambos NULL = general (todos los medicos). No guarda precios: se usan los del catalogo vigente.
-- items_json = [{"id": 3, "nombre": "HEMOGRAMA COMPLETO"}]
-- Idempotente (CREATE TABLE IF NOT EXISTS). Aplicar en la BD clinica de cada instancia.
-- IMPORTANTE (no viaja en el build). Equivale al actualizador de esquema (db/esquema_referencia/esquema_referencia.json).

CREATE TABLE IF NOT EXISTS laboratorio_protocolos (
  id INT AUTO_INCREMENT PRIMARY KEY,
  nombre VARCHAR(150) NOT NULL,
  especialidad VARCHAR(120) NULL,
  medico_id INT NULL,
  activo TINYINT(1) NOT NULL DEFAULT 1,
  items_json JSON NOT NULL,
  creado_por INT NULL,
  autor_medico_id INT NULL,
  creado_por_nombre VARCHAR(150) NULL,
  actualizado_por_nombre VARCHAR(150) NULL,
  creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  actualizado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_lp_activo (activo),
  INDEX idx_lp_medico (medico_id),
  INDEX idx_lp_especialidad (especialidad)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
