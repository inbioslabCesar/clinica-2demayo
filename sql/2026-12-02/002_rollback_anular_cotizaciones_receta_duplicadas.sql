UPDATE cotizaciones SET estado = 'pagado'
WHERE id IN (2201, 2202) AND LOWER(TRIM(estado)) = 'anulada'
  AND observaciones LIKE 'Cotizacion automatica de receta desde Historia Clinica. Consulta #1661%';
SELECT id, estado FROM cotizaciones WHERE id IN (2201, 2202, 2203);
