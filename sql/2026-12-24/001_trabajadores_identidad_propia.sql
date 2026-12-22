-- Salud ocupacional · trabajadores aislados de los pacientes de la clínica.
-- Solo ADITIVO e idempotente. Cada trabajador pasa a guardar su propia identidad (nombres, apellidos, sexo, fecha de nacimiento
-- y N° de historia ocupacional) en pacientes_ocupacionales; external_patient_id queda como enlace histórico opcional.
-- El comportamiento solo cambia cuando la clínica activa «Trabajadores aislados» en Configuración ocupacional.
-- Ejecutar en la BD ocupacional. Hacer respaldo antes de aplicar en producción.

SET @t := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pacientes_ocupacionales' AND COLUMN_NAME = 'nombres');
SET @ddl := IF(@t = 0, 'ALTER TABLE pacientes_ocupacionales ADD COLUMN nombres VARCHAR(120) NULL AFTER external_patient_id', 'SELECT ''nombres ya existe'' AS info');
PREPARE s FROM @ddl; EXECUTE s; DEALLOCATE PREPARE s;

SET @t := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pacientes_ocupacionales' AND COLUMN_NAME = 'apellidos');
SET @ddl := IF(@t = 0, 'ALTER TABLE pacientes_ocupacionales ADD COLUMN apellidos VARCHAR(160) NULL AFTER nombres', 'SELECT ''apellidos ya existe'' AS info');
PREPARE s FROM @ddl; EXECUTE s; DEALLOCATE PREPARE s;

SET @t := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pacientes_ocupacionales' AND COLUMN_NAME = 'sexo');
SET @ddl := IF(@t = 0, 'ALTER TABLE pacientes_ocupacionales ADD COLUMN sexo ENUM(''M'',''F'') NULL AFTER apellidos', 'SELECT ''sexo ya existe'' AS info');
PREPARE s FROM @ddl; EXECUTE s; DEALLOCATE PREPARE s;

SET @t := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pacientes_ocupacionales' AND COLUMN_NAME = 'fecha_nacimiento');
SET @ddl := IF(@t = 0, 'ALTER TABLE pacientes_ocupacionales ADD COLUMN fecha_nacimiento DATE NULL AFTER sexo', 'SELECT ''fecha_nacimiento ya existe'' AS info');
PREPARE s FROM @ddl; EXECUTE s; DEALLOCATE PREPARE s;

SET @t := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pacientes_ocupacionales' AND COLUMN_NAME = 'historia_clinica');
SET @ddl := IF(@t = 0, 'ALTER TABLE pacientes_ocupacionales ADD COLUMN historia_clinica VARCHAR(30) NULL AFTER fecha_nacimiento', 'SELECT ''historia_clinica ya existe'' AS info');
PREPARE s FROM @ddl; EXECUTE s; DEALLOCATE PREPARE s;

-- external_patient_id deja de ser obligatorio (un trabajador nuevo ya no necesita un paciente de la clínica).
SET @t := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pacientes_ocupacionales' AND COLUMN_NAME = 'external_patient_id' AND IS_NULLABLE = 'NO');
SET @ddl := IF(@t = 1, 'ALTER TABLE pacientes_ocupacionales MODIFY COLUMN external_patient_id BIGINT UNSIGNED NULL', 'SELECT ''external_patient_id ya admite NULL'' AS info');
PREPARE s FROM @ddl; EXECUTE s; DEALLOCATE PREPARE s;
