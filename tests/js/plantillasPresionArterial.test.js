import test from "node:test";
import assert from "node:assert/strict";
import fs from "node:fs";
import path from "node:path";

// La presión arterial se escribe «120/80»: un campo numérico no admite la barra.
test("los campos de presión arterial de las plantillas Dorcas aceptan texto (120/80), no solo números", () => {
  const dir = path.resolve("plantillas/dorcas");
  let revisados = 0;
  for (const archivo of fs.readdirSync(dir).filter((f) => f.endsWith(".json"))) {
    const j = JSON.parse(fs.readFileSync(path.join(dir, archivo), "utf8"));
    for (const sec of j.estructura_json.sections) {
      for (const campo of sec.campos || []) {
        // Frases con huecos o filas de la tabla «Característica | Resultado»
        const bloques = campo.type === "ficha" ? (campo.filas || []).filter((x) => /presi[oó]n arterial/i.test(x.label || "")) : (campo.type === "sentence" && /presi[oó]n arterial/i.test(campo.template || "") ? [campo] : []);
        for (const b of bloques) {
          for (const slot of b.slots || []) {
            revisados += 1;
            assert.equal(slot.type, "text", `${archivo}: el hueco ${slot.id} debe ser texto para poder escribir 120/80`);
          }
        }
      }
    }
  }
  assert.ok(revisados >= 14, `se esperaban al menos 14 huecos de presión arterial (7 plantillas × 2), hay ${revisados}`);
});
