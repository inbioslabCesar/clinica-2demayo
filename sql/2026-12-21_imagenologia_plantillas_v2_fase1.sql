-- ============================================================================
-- Imagenología · plantillas dinámicas v2 (fase 1)
-- Aditivo e idempotente: no borra ni modifica datos existentes.
--
-- Los campos nuevos (frase, checklist, tabla, grupo repetible, selección
-- múltiple, fecha) viven DENTRO de imagenologia_plantillas.estructura_json
-- (sections[].campos[]) y sus valores dentro de imagenologia_informes.contenido_json
-- como texto JSON, así que las tablas actuales NO cambian.
--
-- Lo único nuevo es la biblioteca de secciones reutilizables. El endpoint
-- api_imagenologia_biblioteca.php la crea sola si no existe (CREATE TABLE IF NOT EXISTS);
-- este script es la misma definición, por si se prefiere aplicarla a mano.
-- ============================================================================

CREATE TABLE IF NOT EXISTS imagenologia_biblioteca_secciones (
  id INT AUTO_INCREMENT PRIMARY KEY,
  nombre VARCHAR(150) NOT NULL,
  descripcion VARCHAR(255) NULL,
  seccion_json LONGTEXT NOT NULL,           -- {id, nombre, campos[]} (se COPIA a la plantilla al insertarla)
  es_activa TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_activa_nombre (es_activa, nombre)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
