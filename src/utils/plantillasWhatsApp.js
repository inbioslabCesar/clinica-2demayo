// Arma el mensaje de WhatsApp a partir de una plantilla con marcadores {paciente}, {servicio}, {cuando}, {hora}, {medico}, {saldo},
// {promesa}, {indicaciones}, {clinica}. Una línea cuyo marcador queda vacío se omite (ej. sin médico o sin hora).
// Misma regla que modules/PlantillasWhatsApp.php::renderizar.

export function renderizarPlantilla(plantilla, vars = {}) {
  const valor = (nombre) => String(vars[nombre] ?? "").trim();
  const lineas = [];
  for (const linea of String(plantilla || "").split(/\r?\n/)) {
    // Tramos opcionales entre corchetes: "[ con {medico}]" se omite completo si algún marcador de su interior está vacío.
    let opcionalesVacios = false;
    let out = linea.replace(/\[([^[\]]*)\]/g, (_, interior) => {
      const nombres = [...interior.matchAll(/\{([a-z_]+)\}/g)].map((m) => m[1]);
      if (nombres.some((n) => valor(n) === "")) return "";
      return interior.replace(/\{([a-z_]+)\}/g, (__, n) => valor(n));
    });
    let vacia = false;
    out = out.replace(/\{([a-z_]+)\}/g, (_, nombre) => {
      const v = valor(nombre);
      if (v === "") vacia = true;
      return v;
    });
    out = out.replace(/[ \t]{2,}/g, " ").replace(/\s+([.,;:])/g, "$1").trim();
    if ((vacia || opcionalesVacios) && (out.replace(/[\s.,;:-]+/g, "") === "" || out.length < 3)) continue;
    lineas.push(out);
  }
  return lineas.join("\n").replace(/\n{3,}/g, "\n\n").trim();
}

/** lab | imagen | procedimiento | otro | consulta según el servicio de la cita. */
export function clavePlantillaPorServicio(servicioTipo, esConsulta = false) {
  if (esConsulta) return "consulta";
  const t = String(servicioTipo || "").toLowerCase().normalize("NFD").replace(/[\u0300-\u036f]/g, "").replace(/[\s_-]/g, "");
  if (t === "consulta") return "consulta";
  if (t === "laboratorio") return "laboratorio";
  if (["ecografia", "rayosx", "rx", "tomografia", "imagenologia", "imagen", "resonancia", "mamografia", "densitometria"].includes(t)) return "imagen";
  if (t === "procedimiento" || t === "procedimientos") return "procedimiento";
  return "otro";
}
