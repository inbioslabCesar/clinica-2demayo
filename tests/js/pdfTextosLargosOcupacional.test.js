import test from "node:test";
import assert from "node:assert/strict";
import { jsPDF } from "jspdf";
import { dibujarEvaluacionMedicaPdf } from "../../src/utils/pdfEvaluacionMedicaOcupacional.js";
import { dibujarAudiometriaPdf } from "../../src/utils/pdfAudiometriaOcupacional.js";
import { dibujarEkgPdf } from "../../src/utils/pdfEkgOcupacional.js";
import { dibujarOftalmologiaPdf } from "../../src/utils/pdfOftalmologiaOcupacional.js";
import { dibujarAlturaPdf } from "../../src/utils/pdfAlturaOcupacional.js";
import { dibujarPsicologiaPdf } from "../../src/utils/pdfPsicologiaOcupacional.js";

const LARGO = (t, n = 6) => Array(n).fill(t).join(" ");
const orden = {
  paciente_nombre_completo: "JUAN CARLOS PEREZ RAMIREZ DE LA TORRE Y OTROS APELLIDOS LARGOS",
  paciente_edad: "62 años 11 meses", codigo: "OO000001-ABCDEFG", documento_numero: "11111111", paciente_historia_clinica: "HC00001",
  fecha_orden: "2026-12-16", tipo_nombre: "EXAMEN PRE OCUPACIONAL DE INGRESO", empresa: "EMPRESA DE PRUEBA S.A.C. SUCURSAL CHICLAYO LAMBAYEQUE",
  puesto_trabajo: "SOLDADOR CALIFICADO DE ESTRUCTURAS METALICAS PESADAS", medico_nombre_snapshot: "Dr. Prueba", medico_cmp_snapshot: "12345",
};
const EXTREMO = LARGO("BUEN ESTADO NUTRICIONAL, REGULAR ESTADO HIDRICO, BUEN ESTADO GENERAL,", 3);

/** Dibuja y registra la caja de cada texto (pagina, x0, x1, y). */
function registrar(dibujar, params) {
  const doc = new jsPDF({ unit: "mm", format: "a4" });
  const cajas = [];
  const t = doc.text.bind(doc);
  doc.text = (s, x, y, opt = {}) => {
    const lineas = Array.isArray(s) ? s : [s];
    lineas.forEach((linea, i) => {
      const txt = String(linea);
      if (txt.trim() === "") return;
      const w = doc.getTextWidth(txt);
      const x0 = opt.align === "center" ? x - w / 2 : opt.align === "right" ? x - w : x;
      cajas.push({ pagina: doc.getCurrentPageInfo().pageNumber, x0, x1: x0 + w, y: y + i * doc.getLineHeightFactor() * doc.getFontSize() * 0.3528, txt });
    });
    return t(s, x, y, opt);
  };
  dibujar(doc, params);
  return cajas;
}

function revisar(nombre, cajas, { limiteDerecho = 201 } = {}) {
  assert.ok(cajas.length > 20, `${nombre}: se dibujó contenido`);
  for (const c of cajas) {
    assert.ok(c.x1 <= limiteDerecho, `${nombre}: «${c.txt.slice(0, 50)}» se sale del marco (x1=${c.x1.toFixed(1)})`);
  }
  // Dos textos en la misma linea no pueden montarse uno sobre otro.
  for (let i = 0; i < cajas.length; i += 1) {
    for (let j = i + 1; j < cajas.length; j += 1) {
      const a = cajas[i], b = cajas[j];
      if (a.pagina !== b.pagina || Math.abs(a.y - b.y) > 1.0) continue;
      const solape = Math.min(a.x1, b.x1) - Math.max(a.x0, b.x0);
      assert.ok(solape < 0.3, `${nombre}: «${a.txt.slice(0, 40)}» y «${b.txt.slice(0, 40)}» se montan (${solape.toFixed(1)} mm)`);
    }
  }
}

test("Evaluación médica: nombres, empresa, puesto, ectoscopia, estado mental y títulos de exámenes muy largos no se montan ni se salen", () => {
  const cajas = registrar(dibujarEvaluacionMedicaPdf, {
    orden,
    datos: { anamnesis: "ASINTOMATICO", ectoscopia: EXTREMO, estado_mental: EXTREMO, conclusion: "APTO", recomendaciones: "NINGUNA" },
    triaje: { talla_cm: "154", peso_kg: "60", imc: "25.30", perimetro_abdominal_cm: "96", frecuencia_respiratoria: "20", frecuencia_cardiaca: "74", presion_sistolica: "80", presion_diastolica: "60", temperatura: "36.2" },
    otrosResultados: [{ examen: "EVALUACION OFTALMOLOGICA (AGUDEZA VISUAL, PRUEBA DE ESTEREOPSIS (VISIÓN DE PROFUNDIDAD O TRIDIMENSIONAL, TEST DE ISHIHARA, CAMPIMETRIA)", texto: "OD: EMETROPE / OI: EMETROPE" }],
  });
  revisar("evaluación médica", cajas);
});

test("las etiquetas se miden en negrita: el valor no toca a «Apellidos y nombres:»", () => {
  const cajas = registrar(dibujarEvaluacionMedicaPdf, { orden: { ...orden, paciente_nombre_completo: "JUAN PEREZ" }, datos: {}, triaje: {} });
  const etiqueta = cajas.find((c) => c.txt === "Apellidos y nombres:");
  const valor = cajas.find((c) => c.txt === "JUAN PEREZ");
  assert.ok(valor.x0 - etiqueta.x1 >= 1, `separación ${(valor.x0 - etiqueta.x1).toFixed(2)} mm`);
});

test("Audiometría, EKG, Oftalmología y Altura aguantan textos largos en sus campos", () => {
  revisar("audiometría", registrar(dibujarAudiometriaPdf, { orden, datos: { evaluador: EXTREMO, marca: LARGO("MARCA", 8), modelo: LARGO("MODELO", 8), calibracion: LARGO("CALIBRACION", 8), ant_otra: EXTREMO, tapones: "1", orejeras: "1", da_od: "NORMAL", da_oi: "NORMAL" } }));
  revisar("ekg", registrar(dibujarEkgPdf, { orden, datos: { evaluador: EXTREMO, ritmo: LARGO("RITMO SINUSAL REGULAR", 4), fc: "74" }, triaje: {} }));
  revisar("oftalmología", registrar(dibujarOftalmologiaPdf, { orden, datos: { evaluador: EXTREMO, a_otros: "1", a_otros_desc: EXTREMO, od_sc: LARGO("20/20", 8), oi_sc: LARGO("20/20", 8) } }));
  revisar("altura", registrar(dibujarAlturaPdf, { orden, datos: { eventual: "SI", eventual_desc: EXTREMO, permanente: "SI", permanente_desc: EXTREMO, condicion: LARGO("APTO CON RESTRICCIONES PARA TRABAJO EN ALTURA", 3) }, triaje: {} }));
});

test("Psicología: los campos de datos generales largos no se montan", () => {
  const cajas = registrar(dibujarPsicologiaPdf, { orden, datos: { nivel_intelectual: EXTREMO, personalidad: EXTREMO } });
  revisar("psicología", cajas, { limiteDerecho: 205 });
});
