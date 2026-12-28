import React, { useRef, useState } from "react";
import SelectorMedicamentosReceta from "../comunes/SelectorMedicamentosReceta";
import SelectorRecomendacionesProtocolos from "../comunes/SelectorRecomendacionesProtocolos";
import { convertirHtmlWordATexto, insertarEnSeleccion } from "../../utils/pegadoWord";
import { MARCAS, alternarMarca, aplicarTamanoALineas } from "../../utils/formatoRecomendaciones";
import RecomendacionesFormateadas from "../print/RecomendacionesFormateadas";

export default function TratamientoPaciente({ receta, setReceta, tratamiento, setTratamiento, recomendaciones, setRecomendaciones, sugerenciasReceta, consultaId }) {
  const cuadroRef = useRef(null);
  const [verPrevia, setVerPrevia] = useState(false);

  // Aplica un cambio de formato sobre la selección del cuadro y deja la selección puesta para seguir editando.
  const aplicarFormato = (calcular) => {
    const cuadro = cuadroRef.current;
    if (!cuadro) return;
    const { texto, inicio, fin } = calcular(recomendaciones || "", cuadro.selectionStart, cuadro.selectionEnd);
    setRecomendaciones(texto);
    requestAnimationFrame(() => {
      cuadro.focus();
      cuadro.selectionStart = inicio;
      cuadro.selectionEnd = fin;
    });
  };

  const botonFormato = "rounded border border-slate-300 bg-white px-2 py-0.5 text-xs hover:bg-slate-100";

  // Pegado desde Word: se conserva la sangría y la posición de los marcadores (el texto plano del portapapeles no las trae).
  // Si el contenido no es de Word, se deja el pegado normal del navegador.
  const pegarRecomendaciones = (e) => {
    let texto = null;
    try {
      texto = convertirHtmlWordATexto(e.clipboardData?.getData("text/html"));
    } catch {
      texto = null;
    }
    if (texto === null) return;
    e.preventDefault();
    const cuadro = e.currentTarget;
    const { texto: nuevo, cursor } = insertarEnSeleccion(recomendaciones || "", cuadro.selectionStart, cuadro.selectionEnd, texto);
    setRecomendaciones(nuevo);
    requestAnimationFrame(() => {
      cuadro.selectionStart = cuadro.selectionEnd = cursor;
    });
  };

  return (
    <>
      <div className="mb-2 mt-4 rounded-lg border border-blue-200 bg-blue-50 px-3 py-2">
        <h3 className="text-lg font-bold text-blue-900">Tratamiento</h3>
      </div>
      <div className="mb-2">
        <textarea
          className="w-full border rounded p-1"
          rows={2}
          placeholder="Indicación general, reposo, dieta, fisioterapia, etc."
          value={tratamiento || ""}
          onChange={e => setTratamiento(e.target.value)}
        />
      </div>
      <SelectorMedicamentosReceta
        receta={receta}
        setReceta={setReceta}
        sugerenciasReceta={sugerenciasReceta}
        consultaId={consultaId}
      />
      <div className="mt-3">
        <SelectorRecomendacionesProtocolos
          recomendaciones={recomendaciones || ""}
          setRecomendaciones={setRecomendaciones}
          consultaId={consultaId}
        />
        <div className="mb-2 mt-3 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2">
          <label className="block text-sm font-bold text-amber-900">Recomendaciones</label>
        </div>
        <div className="mb-1 flex flex-wrap items-center gap-1" role="toolbar" aria-label="Formato de las recomendaciones">
          <button type="button" className={`${botonFormato} font-bold`} title="Negrita (selecciona el texto)" onClick={() => aplicarFormato((v, a, b) => alternarMarca(v, a, b, MARCAS.negrita))}>B</button>
          <button type="button" className={`${botonFormato} italic`} title="Cursiva" onClick={() => aplicarFormato((v, a, b) => alternarMarca(v, a, b, MARCAS.cursiva))}>I</button>
          <button type="button" className={`${botonFormato} underline`} title="Subrayado" onClick={() => aplicarFormato((v, a, b) => alternarMarca(v, a, b, MARCAS.subrayado))}>U</button>
          <span className="mx-1 h-4 border-l border-slate-300" />
          <button type="button" className={`${botonFormato} font-bold`} title="Título grande (la línea o líneas seleccionadas)" onClick={() => aplicarFormato((v, a, b) => aplicarTamanoALineas(v, a, b, "titulo"))}>Título</button>
          <button type="button" className={`${botonFormato} font-semibold`} title="Subtítulo" onClick={() => aplicarFormato((v, a, b) => aplicarTamanoALineas(v, a, b, "subtitulo"))}>Subtítulo</button>
          <button type="button" className={botonFormato} title="Quitar el tamaño: texto normal" onClick={() => aplicarFormato((v, a, b) => aplicarTamanoALineas(v, a, b, null))}>Normal</button>
          <button type="button" className={`${botonFormato} ml-auto`} onClick={() => setVerPrevia((x) => !x)}>{verPrevia ? "Ocultar vista previa" : "Vista previa"}</button>
        </div>
        <textarea
          ref={cuadroRef}
          className="w-full border rounded p-2"
          rows={3}
          placeholder="Indicaciones adicionales generales para el paciente"
          value={recomendaciones || ""}
          onChange={e => setRecomendaciones(e.target.value)}
          onPaste={pegarRecomendaciones}
        />
        <p className="mt-1 text-[11px] text-slate-500">
          Al pegar desde Word se conservan negrita, cursiva, subrayado y títulos. En el cuadro se ven como marcas (<code>**negrita**</code>, <code># Título</code>); la hoja impresa las dibuja con su formato.
        </p>
        {verPrevia && (
          <div className="mt-2 rounded border border-slate-200 bg-white p-3 text-sm text-slate-800">
            {String(recomendaciones || "").trim() ? <RecomendacionesFormateadas texto={recomendaciones} /> : <span className="text-slate-400">Sin texto.</span>}
          </div>
        )}
      </div>
    </>
  );
}