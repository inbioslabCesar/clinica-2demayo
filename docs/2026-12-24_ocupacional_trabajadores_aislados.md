# Salud Ocupacional · trabajadores aislados de los pacientes de la clínica

## Qué cambia
Antes, cada trabajador era además un paciente de la clínica (`pacientes.id` = `pacientes_ocupacionales.external_patient_id`), por lo que
aparecía en las listas, búsquedas y reportes de la clínica. Ahora la identidad del trabajador (nombres, apellidos, sexo, fecha de
nacimiento y N° de historia ocupacional) vive en `pacientes_ocupacionales`.

El cambio es **gradual y reversible**:
- Migración aditiva `sql/2026-12-24/001_trabajadores_identidad_propia.sql` (columnas nuevas; `external_patient_id` pasa a admitir NULL).
- Interruptor **«Trabajadores aislados»** en Salud Ocupacional → Configuración. Apagado (por defecto) todo funciona como antes.
- Los lectores (órdenes, portal de empresas, listado de trabajadores, certificados) usan la identidad propia y, si el trabajador es
  antiguo y no la tiene, la del paciente enlazado. Nada se pierde ni se rompe a mitad del camino.

## Con el interruptor encendido
- «Registro de trabajador»: se busca el documento **solo en el registro ocupacional**. Si no existe se piden nombres, apellidos, sexo y
  fecha de nacimiento y se guardan solo allí. **No se crea ningún paciente en la clínica.**
- Historia ocupacional propia: `OC` + número de 6 dígitos.

## Pasos para activarlo en una clínica
1. Respaldo de la base de datos.
2. Aplicar `sql/2026-12-24/001_trabajadores_identidad_propia.sql` en la BD ocupacional (con el actualizador de esquema, simulacro primero).
3. Copiar la identidad de los trabajadores existentes (solo copia, no modifica ni borra pacientes):
   `php scripts/ocupacional_aislar_trabajadores.php` (simulación) y luego `--aplicar`.
   El script informa cuántos pacientes de la clínica existen solo por ser trabajadores (sin actividad clínica); la clínica decide
   después si los oculta o depura, el script no los toca.
4. Activar «Trabajadores aislados» en Configuración.

## Pendiente (fuera de esta entrega)
- Ocultar/depurar de `pacientes` los que quedaron solo como trabajadores (decisión de la clínica, con respaldo).
- Firma/huella/fotografía del trabajador (hoy solo existen para pacientes de la clínica).
