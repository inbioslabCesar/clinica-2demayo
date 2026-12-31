import React, { createContext, useCallback, useContext, useEffect, useMemo, useRef, useState } from "react";
import Swal from "sweetalert2";
import { cantidadAlRepetir, cantidadPermitida } from "../utils/cantidadCarrito";
import { aplicarHorarioAItem } from "../utils/horarioCarrito";
import { CARRITO_VACIO, EVENTO_ABRIR_CARRITO, carritoDesdeGuardado, chocaConOtroPaciente, preguntarCarritoOtroPaciente } from "../utils/carritoPaciente";

const STORAGE_KEY = "quote_cart_v1";
const QUOTE_CART_CONTEXT_KEY = "__clinica_quote_cart_context_singleton__";
const globalScope = typeof globalThis !== "undefined" ? globalThis : window;
const QuoteCartContext = globalScope[QUOTE_CART_CONTEXT_KEY] || createContext(null);
if (!globalScope[QUOTE_CART_CONTEXT_KEY]) {
  globalScope[QUOTE_CART_CONTEXT_KEY] = QuoteCartContext;
}

function safeParse(raw) {
  try {
    return JSON.parse(raw);
  } catch {
    return null;
  }
}

function buildItemKey(item) {
  const serviceType = String(item.serviceType || "otros").toLowerCase();
  const medicoKey = [
    Number(item.medicoId || item.medico_id || 0),
    String(item.medicoNombre || item.medico_nombre || ""),
  ].join("::");
  const packageKey = ["paquete", "perfil"].includes(serviceType)
    ? [
        Number(item.packageId || item.serviceId || 0),
        String(item.packageCode || ""),
        String(item.packageType || serviceType),
      ].join("::")
    : "";
  const scheduleKey = [
    String(item.fechaProgramada || item.fecha_programada || ""),
    String(item.horaProgramada || item.hora_programada || ""),
  ].join("::");
  const consultaKey = serviceType === "consulta"
    ? [
        Number(item.consultaId || 0),
        Number(item.consultaMedicoId || 0),
        item.consultaFecha || "",
        item.consultaHora || "",
        item.consultaTipoConsulta || "",
      ].join("::")
    : "";

  return [
    serviceType,
    item.serviceId || "na",
    Number(item.unitPrice || 0).toFixed(2),
    item.presentation || "default",
    item.derivado ? "derivado" : "no-derivado",
    item.derivado ? (item.tipoDerivacion || "") : "",
    item.derivado ? Number(item.valorDerivacion || 0).toFixed(2) : "0.00",
    item.derivado ? (item.laboratorioReferencia || "") : "",
    medicoKey,
    packageKey,
    scheduleKey,
    consultaKey,
  ].join("::");
}

function normalizeCartItem(raw) {
  const normalized = {
    key: buildItemKey(raw),
    serviceType: raw.serviceType || "otros",
    serviceId: raw.serviceId || null,
    description: raw.description || "Item",
    unitPrice: Number(raw.unitPrice || 0),
    quantity: Number(raw.quantity || 1),
    presentation: raw.presentation || "default",
    source: raw.source || raw.serviceType || "otros",
    derivado: Boolean(raw.derivado),
    tipoDerivacion: raw.tipoDerivacion || "",
    valorDerivacion: Number(raw.valorDerivacion || 0),
    laboratorioReferencia: raw.laboratorioReferencia || "",
    fechaProgramada: raw.fechaProgramada || raw.fecha_programada || "",
    horaProgramada: raw.horaProgramada || raw.hora_programada || "",
    // Metadata de consulta (solo para serviceType=consulta)
    consultaMedicoId: raw.consultaMedicoId || null,
    consultaFecha: raw.consultaFecha || "",
    consultaHora: raw.consultaHora || "",
    consultaTipoConsulta: raw.consultaTipoConsulta || "",
    consultaId: raw.consultaId || null,
    medicoId: raw.medicoId || raw.medico_id || null,
    medicoNombre: raw.medicoNombre || raw.medico_nombre || "",
    packageId: raw.packageId || null,
    packageCode: raw.packageCode || "",
    packageType: raw.packageType || "",
    componentes: Array.isArray(raw.componentes) ? raw.componentes : [],
    cotizacionId: raw.cotizacionId || null,
    observacionProgramacion: raw.observacionProgramacion || raw.observacion_programacion || "",
    adicionalAutorizado: Boolean(raw.adicionalAutorizado || raw.adicional_autorizado),
    // El médico no tiene horario regular ese día: no se pregunta "fuera de horario" al registrar (igual que una consulta espontánea).
    sinHorarioMedico: Boolean(raw.sinHorarioMedico),
  };
  normalized.quantity = Math.max(1, normalized.quantity);
  return normalized;
}

function leerCarritoGuardado() {
  return carritoDesdeGuardado(safeParse(sessionStorage.getItem(STORAGE_KEY)), Date.now(), (item) => buildItemKey(item || {}));
}

export function QuoteCartProvider({ children }) {
  const cartRef = useRef(null);
  if (cartRef.current === null) cartRef.current = leerCarritoGuardado();
  const [cart, setCartState] = useState(cartRef.current);
  // Todas las operaciones parten del último carrito (no de un render anterior), así se puede limpiar y agregar en seguida.
  const setCart = useCallback((actualizar) => {
    const siguiente = typeof actualizar === "function" ? actualizar(cartRef.current) : actualizar;
    cartRef.current = siguiente;
    setCartState(siguiente);
  }, []);

  useEffect(() => {
    sessionStorage.setItem(STORAGE_KEY, JSON.stringify({ ...cart, savedAt: Date.now() }));
  }, [cart]);

  const clearCart = useCallback(() => {
    setCart({ ...CARRITO_VACIO });
    if (typeof window !== "undefined") {
      window.dispatchEvent(new CustomEvent("quote-cart-cleared"));
    }
  }, []);

  const setPatient = useCallback((patientId, patientName, patientDni = "") => {
    const numericPatientId = Number(patientId);
    const normalizedPatientId = Number.isFinite(numericPatientId) && numericPatientId >= 0
      ? numericPatientId
      : null;
    setCart((prev) => ({
      ...prev,
      patientId: normalizedPatientId,
      patientName: String(patientName || "").trim(),
      patientDni: String(patientDni || prev.patientDni || "").trim(),
    }));
  }, []);

  // Agrega servicios al carrito y devuelve true si quedaron agregados. Si el carrito ya tiene servicios de OTRO paciente, pregunta
  // qué hacer (limpiar y continuar / ver el carrito) en lugar de ignorar el pedido en silencio.
  const addItems = useCallback(async (payload) => {
    const { patientId, patientName, patientDni, items } = payload || {};

    const numericPatientId = Number(patientId);
    const normalizedPatientId = Number.isFinite(numericPatientId) && numericPatientId >= 0 ? numericPatientId : null;
    const normalizedPatientName = String(patientName || "").trim();
    const normalizedPatientDni = String(patientDni || "").trim();

    if (normalizedPatientId === null || !Array.isArray(items) || items.length === 0) return false;

    if (chocaConOtroPaciente(cartRef.current, normalizedPatientId)) {
      const decision = await preguntarCarritoOtroPaciente(Swal, cartRef.current);
      if (decision === "ver") {
        window.dispatchEvent(new CustomEvent(EVENTO_ABRIR_CARRITO));
        return false;
      }
      if (decision !== "limpiar") return false;
      setCart({ ...CARRITO_VACIO });
      window.dispatchEvent(new CustomEvent("quote-cart-cleared"));
    }

    setCart((prev) => {
      const map = new Map();
      for (const it of prev.items) {
        map.set(it.key, { ...it });
      }

      for (const raw of items) {
        const normalized = normalizeCartItem(raw);

        if (map.has(normalized.key)) {
          const old = map.get(normalized.key);
          // Servicios de cantidad fija (consulta, ecografía, laboratorio…): agregarlos de nuevo no sube la cantidad.
          old.quantity = cantidadAlRepetir(old.serviceType, old.quantity, normalized.quantity);
          old.description = old.description || normalized.description;
          old.medicoId = old.medicoId || normalized.medicoId || null;
          old.medicoNombre = old.medicoNombre || normalized.medicoNombre || "";
          old.consultaMedicoId = old.consultaMedicoId || normalized.consultaMedicoId || null;
          old.consultaFecha = old.consultaFecha || normalized.consultaFecha || "";
          old.consultaHora = old.consultaHora || normalized.consultaHora || "";
          old.consultaTipoConsulta = old.consultaTipoConsulta || normalized.consultaTipoConsulta || "";
          old.consultaId = old.consultaId || normalized.consultaId || null;
          old.fechaProgramada = old.fechaProgramada || normalized.fechaProgramada || "";
          old.horaProgramada = old.horaProgramada || normalized.horaProgramada || "";
          map.set(normalized.key, old);
        } else {
          map.set(normalized.key, normalized);
        }
      }

      return {
        patientId: normalizedPatientId,
        patientName: normalizedPatientName || prev.patientName || "",
        patientDni: normalizedPatientDni || prev.patientDni || "",
        items: Array.from(map.values()),
      };
    });
    return true;
  }, [setCart]);

  const replaceCart = useCallback((payload) => {
    const {
      patientId,
      patientName,
      patientDni,
      items,
    } = payload || {};

    const numericPatientId = Number(patientId);
    const normalizedPatientId = Number.isFinite(numericPatientId) && numericPatientId >= 0
      ? numericPatientId
      : null;
    const normalizedPatientName = String(patientName || "").trim();
    const normalizedPatientDni = String(patientDni || "").trim();

    if (normalizedPatientId === null || !Array.isArray(items)) return;

    const normalizedItems = items.map((raw) => normalizeCartItem(raw));
    setCart({
      patientId: normalizedPatientId,
      patientName: normalizedPatientName,
      patientDni: normalizedPatientDni,
      items: normalizedItems,
    });
  }, []);

  const removeItem = useCallback((key) => {
    setCart((prev) => {
      const items = prev.items.filter((it) => it.key !== key);
      // Sin servicios el carrito no pertenece a nadie (evita el "carrito fantasma" con paciente y sin servicios).
      return items.length === 0 ? { ...CARRITO_VACIO } : { ...prev, items };
    });
  }, []);

  const updateQuantity = useCallback((key, quantity) => {
    const qty = Math.max(1, Number(quantity || 1));
    setCart((prev) => ({
      ...prev,
      items: prev.items.map((it) => (it.key === key ? { ...it, quantity: cantidadPermitida(it.serviceType, it.quantity, qty) } : it)),
    }));
  }, []);

  // Cambia fecha y hora de uno o varios servicios del carrito (por su clave).
  const updateItemsSchedule = useCallback((keys, fecha, hora) => {
    const claves = new Set(Array.isArray(keys) ? keys : [keys]);
    setCart((prev) => ({
      ...prev,
      items: prev.items.map((it) => (claves.has(it.key) ? aplicarHorarioAItem(it, fecha, hora) : it)),
    }));
  }, [setCart]);

  const total = useMemo(() => {
    return cart.items.reduce((acc, it) => acc + Number(it.unitPrice || 0) * Number(it.quantity || 0), 0);
  }, [cart.items]);

  const count = useMemo(() => cart.items.reduce((acc, it) => acc + Number(it.quantity || 0), 0), [cart.items]);

  const value = useMemo(() => ({
    cart,
    total,
    count,
    clearCart,
    setPatient,
    addItems,
    replaceCart,
    removeItem,
    updateQuantity,
    updateItemsSchedule,
  }), [cart, total, count, clearCart, setPatient, addItems, replaceCart, removeItem, updateQuantity, updateItemsSchedule]);

  return <QuoteCartContext.Provider value={value}>{children}</QuoteCartContext.Provider>;
}

// eslint-disable-next-line react-refresh/only-export-components
export function useQuoteCart() {
  const ctx = useContext(QuoteCartContext);
  if (!ctx) {
    throw new Error("useQuoteCart must be used inside QuoteCartProvider");
  }
  return ctx;
}
