// Aviso corto que no interrumpe: se cierra solo y no pide ninguna confirmación (para confirmaciones que no son una decisión).

export function avisoCorto(Swal, titulo, { icono = "success", ms = 2200 } = {}) {
  if (!Swal || typeof Swal.fire !== "function") return Promise.resolve();
  return Swal.fire({
    toast: true,
    position: "top-end",
    icon: icono,
    title: titulo,
    showConfirmButton: false,
    timer: ms,
    timerProgressBar: true,
  });
}
