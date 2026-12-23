import { useState } from 'react';
import { authFetch, resolveAppUrl } from '../../utils/apiClient';
import {
  TIPOS_CON_OPCIONES, TIPOS_COLUMNA, TIPOS_HIJO_GRUPO, TIPOS_SLOT,
  textoAOpciones, opcionesATexto, textoADefs, defsATexto,
  sincronizarSlots, textoAFilasFicha, filasFichaATexto, textoAFilasTabla, filasTablaATexto, textoAItemsChecklist, itemsChecklistATexto,
} from '../../utils/imagenologiaCampos';

const LBL = 'block text-xs font-semibold text-slate-500 mb-1';
const INP = 'w-full px-2.5 py-1.5 border border-slate-300 rounded-lg text-xs focus:outline-none focus:ring-2 focus:ring-indigo-200';

/** Textarea de "una línea por elemento": conserva lo que se escribe (no reformatea mientras se teclea). */
function Lineas({ etiqueta, ayuda, valorInicial, onTexto, rows = 4, placeholder }) {
  const [texto, setTexto] = useState(valorInicial);
  return (
    <div>
      <label className={LBL}>{etiqueta}</label>
      <textarea
        value={texto}
        rows={rows}
        placeholder={placeholder}
        onChange={(e) => { setTexto(e.target.value); onTexto(e.target.value); }}
        className={`${INP} font-mono`}
      />
      {ayuda ? <p className="mt-0.5 text-[11px] text-slate-400">{ayuda}</p> : null}
    </div>
  );
}

function ConfigFrase({ campo, onChange }) {
  const slots = campo.slots || [];
  const setSlot = (id, patch) => onChange({ slots: slots.map((s) => (s.id === id ? { ...s, ...patch } : s)) });
  return (
    <div className="space-y-2">
      <div>
        <label className={LBL}>Frase con huecos</label>
        <textarea
          value={campo.template || ''}
          rows={3}
          onChange={(e) => onChange({ template: e.target.value, slots: sincronizarSlots(e.target.value, slots) })}
          className={INP}
          placeholder="Ovario visto de {{largo}} mm, volumen de {{vol}} cc. {{caracteristicas}}"
        />
        <p className="mt-0.5 text-[11px] text-slate-400">
          Cada <code>{'{{nombre}}'}</code> es un hueco que el médico completa; el PDF imprime la frase ya armada.
        </p>
      </div>
      {slots.length > 0 ? (
        <div className="space-y-1.5">
          {slots.map((s) => (
            <div key={s.id} className="grid grid-cols-12 gap-1.5 items-end bg-white border border-slate-200 rounded-lg p-2">
              <div className="col-span-12 sm:col-span-2">
                <label className={LBL}>Hueco</label>
                <code className="text-[11px] text-indigo-700">{`{{${s.id}}}`}</code>
              </div>
              <div className="col-span-6 sm:col-span-3">
                <label className={LBL}>Etiqueta</label>
                <input type="text" value={s.label || ''} onChange={(e) => setSlot(s.id, { label: e.target.value })} className={INP} />
              </div>
              <div className="col-span-6 sm:col-span-2">
                <label className={LBL}>Tipo</label>
                <select value={s.type || 'text'} onChange={(e) => setSlot(s.id, { type: e.target.value })} className={INP}>
                  {TIPOS_SLOT.map((t) => <option key={t} value={t}>{{ text: 'Texto', number: 'Número', select: 'Lista', date: 'Fecha' }[t]}</option>)}
                </select>
              </div>
              <div className="col-span-12 sm:col-span-5">
                {s.type === 'select' ? (
                  <>
                    <label className={LBL}>Opciones (separadas por ;)</label>
                    <input
                      type="text"
                      value={(s.options || []).join('; ')}
                      onChange={(e) => setSlot(s.id, { options: e.target.value.split(';').map((o) => o.trim()).filter(Boolean) })}
                      className={INP}
                    />
                  </>
                ) : (
                  <>
                    <label className={LBL}>Valor normal prellenado</label>
                    <input type="text" value={s.valor_base || ''} onChange={(e) => setSlot(s.id, { valor_base: e.target.value })} className={INP} />
                  </>
                )}
              </div>
              {s.type === 'number' ? (
                <div className="col-span-12">
                  <label className="inline-flex items-center gap-2 text-[11px] text-slate-600">
                    <input
                      type="checkbox"
                      checked={s.computed?.tipo === 'volumen'}
                      onChange={(e) => {
                        const otros = slots.filter((o) => o.id !== s.id && o.type === 'number').map((o) => o.id);
                        setSlot(s.id, { computed: e.target.checked ? { tipo: 'volumen', de: [otros[0] || '', otros[1] || '', otros[2] || ''] } : undefined });
                      }}
                    />
                    Calcular volumen (cc) con tres medidas en mm
                  </label>
                  {s.computed?.tipo === 'volumen' ? (
                    <div className="mt-1 flex flex-wrap gap-1.5">
                      {[0, 1, 2].map((i) => (
                        <select
                          key={i}
                          value={s.computed.de[i] || ''}
                          onChange={(e) => {
                            const de = [...s.computed.de];
                            de[i] = e.target.value;
                            setSlot(s.id, { computed: { tipo: 'volumen', de } });
                          }}
                          className={`${INP} !w-auto`}
                        >
                          <option value="">— medida {i + 1} —</option>
                          {slots.filter((o) => o.id !== s.id && o.type === 'number').map((o) => <option key={o.id} value={o.id}>{o.label || o.id}</option>)}
                        </select>
                      ))}
                    </div>
                  ) : null}
                </div>
              ) : null}
            </div>
          ))}
        </div>
      ) : null}
    </div>
  );
}

function ConfigFicha({ campo, onChange }) {
  return (
    <div className="space-y-2">
      <div className="grid grid-cols-2 gap-2">
        <div>
          <label className={LBL}>Título de la 1.ª columna</label>
          <input type="text" value={campo.col_estructura ?? 'ESTRUCTURA'} onChange={(e) => onChange({ col_estructura: e.target.value })} className={INP} />
        </div>
        <div>
          <label className={LBL}>Título de la 2.ª columna</label>
          <input type="text" value={campo.col_descripcion ?? 'DESCRIPCIÓN'} onChange={(e) => onChange({ col_descripcion: e.target.value })} className={INP} />
        </div>
      </div>
      <div>
        <label className={LBL}>Disposición</label>
        <select value={Number(campo.pares) === 2 ? 2 : 1} onChange={(e) => onChange({ pares: Number(e.target.value) === 2 ? 2 : 1 })} className={INP}>
          <option value={1}>Una pareja por renglón (Estructura | Descripción)</option>
          <option value={2}>Dos parejas por renglón (Característica | Resultado × 2) — compacta, sin columnas adicionales</option>
        </select>
      </div>
      <div>
        <label className={LBL}>Columnas adicionales de texto libre (opcional, una por línea; máx. 3)</label>
        <input
          type="text"
          value={(campo.cols_extra || []).join(' ; ')}
          onChange={(e) => onChange({ cols_extra: e.target.value.split(';').map((x) => x.trim()).filter(Boolean).slice(0, 3) })}
          className={INP}
          placeholder="Anormal ; No visible"
        />
        <p className="mt-0.5 text-[11px] text-slate-400">Separadas por «;». Útil para tablas «Normal / Anormal / No visible» donde el médico escribe en la columna que corresponda.</p>
      </div>
      <Lineas
        etiqueta="Filas de la tabla (una por línea)"
        ayuda={'Formato: «Rótulo :: descripción». Empieza con «- » para una subfila sangrada. Sin «::» es un rótulo de grupo. '
          + 'Huecos: {{id|tipo|valor normal|opción1;opción2}}. Tipos: text, number, select, date. Volumen: {{vol|number|||volumen:largo,ap,transv}}.'}
        valorInicial={filasFichaATexto(campo.filas)}
        rows={12}
        placeholder={'ÚTERO: :: {{posicion|text|Anteversoflexo}}, diámetro de {{largo|number}} mm\n- Morfología uterina: :: {{v|select|Regular|Regular;Irregular}}'}
        onTexto={(t) => onChange({ filas: textoAFilasFicha(t, campo.filas) })}
      />
    </div>
  );
}

function ConfigNota({ campo, onChange }) {
  return (
    <div className="space-y-2">
      <div>
        <label className={LBL}>Texto fijo (el médico no lo edita)</label>
        <textarea value={campo.texto || ''} rows={6} onChange={(e) => onChange({ texto: e.target.value })} className={INP} />
        <p className="mt-0.5 text-[11px] text-slate-400">Se imprime tal cual en el PDF, en todos los informes de esta plantilla. Úsalo para notas legales y avisos validados.</p>
      </div>
      <div className="max-w-[200px]">
        <label className={LBL}>Tamaño de letra en el PDF</label>
        <select value={campo.tamano || 'normal'} onChange={(e) => onChange({ tamano: e.target.value })} className={INP}>
          <option value="normal">Normal</option>
          <option value="pequeno">Pequeña (nota legal)</option>
        </select>
      </div>
    </div>
  );
}

function ConfigChecklist({ campo, onChange }) {
  const opciones = campo.options && campo.options.length ? campo.options : ['Normal', 'Anormal', 'No visible'];
  return (
    <div className="grid grid-cols-12 gap-2">
      <div className="col-span-12 sm:col-span-5">
        <Lineas
          etiqueta="Opciones (columnas)"
          ayuda="Una por línea. Por defecto: Normal, Anormal, No visible."
          valorInicial={opcionesATexto(opciones)}
          rows={3}
          onTexto={(t) => onChange({ options: textoAOpciones(t) })}
        />
        <div className="mt-2">
          <label className={LBL}>Marcada por defecto</label>
          <select value={campo.default || ''} onChange={(e) => onChange({ default: e.target.value })} className={INP}>
            <option value="">Ninguna</option>
            {opciones.map((o) => <option key={o} value={o}>{o}</option>)}
          </select>
        </div>
        <label className="mt-2 inline-flex items-center gap-2 text-xs text-slate-600">
          <input type="checkbox" checked={Boolean(campo.comentario)} onChange={(e) => onChange({ comentario: e.target.checked })} />
          Columna de comentario
        </label>
      </div>
      <div className="col-span-12 sm:col-span-7">
        <Lineas
          etiqueta="Estructuras a evaluar (filas)"
          ayuda="Una por línea. «# Cabeza» = fila de encabezado de grupo. «Tumoraciones | No visible» = ítem con esa opción marcada por defecto."
          valorInicial={itemsChecklistATexto(campo.items)}
          rows={9}
          onTexto={(t) => onChange({ items: textoAItemsChecklist(t, campo.items, opciones) })}
        />
      </div>
    </div>
  );
}

function ConfigTabla({ campo, onChange }) {
  return (
    <div className="grid grid-cols-12 gap-2">
      <div className="col-span-12 sm:col-span-4">
        <label className={LBL}>Título de la primera columna</label>
        <input type="text" value={campo.row_header || ''} disabled={Boolean(campo.sin_rotulo)} onChange={(e) => onChange({ row_header: e.target.value })} className={INP} placeholder="Medida" />
        <label className="mt-1.5 inline-flex items-center gap-2 text-[11px] text-slate-600">
          <input type="checkbox" checked={Boolean(campo.sin_rotulo)} onChange={(e) => onChange({ sin_rotulo: e.target.checked })} />
          Sin columna de rótulos (solo las columnas de datos)
        </label>
      </div>
      <div className="col-span-12 sm:col-span-4">
        <Lineas
          etiqueta="Columnas"
          ayuda={`"Etiqueta | tipo | opciones". Tipos: ${TIPOS_COLUMNA.join(', ')}.`}
          valorInicial={defsATexto(campo.columns)}
          rows={5}
          placeholder={'Valor (mm) | number\nPercentil | number\nInterpretación | select | Adecuado; Alterado'}
          onTexto={(t) => onChange({ columns: textoADefs(t, TIPOS_COLUMNA, campo.columns) })}
        />
      </div>
      <div className="col-span-12 sm:col-span-4">
        <Lineas
          etiqueta="Filas"
          ayuda="Una por línea; el PDF solo imprime las filas con datos. Para prellenar un valor en una fila: «Etiqueta | Columna=valor»."
          valorInicial={filasTablaATexto(campo.rows, campo.columns)}
          rows={5}
          onTexto={(t) => onChange({ rows: textoAFilasTabla(t, campo.columns || [], campo.rows) })}
        />
      </div>
    </div>
  );
}

function ConfigGrupo({ campo, onChange }) {
  return (
    <div className="grid grid-cols-12 gap-2">
      <div className="col-span-12 sm:col-span-6">
        <Lineas
          etiqueta="Campos de cada elemento"
          ayuda={`"Etiqueta | tipo | opciones". Tipos: ${TIPOS_HIJO_GRUPO.join(', ')}.`}
          valorInicial={defsATexto(campo.campos)}
          rows={6}
          placeholder={'Dimensiones (mm) | text\nPatrón vascular IOTA | radio | 1; 2; 3; 4'}
          onTexto={(t) => onChange({ campos: textoADefs(t, TIPOS_HIJO_GRUPO, campo.campos) })}
        />
      </div>
      <div className="col-span-12 sm:col-span-6 space-y-2">
        <Lineas
          etiqueta="Elementos fijos con nombre (opcional)"
          ayuda="Ej.: Derecha / Izquierda. Siempre aparecen y no se pueden quitar."
          valorInicial={opcionesATexto(campo.titulos)}
          rows={3}
          onTexto={(t) => onChange({ titulos: textoAOpciones(t) })}
        />
        <div className="grid grid-cols-3 gap-2">
          <div>
            <label className={LBL}>Nombre</label>
            <input type="text" value={campo.item_label || ''} onChange={(e) => onChange({ item_label: e.target.value })} className={INP} placeholder="Lesión" />
          </div>
          <div>
            <label className={LBL}>Mínimo</label>
            <input type="number" min="0" max="50" value={campo.min ?? 0} onChange={(e) => onChange({ min: Number(e.target.value) || 0 })} className={INP} />
          </div>
          <div>
            <label className={LBL}>Máximo</label>
            <input type="number" min="1" max="50" value={campo.max ?? 12} onChange={(e) => onChange({ max: Number(e.target.value) || 12 })} className={INP} />
          </div>
        </div>
      </div>
    </div>
  );
}

function ConfigCalculo({ campo, onChange, fechas }) {
  const comp = campo.computed;
  return (
    <div className="grid grid-cols-12 gap-2 items-end">
      <div className="col-span-12 sm:col-span-4">
        <label className={LBL}>Cálculo automático</label>
        <select
          value={comp?.tipo || ''}
          onChange={(e) => onChange({ computed: e.target.value ? { tipo: e.target.value, fur: fechas[0]?.ref || '', al: 'hoy' } : undefined })}
          className={INP}
        >
          <option value="">Ninguno</option>
          <option value="edad_gestacional">Edad gestacional (desde la FUR)</option>
        </select>
      </div>
      {comp?.tipo === 'edad_gestacional' ? (
        <>
          <div className="col-span-6 sm:col-span-4">
            <label className={LBL}>Fecha de última regla</label>
            <select value={comp.fur || ''} onChange={(e) => onChange({ computed: { ...comp, fur: e.target.value } })} className={INP}>
              <option value="">— elegir campo Fecha —</option>
              {fechas.map((f) => <option key={f.ref} value={f.ref}>{f.label}</option>)}
            </select>
          </div>
          <div className="col-span-6 sm:col-span-4">
            <label className={LBL}>Calculada al</label>
            <select value={comp.al || 'hoy'} onChange={(e) => onChange({ computed: { ...comp, al: e.target.value } })} className={INP}>
              <option value="hoy">Hoy (fecha del informe)</option>
              {fechas.map((f) => <option key={f.ref} value={f.ref}>{f.label}</option>)}
            </select>
          </div>
          {fechas.length === 0 ? (
            <p className="col-span-12 text-[11px] text-amber-600">Agrega antes un campo de tipo Fecha (la FUR) en alguna sección.</p>
          ) : null}
        </>
      ) : null}
    </div>
  );
}

function ConfigImagen({ campo, onChange }) {
  const [subiendo, setSubiendo] = useState(false);
  const [error, setError] = useState('');

  const subir = async (archivo) => {
    if (!archivo) return;
    setSubiendo(true);
    setError('');
    try {
      const fd = new FormData();
      fd.append('imagen', archivo);
      fd.append('nombre', campo.label || archivo.name);
      const res = await authFetch('api_imagenologia_assets.php', { method: 'POST', body: fd });
      const data = await res.json();
      if (data.success) onChange({ asset_id: data.asset.id });
      else setError(data.error || 'No se pudo subir la imagen');
    } catch {
      setError('Error de conexión al subir la imagen');
    } finally {
      setSubiendo(false);
    }
  };

  return (
    <div className="grid grid-cols-12 gap-2">
      <div className="col-span-12 sm:col-span-5">
        <label className={LBL}>Imagen de la plantilla (diagrama, esquema…)</label>
        {campo.asset_id ? (
          <img
            src={resolveAppUrl(`api_imagenologia_assets.php?id=${campo.asset_id}`)}
            alt="Vista previa"
            className="mb-2 max-h-40 rounded border bg-white"
          />
        ) : null}
        <input type="file" accept="image/jpeg,image/png,image/webp" disabled={subiendo} onChange={(e) => subir(e.target.files?.[0])} className="text-xs" />
        <p className="mt-0.5 text-[11px] text-slate-400">JPG, PNG o WEBP de hasta 8 MB. Se reduce a 1400 px para no engordar el PDF. No es para logos: estos siguen siendo los del sistema.</p>
        {subiendo ? <p className="text-[11px] text-indigo-600">Subiendo…</p> : null}
        {error ? <p className="text-[11px] text-red-600">{error}</p> : null}
      </div>
      <div className="col-span-12 sm:col-span-7 grid grid-cols-12 gap-2 content-start">
        <div className="col-span-6">
          <label className={LBL}>Ancho en el PDF (mm)</label>
          <input type="number" min="30" max="190" value={campo.ancho_mm ?? 90} onChange={(e) => onChange({ ancho_mm: Number(e.target.value) || 90 })} className={INP} />
        </div>
        <div className="col-span-6">
          <label className={LBL}>Alineación</label>
          <select value={campo.alineacion || 'center'} onChange={(e) => onChange({ alineacion: e.target.value })} className={INP}>
            <option value="left">Izquierda</option>
            <option value="center">Centro</option>
            <option value="right">Derecha</option>
          </select>
        </div>
        <div className="col-span-12">
          <label className={LBL}>Leyenda (opcional)</label>
          <input type="text" value={campo.leyenda || ''} onChange={(e) => onChange({ leyenda: e.target.value })} className={INP} placeholder="Cortes de visualización" />
        </div>
        <label className="col-span-12 inline-flex items-center gap-2 text-xs text-slate-600">
          <input type="checkbox" checked={Boolean(campo.marcas_editables)} onChange={(e) => onChange({ marcas_editables: e.target.checked })} />
          El médico coloca marcas numeradas sobre la imagen en cada informe (p. ej. rueda de colposcopia)
        </label>
        {campo.marcas_editables ? (
          <label className="col-span-12 inline-flex items-center gap-2 text-xs text-slate-600">
            <input type="checkbox" checked={campo.imprimir_sin_marcas !== false} onChange={(e) => onChange({ imprimir_sin_marcas: e.target.checked })} />
            Imprimir la imagen aunque no tenga marcas
          </label>
        ) : null}
      </div>
    </div>
  );
}

/** Configuración propia de cada tipo de campo del constructor. */
export default function ConfigCampoPlantilla({ campo, onChange, fechas = [] }) {
  const tipo = String(campo.type || '').toLowerCase();
  let contenido = null;
  if (TIPOS_CON_OPCIONES.includes(tipo)) {
    contenido = (
      <Lineas
        etiqueta="Opciones"
        ayuda={tipo === 'multiselect'
          ? 'Una por línea. En "Texto base" puedes dejar marcadas algunas, separadas por |'
          : 'Una por línea. Es lo que el médico elige en el informe.'}
        valorInicial={opcionesATexto(campo.options)}
        rows={4}
        onTexto={(t) => onChange({ options: textoAOpciones(t) })}
      />
    );
  } else if (tipo === 'date') {
    const comp = campo.computed;
    contenido = (
      <div className="space-y-2">
        <label className="flex items-center gap-2 text-xs text-slate-700">
          <input type="checkbox" checked={Boolean(campo.permite_no_recuerda)} onChange={(e) => onChange({ permite_no_recuerda: e.target.checked })} />
          Permitir «No recuerda» (para la FUR u otra fecha que la paciente pueda no recordar)
        </label>
        <div className="grid grid-cols-12 items-end gap-2">
          <div className="col-span-12 sm:col-span-6">
            <label className={LBL}>Cálculo automático</label>
            <select
              value={comp?.tipo || ''}
              onChange={(e) => onChange({ computed: e.target.value ? { tipo: e.target.value, fur: (fechas.find((f) => f.ref !== comp?.fur)?.ref) || fechas[0]?.ref || '' } : undefined })}
              className={INP}
            >
              <option value="">Ninguno</option>
              <option value="fecha_probable_parto">Fecha probable de parto (FUR + 280 días)</option>
            </select>
          </div>
          {comp?.tipo === 'fecha_probable_parto' ? (
            <div className="col-span-12 sm:col-span-6">
              <label className={LBL}>Fecha de última regla</label>
              <select value={comp.fur || ''} onChange={(e) => onChange({ computed: { ...comp, fur: e.target.value } })} className={INP}>
                <option value="">— elegir campo Fecha —</option>
                {fechas.map((f) => <option key={f.ref} value={f.ref}>{f.label}</option>)}
              </select>
            </div>
          ) : null}
        </div>
      </div>
    );
  } else if (tipo === 'sentence') contenido = <ConfigFrase campo={campo} onChange={onChange} />;
  else if (tipo === 'checklist') contenido = <ConfigChecklist campo={campo} onChange={onChange} />;
  else if (tipo === 'table') contenido = <ConfigTabla campo={campo} onChange={onChange} />;
  else if (tipo === 'group') contenido = <ConfigGrupo campo={campo} onChange={onChange} />;
  else if (tipo === 'nota') contenido = <ConfigNota campo={campo} onChange={onChange} />;
  else if (tipo === 'ficha') contenido = <ConfigFicha campo={campo} onChange={onChange} />;
  else if (tipo === 'image') contenido = <ConfigImagen campo={campo} onChange={onChange} />;
  else if (tipo === 'text') contenido = <ConfigCalculo campo={campo} onChange={onChange} fechas={fechas} />;

  if (!contenido) return null;
  return <div className="col-span-12 rounded-lg border border-indigo-100 bg-indigo-50/40 p-2.5">{contenido}</div>;
}
