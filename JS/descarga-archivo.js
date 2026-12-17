(() => {
    const enlaces = document.querySelectorAll(".js-descarga");
    const estado = document.getElementById("descarga-estado");
    if (!enlaces.length || !estado || typeof window.fetch !== "function" || !window.URL || typeof window.URL.createObjectURL !== "function") return;

    const mensaje = estado.querySelector(".descarga-mensaje");
    const spinner = estado.querySelector(".descarga-spinner");
    const cerrar = estado.querySelector(".descarga-cerrar");
    let pendientes = 0;
    let fallo = false;
    let temporizador = null;

    cerrar.addEventListener("click", () => { estado.hidden = true; });

    enlaces.forEach((enlace) => {
        enlace.addEventListener("click", (evento) => {
            if (evento.button !== 0 || evento.ctrlKey || evento.metaKey || evento.shiftKey || evento.altKey) return;
            evento.preventDefault();
            if (enlace.dataset.descargando === "true") return;

            if (pendientes === 0) {
                fallo = false;
                estado.hidden = true;
                estado.setAttribute("role", "status");
                mensaje.textContent = "Un momento, estamos preparando tu archivo. Gracias por esperar.";
                spinner.hidden = false;
                cerrar.hidden = true;
                temporizador = window.setTimeout(() => { estado.hidden = false; }, 250);
            }
            pendientes += 1;
            enlace.dataset.descargando = "true";

            window.fetch(enlace.href, {
                credentials: "same-origin",
                headers: { Accept: "*/*" }
            })
                .then((respuesta) => {
                    if (!respuesta.ok) throw new Error("HTTP " + respuesta.status);
                    const disposicion = respuesta.headers.get("Content-Disposition") || "";
                    if (!/\battachment\b/i.test(disposicion)) {
                        throw new Error("La respuesta no corresponde a un archivo descargable.");
                    }
                    return respuesta.blob().then((archivo) => ({ disposicion, archivo }));
                })
                .then(({ disposicion, archivo }) => {
                    if (!archivo.size) throw new Error("El archivo recibido está vacío.");
                    const coincidencia = disposicion.match(/filename="([^"]+)"/i);
                    const descarga = document.createElement("a");
                    const url = window.URL.createObjectURL(archivo);
                    descarga.href = url;
                    descarga.download = coincidencia ? coincidencia[1] : "documento";
                    descarga.hidden = true;
                    window.setTimeout(() => window.URL.revokeObjectURL(url), 1000);
                    document.body.appendChild(descarga);
                    descarga.click();
                    descarga.remove();
                    finalizar(enlace, null);
                })
                .catch((error) => {
                    console.error("No se pudo descargar el archivo:", error);
                    finalizar(enlace, error);
                });
        });
    });

    function finalizar(enlace, error) {
        pendientes -= 1;
        delete enlace.dataset.descargando;
        if (error) {
            fallo = true;
            estado.hidden = false;
            estado.setAttribute("role", "alert");
            mensaje.textContent = "No pudimos descargar el archivo. Comprueba tu conexión e inténtalo de nuevo.";
            spinner.hidden = true;
            cerrar.hidden = false;
        }
        if (pendientes === 0) {
            window.clearTimeout(temporizador);
            temporizador = null;
            if (!fallo) estado.hidden = true;
        }
    }
})();
