import test from "node:test";
import assert from "node:assert/strict";
import { htmlAMarcado, htmlTieneNegritas, pegarConNegritas } from "../../src/utils/textoRico.js";

test("conserva en negrita los rótulos pegados desde Word", () => {
  const html = "<p><b>Cabeza:</b> Cráneo íntegro, estructuras simétricas.</p><p><b>Cara:</b> Dos órbitas.</p>";
  assert.equal(htmlAMarcado(html), "**Cabeza:** Cráneo íntegro, estructuras simétricas.\n**Cara:** Dos órbitas.");
});

test("reconoce negritas por estilo y entiende el <b> de Word (mso-bidi) y un <b> con peso normal explícito", () => {
  const word = "<p><span style='font-weight:bold'>Cuello:</span> Forma normal. <b style='mso-bidi-font-weight:normal'>Corazón:</b> Situs solitus <b style=\"font-weight:normal\">sin negrita</b></p>";
  assert.equal(htmlAMarcado(word), "**Cuello:** Forma normal. **Corazón:** Situs solitus sin negrita");
});

test("el espacio dentro de la negrita queda fuera de las marcas y las marcas vecinas se unen", () => {
  assert.equal(htmlAMarcado("<b>Útero </b>y <b>anexos:</b><b> Forma</b>"), "**Útero** y **anexos: Forma**");
});

test("br y listas separan líneas; las entidades se decodifican; sin negritas no se convierte nada", () => {
  assert.equal(htmlAMarcado("Línea 1<br>Línea&nbsp;2 &amp; más"), "Línea 1\nLínea 2 & más");
  assert.equal(htmlTieneNegritas("<p>texto normal</p>"), false);
  assert.equal(htmlTieneNegritas("<p><strong>x</strong></p>"), true);
  assert.equal(htmlTieneNegritas("<span style='font-weight:700'>x</span>"), true);
});

test("pegarConNegritas inserta en el cursor y respeta el pegado normal cuando no hay negritas", () => {
  let nuevo = null;
  let evitado = false;
  const evento = (html) => ({ clipboardData: { getData: () => html }, preventDefault: () => { evitado = true; }, target: { selectionStart: 6, selectionEnd: 6 } });
  pegarConNegritas(evento("<p><b>Mama:</b> normal</p>"), "Antes. Despues.", (v) => { nuevo = v; });
  assert.equal(evitado, true);
  assert.equal(nuevo, "Antes.**Mama:** normal Despues.");
  nuevo = null;
  evitado = false;
  pegarConNegritas(evento("<p>sin negrita</p>"), "abc", (v) => { nuevo = v; });
  assert.equal(evitado, false);
  assert.equal(nuevo, null);
});
