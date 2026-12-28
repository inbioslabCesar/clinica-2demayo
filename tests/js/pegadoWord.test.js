import test from "node:test";
import assert from "node:assert/strict";
import { convertirHtmlWordATexto, esHtmlDeWord, insertarEnSeleccion } from "../../src/utils/pegadoWord.js";
import { parsearRecomendaciones } from "../../src/utils/recomendacionesImpresion.js";

// HTML real que Word 2016 pone en el portapapeles al copiar una lista "I)" (colgante 36 pt) y otra "1." (colgante 18 pt, 18 pt más adentro).
const HTML_WORD = `<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:w="urn:schemas-microsoft-com:office:word"><body>
<!--StartFragment-->

<p class=MsoListParagraphCxSpFirst style='margin-left:54.0pt;mso-add-space:
auto;text-indent:-36.0pt;mso-list:l1 level1 lfo1'><![if !supportLists]><span
style='mso-bidi-font-family:Calibri;mso-bidi-theme-font:minor-latin'><span
style='mso-list:Ignore'>I)<span style='font:7.0pt "Times New Roman"'>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;
</span></span></span><![endif]>Lorem Ipsum is simply dummy text of the printing
and typesetting industry. A.- a.- Lorem Ipsum has been the industry's standard
dummy text ever since 1966, when designers at Letraset and James Mosley, the
librarian at St Bride Printing Library in London, took a 1914 Cicero
translation and<o:p></o:p></p>

<p class=MsoListParagraphCxSpLast style='margin-left:54.0pt;mso-add-space:auto;
text-indent:-18.0pt;mso-list:l0 level1 lfo2'><![if !supportLists]><span
style='mso-bidi-font-family:Calibri;mso-bidi-theme-font:minor-latin'><span
style='mso-list:Ignore'>1.<span style='font:7.0pt "Times New Roman"'>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;
</span></span></span><![endif]>scrambled it to make dummy text for Letraset's
Body Type sheets. It has survived not only many decades, but also the leap into
electronic typesetting, remaining essentially unchanged.<o:p></o:p></p>

<!--EndFragment-->
</body></html>`;

test("Word real: la lista I) y la lista 1. conservan posición del marcador y distancia al texto", () => {
  const texto = convertirHtmlWordATexto(HTML_WORD);
  const [l1, l2] = texto.split("\n");
  assert.ok(l1.startsWith("I)\t\tLorem Ipsum is simply dummy text of the printing and typesetting industry. A.- a.- Lorem Ipsum"), l1);
  assert.ok(l1.endsWith("1914 Cicero translation and"), "el texto del párrafo no se parte por los saltos del HTML");
  assert.ok(l2.startsWith("\t1.\tscrambled it to make dummy text for Letraset's Body Type sheets."), l2);

  const [a, b] = parsearRecomendaciones(texto);
  assert.deepEqual([a.nivel, a.marcador, a.hueco], [0, "I)", 2]);
  assert.deepEqual([b.nivel, b.marcador, b.hueco], [1, "1.", 1]);
  assert.equal(a.nivel + a.hueco, b.nivel + b.hueco, "los dos textos arrancan en la misma columna, como en Word");
});

test("Word: párrafo normal, viñetas Symbol/Courier y línea vacía", () => {
  const html = `<!--StartFragment--><p class=MsoNormal style='margin-left:0cm'>Título<o:p></o:p></p>
<p class=MsoNormal><o:p>&nbsp;</o:p></p>
<p class=MsoListParagraph style='margin-left:36.0pt;text-indent:-18.0pt;mso-list:l0 level1 lfo1'><![if !supportLists]><span style='font-family:Symbol;mso-fareast-font-family:Symbol'><span style='mso-list:Ignore'>·<span style='font:7.0pt "Times New Roman"'>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;
</span></span></span><![endif]>Beber agua &aacute;gil<o:p></o:p></p>
<p class=MsoListParagraph style='margin-left:72.0pt;text-indent:-18.0pt;mso-list:l0 level2 lfo1'><![if !supportLists]><span style='font-family:"Courier New"'><span style='mso-list:Ignore'>o<span style='font:7.0pt "Times New Roman"'>&nbsp;&nbsp;
</span></span></span><![endif]>Dos litros<o:p></o:p></p><!--EndFragment-->`;
  assert.equal(convertirHtmlWordATexto(html), "Título\n\n\t•\tBeber agua ágil\n\t\t\t◦\tDos litros");
});

test("no interviene si no es HTML de Word, si trae tablas o si no hay párrafos", () => {
  assert.equal(convertirHtmlWordATexto(""), null);
  assert.equal(convertirHtmlWordATexto(null), null);
  assert.equal(convertirHtmlWordATexto("<p>Texto de una página web</p>"), null);
  assert.equal(convertirHtmlWordATexto("<p class=MsoNormal>a</p><table><tr><td>x</td></tr></table>"), null);
  assert.equal(convertirHtmlWordATexto("<span style='mso-bidi:x'>solo span</span>"), null);
  assert.equal(esHtmlDeWord("<html xmlns:w=\"urn:schemas-microsoft-com:office:word\">"), true);
  assert.equal(esHtmlDeWord("<div>normal</div>"), false);
});

test("insertarEnSeleccion reemplaza la selección y deja el cursor al final de lo pegado", () => {
  assert.deepEqual(insertarEnSeleccion("abcdef", 2, 4, "XY"), { texto: "abXYef", cursor: 4 });
  assert.deepEqual(insertarEnSeleccion("abc", 3, 3, "Z"), { texto: "abcZ", cursor: 4 });
  assert.deepEqual(insertarEnSeleccion("", undefined, undefined, "hola"), { texto: "hola", cursor: 4 });
});

// HTML tipo Word con un título grande en negrita, un subtítulo, texto normal con negrita/cursiva y una viñeta con negrita.
const HTML_WORD_FORMATO = `<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:w="urn:schemas-microsoft-com:office:word"><body>
<!--StartFragment-->
<p class=MsoNormal><b><span style='font-size:18.0pt'>Cuidados después del procedimiento</span></b><o:p></o:p></p>
<p class=MsoNormal><b><span style='font-size:13.0pt'>Alimentación</span></b><o:p></o:p></p>
<p class=MsoNormal><span style='font-size:11.0pt'>Tomar <b>abundante agua</b> y evitar <i>alimentos irritantes</i> durante <u>tres días</u>.</span><o:p></o:p></p>
<p class=MsoNormal><span style='font-size:11.0pt'>Texto normal sin formato.</span><o:p></o:p></p>
<p class=MsoListParagraph style='margin-left:36.0pt;text-indent:-18.0pt;mso-list:l0 level1 lfo1'><![if !supportLists]><span style='mso-list:Ignore'>·<span style='font:7.0pt "Times New Roman"'>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;</span></span><![endif]><span style='font-size:11.0pt'>Reposo <b>absoluto</b></span><o:p></o:p></p>
<!--EndFragment-->
</body></html>`;

test("Word con formato: títulos por tamaño, negrita, cursiva y subrayado se conservan como marcas", () => {
  const lineas = convertirHtmlWordATexto(HTML_WORD_FORMATO).split("\n");
  assert.equal(lineas[0], "# **Cuidados después del procedimiento**");
  assert.equal(lineas[1], "## **Alimentación**");
  assert.equal(lineas[2], "Tomar **abundante agua** y evitar __alimentos irritantes__ durante ++tres días++.");
  assert.equal(lineas[3], "Texto normal sin formato.");
  assert.ok(lineas[4].endsWith("Reposo **absoluto**"), lineas[4]);
  assert.ok(!lineas[4].startsWith("#"), "los ítems con viñeta no llevan tamaño");
});

test("Word sin formato especial sigue pegándose igual (sin marcas)", () => {
  const texto = convertirHtmlWordATexto(HTML_WORD);
  assert.ok(!/\*\*|__|\+\+|^#/m.test(texto));
});
