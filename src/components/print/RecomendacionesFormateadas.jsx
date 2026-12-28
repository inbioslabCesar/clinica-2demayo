import { parsearRecomendaciones } from "../../utils/recomendacionesImpresion";
import { parsearInline } from "../../utils/formatoRecomendaciones";

const UNIDAD_EM = 1.6;
const TAMANO_EM = { titulo: "1.35em", subtitulo: "1.15em" };

/** Texto con marcas **negrita**, __cursiva__ y ++subrayado++ dibujado como elementos. */
export function TextoInline({ texto }) {
  return parsearInline(texto).map((t, i) => {
    const estilo = {};
    if (t.negrita) estilo.fontWeight = 700;
    if (t.cursiva) estilo.fontStyle = "italic";
    if (t.subrayado) estilo.textDecoration = "underline";
    return Object.keys(estilo).length ? <span key={i} style={estilo}>{t.texto}</span> : <span key={i}>{t.texto}</span>;
  });
}

function Linea({ linea }) {
  if (linea.tipo === "vacia") return <div style={{ height: "0.7em" }} aria-hidden="true" />;
  const sangria = `${linea.nivel * UNIDAD_EM}em`;
  const estiloTexto = { whiteSpace: "pre-wrap", overflowWrap: "anywhere", minWidth: 0 };

  if (linea.tipo === "item") {
    return (
      <div className="flex items-start" style={{ marginLeft: sangria, breakInside: "avoid", pageBreakInside: "avoid", marginBottom: "0.15em" }}>
        <span style={{ minWidth: `${(linea.hueco || 1) * UNIDAD_EM}em`, paddingRight: "0.3em", flexShrink: 0 }}>{linea.marcador}</span>
        <span style={estiloTexto}><TextoInline texto={linea.texto} /></span>
      </div>
    );
  }

  const esTitulo = Boolean(linea.tamano);
  return (
    <p
      style={{
        ...estiloTexto,
        marginLeft: sangria,
        breakInside: "avoid",
        pageBreakInside: "avoid",
        breakAfter: esTitulo ? "avoid" : undefined,
        pageBreakAfter: esTitulo ? "avoid" : undefined,
        marginBottom: "0.15em",
        marginTop: esTitulo ? "0.4em" : undefined,
        fontSize: esTitulo ? TAMANO_EM[linea.tamano] : undefined,
        fontWeight: esTitulo ? 700 : undefined,
      }}
    >
      <TextoInline texto={linea.texto} />
    </p>
  );
}

/** Recomendaciones tal como se guardaron (sangría, viñetas) con negrita, cursiva, subrayado y tamaños de título. */
export default function RecomendacionesFormateadas({ texto }) {
  return parsearRecomendaciones(texto).map((linea, i) => <Linea key={i} linea={linea} />);
}
