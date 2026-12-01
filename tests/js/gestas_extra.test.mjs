// Prueba de la lógica de gestas extra de la HC (G5..G12). Ejecutar: node tests/js/gestas_extra.test.mjs
import { ordinalGestaExtra, gestaExtraVisibleHasta, siguienteGestaExtra } from "../../src/utils/gestasExtra.js";

let fallos = 0;
const igual = (nombre, obtenido, esperado) => {
  const ok = JSON.stringify(obtenido) === JSON.stringify(esperado);
  if (!ok) fallos++;
  console.log((ok ? "  ok   " : "  FALLA ") + nombre + (ok ? "" : ` -> obtenido ${JSON.stringify(obtenido)}, esperado ${JSON.stringify(esperado)}`));
};

console.log("ordinalGestaExtra");
igual("g5 -> 5", ordinalGestaExtra("g5"), 5);
igual("G12 -> 12", ordinalGestaExtra("G12"), 12);
igual("g4 no es extra", ordinalGestaExtra("g4"), 0);
igual("g1 no es extra", ordinalGestaExtra("g1"), 0);
igual("g no es extra", ordinalGestaExtra("g"), 0);
igual("gestas_total no es extra", ordinalGestaExtra("gestas_total"), 0);
igual("g_obst no es extra", ordinalGestaExtra("g_obst"), 0);
igual("g123 no es extra", ordinalGestaExtra("g123"), 0);
igual("null seguro", ordinalGestaExtra(null), 0);

const ords = [5, 6, 7, 8, 9, 10, 11, 12];
console.log("gestaExtraVisibleHasta (edición)");
igual("HC vacía: no se ve ninguna extra", gestaExtraVisibleHasta(ords, {}), 0);
igual("g7 con valor: se ven hasta G7", gestaExtraVisibleHasta(ords, { g7: "aborto" }), 7);
igual("g5 con espacios no cuenta", gestaExtraVisibleHasta(ords, { g5: "   " }), 0);
igual("total 6: se ven G5 y G6", gestaExtraVisibleHasta(ords, { gestas_total: "6" }), 6);
igual("total 3: no hay extras", gestaExtraVisibleHasta(ords, { gestas_total: "3" }), 0);
igual("total 4: no hay extras", gestaExtraVisibleHasta(ords, { gestas_total: 4 }), 0);
igual("total 20 se limita a la plantilla (G12)", gestaExtraVisibleHasta(ords, { gestas_total: "20" }), 12);
igual("total con coma/decimal 6,0", gestaExtraVisibleHasta(ords, { gestas_total: "6,0" }), 6);
igual("total no numérico se ignora", gestaExtraVisibleHasta(ords, { gestas_total: "varias" }), 0);
igual("botón agregó G5", gestaExtraVisibleHasta(ords, {}, { agregadoManual: 5 }), 5);
igual("manda el mayor (valor G8, total 6, botón 5)", gestaExtraVisibleHasta(ords, { g8: "x", gestas_total: "6" }, { agregadoManual: 5 }), 8);
console.log("gestaExtraVisibleHasta (solo lectura)");
igual("lectura: ignora el total y el botón", gestaExtraVisibleHasta(ords, { gestas_total: "9" }, { soloLectura: true, agregadoManual: 7 }), 0);
igual("lectura: muestra hasta la última con valor", gestaExtraVisibleHasta(ords, { g6: "x" }, { soloLectura: true }), 6);
igual("sin extras en la plantilla", gestaExtraVisibleHasta([], { g5: "x", gestas_total: "8" }), 0);
igual("plantilla con huecos (solo G5 y G7)", gestaExtraVisibleHasta([5, 7], { gestas_total: "9" }), 7);

console.log("siguienteGestaExtra");
igual("nada visible -> G5", siguienteGestaExtra(ords, 0), 5);
igual("hasta G6 -> G7", siguienteGestaExtra(ords, 6), 7);
igual("hasta G12 -> no quedan", siguienteGestaExtra(ords, 12), 0);
igual("con huecos [5,7] visible 5 -> 7", siguienteGestaExtra([5, 7], 5), 7);

console.log(fallos === 0 ? "\nTODAS LAS PRUEBAS PASARON" : `\n${fallos} PRUEBA(S) FALLARON`);
process.exit(fallos === 0 ? 0 : 1);
