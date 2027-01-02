# 10 — Protocolo y registro de pruebas (CP01–CP13) y piloto

Este documento manda sobre **cómo se ejecuta cada caso de prueba y dónde queda su resultado**. Cada caso tiene su criterio de aceptación, su procedimiento paso a paso, la evidencia que lo prueba (qué línea de log, qué pantalla del CMS) y una planilla de registro que se completa en cada corrida. Un caso cuenta como ejecutado cuando su planilla tiene las repeticiones indicadas y un veredicto, no antes.

Las pruebas de carga (CP11, CP12) las corre el simulador de `tools/simulador/` y dejan su informe en `pruebas/`. Acá sólo se registra el resumen y el enlace.

---

## 1. Estado

| Caso | Criterio | Necesita ver la pantalla | Estado |
|---|---|---|---|
| CP01 | Publicación y sincronización en < 60 s | No | ✅ 10 de 10, versión final: ≤ 2,3 s (05/11/2026). Versión nueva: ≤ 2,54 s (31/12/2026) |
| CP02 | Segmentación por pantalla, ubicación y edificio | No (necesita 2 reproductores) | Sin ejecutar |
| CP03 | Orden de prioridad | No | ✅ 2 de 2 vueltas, versión final: 6 pasos correctos (05/11/2026). Versión nueva: igual (31/12/2026) |
| CP04 | Alerta global con sonido, < 2 s (p95) | La latencia no; el sonido sí | ✅ 10 de 10, versión final: ≤ 0,3 s (05/11/2026); el sonido, oído el 28/10/2026 en 5 de 5. Versión nueva: ≤ 1,0 s, medido con segundos enteros (31/12/2026) |
| CP05 | Corte de red sin interrupción | No (se ve en el log) | ✅ 3 de 3, versión final (06/11/2026). Versión nueva: 3 de 3 (31/12/2026) |
| CP06 | Resincronización tras el corte, < 60 s | No | ✅ 3 de 3, versión final: 3,7–11,1 s (06/11/2026). Versión nueva: 5,4–25,2 s (31/12/2026) |
| CP07 | Descarga interrumpida o archivo alterado no entra a caché | No | ✅ Versión final: alterado 3 de 3 (06/11/2026), descarga interrumpida 2 de 2 (27/11/2026). Versión nueva: igual (31/12/2026) |
| CP08 | Desconexión abrupta visible en el panel | No | ✅ 6 de 6, versión final: 123–166 s (27/11/2026). Versión nueva: 118–206 s (31/12/2026) |
| CP09 | Solicitud o mensaje sin credenciales, rechazado | No | ✅ 7 vectores × 5 repeticiones, versión final (27/11/2026). Versión nueva: igual (31/12/2026) |
| CP10 | Encendido y apagado programado | **Sí** | ✅ Monitor Philips: apagado, encendido y brillo real al 30 % (28/10/2026). Smart TV sin CEC: corte de señal, encendido solo y brillo por software (29/12/2026). Falta un TV con CEC |
| CP11 | Carga con 50 simulados: error < 1 %, API < 500 ms (p95) | No | ✅ Cumple en la VM que ensaya el servidor: 0 %, p95 84 ms (04/12/2026). Versión de cierre: 0 %, p95 64 ms (02/01/2027). Antes, en desarrollo (13/10) |
| CP12 | Alerta simultánea a 100 simulados, < 5 s | No | ✅ Cumple en la VM que ensaya el servidor: el último a 0,05 s (04/12/2026). Versión de cierre: 0,04 s (02/01/2027). Antes, en desarrollo (13 y 15/10) |
| CP13 | Usabilidad: evaluación heurística sin problemas de severidad 3 o 4 sin resolver | — (inspección, sin usuarios) | ✅ 15/12/2026: el único de severidad 3 (H1) se corrigió, y la segunda pasada no encontró ninguno de severidad 3 o 4. `pruebas/2026-12-15_evaluacion_heuristica.md` |

### 1.1. Lo que falta y de qué depende

Todo lo que se podía probar con una Pi, el monitor Philips y la PC ya está hecho. Lo que queda depende de algo que no está a mano. Cada fila dice qué hace falta conseguir y cómo se corre cuando esté.

| Pendiente | Qué hace falta | Cómo se corre | Qué se registra |
|---|---|---|---|
| ~~**CP02** — segmentación~~ **Hecha el 15/12/2026** con reproductores de prueba (§3, CP02) | — | — | — |
| **CP10 con un TV con CEC** — apagado por CEC (con un TV sin CEC, por corte de señal: hecho el 29/12/2026) | El TV del piloto, con HDMI-CEC activado en su menú (Anynet+ en Samsung, Bravia Sync en Sony, SimpLink en LG) | En la instalación del piloto: §5.4, paso 6. Con un TV sin CEC (corte de señal), en la prueba final: §7.7 | Si apagó por CEC o cortando la señal (lo dice el journal), si volvió a encenderse a la hora y cómo se vio el brillo |

**Lo que queda de diciembre** (etapas 0 a 9 y el cierre del plan), en una sola corrida en la Pi real con la VM: §7.

Lo que no es una prueba está en `README.md` §6, ordenado según el Informe.

### 1.2. Repetición sobre la versión final, por log

Las corridas de §4 son de octubre. En noviembre cambió cómo dibuja el reproductor (`06`, ventana propia), así que hay que repetirlas antes de cerrar el Informe. **Hecho dos veces:** sobre `2714363` en noviembre, con el CMS en la PC, y sobre `a11a8cd` el 30 y 31/12/2026, con la VM (§4), después de los cambios de diciembre en el cliente. **Se hace sin mirar la pantalla:** alcanza con SSH por Tailscale y el espejo apagado, que satura la Pi. Cada corrida se anota como "verificado por log" (§2.1).

| Caso | Cómo | Qué se ve en el log | Qué queda sin ver |
|---|---|---|---|
| CP01 | Editar y Guardar en el CMS, 10 veces, con 35 s o más entre una y otra | `Sync OK` y `Reproduciendo` del contenido | El texto en la pantalla |
| CP03 | Los 6 pasos de §3, 2 vueltas | `programacion=` y `Reproduciendo` | — |
| CP04 | Activar y Desactivar, 10 veces | `Alerta de emergencia recibida`, `ALERTA:` y el intento de sonido | Si la imagen se ve y si suena |
| CP05 y CP06 | `bash /opt/spui/pruebas/cp05_06.sh`, 3 veces | La tabla y el veredicto del script | — |
| CP07 | `bash /opt/spui/pruebas/cp07.sh alterado` ×3 y `descarga` ×2 | El veredicto del script | — |
| CP08 | `bash /opt/spui/pruebas/cp08.sh colgado` ×3 y `red` ×3 | Las horas del script | — |
| CP09 | `sudo /opt/spui/venv/bin/python3 /opt/spui/pruebas/cp09.py` | Los vectores y el veredicto | — |
| R1 | Pasos de "Complementaria R1" | `Usando caché de sync` y `Hora confirmada` | La fecha en la cabecera del cronograma |

**CP10 no se repite por log:** el log dice qué se decidió, pero el caso prueba que la pantalla se apague y vuelva. Queda para cuando alguien pueda mirarla.

**Por Tailscale** las latencias de CP01 y CP04 incluyen ese túnel. Se anota la red en cada planilla: si cumplen así, cumplen con margen, y en el piloto se miden en la red real.

---

## 2. Reglas comunes

### 2.1. Condiciones de cada corrida

Cada planilla registra:

- **Fecha y hora.**
- **Versión en la Pi:** la que muestra el log al arrancar (`SPUI Client iniciado (versión <commit> <fecha>)`). Sale del `/opt/spui/VERSION` que escribe `deploy.ps1`.
- **Salida de la Pi:** monitor o TV conectado, o **sin pantalla**.
- **Red:** la misma LAN que el CMS o el campus.

**Sin pantalla conectada** el reproductor puede entrar en modo simulación (`Modo SIMULACIÓN (sin salida de pantalla)` en el log). En ese modo registra con `[SIM] imagen: …`, `[SIM] video: …` lo que mostraría, sin dibujarlo. Las decisiones (qué se muestra, cuándo llega cada mensaje, qué pasa sin red) son las mismas, así que los casos marcados "No" en §1 valen igual. Hay que anotarlo en la planilla como "verificado por log, sin pantalla".

### 2.2. Relojes

Los casos que miden latencia comparan la hora del log del CMS con la hora del log de la Pi. Antes de medir, los dos relojes tienen que estar sincronizados:

```bash
# En la Pi: "System clock synchronized: yes"
timedatectl
```

```powershell
# En la PC: "Origen" distinto de "Local CMOS Clock" y desviación chica
w32tm /query /status
```

Si alguno no está sincronizado, la latencia medida no vale: se anota y se mide igual sólo como referencia.

### 2.3. Dónde mirar

| Qué | Dónde |
|---|---|
| Log de la Pi, con milisegundos | `journalctl -u spui -o short-precise --since "HH:MM"` (en vivo: `-f`). Cada línea del cliente trae además su propia hora con milisegundos (`2026-10-19 10:00:00,123`) |
| Log del CMS | `var/log/spui/dev.log` del monorepo (en producción, `prod.log`) |
| Log del daemon MQTT | La consola o el log del servicio `spui-telemetria` (`spui:mqtt:subscribe`) |
| Estado en el panel | CMS → Reproductores (columna de conexión) y Dashboard |

### 2.4. Repeticiones y métricas

- Latencias: **10 repeticiones**. Con 10 muestras, el p95 es prácticamente el máximo, así que se informa el **máximo** como valor conservador, además de la mediana.
- Casos de sí/no: las repeticiones que indica cada caso. Una sola falla alcanza para que no cumpla.
- Límite de sync: el CMS acepta **4 syncs por minuto por reproductor** (`config/packages/rate_limiter.yaml`). Las repeticiones que disparan un sync van separadas al menos **35 s**. Si no, la medición choca con un 429 en vez de medir el sistema.

### 2.5. Scripts de la Pi

Las pruebas que se hacen en la Pi tienen un script en `pi-client/pruebas/`. `deploy.ps1` los copia a `/opt/spui/pruebas/`. Imprimen la planilla y el veredicto listos para pegar en §4.

| Caso | Comando, en la Pi |
|---|---|
| CP05 y CP06 | `bash /opt/spui/pruebas/cp05_06.sh [segundos]` |
| CP07 | `bash /opt/spui/pruebas/cp07.sh alterado` · `bash /opt/spui/pruebas/cp07.sh descarga` |
| CP08 | `bash /opt/spui/pruebas/cp08.sh colgado` · `bash /opt/spui/pruebas/cp08.sh red` |
| CP09 | `sudo /opt/spui/venv/bin/python3 /opt/spui/pruebas/cp09.py` |

Se corren con `bash` porque `scp` desde Windows no conserva el permiso de ejecución.

---

## 3. Casos

### CP01 — Publicación y sincronización (< 60 s)

**Qué prueba.** Un cambio guardado en el CMS llega al reproductor en menos de 60 s. El camino normal es el aviso `sync_ahora` por MQTT seguido de un sync HTTP. El camino de respaldo es el sync periódico.

**Procedimiento.**
1. Dejar el log de la Pi en vivo: `journalctl -u spui -f -o short-precise`.
2. En el CMS, editar un contenido de la playlist que muestra la pantalla de la Pi (por ejemplo, el texto de un contenido de tipo texto) y **Guardar**. Anotar la hora.
3. Esperar en el log de la Pi `MQTT: sync inmediato pedido (motivo=…)` y luego `Sync OK (…)`.
4. Comprobar en el log que se reproduce la versión nueva: `Reproduciendo [texto] "<título>"` o `[SIM] texto: <texto nuevo>`.
5. Repetir 10 veces, con 35 s o más entre una y otra.

**Medida.** Desde `MQTT comando publicado.` en `dev.log` hasta `Sync OK` en la Pi. El aviso se demora a propósito entre 0 y 2 s al azar.

**Con la VM** (producción), el registro del CMS no tiene esa línea: el momento del Guardar sale del registro de acceso de Apache, en segundos enteros (`sudo sh -c "grep -h 'POST /Intranet/public/spui/contenidos/[0-9]*/editar' /var/log/apache2/*access*.log" | tail -12`), y la latencia medida es un tope. **Los 35 s entre uno y otro no son opcionales:** con menos, el límite de 4 sincronizaciones por minuto junta varios cambios en uno y la repetición no vale.

**Variante sin MQTT** (1 repetición, opcional). Detener el listener no es posible sin detener el cliente, así que esta variante se hace cuando corresponda C2: con el broker inaccesible para la Pi, el cambio tiene que llegar en el próximo sync periódico (el intervalo configurado en el reproductor).

| # | Hora Guardar | `MQTT comando publicado` | `Sync OK` en la Pi | Latencia | Contenido nuevo en el log |
|---|---|---|---|---|---|
| 1 | | | | | |

### CP02 — Segmentación por pantalla, ubicación y edificio

**Qué prueba.** Una regla de Programación con alcance de pantalla, ubicación o edificio la recibe sólo la pantalla que corresponde.

**Cómo se prueba sin una segunda Pi** (decisión del 15/12/2026). Qué regla le toca a cada pantalla lo decide el CMS cuando el reproductor pide `/sync`. La Pi sólo muestra lo que recibe, y eso ya lo prueban CP01 y CP03. Entonces se comprueba con reproductores de prueba que piden `/sync` de verdad, con su propia clave, contra el CMS real.

**La herramienta:** `tools/simulador/sim.php segmentacion`. Hace todo sola y no toca los datos reales:
1. **Crea** dos edificios, tres ubicaciones y cuatro pantallas con su reproductor, todo marcado `[SEG]`:
   - Edificio A, ubicación A1: pantallas P1 y P2;
   - Edificio A, ubicación A2: pantalla P3;
   - Edificio B, ubicación B1: pantalla P4.
2. **Crea cuatro reglas** «Todo el día», vigentes sólo hoy:
   - para la pantalla P1, prioridad 40;
   - para la ubicación A1, prioridad 30;
   - para el edificio A, prioridad 20;
   - para todas las pantallas, prioridad 10.
3. **Pide `/sync`** con la clave de cada reproductor y anota qué regla recibió.
4. **Borra todo** lo que creó, aunque algo falle, y revoca las credenciales MQTT de los reproductores de prueba.

**Por qué alcanza con una corrida:** las prioridades están escalonadas a propósito. Si una regla le llegara a una pantalla que no le corresponde, esa pantalla recibiría la regla equivocada, porque la intrusa siempre tiene más prioridad que la esperada. Que cada una reciba la suya prueba a la vez que llega a quien debe y que no se filtra a las demás.

**Cómo se corre:**
- **En la PC de desarrollo** (WAMP prendido), desde `C:\wamp64\www\intranet\apps\spui`:
  ```powershell
  php tools/simulador/sim.php segmentacion
  ```
- **En la VM** (`ssh <usuario>@<vm>`), con la dirección completa del CMS:
  ```bash
  cd /var/www/html/Intranet/apps/spui
  sudo -u www-data php tools/simulador/sim.php segmentacion --base=https://<nombre_vm>.<tailnet>.ts.net/Intranet/public
  ```

**Qué tiene que salir:** `"resultado": "OK"` y esta tabla, con `OK` en las cuatro filas:

| Pantalla | Regla esperada | Por qué |
|---|---|---|
| P1 (A / A1) | pantalla P1 | Le aplican las cuatro; gana la de pantalla (40) |
| P2 (A / A1) | ubicación A1 | La de P1 no es suya; gana la de su ubicación (30) |
| P3 (A / A2) | edificio A | No es de A1; gana la de su edificio (20) |
| P4 (B / B1) | global | No es del edificio A; sólo le aplica la global (10) |

Al final dice `"limpieza": "hecha"`. Si se corta a mitad de camino (por ejemplo, con Ctrl+C), pueden quedar datos `[SEG]`: se borran desde el panel (Edificios `[SEG] Edificio A` y `[SEG] Edificio B`, con sus ubicaciones, pantallas y reproductores).

**Resultado:**

| Fecha | Dónde | Resultado |
|---|---|---|
| 15/12/2026 | PC de desarrollo | ✅ Las cuatro pantallas recibieron su regla; limpieza hecha |

### CP03 — Orden de prioridad

**Qué prueba.** El orden de §4 de `06_funcionamiento_del_sistema.md`: alerta activa → programación vigente de mayor prioridad → playlist de fallback de la pantalla → pantalla de espera.

**Procedimiento.** Cada paso se comprueba en el log de la Pi tras el sync (`Sync OK … programacion=<id> alerta=<id>` y las líneas `Reproduciendo` o `[SIM]`):

1. **Sin reglas ni fallback:** `[FALLBACK] Sin programación — se muestra la pantalla de espera`.
2. **Sólo la playlist de fallback de la pantalla:** se reproduce esa playlist; `programacion=None`.
3. **Una regla vigente A, prioridad 5, con la playlist P1:** `programacion=<A>` y contenidos de P1.
4. **Se suma una regla vigente B, prioridad 10, con P2, en la misma franja:** `programacion=<B>` y contenidos de P2.
5. **Se desactiva B:** vuelve a A.
6. **Se activa una alerta dirigida a la pantalla:** `MQTT: Alerta de emergencia recibida` y `ALERTA: <título>`. Al desactivarla, `Alerta desactivada — volviendo a programación normal` y vuelve a A.

Cada paso es una repetición. Se corre la secuencia completa 2 veces.

| Paso | Configuración | Esperado | Línea del log | ¿Cumple? |
|---|---|---|---|---|
| 1 | Sin reglas ni fallback | Pantalla de espera | | |

### CP04 — Alerta global con sonido (< 2 s, p95)

**Qué prueba.** Desde que se presiona **Activar** en una alerta de alcance "Todas" hasta que la Pi la recibe, menos de 2 s. Además, que suene.

**Procedimiento.**
1. Relojes sincronizados (§2.2). Log de la Pi en vivo.
2. En el CMS, crear una alerta de prueba con alcance Todas, sin vencimiento. **Activar** y anotar la hora.
3. En la Pi: `MQTT: Alerta de emergencia recibida — id=<id>` y luego `ALERTA: <título>`. Sin pantalla aparecen además `[SIM] ALERTA (imagen compuesta)` y `[SIM] sonido de alerta`.
4. **Desactivar.** En la Pi: `MQTT: Alerta desactivada.`
5. Repetir 10 veces.

**Medida.** Desde `MQTT alerta publicada. {"accion":"activada"…}` en `dev.log` hasta `Alerta de emergencia recibida` en la Pi. El tiempo que tarda Activar en responder se anota aparte.

**Con la VM** (producción), sin esa línea en el registro del CMS: el momento del Activar sale del registro de acceso de Apache (`…/alertas/[0-9]*/activar`), y la Pi anota su propia demora en el Historial (`SELECT ocurrido_en, JSON_EXTRACT(datos,'$.demora_seg') FROM evento_reproductor WHERE tipo = 'alerta' …`), las dos en segundos enteros: es un tope. La Pi manda el Historial antes de cada heartbeat, así que la última demora puede tardar un minuto en aparecer.

**El sonido** (que salga por el HDMI y se escuche) **necesita la pantalla.** Sin ella sólo se comprueba en el log que se intentó reproducir. Va en una columna aparte, que se completa el día que haya monitor.

| # | `alerta publicada` (CMS) | `Alerta recibida` (Pi) | Latencia | Desactivación recibida | Sonido (oído) |
|---|---|---|---|---|---|
| 1 | | | | | |

### CP05 y CP06 — Corte de red sin interrupción y resincronización (< 60 s)

**Qué prueban.**
- **CP05:** sin red hacia el CMS y el broker, la Pi sigue mostrando lo que tenía en caché, sin errores.
- **CP06:** al volver la red, se resincroniza en menos de 60 s.

**Script:** `bash /opt/spui/pruebas/cp05_06.sh [segundos]` (300 por defecto). Corta, espera, restaura, espera el `Sync OK` y saca la tabla y el veredicto del log.

**Cómo corta la red sin perder el SSH** (`pruebas/red.sh`):
- No apaga la interfaz. Con `nft`, bloquea sólo las conexiones salientes de la Pi hacia las IPs del CMS y del broker, en los puertos 80, 443, 1883 y 8883. Las respuestas del SSH salen del puerto 22 y no se tocan, aunque vengan de la misma PC que el CMS.
- Cada corte programa su propia restauración con un temporizador de systemd. Si el script se corta o se cae la sesión, la red vuelve sola. Un reinicio de la Pi también la borra.
- A mano: `sudo nft delete table inet spui_prueba`.

**Antes de correrlo**, en el CMS:
- **El intervalo de sync del reproductor en 1 minuto.** El cliente recién nota el corte en su próximo ciclo: con 5 minutos podría no llegar a reintentar.
- **Una playlist con dos ítems o más con duración** (imagen y video). Un único contenido permanente no vuelve a registrarse en el log, y el script no tendría evidencia de que siguió reproduciendo.

**Qué mira el script:**
- **CP05 cumple** si después del corte el cliente usó la caché (`Usando caché de sync`), registró reproducciones y no hubo errores (`No hay una copia válida`, `Archivo no cacheado y sin red`, `Traceback`, `Error reproduciendo`).
- **El jitter:** el reintento sin red es cada 30 ± 10 s más ~3 s del chequeo de red, sin importar qué se esté mostrando: desde el 24/10/2026 el sync corre en su propio hilo y no espera a que termine la vuelta de la playlist. Los intervalos tienen que variar entre ~23 y ~43 s; si son todos iguales, el cliente corre código anterior al 15/10. Desde el 21/12/2026 el heartbeat, cuando falla, también consulta la caché (para anotar el corte en el Historial) y escribe la misma línea: el script cuenta las dos, y aparecen además intervalos cortos, de pocos segundos. No es un error; lo que importa es que no sean todos iguales.
- **CP06 cumple** con un `Sync OK` en menos de 60 s desde la restauración. Por diseño es como mucho ~43 s: el próximo reintento más el chequeo.

**Repeticiones:** 3.

| # | Corte | Primer uso de caché | Intervalos (s) | Reproducciones / errores | CP05 | CP06 latencia | CP06 |
|---|---|---|---|---|---|---|---|
| 1 | | | | | | | |

### CP07 — Descarga interrumpida o archivo alterado no entra a caché

**Qué prueba.** Un archivo incompleto o modificado nunca se reproduce. El caché vive en `SPUI_CACHE_DIR` de `/etc/spui/spui.env`. `install.sh` lo deja en `/var/cache/spui`, así que los archivos están en `/var/cache/spui/media/`.

**A. Archivo alterado:** `bash /opt/spui/pruebas/cp07.sh alterado`, 3 repeticiones.
1. El script ofrece los archivos de la playlist que se está mostrando. Fuera de ella, un archivo no se revisa.
2. Le agrega un byte y espera (hasta 15 min) la línea `Archivo del caché alterado o incompleto (hash distinto): <archivo> — se descarta.` y que la descarga nueva termine. Suele llegar con el próximo sync, sin esperar a que le toque reproducirse.
3. Al final compara el SHA-256 del archivo con el que tenía antes de alterarlo: tienen que coincidir.

**B. Descarga interrumpida:** `bash /opt/spui/pruebas/cp07.sh descarga <archivo>`, 2 repeticiones, con un video de la playlist que tarde más de unos segundos en bajar.
1. El script altera el archivo, y el cliente lo descarta y lo vuelve a bajar en el próximo sync. Sin `<archivo>`, hay que subir un video grande al CMS y agregarlo a la playlist mientras el script espera.
2. Apenas aparece `Descargando media: <archivo>`, el script corta la red y comprueba que el archivo **no** quedó con su nombre final. A lo sumo queda el `.part`, y si la descarga falló el cliente lo borra.
3. Después de 60 s restaura y espera hasta 10 min a que el archivo esté completo y con el hash que indica el último sync. No alcanza con que exista el nombre.
4. Si el nombre final aparece durante el corte, la prueba no vale y hay que repetirla sin tocar ese archivo. Si bajó antes del corte, repetir con uno más grande.

Cubierto además por los tests de `pi-client/tests/`.

| # | Variante | Archivo | Evidencia | ¿Se usó la copia mala? | ¿Cumple? |
|---|---|---|---|---|---|
| 1 | A | | | | |

### CP08 — Desconexión abrupta visible en el panel

**Qué prueba.** Si un reproductor cae sin aviso, el panel lo muestra como desconectado.

**Cuánto se espera.**
- El estado del panel se calcula **sólo por el heartbeat HTTP** (`SPUI_UMBRAL_CONEXION_SEG`, 150 s). El mantenimiento del daemon lo marca cada 60 s.
- Por eso lo esperable es **entre 150 y 210 s desde el último heartbeat**, que fue como mucho 60 s antes de la caída.
- El aviso de caída del broker (LWT) llega mucho antes y queda registrado en el log del daemon (`LWT: caída detectada por el broker`). El panel no lo usa a propósito (`Reproductor.php`, comentario de `marcarLwtOffline()`).

**Script:** `bash /opt/spui/pruebas/cp08.sh colgado|red`, con el panel de Reproductores abierto en la PC. El script toma las horas. Vos refrescás el panel y apretás Enter cuando cambia el estado: primero a Desconectado y, después de restaurar, a Conectado. Una demora de menos de 60 s la marca como sospechosa: con el umbral de 150 s es imposible, así que seguramente se apretó Enter antes de tiempo.

**Dos variantes**, 3 repeticiones cada una:
- **`colgado`:** congela el proceso (`SIGSTOP`) y después lo libera (`SIGCONT`). Las conexiones quedan abiertas, pero sin heartbeats, como un equipo colgado.
- **`red`:** el bloqueo de CP05 con `drop` en lugar de `reject`. Los paquetes se pierden sin respuesta, que es lo que ve el CMS cuando se desenchufa la Pi o se cae el Wi-Fi. El broker se entera por el keepalive (60 s × 1,5).

No se usa matar el proceso: el servicio tiene `Restart=always`, y systemd lo levanta a los 10 s, antes de que el panel llegue a notarlo.

| # | Variante | Caída | LWT (daemon) | Desconectado en el panel | Demora | Volvió a Conectado |
|---|---|---|---|---|---|---|
| 1 | colgado | | | | | |

### CP09 — Solicitud o mensaje sin credenciales, rechazado

**Qué prueba.** Ni la API ni el broker aceptan pedidos sin credenciales válidas, y un reproductor no puede emitir alertas.

**Script:** `sudo /opt/spui/venv/bin/python3 /opt/spui/pruebas/cp09.py [--repeticiones 5]`. Usa la configuración real de la Pi (`/etc/spui/spui.env`) y el mismo `paho-mqtt` del cliente, así que no hace falta instalar `mosquitto-clients`. Se conecta con su propio client id, así que no le corta la sesión al servicio.

| Vector | Esperado |
|---|---|
| Control: API con la clave real | 200 (sirve además para obtener el id del reproductor) |
| API sin clave | 401 |
| API con clave inventada | 401 |
| Media sin clave | 401 |
| MQTT anónimo en el puerto configurado (8883 con TLS) | Rechazado |
| Puerto 1883 sin TLS desde la red (cerrado desde C2, 28/10/2026) | Cerrado (conexión rechazada) |
| MQTT con el usuario del reproductor y una clave incorrecta | Rechazado |
| El reproductor publica en `spui/alertas/emergencia` con sus credenciales reales | No llega: un suscriptor no la recibe |

El último vector manda un mensaje sin `retain` con una marca propia. Si la ACL estuviera mal y pasara, las pantallas lo descartan como "payload desconocido": la prueba no puede disparar una alerta real.

`sin conexión` en el resultado significa que no hubo respuesta: es un problema de red, no un rechazo, y la corrida no vale.

### CP10 — Encendido y apagado programado

**Qué prueba:** que la pantalla se apague y se vuelva a encender sola con el horario energético, no sólo que la Pi lo decida. Por eso se mira la pantalla, no sólo el log.

**Con el monitor Philips (DDC/CI):** hecho (ver §4, registro de corridas).

**Con un TV (HDMI-CEC):** se hace en el piloto, con el TV de la oficina, en la instalación (§5.4, paso 6). Ahí está el paso a paso.

| Fecha | TV (marca y modelo) | Tipo de apagado (`cec` o `senal`) | ¿Se apagó a la hora? | ¿Volvió a encenderse solo? | Cómo se vio el brillo al 30 % | Observaciones |
|---|---|---|---|---|---|---|
| 29/12/2026 | RCA Smart TV Full HD (1920×1080 a 60 Hz, plataforma TCL MT9221), sin HDMI-CEC ni DDC/CI | `senal` | Sí: a las 14:49:01, «sin señal» en el TV | Sí, al volver a horario, sin el control | La Pi oscureció la imagen (el TV no deja bajar su brillo) | En casa, en la prueba final (§7.7) |

### Complementaria R1 — Arranque con la hora atrasada y sin el CMS (por wifi o por cable)

**Qué prueba** (resiliencia de noviembre 2026, `docs/06` §5 "La hora, el TV y los datos viejos"):

- **Con la hora dudosa:** el cliente no apaga la pantalla por horario y muestra lo del caché.
- **Al volver el CMS:** corrige la hora sin tocar el reloj del sistema.

**Por qué así y no desenchufando.** Por wifi o por Tailscale, apagar la red deja sin SSH, y la Pi no vuelve sola. Esta prueba simula lo mismo sin perder la conexión:

- **La hora vieja:** se le saca NTP al sistema y se lo atrasa dos días. Es lo que pasa al arrancar sin internet, porque la Pi no tiene reloj con pila.
- **El CMS caído:** se bloquean sólo el CMS y el broker con `pruebas/red.sh`, igual que en CP05.
- **El arranque:** se reinicia el servicio y no la Pi. Un reinicio de la Pi borraría el corte.

**Con HTTPS hay dos variantes** (desde el 04/12/2026, con el CMS en la VM):

- **Hasta un par de horas atrás** (`-2 hours`): prueba el mecanismo propio. El reloj queda después de la fecha desde la que vale el certificado, y el CMS corrige la hora.
- **Días atrás** (`-2 days`): si el reloj queda antes de la fecha de emisión del certificado, la Pi lo rechaza (`certificate is not yet valid`). No hay sync ni MQTT, así que el CMS no puede corregirla, y recién se recupera con NTP. Es una limitación conocida (`06` §5), no un fallo de la prueba.

**Antes:** que la playlist tenga un cronograma. Si se quiere probar también el horario energético, poné una regla para hoy que, con la hora atrasada, mande apagar.

```bash
# 1. Sin NTP y con la hora dos días atrás
sudo timedatectl set-ntp false
sudo date -s "$(date -d '-2 days' '+%Y-%m-%d %H:%M:%S')"

# 2. Cortar el CMS y el broker (vuelve solo a los 10 minutos)
source /opt/spui/pruebas/red.sh && cortar reject 600

# 3. Arrancar el cliente de cero y mirar el log
sudo systemctl restart spui
journalctl -u spui -f
```

**Qué tiene que pasar:**

- **Sin red:** el log dice `Usando caché de sync` y no aparece `Hora confirmada con el CMS`. La pantalla no se apaga aunque la regla lo mande.
- **El cronograma:** se ve el del caché, con la fecha de dos días atrás en la cabecera. Es la limitación conocida: hasta que el CMS confirme la hora, la Pi no sabe qué día es.

```bash
# 4. Volver a dar el CMS (o esperar los 10 minutos)
restaurar
```

**Después de restaurar:**

- **El log:** en menos de un minuto aparecen `Sync OK`, `El reloj de la Pi difiere 2 días 0 h 0 min de la hora del CMS: se usa la del CMS.` y `Hora confirmada…`.
- **El cronograma:** al volver a su primera página muestra el día correcto.
- **El horario energético:** vuelve a regir.

```bash
# 5. Devolverle NTP al sistema (corrige su reloj solo)
sudo timedatectl set-ntp true
timedatectl   # "System clock synchronized: yes"
```

| Fecha | Sin red: pantalla encendida y caché | Al volver: hora del CMS y día correcto | Observaciones |
|---|---|---|---|
| 04/12/2026, **−2 días**, CMS en la VM con HTTPS | ✅ Pantalla encendida, cronograma del caché con fecha miércoles 2 | ❌ Esperado: `certificate is not yet valid` durante 5 min, la hora no se corrigió. Con NTP, `Sync OK` y `Hora confirmada` en menos de 1 min | La hora vieja sola ya corta el sync, aun con la red andando. Ver §4 |
| 04/12/2026, **−2 horas**, ídem | ✅ `Usando caché de sync`, `ENCENDER pantalla`, sin errores de certificado | ✅ A los 0,3 s de volver la red: `El reloj de la Pi difiere 2 h 0 min de la hora del CMS: se usa la del CMS.` y `Sync OK` | El reloj del sistema siguió en 17:XX hasta NTP, como está previsto |

### Complementaria QR — Conteo de escaneos y destino modificable (RF10)

**Qué prueba:** lo que promete RF10 en la Tabla 4 del Informe:
- cada escaneo se cuenta, y el contador del panel se actualiza en el momento;
- el destino se cambia sin rehacer el código: el mismo código, ya impreso o en pantalla, lleva al destino nuevo;
- un código vencido no redirige a ningún lado.

Se escanea **desde la pantalla del TV**, así se prueba también que la Pi lo dibuja legible. Lleva unos 20 minutos.

#### Antes de empezar: cómo funciona el código y qué hace falta

El QR **no** guarda el destino (la web de la UNRaf, por ejemplo): guarda una dirección del propio CMS, `…/api/spui/qr/<número>/r`, que cuenta el escaneo y recién ahí manda al destino. Por eso el destino se puede cambiar sin rehacer el código. Consecuencias:

1. **El celular tiene que llegar al CMS**, no sólo a internet. Con el CMS en la VM de ensayo, el CMS sólo se alcanza por Tailscale:
   - instalar la app **Tailscale** en el celular (Play Store o App Store);
   - abrirla e iniciar sesión **con la misma cuenta** que la VM y la Pi;
   - dejarla **conectada** (el interruptor de la app en *Connected* / *Conectado*) durante toda la prueba.
2. **El código guarda la dirección por la que estás entrando al panel al crearlo.** Hay que crearlo entrando por la dirección de Tailscale, `https://<nombre_vm>.<tailnet>.ts.net/Intranet/public/spui` (la misma que figura en el journal de la Pi como `API: https://…`, cambiando `api/spui` por `spui`). **No** por `spui-vm.mshome.net`: esa dirección sólo existe en la PC de la VM, y un QR creado desde ahí no abre en ningún celular.
3. **Para el contador en vivo,** el panel tiene que estar abierto en una computadora (no en el mismo celular con el que se escanea), en el modal **Ver** del contenido.

Con el CMS en la PC de desarrollo en lugar de la VM: el celular en la misma red Wi-Fi que la PC y el puerto 80 abierto con `config/servicios/abrir-firewall-desarrollo.ps1` (al terminar, el mismo script con `-Quitar`). En producción alcanza cualquier celular con internet.

#### Preparación (en el panel, desde una computadora, por la dirección de Tailscale)

1. **Crear el código:** **Contenidos → + Nuevo contenido**.
   - Tipo: **QR**.
   - Título: `Prueba QR`.
   - Enlace de destino: `https://www.unraf.edu.ar` (destino **A**).
   - Vence el: **vacío**.
   - Guardar.
2. **Una playlist sólo con ese código:** **Playlists → + Nueva playlist**.
   - Nombre: `Prueba QR`.
   - **Editar ítems** → en la lista de abajo, agregar `Prueba QR` → **Guardar** de esa ventana → **Guardar** de la playlist.
   - Con un solo ítem, la pantalla lo muestra fijo (sin pasar a otro contenido).
3. **Ponerla en la pantalla con una regla temporal:** **Programación → + Nueva regla**.
   - Playlist: `Prueba QR`.
   - Pantallas: **Una pantalla** → la del TV.
   - Horario: **Todo el día**.
   - Vigente desde: hoy. Hasta: **hoy** (así, si te olvidás de borrarla, deja de valer a la medianoche).
   - Días: todos.
   - Prioridad: **100** (más que cualquier otra regla).
   - Guardar. En unos segundos el TV muestra el código, y la regla dice **En horario**.
4. **Abrir el contador:** **Contenidos** → en la tarjeta `Prueba QR`, **Ver**. Abajo dice **Escaneos: 0**. Dejar este modal abierto.

#### Pasos

1. **Tres escaneos.** Con la cámara del celular apuntando al TV:
   - el celular muestra un enlace antes de abrirlo: tiene que empezar con `https://<nombre_vm>.<tailnet>.ts.net/` y terminar en `/r`. Si empieza con otra cosa, el código se creó desde otra dirección: ver «Si algo no anda»;
   - abrirlo: tiene que llegar a la web de la UNRaf (destino A);
   - mirar el modal Ver en la computadora: **Escaneos** sube a 1 sin tocar nada;
   - cerrar la pestaña en el celular y repetir dos veces más (2, 3).
2. **Cambiar el destino sin tocar el código:** en **Contenidos**, tarjeta `Prueba QR` → **Más → Editar**.
   - Enlace de destino: `https://www.google.com` (destino **B**).
   - Guardar. El TV sigue mostrando **el mismo código**: no hay que hacer nada en la pantalla.
3. **Un escaneo:** el mismo código ahora abre **Google** (B). Volver a abrir **Ver**: Escaneos en **4**.
4. **Hacerlo vencer:** **Más → Editar** del contenido.
   - Vence el: la hora actual **más 2 minutos** (el formulario no acepta una fecha pasada).
   - Guardar y **esperar a que pase esa hora**.
5. **Un escaneo más,** desde el TV: el código vencido sigue en pantalla, y al abrirlo tiene que aparecer una página de la UNRaf que dice **«Este código venció»**, sin llevar ni a A ni a B. En **Ver**: Escaneos sigue en **4**, y Vigencia dice **«Vencido: ya no redirige»**.

#### Qué tiene que pasar

| Paso | Esperado |
|---|---|
| 1 | Cada escaneo abre A, y el contador del modal sube 1, 2, 3 **sin recargar la página** |
| 2–3 | El mismo código abre **B**. Contador en 4 |
| 4–5 | Aparece «Este código venció», no A ni B, y el contador **no** sube |

#### Al terminar: dejar todo como estaba

1. **Programación** → tarjeta de la regla `Prueba QR` → **Más → Eliminar**. El TV vuelve a su playlist en segundos.
2. **Playlists** → `Prueba QR` → **Más → Eliminar**.
3. **Contenidos** → `Prueba QR` → **Más → Eliminar** (se borra también su código).

#### Si algo no anda

| Síntoma | Causa | Qué hacer |
|---|---|---|
| El celular dice que no encuentra el sitio | Tailscale apagado en el celular, o con otra cuenta | Abrir la app Tailscale, conectarla con la misma cuenta y volver a escanear |
| El enlace no empieza con `https://<nombre_vm>.<tailnet>.ts.net/` | El código se creó entrando al panel por otra dirección | Entrar al panel por la dirección de Tailscale y abrir **Contenidos**: el panel nota que esa dirección es mejor que la guardada, rehace el código solo y le avisa al TV, que lo muestra en segundos. No hay un botón para esto. Si sigue igual, eliminar el contenido y crearlo de nuevo por esa dirección |
| El celular abre el destino, pero el contador no se mueve | El canal en vivo del panel no está conectado | Cerrar y volver a abrir **Ver**: si el número subió, el escaneo se contó y lo que falla es sólo el aviso en vivo. Anotarlo en Observaciones |
| El TV no muestra el código | La regla no está **En horario**, o el reproductor está desconectado | Revisar la regla en Programación y el estado del reproductor en el Dashboard |

#### Registro

| Fecha | Escaneos contados en vivo (1) | Destino nuevo sin rehacer (2–3) | Vencido (4–5) | Observaciones |
|---|---|---|---|---|
| 15/12/2026 | ✅ | ✅ | ✅ | VM de ensayo por Tailscale, escaneando desde el TV con la Pi del banco. Lo hizo Mateo siguiendo esta guía |

### CP11 y CP12 — Carga y alerta simultánea

Los corre el simulador (`tools/simulador/simulador.py carga` y `alerta`), y cada corrida deja su informe en `pruebas/`.

| Corrida | Resultado | Informe |
|---|---|---|
| CP11, 13/10/2026, 50 simulados × 10 min | 0 % de error, p95 344 ms ✅ | `pruebas/2026-10-13_0947_carga.md` |
| CP12, 13/10/2026, 100 × 10 rondas | Último reproductor a 3,27 s ✅ | `pruebas/2026-10-13_0959_alerta.md` |
| CP12, 15/10/2026, 100 × 10 rondas, después de las mejoras | Último reproductor a 0,29 s ✅ | `pruebas/2026-10-15_1314_alerta.md` |
| **CP11, 04/12/2026, VM local (2 núcleos, 3,8 GB, HTTPS, `prod`), 50 × 10 min** | 0 % de error, p95 84 ms ✅ | `pruebas/2026-12-04_1433_carga.md` |
| **CP12, 04/12/2026, VM local, 100 × 10 rondas** | Último reproductor a 0,05 s, 1000 de 1000 ✅ | `pruebas/2026-12-04_1443_alerta.md` |
| **CP11, 02/01/2027, VM local, versión de cierre (`3d50f42`), 50 × 10 min** | 0 % de error, p95 64 ms ✅ | `pruebas/2027-01-02_1345_carga.md` |
| **CP12, 02/01/2027, VM local, versión de cierre, 100 × 10 rondas** | Último reproductor a 0,04 s, 1000 de 1000 ✅ | `pruebas/2027-01-02_1355_alerta.md` |
| Ráfagas, 04/12/2026, VM local, 10 / 25 / 50 / 100 simultáneos | 0 errores; el último a 0,23 / 0,58 / 0,97 / 1,76 s | `pruebas/2026-12-04_14{46,48,51,53}_rafaga.md` |

Análisis de las corridas en la VM, con la comparación con desarrollo: `pruebas/2026-12-04_analisis.md`. La repetición sobre la versión de cierre, comparada con el 04/12: `pruebas/2027-01-02_analisis.md` (la respuesta del sync fue más chica porque la playlist que copian los simulados tenía 1 ítem). **No se repiten en la VM real** (decisión de Mateo, 15/12/2026): la VM local se armó igual a propósito. Que la real comparta la CPU con otras apps queda como limitación.

### CP13 — Usabilidad (evaluación heurística)

**Cambio del 15/12/2026:** el cuestionario SUS se reemplaza por una evaluación heurística (Nielsen, 1994). Con 1 o 2 operadores reales, un puntaje SUS no es representativo, y depende de que respondan una encuesta. Un evaluador recorre el panel contra los 10 principios de Nielsen y anota cada problema con su severidad, de 0 a 4. **Criterio:** ningún problema de severidad 3 o 4 sin resolver.

**Resultado** (15/12/2026, sobre la VM de ensayo): 10 problemas, 1 de severidad 3 (H1: la alerta se crea inactiva y el aviso no lo dice), 2 de severidad 2 y 7 de severidad 1. Detalle, evidencia por principio y correcciones propuestas: `pruebas/2026-12-15_evaluacion_heuristica.md`.

**Segunda pasada** (15/12/2026, después de las correcciones, sobre el panel local con la suite en verde):
- H1, H2 y H4 a H9 están resueltos.
- H10 era un error del evaluador.
- H3 se resuelve fuera del panel.
- Hay 4 problemas nuevos, de severidad 2 o 1, y los 4 se corrigieron el mismo día:
  - N1: Programación no validaba que el fin fuera posterior al inicio;
  - N2: el mensaje técnico del formulario vencido;
  - N3: el histórico vacío sin aviso;
  - N4: no se podía volver de los ítems al detalle.

**Ninguno de severidad 3 o 4: el criterio se cumple.**

---

## 4. Registro de corridas

Las planillas completas de cada corrida se agregan debajo, con la fecha. La más reciente va primero.

### 02/01/2027 — Pruebas de cierre para el Informe, en la VM y con la Pi

**Condiciones.** La VM de ensayo y la Pi del banco, con un Smart TV, y la PC del panel, todo en el mismo lugar; la VM por Tailscale. Versión `3d50f42` en la VM y en la Pi, el mismo código que `main` en `50cf324`. Los cortes de red, con la función `cortar drop` de `/opt/spui/pruebas/red.sh`: una regla de nftables en la Pi que descarta lo que sale hacia la VM por 80, 443, 1883 y 8883, con el SSH andando. Las horas de Activar y Desactivar, del registro de acceso de Apache (segundos enteros); las de la Pi, de `journalctl -u spui`.

**1. El Historial después de un corte de más de una hora (el arreglo de `#29`) — ✅.**
- Corte de 12:05:18 a 13:15:06: 1 h 9 min 48 s.
- La Pi sincronizó a las 13:15:27, 21 s después, y no anotó «rechazó los eventos».
- En `var/log/spui/` de la VM, ningún `UniqueConstraintViolation` ni `CRITICAL` después del de las 09:45:30, anterior al arreglo.
- En el Historial, los cuatro eventos del corte, una vez cada uno:

  | Hora | Evento | Lo anotó |
  |---|---|---|
  | 12:04:48 | Se desconectó: sin señal desde las 12:04 | el CMS |
  | 12:05:53 | Dejó de sincronizar con el servidor | la Pi |
  | 13:15:27 | Volvió a sincronizar, después de 1 h 9 min | la Pi |
  | 13:15:31 | Se conectó, después de 1 h 10 min sin señal | el CMS |

  La desconexión figura con la hora de la última señal, que puede ser hasta 60 s anterior al corte (`HistorialReproductorService`, `registrar(..., $ultimaSenal)`).

**2. Una alerta activada y desactivada con la Pi sin red (31/12, `#25`) — ✅.** Alerta «Prueba», para todas las pantallas.

| Paso | Corte | Panel: desconectada | Panel | Red de vuelta | En la Pi |
|---|---|---|---|---|---|
| Activar | 13:22:41 | 13:24 | Activar 13:25:17, aviso amarillo con la pantalla | 13:26 | `Sync OK ... alerta=12` 13:26:23: **1 min 6 s después de activar**. Por MQTT, retenida, a las 13:26:45: se ignora por ser la misma |
| Desactivar | 13:28 | 13:30 | Desactivar 13:30:24, aviso amarillo con la pantalla | 13:30:46 | «El sync no reporta alerta activa» 13:31:23: **37 s después de volver la red** |

El «desactivada» por MQTT no se retiene y se pierde sin red: la Pi se entera por la sincronización. Sin red reintenta cada 30 ± 10 s, y volver a conectarse no adelanta el reintento, así que la demora después de volver la red llega, como mucho, a unos 50 s, dentro de los 60 s de CP06. Se decidió dejarlo así (Mateo, 02/01/2027).

**3. Cambio de Wi-Fi real con la VM por Tailscale (`09` §16.5) — ✅.** La segunda red fue el hotspot de un celular, cargado con `09` §6.3 con prioridad 1 y borrado al terminar. El cambio, con `systemd-run --on-active=3 nmcli connection up`.
- Al hotspot a las 13:37:05: `getent hosts` resolvió la VM, sin `NameResolution`, y MQTT no se cortó. **Sincronizar** desde el panel: `Sync OK` a las 13:39:29.
- De vuelta a las 13:39:58: **Sincronizar**, `Sync OK` a las 13:40:06.
- El panel la mostró Conectada todo el tiempo. El Historial anotó sólo los dos «Cambió de red» (79 % y 91 %).

**4. CP11 y CP12 repetidos en la VM — ✅.** §3, «CP11 y CP12». Con el correo de avisos apagado en la VM durante las dos corridas (`11` §1.2) y encendido al terminar.

**5. El contraste del turquesa en el tema claro (`#32`) — ✅.** `#147C80`: 4,62:1, medido sobre la imagen que dibuja la Pi, antes 2,9:1. Llevado a la VM y a la Pi, y visto en el TV. Al mirarlo en el panel apareció el defecto de los selectores que corrían el modal en una ventana baja, y se corrigió en `#33`.

### 30 y 31/12/2026 — CP01, CP03 a CP09 y R1 sobre la versión nueva, por log, con la VM

**Condiciones.**
- **La versión:** `a11a8cd` en la VM de ensayo y en la Pi del banco (`dev`, con los arreglos de diciembre: el reloj de la Pi, el vigía de la reproducción y el que no confunde el programa congelado con una traba). En noviembre se había corrido sobre `2714363`.
- **Dónde:** la Pi en casa, con un Smart TV y Wi-Fi; la VM y el panel desde la PC, en el trabajo, todo por Tailscale. Sin mirar la pantalla y sin el espejo: «verificado por log» (§2.1). Las latencias de CP01 y CP04 incluyen el túnel.
- **La preparación:** una playlist `Prueba log` (dos textos de 8 s, una imagen, dos videos y un cronograma) en una regla de prioridad 100 para la pantalla del TV; «Sincronizar cada» en 1 min (para CP05); el horario de energía hasta las 23:59; el correo de avisos apagado para el usuario. Al terminar se dejó todo como estaba.
- **Cómo se midió CP01 y CP04 en la VM:** la VM corre en producción y su registro del CMS sólo guarda desde `notice`, así que no tiene `MQTT comando publicado` ni `MQTT alerta publicada`. El momento de cada Guardar y cada Activar sale del registro de acceso de Apache (`/var/log/apache2/*access*.log`), que tiene segundos enteros: la latencia medida es un tope (la real es hasta 1 s menor). CP04 suma la demora que anota la propia Pi al recibir la alerta (`datos.demora_seg` del evento `alerta` del Historial), contra `activada_en`, también en segundos enteros.

**CP01 — ✅ 10 de 10.** Una primera corrida no valió: los Guardar se hicieron cada 4 a 23 s, y el límite de 4 sincronizaciones por minuto de cada reproductor juntó varios cambios en uno (aun así, ninguno tardó más de 9 s). Se repitió con 35 s o más entre uno y otro:

| # | Guardar (Apache) | Aviso en la Pi | `Sync OK` | Título nuevo | Guardar → `Sync OK` | Aviso → título |
|---|---|---|---|---|---|---|
| 11 | 11:34:50 | 11:34:50,643 | 11:34:52,159 | 11:34:52,436 | ≤ 2,16 s | 1,79 s |
| 12 | 11:35:33 | 11:35:33,383 | 11:35:35,130 | 11:35:35,220 | ≤ 2,13 s | 1,84 s |
| 13 | 11:36:17 | 11:36:17,963 | 11:36:18,916 | 11:36:19,073 | ≤ 1,92 s | 1,11 s |
| 14 | 11:37:05 | 11:37:05,858 | 11:37:07,535 | 11:37:07,699 | ≤ 2,54 s | 1,84 s |
| 15 | 11:37:50 | 11:37:50,966 | 11:37:52,476 | 11:37:52,554 | ≤ 2,48 s | 1,59 s |
| 16 | 11:38:36 | 11:38:36,697 | 11:38:38,273 | 11:38:38,368 | ≤ 2,27 s | 1,67 s |
| 17 | 11:39:23 | 11:39:23,163 | 11:39:25,341 | 11:39:25,490 | ≤ 2,34 s | 2,33 s |
| 18 | 11:40:09 | 11:40:09,823 | 11:40:10,998 | 11:40:11,162 | ≤ 2,00 s | 1,34 s |
| 19 | 11:40:59 | 11:40:59,671 | 11:41:00,471 | 11:41:00,684 | ≤ 1,47 s | 1,01 s |
| 20 | 11:41:57 | 11:41:57,758 | 11:41:59,271 | 11:41:59,293 | ≤ 2,27 s | 1,54 s |

Promedio ≤ 2,16 s, máximo ≤ 2,54 s, contra 60 s. La última columna se mide sólo con el reloj de la Pi (promedio 1,61 s); la mayor parte es la demora al azar de 0 a 2 s del aviso, a propósito.

**CP04 — ✅ 10 de 10.** Alerta para todas las pantallas, sin vencimiento, Activar y Desactivar:

| # | Activar (Apache) | Recibida en la Pi | `ALERTA:` | Demora (Pi) | Desactivación recibida |
|---|---|---|---|---|---|
| 1 | 11:44:26 | 11:44:26,810 | 11:44:26,890 | ≤ 0,81 s | ✅ |
| 2 | 11:44:44 | 11:44:44,150 | 11:44:44,296 | ≤ 0,15 s | ✅ |
| 3 | 11:45:00 | 11:45:00,908 | 11:45:00,945 | ≤ 0,91 s | ✅ |
| 4 | 11:45:16 | 11:45:16,745 | 11:45:16,903 | ≤ 0,75 s | ✅ |
| 5 | 11:45:32 | 11:45:32,155 | 11:45:32,235 | ≤ 0,16 s | ✅ |
| 6 | 11:45:47 | 11:45:47,998 | 11:45:48,174 | ≤ 1,00 s | ✅ |
| 7 | 11:46:04 | 11:46:04,547 | 11:46:04,751 | ≤ 0,55 s | ✅ |
| 8 | 11:46:34 | 11:46:34,971 | 11:46:35,192 | ≤ 0,97 s | ✅ |
| 9 | 11:50:23 | 11:50:23,691 | 11:50:23,739 | ≤ 0,69 s | ✅ |
| 10 | 11:50:36 | 11:50:36,896 | 11:50:37,051 | ≤ 0,90 s | ✅ |

Máximo ≤ 1,00 s (con 10 repeticiones, también el p95), contra 2 s. No se compara uno a uno con noviembre (≤ 0,27 s): ese se midió con milésimas en `dev.log`. El sonido no se comprobó (sin mirar ni oír la pantalla); está oído el 28/10 y el 29/12.

**CP05 y CP06 — ✅ 3 de 3** (`cp05_06.sh`, 300 s cada corte):

| # | Corte | Primer uso de la caché | Reproducciones / errores | CP05 | CP06 |
|---|---|---|---|---|---|
| 1 | 12:02:31 → 12:07:35 | +11,8 s | 11 / 0 | ✅ | 25,2 s ✅ |
| 2 | 12:08:12 → 12:13:12 | +29,5 s | 11 / 0 | ✅ | 5,4 s ✅ |
| 3 | 12:14:09 → 12:19:09 | +11,5 s | 14 / 0 | ✅ | 7,8 s ✅ |

Los intervalos que da el script incluyen algunos de 4 a 8 s: desde el 21/12 también el heartbeat, cuando falla, consulta la caché y escribe la misma línea «Usando caché de sync» (§3, CP05).

**CP07 — ✅ A 3 de 3 y B 2 de 2.** A (alterado, el video de la playlist): descartado a los 7, 15 y 52 s y vuelto a bajar con su hash original. B (descarga interrumpida, un video de 28 MB): las dos veces quedó sólo el `.part` durante el corte, nunca el nombre final, sin excepciones, y bajó entero y con su hash a los 98,6 y 94,5 s de restaurar. El video de 5 MB no sirve para B: baja en menos del segundo que espera el script.

**CP08 — ✅ 6 de 6:**

| # | Variante | Caída | LWT (daemon) | Desconectado en el panel | Demora | Conectado de nuevo |
|---|---|---|---|---|---|---|
| 1 | colgado | 13:36:30 | 13:37:24 | 13:39:56 | 205,8 s | 2,9 s |
| 2 | colgado | 13:40:14 | 13:41:30 | 13:42:29 | 135,7 s | 2,8 s |
| 3 | colgado | 13:42:36 | 13:44:06 | 13:45:09 | 153,5 s | 4,2 s |
| 4 | red | 13:45:51 | 13:46:42 | 13:47:49 | 117,6 s | 29,5 s |
| 5 | red | 13:52:53 | 13:53:42 | 13:55:11 | 137,7 s | 2,8 s |
| 6 | red | 13:55:17 | 13:56:42 | 13:57:49 | 151,4 s | 27,7 s |

Desde la caída se espera entre 90 y 210 s (150–210 s desde el último heartbeat, que fue hasta 60 s antes); las demoras incluyen cuándo se recargó el panel. En las tres «colgado», la Pi anotó «El programa estuvo detenido 203 / 139 / 155 s (no la reproducción sola): la cuenta del vigía empieza de nuevo» y siguió con el mismo proceso: el arreglo de `#22` funcionó; sin él, cada una habría terminado en un reinicio.

**CP09 — ✅ 7 vectores × 5 repeticiones,** igual que en noviembre (control con la clave real: 200).

**CP03 — ✅ 2 de 2 vueltas, los 6 pasos correctos.** En la segunda, el paso 5 llegó 20 s tarde: los pasos se hicieron seguidos y la quinta sincronización del minuto recibió 429; la Pi reintentó cuando el servidor lo permitió (13:33:50, `programacion=` de A). En la primera, la regla B se cargó primero con la playlist de A y se corrigió en el momento.

**R1 (−2 h) — ✅.** Sin NTP, con la hora 2 h atrás, la VM cortada y el programa arrancado de cero: siguió con la caché y no apagó la pantalla. Al restaurar, en el mismo segundo: «El reloj de la Pi difiere 2 h 0 min de la hora del CMS: se usa la del CMS.» y `Sync OK`. Una primera corrida no lo mostró porque se le devolvió NTP antes del primer reintento: la Pi sincronizó ya con su hora bien.

### 29/12/2026 — Prueba final de diciembre (§7), en la VM y con la Pi

**Condiciones.**
- La VM de ensayo y la Pi del banco, en casa, con un Smart TV RCA Full HD sin HDMI-CEC ni DDC/CI, por Wi-Fi. SSH por Tailscale desde la PC.
- Se llevó con `Llevar a la VM.cmd`: primero `c5f459f` (`fix/reloj-pi-ntp`), y desde el bloque 5 la rama local `prueba/final`, que junta `fix/reloj-pi-ntp`, `fix/avisos-cantidades`, `fix/video-fragmentado` y `fix/reproductor-trabado` (`ef75446`, también en la Pi) y después `fix/semanal-silenciados` (`b4e4df7`, sólo la VM).
- Se siguió §7, por bloques.

| Prueba | Resultado |
|---|---|
| 7.1 Versión, endurecimiento y nada cortado en el celular | ✅ |
| 7.2 QR vence con red | ✅ Salió de pantalla a las 10:56:02, a la hora: la Pi sincronizó sola en el momento |
| 7.2 Corte de red, campana y correo urgente | ✅ Corte 10:57, Desconectado 10:59, correo 11:00. La campana de la PC necesitó recargar esa vez; en los bloques siguientes se actualizó sola, sin errores en la consola |
| 7.2 QR vence sin red | ✅ «Final sin red» venció a las 11:00:02, sin servidor |
| 7.2 Historial del corte y CSV | ✅ «Dejó de sincronizar» a las 10:58:07, dentro del minuto; «Volvió a sincronizar, después de 4 min» (la Pi cuenta desde su primer aviso, el CMS desde la última señal: 5 min) |
| 7.3 Ajustes y página Avisos | ✅ Tipo, edificios, silenciar sin motivo, silenciar, quitar silencio y cierre solo. ⚠️ Los números de los filtros no cambiaban hasta tocarlos: corregido en `fix/avisos-cantidades` y comprobado |
| 7.4.1 a 7.4.4 Reinicio remoto | ✅ Pedidos 15 a 18: programa 12 s, equipo 44 s (por `spui-reiniciar.service`, `spui` sin `sudo`), sin confirmar, no vuelve (6 min, con su aviso urgente y Entendido) |
| 7.4.5 Se reinició solo 3 veces | ✅ Tres «Arrancó de nuevo: el programa anterior se cerró por un fallo» y el aviso, silenciado |
| 7.5.1 a 7.5.4 Avisos de pantalla y reglas | ✅ Se abrieron y cerraron al guardar |
| 7.5.5 Volumen del contenido | ✅ 30 y 0 % en segundos, sobre el mismo video (con el cable cambiado, ver abajo) |
| 7.5.6 Alerta que termina y su volumen | ✅ 100 → 30 → 0 % desde la repetición siguiente del tono |
| 7.6 Correo diario y semanal | ✅ Diario a las 12:45 (una vez por día), semanal a su hora, igual que el Historial; no se repitieron al reiniciar `spui-telemetria`. ⚠️ El semanal mostraba un aviso silenciado en «Siguen abiertos»: corregido en `fix/semanal-silenciados` y comprobado con otro semanal |
| 7.7 CP10 con el TV sin CEC | ✅ Brillo 30 % por software al guardar; `APAGAR pantalla por senal` a las 14:49:01 y el TV mostró «sin señal»; al volver, imagen y brillo normales, sin tocar el control |
| 7.8 Reloj de la VM atrasado 12 min | ✅ La Pi siguió con su hora y anotó «difiere 12 min 0 s» una sola vez; «volvió a coincidir» 26 s después de devolverle la hora a la VM. ⚠️ El aviso llegó a los 4 min, no al minuto: ver abajo |

**Lo que se encontró en el camino.**
- **La reproducción se trabó** (11:56) dentro de una llamada a VLC: la pantalla quedó congelada y el reinicio pedido desde el CMS (comando 14) nunca terminó de cerrar el programa; hubo que desenchufar la Pi. Corregido en `fix/reproductor-trabado` (`spui/trabas.py`: el vigía de la reproducción y el cierre con límite). En los 20 minutos siguientes de uso normal no dio ninguna falsa alarma; una traba no se puede provocar a propósito, así que el arreglo lo prueban `tests/test_trabas.py`.
- **Un video bajado de YouTube no se podía guardar** («No se pudo determinar cuánto dura el video»): era un MP4 fragmentado, con duración cero en el encabezado. Corregido en `fix/video-fragmentado`; el mismo archivo se guardó con 1 min 20 s.
- **Sin sonido por HDMI:** el cable micro-HDMI de esa mañana pasaba los datos del TV (EDID) dañados (`EDID 0 bytes`, «checksum is invalid»): sin ellos la Pi manda sólo imagen y el audio falla con el error 524. Con el cable de las pruebas con el monitor: `EDID 256 bytes` y sonido. No es del programa.
- **Con el reloj de la VM atrasado, el servidor rechazó los heartbeats con 429** hasta devolverle la hora: el límite de pedidos guarda cuándo termina su minuto con la hora del servidor, y al atrasarla queda en el futuro. La diferencia llegó con el sync siguiente (que tiene un límite más alto) y, por esos rechazos, el panel mostró un «Desconectado» de 5 minutos. Se corrige solo con la hora; queda como hecho operativo (`README.md`, hecho 40).
- Los casos 7.4.1 a 7.4.4 se hicieron recién a la tarde: a la mañana sólo había quedado registrado el 7.4.5. Lo mostró `comando_reproductor`.

### 23/12/2026 — El correo de avisos (etapas 8 y 9), en la VM y con la Pi

**Condiciones.**
- La VM de ensayo, llevada con `tools\despliegue\Llevar a la VM.cmd` hasta `5a514ee` (migraciones `Version20261223131546` y `Version20261223144610`). El correo, con `SPUI_CORREO_ACTIVO=1`, `SPUI_URL_PUBLICA` de la VM y `MAILER_DSN` por la cuenta de Gmail de Mateo (contraseña de aplicación), en producción (`APP_ENV=prod`): los correos llegaron a su casilla de la intranet.
- La Pi del banco, en casa, con su cliente sin cambios.
- Se siguió §6.14.

| Prueba | Resultado |
|---|---|
| Ajustes → Correo | ✅ «Recibir correos» y «Reporte semanal» despliegan y repliegan lo suyo, de a poco |
| Reporte diario | ✅ Llegó a su hora, con los avisos, «Reproductores» y los enlaces al panel |
| Lo urgente | ✅ Al detener la Pi, «[SPUI] Urgente: «spui-pi-01» está desconectado» llegó en el minuto siguiente a que la tarjeta pasó a Desconectado |
| Reporte semanal | ✅ Con el corte, la alerta (quién la activó y cuánto duró) y el escaneo de un QR; el porcentaje y los cortes coincidieron con el Historial, «Últimos 7 días» |

**Lo que se encontró en el camino.**
- Con `4746af6`, `spui-telemetria` no arrancaba en la VM: el mailer de la intranet declara dos transportes y faltaba `CONTRATOS_MAILER_DSN`, y armar el mailer al crear el servicio tumbaba el proceso entero. Desde `4746af6` el mailer se pide al mandar; en la VM se definió `CONTRATOS_MAILER_DSN` en `null://null`, y `11` §1.2 pide revisar todas las variables de `mailer.yaml`.
- `MAILER_DSN` de la VM estaba en `null://null`: los correos se «enviaban» y se descartaban. El diario de ese día quedó como enviado y no se repitió con Gmail hasta borrar su registro de `envio_correo` (el diario y el semanal salen una vez por día y por semana, a propósito). Lo mismo para repetir el semanal después de la alerta y el escaneo.

### 23/12/2026 — Vencimientos y alertas en la campana (etapa 6b-2), en la VM y con la Pi

**Condiciones.**
- La VM de ensayo, llevada con `tools\despliegue\Llevar a la VM.cmd` a `e8ed2dd`, con la migración `Version20261223113413`. El cliente de la Pi, sin cambios.
- La Pi del banco, en casa. Mateo, con el panel abierto en la PC y el celular.
- Se siguió §6.13.

| Prueba | Resultado |
|---|---|
| Ajustes de notificaciones | ✅ Los 10 tipos y «Lo que vence», con 7 días |
| QR que vence en 3 días | ✅ El aviso apareció al guardar, en las dos campanas, con dónde se usa |
| Anticipación | ✅ Con 2 días, el aviso se fue de los dos navegadores sin contarse como oculto; con 7, volvió |
| Al vencer | ✅ A la hora, «vence» se cerró y llegó «venció», nuevo y sin leer; el QR dejó de verse en el TV y volvió al quitarle el vencimiento |
| Regla que termina | ✅ Apareció al guardar, en Programación, y se fue al eliminarla |
| Alerta por terminar | ✅ Informativo, en azul, al activarla; se fue al desactivarla |

### 22/12/2026 — Pantallas, playlists, reglas y reinicios en la campana (etapa 6b-1), en la VM y con la Pi

**Condiciones.**
- La VM de ensayo, llevada con `tools\despliegue\Llevar a la VM.cmd` a `a8b4095` (sin migraciones; `spui-telemetria` reiniciado por el script).
- La Pi del banco, en casa. Mateo, con el panel abierto en la PC y el celular.
- Se siguió §6.12.

| Prueba | Resultado |
|---|---|
| Ajustes de notificaciones | ✅ Los 8 tipos, con Pantallas sin contenido, Programación y Acciones remotas |
| Sin playlist de respaldo | ✅ El aviso apareció al guardar, sin recargar, y se fue al volver a ponerla |
| Playlist en uso sin contenidos | ✅ Apareció al guardar la regla, con quién la usa, y se fue al eliminarla |
| Regla que no llega a ninguna pantalla | ✅ Apareció en Programación y se fue al eliminar la regla |
| Reinicio que no volvió | ✅ A los 5 minutos, el chip y el aviso urgente juntos; **Entendido** sacó los dos en el momento |
| Se reinició sola | ✅ Con tres `kill -s KILL`, el aviso con las tres horas, y el Historial con los tres arranques por fallo |

### 22/12/2026 — La página Avisos y silenciar (etapa 6a), en la VM y con la Pi

**Condiciones.**
- La VM de ensayo, con `9767c28` (la migración `Version20261222151443`), que también trae `9c0dfa3` (el edificio borrado se quita de la base en el momento), con `spui-telemetria` reiniciado.
- La Pi del banco, en casa, con su cliente sin cambios. Mateo, con la página Avisos abierta en la PC y el celular.
- Se siguió §6.11.

| Prueba | Resultado |
|---|---|
| Aviso abierto | ✅ Al detener la Pi, «spui-pi-01 está desconectado» apareció en la página de los dos navegadores sin recargar, con sus chips; Ver llevó a Reproductores |
| Silenciar sin motivo | ✅ El error apareció debajo del campo y no se silenció nada |
| Silenciar | ✅ El aviso salió de «Abiertos» y de la campana en los dos navegadores, sin recargar |
| Silenciados | ✅ El aviso, con quién lo silenció, cuándo y el motivo completo |
| Quitar silencio | ✅ El aviso volvió a la campana de los dos; en «Todos», con los dos renglones |
| Filtros | ✅ Edificio, «Sólo lo mío», buscador y los números de cada filtro coincidieron |
| Se cierra solo | ✅ Al arrancar la Pi, el aviso pasó a «Cerrados» con cuándo se cerró y cuánto duró |
| Edificio borrado (`9c0dfa3`) | ✅ Al borrar el único edificio elegido, la página mostró «Todos los edificios» y en la base `ambito_edificios` quedó vacío |

### 22/12/2026 — Qué te aparece en la campana (etapa 5), en la VM y con la Pi

**Condiciones.**
- La VM de ensayo, con `34b19a5` (la migración `Version20261222134641`) y después `256b5e3`, que suma que un edificio borrado deja de contar (`aa0dc39`), que la página se abre en el primer error (`9678857`) y que el QR nunca lleva una dirección de loopback (`256b5e3`).
- La Pi del banco, en casa, con su cliente sin cambios. Mateo, con el panel abierto en la PC y el celular.
- Se siguió §6.10.

| Prueba | Resultado |
|---|---|
| Aviso abierto | ✅ Al detener la Pi, el aviso apareció en la campana unos segundos después de que la tarjeta pasó a Desconectado |
| Apagar un tipo | ✅ Con Conexión en No, el número se fue de la campana, sin recargar |
| Sin edificio | ✅ Con `34b19a5`, el error apareció debajo de la lista y la campana siguió igual, pero la página volvía arriba de todo, como un guardado correcto. Con `256b5e3`, la página se abre en el error |
| Otro edificio | ✅ Los avisos desaparecieron y el pie de la campana dijo cuántos quedaron ocultos; el texto lleva a Notificaciones |
| El edificio de la Pi | ✅ El aviso volvió |
| Edificio borrado (`256b5e3`) | ✅ Con sólo `Prueba etapa 5` elegido, el aviso quedó oculto; el edificio se borró sin ningún aviso, y al recargar el aviso volvió y Notificaciones mostró «Todos los edificios». En la base quedaba `[14]` (el edificio borrado, sin efecto): desde `9c0dfa3` se quita en el momento |

### 22/12/2026 — La campana (etapa 4), en la VM y con la Pi

**Condiciones.**
- La VM de ensayo, con `775d005` (la migración `Version20261221175133`) y después `8622673`, con `spui-telemetria` reiniciado.
- La Pi del banco, en casa, con su cliente sin cambios. Mateo, con el panel abierto en dos navegadores.
- Se siguió §6.9.

| Prueba | Resultado |
|---|---|
| Con `775d005`: desconectado | ⚠️ La campana se puso roja recién a los 5 minutos de la caída (08:28:49), con la tarjeta ya en Desconectado desde antes: era el criterio del 21/12. «Informa un problema» se cerró al reiniciar la Pi (08:31:49) y se volvió a abrir como nuevo al minuto (08:32:49). Marcar todo como leído no llegaba al otro navegador |
| Con `8622673`: desconectado | ✅ La campana se puso roja en los dos navegadores **al mismo tiempo** que la tarjeta pasó a Desconectado, sin recargar |
| Vuelve | ✅ El aviso se fue en el momento en que la tarjeta volvió a Conectado (aviso abierto de 10:20:54 a 10:21:19) |
| Sin reabrir problemas | ✅ «Informa un problema» siguió abierto desde las 08:32:49, a través de dos reconexiones de la Pi (09:46 y 10:21) |
| Leído en todas las pestañas | ✅ «Marcar todo como leído» en un navegador dejó sin número al otro, sin recargar |
| Corte de luz (08:47 a 09:46) | ✅ La Pi quedó desconectada en horario de encendido: el aviso se abrió y se cerró solo al volver |

**En el entorno de desarrollo (Playwright, 21 y 22/12):** el número subió sin recargar en dos navegadores, una pestaña oculta no hizo ningún pedido y se puso al día al volver, y **0 pedidos HTTP en 3 minutos** sin avisos nuevos.

### 21/12/2026 — Reinicio remoto con chip y modal (`c62271e`), a distancia

**Condiciones.**
- La VM de ensayo y la Pi del banco tenían `c62271e` (VM: `merge --ff-only` y la migración `Version20261220161231`; Pi: `deploy.ps1`).
- Mateo probó desde el trabajo, con la Pi en su casa: todo por Tailscale, sin ver el TV.
- Se siguió §6.4. El TV no responde a CEC ni a DDC/CI: dos problemas que ya estaban antes de cada pedido.

| Caso | Resultado |
|---|---|
| §6.4.1 Programa (12:07) | ✅ Recibido a las 12:07:02, arrancó a las 12:07:18. El modal avanzó solo. Verde, «sin problemas nuevos. Siguen 2 que ya estaban…», y el chip desapareció. Ningún «repetido» en el journal |
| §6.4.2 Equipo (12:10) | ✅ `spui-reiniciar.service` a las 12:10:04. `spui` no puede usar `sudo`. Volvió solo |
| §6.4.3 Sin confirmar (12:13, repetido a las 12:16 y a las 12:19) | ✅ Rojo con el texto nuevo, sin referencias a la documentación. Con `restaurar`, «confirmó tarde» y verde. **Entendido** a las 12:15:12 sobre el rojo: se anotó en el Historial, y al reabrirse el reinicio el chip volvió |
| §6.4.4 No vuelve (12:24) | ✅ «No volvió en 5 minutos» a las 12:29:52; tras el `start`, «confirmó tarde» a las 12:30:20. ⚠️ El resultado salió a las 12:30:52, **38 s después de volver**: el mantenimiento evalúa un pedido de más de 5 minutos en cuanto vuelve, sin esperar el minuto, y comparó con un diagnóstico todavía vacío (los dos problemas llegaron a las 12:31:20). Dio bien de casualidad |
| §6.4.5 Historial | ✅ Todo completo, sin «…». ⚠️ El resultado dice «volvió en 5 min» y el modal «en 5 min 26 s». ⚠️ «La Pi lo recibió 12:24:47» figura antes de «Pedido 12:24:48»: el segundo de diferencia entre el reloj de la Pi y el de la VM |

**Observación.** Después de cada reinicio, la Pi vuelve a anotar como «Problema nuevo» los problemas permanentes de la pantalla (CEC y DDC/CI), porque se olvida de lo que ya había informado: 2 eventos por reinicio en el Historial.

**Corregido en `6e42c5e` y repetido §6.4.4 (12:58).** Pedido a las 12:58:44 y «recibido» en el mismo segundo. «No volvió» a las 13:04:17. Arrancó a las 13:04:26 y el resultado salió a las 13:05:32, 66 s después: «volvió en 5 min 42 s, sin problemas nuevos. Siguen 2 que ya estaban antes del pedido», con la misma duración en el modal y en el Historial. Después del reinicio no se anotó ningún «Problema nuevo»: los dos quedaron guardados en `diagnostico-informado.json`. ✅

**Parte B (`3a1f3a4`), §6.3 repetido: corte a las 13:34, `restaurar` hacia las 13:39.** «Dejó de sincronizar con el servidor (el servidor no respondió)» a las 13:35:09, con el primer heartbeat que falló (el 20/12, 2 minutos después del corte). «Volvió a sincronizar…, después de 5 min» a las 13:40:14, con «Red RESTAURADA» y el primer `Sync OK`: lo cerró el sync, porque el ciclo principal también había visto el corte. Llegó al Historial con el heartbeat siguiente, un minuto después del «Se conectó» del CMS (13:39:57): desde ese commit se manda apenas se anota. `verificar.ps1` en verde. ✅

**Con `e72bccc` (13:45).** «Dejó de sincronizar» a las 13:46:37. «Volvió a sincronizar…, después de 2 min» y «Se conectó, después de 3 min sin señal» llegaron **juntos**, a las 13:48:53. Las duraciones difieren a propósito: la Pi cuenta desde su primer heartbeat fallido y el CMS desde la última señal que recibió. El CSV se ve bien en Excel. ✅

### 20/12/2026 — Etapas 0 a 2 (Historial, reinicio remoto y vencidos) en la Pi, con la VM de ensayo

**Condiciones.**
- La VM de ensayo tenía `e951294` de `feature/notificaciones`.
- La Pi del banco tenía el cliente `589800f`, con el cortafuegos corregido el día anterior (`09` §18.5).
- La Pi estaba en casa, con Wi-Fi y un TV sin HDMI-CEC.
- Se siguió §6.3 a §6.5 en el panel de la VM. Los cortes se hicieron con `cortar drop 600`.

| Prueba | Resultado |
|---|---|
| §6.3 Corte de red (12:05:20 → `restaurar` hacia las 12:08:30) | ✅ **Desconectado** a los 1 min 22 s: la caída la avisa el broker cuando vence el keepalive de MQTT, sin esperar los 150 s del heartbeat. Llegaron solos «Dejó de sincronizar…» (12:07:30), «Volvió a sincronizar…, después de 1 min» (12:08:39), «Se desconectó: sin señal desde las 12:04» y «Se conectó, después de 4 min». ⚠️ La Pi anota «Dejó de sincronizar» recién cuando falla un sync, no cuando falla el primer heartbeat: su duración (1 min) es menor que la del corte |
| §6.3 Exportar CSV | ⚠️ Baja y abre, pero la columna «Hora» dice «Exacta» o «Aproximada» en vez de la hora: confunde |
| §6.4.1 Reiniciar el programa (12:12) | ✅ Recibido a las 12:12:15, «Cerrando para reiniciar» a las 12:12:16, arrancó a las 12:12:31, «Volvió en 12 s». ⚠️ El resultado («pero sigue: horario energético: la pantalla no responde a HDMI-CEC…») salió **recortado con «…»** y queda fijo en la tarjeta |
| §6.4.2 Reiniciar el equipo (12:18) | ✅ `spui-reiniciar.service` a las 12:18:12, `Sync OK` a las 12:18:32. `spui` no puede usar `sudo` |
| §6.4.3 La Pi no puede confirmar (12:21) | ✅ Rojo a las 12:23. Volvió a los 22 s de `restaurar`. ⚠️ El texto del rojo remitía a la documentación («ver 11 §9»): no corresponde en el panel |
| §6.4.4 No vuelve (12:26) | ✅ Desconectado a las 12:28, «No volvió en 5 minutos» a las 12:31:58. Al `start`, «La Pi confirmó tarde…» y «volvió en 6 min, sin problemas informados» |
| §6.5.1 Vence con red (12:38) | ✅ `Sync OK` a las 12:38:01, el QR dejó de salir y quedó **Vencido**; el escaneo muestra que venció |
| §6.5.2 Vence sin red (12:43, corte a las 12:40:11) | ✅ Dejó de salir. `«Vence sin red» venció (2026-12-20T12:43:00-03:00)` a las 12:43:53: es cuando le tocaba el turno |

**Pendiente de explicar.** Entre §6.4.3 y §6.4.4, el programa arrancó dos veces: PID 1126 (`Sync OK` a las 12:24:47) y PID 1274 (a las 12:25:44), antes del pedido de las 12:26.

**Conclusión.** Lo funcional anda en la Pi real. Hay que rehacer la presentación del reinicio en el panel (los «…», el aviso que queda fijo y la referencia a la documentación) y revisar el CSV del Historial antes de aprobar la etapa 2.

### 04/12/2026 — R1 con el CMS en la VM con HTTPS, mirando la pantalla

**Condiciones.**
- La Pi tiene la versión `2714363` del cliente, la final, conectada a la VM local por Tailscale.
- HTTPS y MQTT con TLS, con un certificado de Let's Encrypt emitido el 04/12 a las 11:23.
- El monitor Philips estaba a la vista y el SSH entraba por la red local.
- El corte fue `cortar reject 600`, de `pruebas/red.sh`.

**Variante −2 días.**

| Paso | Hora del log | Qué pasó |
|---|---|---|
| Atrasar la hora | 18:44:53 | El primer heartbeat ya falla con `certificate is not yet valid`, **antes de cortar la red** |
| Reiniciar sin CMS | 18:46:19 | `Estado de red inicial: OFFLINE`, `Usando caché de sync`, `ENCENDER pantalla` y el cronograma con fecha miércoles 2 en la cabecera ✅ |
| Volver el CMS (`restaurar`) | 18:48:12 – 18:52:27 | `Red RESTAURADA`, pero cada sync y heartbeat falla con `not yet valid`. La fecha no cambia |
| Volver NTP | 18:53:56 | `Hora confirmada con el CMS (diferencia -0.1 s)`, `Sync OK` y MQTT conectado por 8883, en menos de 1 min |

**Variante −2 horas.**

| Paso | Hora del log (la de la Pi) | Qué pasó |
|---|---|---|
| Reiniciar sin CMS | 16:59:41 | `OFFLINE`, `Usando caché de sync`, `ENCENDER pantalla`, cronograma ✅. Sin errores de certificado |
| Volver el CMS | 17:00:16,8 → 17:00:17,1 | `Red RESTAURADA` y, 0,3 s después, `El reloj de la Pi difiere 2 h 0 min de la hora del CMS: se usa la del CMS.` y `Sync OK` ✅ |
| Volver NTP | 19:05:18 | `Sync OK`, sin cortes ✅ |

**Conclusión.**
- **R1 cumple** en lo que el mecanismo puede hacer: la pantalla no se apaga con la hora dudosa y el CMS corrige la hora en cuanto vuelve.
- **Con HTTPS aparece un límite nuevo:** si el reloj de la Pi quedó antes de la fecha de emisión del certificado, la Pi no puede hablar con el CMS hasta que NTP la corrija. Esto lo puede causar una Pi que estuvo apagada mientras se renovaba el certificado (cada ~60 días) y arrancó sin NTP. Mientras dura, la pantalla sigue con el caché, pero no le llegan cambios ni alertas.
- **Detalle cosmético:** el `anterior … hace 2 h 1 min` del `Sync OK` usa la hora del sistema, no la corregida.

### 27/11/2026 — CP07 B, CP09 y CP08 sobre la versión final, por log

**Condiciones.**
- La Pi tiene la versión `2714363` del cliente. Desde ese commit no cambió nada en `pi-client/spui`, `main.py` ni `config.py`: es la versión final.
- Los scripts de prueba son los de `952a42d`.
- Monitor Philips conectado, sin mirar la pantalla.
- Red: Tailscale.
- El panel de Reproductores se miró en el navegador de la PC del CMS.
- Horas en hora local, con el reloj de la Pi.

**CP07 B — ✅ cumple (2 de 2).** Corrió `cp07.sh descarga <archivo>`: el script altera el video para forzar que se vuelva a bajar y corta la red 1 s después de que empieza la descarga.

| # | Archivo | Descarga empezó | Corte | Nombre final durante el corte | `.part` a los 5 s / al final | Excepciones | Completo y con su hash tras restaurar |
|---|---|---|---|---|---|---|---|
| 1 | Estudia en la UNRaf | 12:05:34 | +1 s, 60 s | no | sí / no | 0 | 12:07:34 (+52,5 s) |
| 2 | Facultades de la UNRaf | 12:09:41 | +1 s, 60 s | no | sí / no | 0 | 12:11:47 (+58,5 s) |

La descarga cortada quedó como temporal `.part` y nunca con el nombre que usa el player. Al fallar la descarga, el cliente borró el temporal. Tras volver la red, el archivo se bajó entero y con el SHA-256 que indica el sync. Esta vez el script exige ese hash, no sólo que exista el nombre (§4, 06/11, falso ✅). El broker registró la caída durante el primer corte (LWT a las 12:06:23) y la reconexión a las 12:06:43.

**CP09 — ✅ cumple (5 repeticiones por vector).** Corrió `cp09.py --repeticiones 5`: API por HTTP y broker por TLS en el 8883. Control: la API con la clave real responde 200.

| Vector | Esperado | Resultado (5 de 5) |
|---|---|---|
| API sin clave | 401 | 401 |
| API con clave inválida | 401 | 401 |
| Media sin clave | 401 | 401 |
| MQTT anónimo, 8883 | rechazado | rechazado |
| 1883 sin TLS desde la red | cerrado | cerrado |
| MQTT con clave incorrecta | rechazado | rechazado |
| El reproductor publica una alerta | no llega | no llegó |

**CP08 — ✅ cumple (6 de 6: 3 colgado, 3 red).** El LWT sale del log del daemon (`telemetria.log`).

| # | Variante | Caída | LWT (broker) | Desconectado en el panel | Demora | Volvió a Conectado |
|---|---|---|---|---|---|---|
| 1 | colgado | 12:15:26 | 12:16:56 (+90 s) | 12:17:37 | **131,4 s** | +19,6 s |
| 2 | colgado | 12:18:20 | 12:19:10 (+50 s) | 12:20:23 | **122,8 s** | +17,5 s |
| 3 | red | 12:21:15 | 12:21:55 (+40 s) | 12:23:20 | **125,1 s** | +16,7 s |
| 4 | colgado | 12:37:32 | 12:38:57 (+85 s) | 12:39:51 | **138,4 s** | +17,5 s |
| 5 | red | 12:40:21 | 12:41:23 (+62 s) | 12:42:35 | **133,9 s** | +18,6 s |
| 6 | red | 12:42:58 | 12:44:22 (+84 s) | 12:45:44 | **166,2 s** | +73,3 s¹ |

¹ El CMS publicó el aviso de reconexión a las 12:45:51, 7 s después de restaurar la red. Los 73 s son lo que tardó en refrescarse el panel, no el sistema.

**Lo esperable.** El panel marca Desconectado 150 s después del último heartbeat, y ese heartbeat llega como mucho 60 s antes de la caída. Contada desde la caída, la demora esperable va de 90 a 210 s: las seis están adentro. El broker detectó la caída entre 40 y 90 s después.

**Qué registró el CMS.**
- En las corridas 2, 3 y 4, el aviso de desconexión a los navegadores (`MQTT aviso de conexión publicado … desconectado`) sale a las 12:20:16, 12:23:04 y 12:39:14. Es decir, 116, 110 y 102 s después de la caída, unos segundos o decenas de segundos antes del Enter.
- En las corridas 1, 5 y 6 no hay aviso: se restauró antes de que el mantenimiento marcara al reproductor. El panel ya lo mostraba porque calcula el estado al cargar la página, con el mismo umbral.

**Queda sin ver:** la pantalla, en las seis corridas.

### 06/11/2026 — CP07 A (archivo alterado) sobre la versión final

**Condiciones.** Versión `2714363` en la Pi, monitor Philips conectado y sin mirar la pantalla. Red: Tailscale, como en CP05. Corrió `cp07.sh alterado` con videos de la playlist de la pantalla.

| # | Archivo | Alterado | Descartado | Descarga completa | Primera reproducción después | ¿Se usó la copia mala? | ¿Cumple? |
|---|---|---|---|---|---|---|---|
| 1 | Estudia en la UNRaf | 11:06:43 | 11:06:51 | ≤ 11:07:58 | 11:07:58 | No | ✅ |
| 2 | Facultades de la UNRaf | 11:58:05 | 11:58:25 | ≤ 12:01:14 | 12:01:14 | No | ✅ |
| 3 | Estudia en la UNRaf | 12:52:36 | 12:52:51 | 12:53:37 | Sin mirar | No (el script) | ✅ |

**Resultado: ✅ cumple en 3 de 3.** En las tres el archivo terminó con el mismo SHA-256 que el original: las dos primeras se compararon a mano con el del CMS, la tercera la comparó el script.

**Falso fallo del script en las dos primeras.** `cp07.sh` comparaba el hash a los 5 s de empezar la descarga, y un video tarda más (la tercera, 46 s): daba ❌ con el archivo todavía sin bajar. El log de esas dos muestra el descarte, la descarga y la reproducción del video a su turno, sin errores. Se corrigió el script (commit `2be7df8`) y la tercera corrió con la versión corregida. El mismo commit arregla la variante B, que buscaba el temporal `.part` con un nombre que el cliente no usa.

**La detección llega antes de lo previsto.** La revisión ocurre también en la descarga anticipada que corre con el sync, no sólo al ir a reproducir: en la primera corrida, el archivo se descartó 8 s después de alterarlo, con otro video en pantalla. La playlist siguió en orden mientras se volvía a bajar.

**Queda sin ver:** la imagen en la pantalla.

### 06/11/2026 — CP05 y CP06 sobre la versión final, por log

**Condiciones.** Versión `2714363` en la Pi, monitor Philips conectado y sin mirar la pantalla. Red: la Pi llega al CMS por Tailscale; el script cortó hacia una dirección de ese rango (100.x). Playlist normal de la pantalla y sync cada minuto. Corrió `cp05_06.sh` con 300 s de corte, 3 veces seguidas.

| # | Corte | Primer uso de caché | Intervalos (s) | Reproducciones / errores | CP05 | CP06 latencia | CP06 |
|---|---|---|---|---|---|---|---|
| 1 | 10:36:15 → 10:41:16 (300,9 s) | +9,9 s | 28,2 · 25,9 · 29,4 · 31,8 · 25,5 · 30,4 · 37,7 · 26,6 · 36,5 | 6 / 0 | ✅ | 5,8 s | ✅ |
| 2 | 10:41:53 → 10:46:53 (300,6 s) | +32,3 s | 41,9 · 32,8 · 34,1 · 29,7 · 35,5 · 40,2 · 34,0 | 4 / 0 | ✅ | 11,1 s | ✅ |
| 3 | 10:47:35 → 10:52:35 (299,7 s) | +32,4 s | 42,2 · 24,4 · 31,0 · 36,4 · 27,7 · 23,1 · 42,0 · 23,2 | 6 / 0 | ✅ | 3,7 s | ✅ |

**Resultado: ✅ CP05 y CP06 cumplen en 3 de 3.** La Pi siguió reproduciendo desde la caché, sin errores, y se resincronizó entre 3,7 y 11,1 s después de volver la red, contra un límite de 60 s. Los intervalos varían entre 23,1 y 42,2 s, dentro de lo esperado.

**Queda sin ver:** que la imagen en la pantalla no se haya interrumpido. El script lo comprueba por las reproducciones del log.

### 05/11/2026 — CP04 sobre la versión final, por log

**Condiciones.** Versión `2714363` en la Pi, monitor Philips conectado y sin mirar la pantalla, parlante apagado. Red sin comprobar, como en CP01.

**Cómo se corrió.** Un script hizo los 10 Activar y Desactivar por HTTP real contra el CMS, sobre una alerta de alcance Todas (id 59), con 15 s de alerta y 20 s entre una repetición y la siguiente. La alerta se borró al terminar. La Pi era el único reproductor conectado.

| # | Se pide Activar (PC) | `MQTT alerta publicada` (CMS) | Recibida (Pi) | Pedido → Pi | Imagen, tras recibir | Primer sonido, tras recibir | Se pide Desactivar (PC) | Baja recibida (Pi) | Pedido → Pi |
|---|---|---|---|---|---|---|---|---|---|
| 1 | 14:48:03,923 | 14:48:04,044 | 14:48:03,890 | −0,03 s | 0,07 s | 0,40 s | 14:48:19,098 | 14:48:19,195 | 0,10 s |
| 2 | 14:48:39,408 | 14:48:39,638 | 14:48:39,680 | 0,27 s | 0,07 s | 1,09 s | 14:48:54,696 | 14:48:54,672 | −0,02 s |
| 3 | 14:49:14,877 | 14:49:15,086 | 14:49:15,106 | 0,23 s | 0,02 s | 1,05 s | 14:49:30,146 | 14:49:30,256 | 0,11 s |
| 4 | 14:49:50,493 | 14:49:50,655 | 14:49:50,496 | 0,00 s | 0,18 s | 0,64 s | 14:50:05,708 | 14:50:05,740 | 0,03 s |
| 5 | 14:50:25,974 | 14:50:26,207 | 14:50:26,051 | 0,08 s | 0,07 s | 1,09 s | 14:50:41,287 | 14:50:41,324 | 0,04 s |
| 6 | 14:51:01,538 | 14:51:01,715 | 14:51:01,557 | 0,02 s | 0,17 s | 1,20 s | 14:51:16,805 | 14:51:16,966 | 0,16 s |
| 7 | 14:51:37,085 | 14:51:37,327 | 14:51:37,241 | 0,16 s | 0,15 s | 1,17 s | 14:51:52,407 | 14:51:52,442 | 0,04 s |
| 8 | 14:52:12,692 | 14:52:12,953 | 14:52:12,795 | 0,10 s | 0,17 s | 0,65 s | 14:52:28,009 | 14:52:28,236 | 0,23 s |
| 9 | 14:52:48,318 | 14:52:48,504 | 14:52:48,350 | 0,03 s | 0,11 s | 0,59 s | 14:53:03,579 | 14:53:03,630 | 0,05 s |
| 10 | 14:53:23,875 | 14:53:24,139 | 14:53:23,983 | 0,11 s | 0,12 s | 0,58 s | 14:53:39,197 | 14:53:39,270 | 0,07 s |

**Resultado: ✅ cumple en 10 de 10.** Desde que se pide Activar hasta que la Pi recibe la alerta pasan 0,27 s como máximo, contra un límite de 2 s. Con 10 repeticiones, ese máximo es también el p95. Activar respondió en 158 a 319 ms y Desactivar, en 180 a 345 ms.

**La medida.** La de §3 (de `MQTT alerta publicada` a recibida) no sirve acá: en 8 de 10 repeticiones la Pi recibe *antes* de esa línea, hasta 0,16 s, porque el CMS la escribe después de publicar y los relojes pueden diferir. Por eso se midió desde el pedido, que siempre es anterior a la publicación. Aun así dos valores dan negativos, así que el reloj de la Pi va algo atrasado respecto de la PC. Si ese desfase fuera de 0,2 s, como se estimó en CP01, el máximo sería cerca de 0,5 s y seguiría cumpliendo. Las columnas "tras recibir" se miden sólo con el reloj de la Pi.

**Sonido.** En las 10 activaciones el log dice `Sonido de alerta reproduciendo` y se repite mientras la alerta sigue activa. Después de cada baja no aparece ninguna línea más. Eso muestra el intento, no que se oiga: el parlante estaba apagado. Lo último oído es del 28/10/2026, en 5 activaciones.

Durante las alertas hubo syncs periódicos (`alerta=59`) y no las cortaron. No apareció ningún 429 ni error.

**Queda sin ver ni oír:** la imagen de la alerta en la pantalla y el sonido.

### 05/11/2026 — CP03 sobre la versión final, por log

**Condiciones.** Versión `2714363` en la Pi, monitor Philips conectado y sin mirar la pantalla. Parlante apagado: el sonido no es parte de este caso. Red sin comprobar, como en CP01.

**Cómo se corrió.** Un script hizo las acciones por HTTP real contra el CMS (formulario de la pantalla, botones de la regla y de la alerta), con 32 s entre una y otra. Las reglas y la alerta, dirigida a esta pantalla, se crearon inactivas y se borraron al terminar. Cada playlist de prueba tenía un texto de 8 s con su nombre. Entre vuelta y vuelta se desactivó la regla A, porque el paso 1 arranca sin reglas. La regla A es la 30 y la B, la 31.

| Paso | Esperado | Vuelta 1 | Vuelta 2 | En el log de la Pi |
|---|---|---|---|---|
| 1. Sin reglas ni respaldo | Pantalla de espera | ✅ 14:36:40 | ✅ 14:40:58 | `[FALLBACK] Sin programación` |
| 2. Sólo respaldo | Playlist de respaldo | ✅ 14:37:11 | ✅ 14:41:30 | `programacion=None`, "CP03 respaldo" |
| 3. Regla A, prioridad 5 | Playlist de A | ✅ 14:37:43 | ✅ 14:42:03 | `programacion=30`, "CP03 regla A" |
| 4. Regla B, prioridad 10 | Playlist de B | ✅ 14:38:17 | ✅ 14:42:35 | `programacion=31`, "CP03 regla B" |
| 5. Se desactiva B | Vuelve a A | ✅ 14:38:47 | ✅ 14:43:06 | `programacion=30`, "CP03 regla A" |
| 6. Se activa la alerta | Alerta | ✅ 14:39:19 | ✅ 14:43:38 | `Alerta de emergencia recibida — id=58`, `ALERTA: CP03 alerta` |
| 6. Se desactiva | Vuelve a A | ✅ 14:39:51 | ✅ 14:44:10 | `Alerta desactivada — volviendo a programación normal`, "CP03 regla A" |

**Resultado: ✅ cumple en 2 de 2 vueltas, los 6 pasos.** Desde el pedido al CMS hasta el `Sync OK`, los cambios de regla o de respaldo tardaron entre 0,79 y 3,17 s. La alerta llegó en 0,13 y 0,21 s, y la baja en 0,09 y 0,05 s. Estos tiempos no son un criterio de CP03 y dependen de los relojes de las dos máquinas (§2.2).

Durante la alerta hubo un sync periódico (`programacion=30 alerta=58`) y no la cortó. Al terminar, la Pi volvió a su playlist original y no apareció ningún 429 ni error.

**Queda sin ver:** lo que se dibujó en la pantalla.

### 05/11/2026 — CP01 sobre la versión final, por log

**Condiciones.** Versión `2714363` en la Pi, monitor Philips conectado y sin mirar la pantalla. Red: la Pi llega al CMS por lo que indique su `/etc/hosts` (Tailscale según `09` §16; no se comprobó en esta corrida).

**Cómo se corrió.** Los 10 Guardar los hizo un script por HTTP real contra el CMS, con 36 s entre uno y otro. Para que cada cambio se viera enseguida, la pantalla usó una playlist de prueba de dos textos de 8 s, y al terminar volvió a la suya. El título llevaba el número de repetición, así el log muestra que se reproduce la versión nueva.

| # | `MQTT comando publicado` (CMS) | Aviso recibido (Pi) | `Sync OK` (Pi) | Latencia | Título nuevo en el log, tras el aviso |
|---|---|---|---|---|---|
| 1 | 13:22:24,800 | 13:22:24,635 | 13:22:26,462 | 1,66 s | "CP01 prueba 1", 1,98 s |
| 2 | 13:23:01,253 | 13:23:01,096 | 13:23:03,291 | 2,04 s | "CP01 prueba 2", 2,27 s |
| 3 | 13:23:40,590 | 13:23:40,422 | 13:23:42,249 | 1,66 s | "CP01 prueba 3", 1,91 s |
| 4 | 13:24:17,042 | 13:24:16,875 | 13:24:18,695 | 1,65 s | "CP01 prueba 4", 1,84 s |
| 5 | 13:24:53,589 | 13:24:53,426 | 13:24:55,168 | 1,58 s | "CP01 prueba 5", 1,76 s |
| 6 | 13:25:30,158 | 13:25:29,993 | 13:25:30,870 | 0,71 s | "CP01 prueba 6", 1,01 s |
| 7 | 13:26:06,662 | 13:26:06,501 | 13:26:08,980 | 2,32 s | "CP01 prueba 7", 2,52 s |
| 8 | 13:26:43,208 | 13:26:43,151 | 13:26:44,702 | 1,49 s | "CP01 prueba 8", 1,60 s |
| 9 | 13:27:19,747 | 13:27:19,583 | 13:27:20,506 | 0,76 s | "CP01 prueba 9", 1,09 s |
| 10 | 13:27:56,266 | 13:27:56,103 | 13:27:58,276 | 2,01 s | "CP01 prueba 10", 2,32 s |

**Resultado: ✅ cumple en 10 de 10.** Latencia promedio 1,59 s, máxima 2,32 s, contra un límite de 60 s. La parte mayor es la demora al azar de 0 a 2 s del aviso, que es a propósito.

**Relojes.** El aviso aparece en la Pi unos 0,16 s *antes* de que el CMS registre la publicación, algo imposible con relojes iguales (en la repetición 8, 0,06 s). O el reloj de la Pi va atrasado, o el CMS registra después de publicar, o ambas cosas. Con esos relojes, la latencia puede estar subestimada en unos 0,2 s. No cambia el veredicto. La última columna se mide sólo con el reloj de la Pi, sin ese error.

**Queda sin ver:** el texto en la pantalla.

### 28/10/2026 — Acceso remoto de desarrollo (Tailscale y espejo), en casa

No es un caso de prueba de la tesis: es la herramienta de `09` §16 para trabajar con la Pi lejos de la PC.

| Paso | Resultado |
|---|---|
| La Pi apunta al CMS por la IP de Tailscale de la PC | `curl` → 401, `Sync OK` y MQTT conectado a `spui-broker.unraf.local:8883` ✅ (antes, 403 hasta reiniciar Apache con `Restart-Service`) |
| Deploy por Tailscale | ✅ |
| Espejo: imagen en VLC desde la PC | Casi en tiempo real ✅ |
| Espejo: sonido | El tono de `probar` y una alerta suenan en la PC y en el monitor ✅ (la primera versión, con el plugin `multi`, daba underruns: se cambió por `alsaloop`) |
| Videos con el espejo prendido | Sin trabarse ✅ |

**Desde la red del trabajo (29/10/2026) — ✅:** SSH a la Pi, reproductor Conectado en el CMS, espejo con imagen y sonido (unos segundos de demora, suficiente para desarrollar).

### 28/10/2026 — C2: el 1883 sin TLS cerrado a la red

**Cambio:** `listener 1883 127.0.0.1` en el broker (`config/mosquitto/mosquitto.conf`, copiado y validado con `--test-config`) y se borraron las reglas de firewall del 1883 (`SPUI - Mosquitto LAN`, `SPUI - Mosquitto desde VM`). Después del reinicio, el broker escucha `0.0.0.0:8883` y `127.0.0.1:1883`.

**Reconexión:** la Pi (versión `c13977b` + C2) volvió a conectar sola a `spui-broker.unraf.local:8883` como `spui-repro-17`, se suscribió a alertas y comandos y publicó su estado online, sin tocar nada. En el CMS el reproductor siguió Conectado, y una alerta de prueba se mostró y se desactivó en el acto: el CMS publica por 8883 después del reinicio del broker.

**CP09 desde la Pi — ✅ cumple (5 repeticiones, 21:13).**

| Vector | Esperado | Rep. 1–5 | ¿Cumple? |
|---|---|---|---|
| API sin clave | 401 | 401 ×5 | ✅ |
| API con clave inválida | 401 | 401 ×5 | ✅ |
| Media sin clave | 401 | 401 ×5 | ✅ |
| MQTT anónimo, puerto 8883 | rechazado | rechazado ×5 | ✅ |
| Puerto 1883 sin TLS desde la red | cerrado | sin respuesta (timeout) ×5 | ✅ |
| MQTT con clave incorrecta | rechazado | rechazado ×5 | ✅ |
| Reproductor publica una alerta | no llegó | no llegó ×5 | ✅ |

El script de esa corrida marcó ❌ el vector del 1883 porque sólo aceptaba "conexión rechazada". Sin regla para ese puerto, el firewall de Windows descarta el paquete en silencio, así que la Pi ve un timeout: el puerto igual es inalcanzable desde la red. Desde entonces `cp09.py` cuenta las dos respuestas como cerrado.

### 28/10/2026 — Tanda 3, con el monitor Philips (DDC/CI, sin CEC)

**CP10 y brillo (B2) — ✅ cumplen (1 repetición).**

| Paso | Configuración | Esperado | Resultado |
|---|---|---|---|
| Brillo | Regla de 17:20 a 17:25 con brillo 30 % | Brillo real del monitor al 30 % de la referencia (73) ≈ 22 | `ddcutil getvcp 10` → **22** de 100 ✅ |
| Apagado | Se pasa la hora de apagado (17:25) | El monitor entra en reposo | Se apagó del todo ✅ |
| Encendido | Encendido 2 min después, brillo 100 | El monitor se prende solo a esa hora | Se prendió a la hora ✅ |

Con este monitor el apagado es por corte de señal HDMI (no responde a CEC) y el brillo es el real, por DDC/CI, relativo al que tenía configurado. Falta el Smart TV (CEC y oscurecido por software).

**Aviso de cambio manual (VCP 0x02) — el Philips lo implementa.** Antes de tocar nada, `getvcp 02` → `0x01` ("No new control values"). Después de cambiar el brillo con los botones del monitor → `0x02` ("One or more new control values have been saved"). Es lo que usa `ddc.hubo_cambio_manual()` para tomar un brillo manual como nueva referencia en los momentos clave, sin consultar el monitor periódicamente.

**B6 YouTube — ❌ no se reproduce.** VLC no abre la URL de YouTube: queda en `State.Opening` y el log informa `El contenido no llegó a mostrarse en pantalla`. Además, la pantalla quedaba trabada los 10 s del contenido antes de pasar al siguiente. Esa espera se corrigió el mismo día: un contenido que VLC no logra mostrar se saltea en el acto. Después se probó bajarlo en la Pi con `yt-dlp` (con Deno y ffmpeg): desde la PC anduvo, pero YouTube frenó a la Pi en todos sus modos de acceso (429 y "Sign in to confirm you're not a bot"). **Decisión de Mateo: se saca el tipo YouTube;** un video de YouTube se baja desde la PC y se sube como video (`06` §5).

### 28/10/2026 — Tanda 2, desde el CMS con la Pi y el monitor Philips

**Condiciones:**
- Pi `spui-pi-01` con el monitor conectado, versión `ad78d0b`; `PRUEBA PRINCIPAL` (imagen 10 s, texto 10 s, video 23 s) y sync cada 1 min.
- Las latencias salen de cruzar dos fuentes: la hora de llegada de cada POST al Apache del CMS (`c:\wamp64\logs\access.log`, resolución de 1 s) y la hora del evento en el journal de la Pi (`journalctl -o short-unix`, con microsegundos).
- Como el POST llegó en algún momento dentro de ese segundo, cada valor es una **cota superior**. La PC no sincroniza su reloj, y en 2 de los 15 eventos la Pi registró el evento unas décimas antes del segundo de Apache. Para criterios de 2 y 60 s esa incertidumbre no cambia el veredicto.

**CP01 — ✅ cumple en 5 de 10 repeticiones** (Mateo hizo 5; las 5 se vieron en el monitor).

| # | Guardar (Apache) | Sync OK en la Pi | Latencia | Texto nuevo en pantalla |
|---|---|---|---|---|
| 1 | 16:43:00 | 16:43:01,589 | ≤ 1,6 s | sí |
| 2 | 16:43:30 | 16:43:30,225 | ≤ 0,2 s | sí |
| 3 | 16:43:51 | 16:43:53,528 | ≤ 2,5 s | sí |
| 4 | 16:44:06 | 16:44:08,025 | ≤ 2,0 s | sí |
| 5 | 16:44:25 | 16:44:26,159 | ≤ 1,2 s | sí |

Máximo ≤ 2,5 s, frente a un criterio de 60 s. Incluye los 0 a 2 s de azar a propósito del `sync_ahora`. En cada caso la playlist se cortó y volvió a empezar, y el texto nuevo apareció en su turno, 10 s después.

**CP04 — ✅ cumple en 5 de 10 repeticiones** (Mateo hizo 5; la quinta es el paso 6 de CP03).

| # | Activar (Apache) | Alerta recibida en la Pi | Latencia | Desactivar (Apache) | Baja recibida | Latencia | Sonido |
|---|---|---|---|---|---|---|---|
| 1 | 16:45:51 | 16:45:51,519 | ≤ 0,5 s | 16:46:12 | 16:46:12,617 | ≤ 0,6 s | sí (oído y en el log) |
| 2 | 16:46:25 | 16:46:25,520 | ≤ 0,5 s | 16:47:19 | 16:47:19,181 | ≤ 0,2 s | sí |
| 3 | 16:48:19 | 16:48:19,387 | ≤ 0,4 s | 16:48:49 | 16:48:49,499 | ≤ 0,5 s | sí |
| 4 | 16:48:53 | 16:48:52,975 | ≈ 0 s | 16:49:09 | 16:49:08,815 | ≈ 0 s | sí |
| 5 | 16:57:12 | 16:57:12,085 | ≤ 0,1 s | 16:57:18 | 16:57:18,229 | ≤ 0,2 s | sí |

Máximo ≤ 0,5 s, frente a un criterio de 2 s. La imagen de la alerta aparece entre 0,02 y 0,15 s después de recibirla. El sonido arranca entre 0,3 y 0,9 s después, y se repite al terminar mientras la alerta sigue activa. Mateo la escuchó en todas las activaciones.

**CP03 — ✅ cumple en 1 de 2 vueltas** (Mateo hizo una; los 6 pasos dieron lo esperado).

| Paso | Configuración | Esperado | Visto en el monitor | En el log de la Pi |
|---|---|---|---|---|
| 1 | Sin respaldo ni reglas | Pantalla de espera | Pantalla de espera ⚠ | 16:51:15 |
| 2 | Respaldo `PRUEBA PRINCIPAL` | Playlist principal | Ni bien se guarda | 16:53:23 |
| 3 | Regla A, prioridad 5 | REGLA A | REGLA A | `programacion=7`, 16:55:06 |
| 4 | + Regla B, prioridad 10 | REGLA B | REGLA B | `programacion=8`, 16:56:31 |
| 5 | Se desactiva B | REGLA A | REGLA A | `programacion=7`, 16:56:51 |
| 6 | Alerta y baja | Alerta, después REGLA A | Alerta, después REGLA A | 16:57:12 → 16:57:18 |

Cada cambio llegó a la pantalla en 1 a 2 s.

**Observaciones de Mateo que no hacen fallar el caso, pero hay que corregir:**
- **Pantalla de espera ilegible de lejos.** El texto "UNRaf / Sistema de Pantallas Informativas" se ve chiquito en el centro: la imagen se genera con la fuente de mapa de bits de Pillow, que no escala. **Corregido el 28/10:** "UNRaf" en grande con la fuente de marca y el nombre del sistema debajo (`_fallback_v2.png`).
- **El formulario de reglas de Programación se ve desprolijo,** en el alta y en la edición. **Corregido el 28/10:** etiquetas a la izquierda, los 7 días en una grilla pareja (4 + 3 en celular) y Prioridad, Estado y Repetir alineados. La sangría de Bootstrap (`.form-check` y `.form-switch`) corría los interruptores.

### 25 y 27/10/2026 — Tanda 1, con la Pi y el monitor Philips

**Condiciones:**
- Pi `spui-pi-01` por Wi-Fi en la misma LAN que el CMS, con el monitor conectado. Versión `943b3aa` el 25/10 y `ad78d0b` el 27/10 (sólo cambió el listado de `cp07.sh`; el cliente es el mismo).
- Playlist de respaldo `PRUEBA PRINCIPAL` (imagen 10 s, texto 10 s, video 1080p de 23 s) y sync cada 1 min.
- Los scripts de `pi-client/pruebas/` corrieron en la Pi. Las horas del LWT salen de `C:\ProgramData\spui\telemetria.log`, en la PC.

**CP09 — ✅ cumple (5 repeticiones por vector, desde la Pi).**

| Vector | Esperado | Rep. 1–5 | ¿Cumple? |
|---|---|---|---|
| Control: API con la clave real | 200 | 200 | ✅ |
| API sin clave | 401 | 401 ×5 | ✅ |
| API con clave inválida | 401 | 401 ×5 | ✅ |
| Media sin clave | 401 | 401 ×5 | ✅ |
| MQTT anónimo, puerto 8883 | rechazado | rechazado ×5 | ✅ |
| MQTT anónimo, puerto 1883 sin TLS | rechazado | rechazado ×5 | ✅ |
| MQTT con clave incorrecta | rechazado | rechazado ×5 | ✅ |
| Reproductor publica una alerta | no llegó | no llegó ×5 | ✅ |

**CP07 A — ✅ cumple (3 de 3).**

| # | Archivo | Alterado | Descartado (log) | Vuelto a bajar | Hash final = original |
|---|---|---|---|---|---|
| 1 | `ContenidoPrueba` (`IMG-20241020-155457-…-6add45e291f90.jpg`) | 25/10 20:41:13 | 20:41:41 (+28,3 s) | 20:41:41 | sí |
| 2 | ídem | 27/10 22:10:45 | 22:10:59 (+14,2 s) | 22:10:59 | sí |
| 3 | ídem | 27/10 22:12:30 | 22:12:51 (+21,5 s) | 22:12:51 | sí |

Un primer intento de la repetición 2 (25/10) se cortó a mano. El script listaba todo el caché por fecha, el orden había cambiado y el número elegido ya era una foto que no estaba en la playlist, así que nunca se mostró. Se corrigió el script: ahora lista sólo las imágenes y videos de la playlist en pantalla, con su título. Esa foto quedó alterada en el caché; la Pi la va a descartar y volver a bajar la próxima vez que la muestre, que es justamente lo que prueba el caso.

**CP07 B — ✅ cumple (2 de 2).**

| # | Archivo | Descarga empezó | Corte | Nombre final durante el corte | `.part` durante el corte | Excepciones | Completo tras restaurar |
|---|---|---|---|---|---|---|---|
| 1 | `videoplayback-1-6ade9619d9018.mp4` | 20:57:56 | +1 s | no | no (descarga fallida, borrado) | 0 | 20:59:34 (+30,2 s) |
| 2 | `videoplayback-2-6ade9857281dd.mp4` | 21:02:12 | +1 s | no | no | 0 | 21:03:49 (+30,2 s) |

La descarga cortada nunca quedó con el nombre que usa el player, y se completó en el primer reintento tras volver la red.

**CP08 — ✅ cumple (6 de 6: 3 colgado, 3 red).**

| # | Variante | Caída | LWT (broker) | Desconectado en el panel | Demora | Volvió a Conectado |
|---|---|---|---|---|---|---|
| 1 | colgado | 21:05:24 | 21:06:54 (+90 s) | 21:07:25 | **120,7 s** | +14,9 s |
| 2 | colgado | 21:08:03 | 21:08:56 (+53 s) | 21:10:26 | **142,5 s** | +13,0 s |
| 3 | red | 21:10:57 | 21:11:58 (+61 s) | 21:12:59 | **122,8 s** | +39,2 s |
| 4 | red | 21:13:46 | 21:14:57 (+71 s) | 21:16:20 | **154,6 s** | +19,0 s |
| 5 | colgado | 27/10 22:17:59 | 22:18:31 (+32 s) | 22:19:52 | **112,7 s** | +6,5 s |
| 6 | red | 27/10 22:20:13 | 22:21:24 (+71 s) | 22:22:43 | **150,6 s** | +14,9 s |

Todas dentro de lo esperado por diseño: 150 s desde el último heartbeat, que es como mucho 60 s antes de la caída, más hasta 60 s del mantenimiento. El broker detecta la caída por el keepalive (60 s × 1,5) entre 53 y 90 s antes de que lo muestre el panel, que usa sólo el heartbeat (ver §3, CP08).

**CP05 y CP06 — ✅ cumplen (3 de 3).**

| # | Corte | Primer uso de caché | Intervalos (s) | Reproducciones / errores | CP05 | CP06 latencia | CP06 |
|---|---|---|---|---|---|---|---|
| 1 | 25/10 21:17:22 → 21:22:22 (300,6 s) | +45,0 s | 23,5 · 28,4 · 33,4 · 35,5 · 21,3 · 39,3 · 28,9 · 38,3 | 21 / 0 | ✅ | **33,8 s** | ✅ |
| 2 | 27/10 22:23:07 → 22:28:08 (300,7 s) | +47,4 s | 38,2 · 33,9 · 25,8 · 28,9 · 24,7 · 25,7 · 26,9 · 38,3 | 21 / 0 | ✅ | **38,6 s** | ✅ |
| 3 | 27/10 22:30:41 → 22:35:41 (300,6 s) | +5,8 s | 38,4 · 22,3 · 25,3 · 35,0 · 31,5 · 39,0 · 35,6 · 34,5 | 21 / 0 | ✅ | **0,8 s** | ✅ |

En la repetición 3, el primer uso de la caché (+5,8 s) y la resincronización (0,8 s) salieron cortos porque un reintento cayó justo después del corte y otro justo después de restaurar: es el azar de los reintentos, no otra cosa. Con las tres, CP06 queda entre 0,8 y 38,6 s, siempre por debajo de los ~43 s del diseño. Los intervalos varían entre 21 y 39 s: el jitter funciona, y desde el 24/10 lo hace aunque la playlist incluya un video de 23 s. El primer uso de la caché llegó a los 45 s porque el cliente nota el corte en su próximo sync, que con intervalo de 1 minuto puede tardar hasta 60 s.

### 21/10/2026 — CP09 en banco, con un reproductor simulado desde la PC

**Condiciones:**
- `pruebas/cp09.py` corrido en la PC del CMS con las credenciales de un reproductor `[SIM]`, creado con `tools/simulador/sim.php preparar 1` y borrado al terminar.
- Broker real: 8883 con TLS y verificación de hostname contra `spui-broker.unraf.local`. API real: `http://intranet/api/spui`.
- 3 repeticiones por vector. No reemplaza la corrida desde la Pi: falta la red real entre la Pi y el CMS.

| Vector | Esperado | Rep. 1 | Rep. 2 | Rep. 3 | ¿Cumple? |
|---|---|---|---|---|---|
| Control: API con la clave real | 200 | 200 | — | — | ✅ |
| API sin clave | 401 | 401 | 401 | 401 | ✅ |
| API con clave inválida | 401 | 401 | 401 | 401 | ✅ |
| Media sin clave | 401 | 401 | 401 | 401 | ✅ |
| MQTT anónimo, puerto 8883 | rechazado | rechazado | rechazado | rechazado | ✅ |
| MQTT anónimo, puerto 1883 sin TLS | rechazado | rechazado | rechazado | rechazado | ✅ |
| MQTT con clave incorrecta | rechazado | rechazado | rechazado | rechazado | ✅ |
| Reproductor publica una alerta | no llegó | no llegó | no llegó | no llegó | ✅ |

**Control positivo del último vector** (3 de 3): el CMS, que sí tiene permiso, publicó una marca sin `retain` en `spui/alertas/emergencia`, y el mismo suscriptor del reproductor la recibió las 3 veces. El suscriptor puede leer ese topic, así que "no llegó" en el vector se debe a la ACL de publicación del broker, no a un suscriptor que no recibe nada. Desde esta corrida, el script también comprueba que el broker acepte la suscripción (SUBACK distinto de 128). Si no la acepta, el vector da "no se pudo probar".

**Veredicto en banco:** ✅ cumple. **Pendiente:** la corrida desde la Pi, con 5 repeticiones.

### 19/10/2026 — preparación, con la Pi por SSH y sin pantalla

**Condiciones:**
- Pi `spui-pi-01` por Wi-Fi en la misma LAN que el CMS, sin monitor conectado.
- Reloj de la Pi sincronizado por NTP. La PC no sincroniza (`Local CMOS Clock`), pero su desfase medido es de **+0,03 s, estable** (5 muestras contra `pool.ntp.org` y 5 contra `time.windows.com`). Para los 2 s de CP04 es despreciable, así que no se corrige.

**Resultados:**
- **Tests del cliente en la Pi:** 54 de 54 OK.
- **Puerto MQTT de la Pi:** 8883 con TLS (`MQTT_TLS=true`), host `spui-broker.unraf.local`. La parte de la Pi de C2 ya está hecha; el 1883 se cerró en el broker el 28/10.
- **CP09 (API):** no se pudo ejecutar. Los 15 pedidos dieron `000`, sin conexión. La Pi hacía ping al CMS, pero el puerto 80 no respondía ni pidiendo por IP. La causa estaba en el host: ESET manejaba el firewall e ignoraba las reglas de Windows (`docs/README.md` §3, hecho 18). Se desinstaló ESET el 21/10. **Repetir CP09.**
- **Observación, no cuenta como corrida de CP05:** con el CMS inaccesible, el reproductor siguió funcionando con la caché del 10/10, sin caerse, y reintentó solo. Los reintentos salieron cada 33,0 s fijos: 30 s más ~3 s del chequeo de red. Es el código anterior al jitter: el servicio seguía con el PID del arranque (773) y no se había reiniciado después del deploy, aunque el código nuevo ya estaba en disco y sus tests pasaban (hecho 19). Desde el 21/10, `deploy.ps1` comprueba el reinicio y falla si no ocurrió, y el log de arranque muestra la versión desplegada. Al repetir CP05 hay que ver intervalos variables entre ~23 y ~43 s.

---

## 5. Piloto en la UNRaf (16 al 23/12/2026)

**Qué demuestra** (OE3, reformulado el 15/12/2026): que el sistema opera en un entorno real del campus **sin que la pantalla pierda contenido** durante el período, con los incidentes registrados. No se mide un porcentaje de disponibilidad.

### 5.1. Cómo está armado

| Qué | Cómo |
|---|---|
| **Pantalla** | Un TV en la oficina de Mateo, en el campus. Modelo y si tiene HDMI-CEC: se anotan el día de la instalación |
| **Reproductor** | `spui-pi-01` (Raspberry Pi 4), el del banco, con el endurecimiento aplicado (`09` §18) |
| **Red** | Wi-Fi institucional `UNRaf`, cargada antes de llevar la Pi (`09` §6.3). Es provisoria, hasta que se defina la conexión de las pantallas |
| **Servidor** | **La VM de ensayo** (`08` §4.1), igual a la de producción y con HTTPS, en la PC de trabajo de Mateo. La Pi llega por Tailscale. No se usa infraestructura de la UNRaf |
| **Horario del servidor** | Prendido de lunes a viernes de 8 a 15, mientras la PC está encendida. **Fuera de ese horario la pantalla sigue con su caché:** es el funcionamiento sin conexión (OE2, CP05) en condiciones reales. El panel la ve desconectada y no llegan alertas nuevas; se registra como corte esperado, no como falla |
| **Horario energético** | Lunes a viernes, encendida de 8:00 a 15:00; sábado y domingo, apagada. La Pi lo aplica aunque el servidor esté apagado, así el TV no queda prendido el fin de semana |

### 5.2. Calendario

| Fecha | Servidor | Qué pasa |
|---|---|---|
| Lun 15 (noche, en casa) | — | **Preparación** (§5.3) |
| Mié 16 | 8–15 | **Instalación** en la oficina (§5.4). Empieza el registro |
| Jue 17 | **Apagado todo el día** (paro) | La pantalla opera sólo con la caché |
| Vie 18 | 8–15 | Operación normal. Antes de irse, comprobar que el TV se apague a las 15:00 |
| Sáb 19 y dom 20 | Apagado | Pantalla apagada por horario |
| Lun 21 y mar 22 | 8–15 | Operación normal |
| Mié 23 | 8–15 | **Cierre** (§5.6) |

### 5.3. Preparación (la noche del 15/12, con la Pi en casa)

1. **El código nuevo en la VM** (`11` §1.1, con un `git bundle`). Trae las correcciones de la evaluación heurística: «Guardar y activar» en las alertas, «Todo el día» en Programación, y el resto.
2. **El código nuevo en la Pi** con `deploy.ps1` (`11` §3). Hace falta **antes** del paso 3: lleva el `endurecer.sh` que corre las actualizaciones separadas de la sesión SSH y avisa si hace falta reiniciar.
3. **Actualizaciones de la Pi** (`09` §18.3), por la red local y no por Tailscale, con el reinicio si lo pide. Anotarlas en la bitácora de `11`.
4. **Cargar el Wi-Fi `UNRaf`** (`09` §6.3).
5. **En el panel de la VM:**
   - un edificio y una ubicación para la oficina, y mover la pantalla ahí;
   - el horario energético de §5.1: de lunes a viernes, encendido 08:00 y apagado 15:00. **Sábado y domingo, «Apagada todo el día»** (opción agregada el 15/12/2026; un día sin horario queda siempre encendido). Antes de tenerla se usó 00:00 a 00:01 con brillo 0;
   - el intervalo de sincronización del reproductor en **5 minutos** (hoy está en 1, de las pruebas);
   - una playlist con contenido real: un cronograma, un video, una imagen y un QR, como respaldo de la pantalla.
6. **Si da el tiempo:** la verificación del QR (§3, *Complementaria QR*).
7. **Anotar en la bitácora de `11`** las versiones que quedaron en la VM y en la Pi.

### 5.4. Instalación (miércoles 16)

**Antes de salir de casa:**
- La Pi, su fuente y el cable HDMI.
- La PC donde corre la VM de ensayo (la misma con la que preparaste todo), con la VM y Tailscale. **El panel y la Pi dependen de esa PC prendida.**
- Para mirar el journal de la Pi hace falta una computadora con Tailscale y **con tu llave SSH cargada en la Pi** (`09` §18). La PC con la que hiciste la preparación sirve.
- Un teclado USB, por las dudas (paso 3).
- Los comandos de abajo usan `spui-pi-01`, el nombre de la Pi en Tailscale. Si `ssh` dice que no lo encuentra, usar la IP que empieza con `100.` que muestra la app de Tailscale para esa Pi.

**En la oficina:**

1. **Prender la PC y la VM.** En la PC, abrir el panel en `https://<nombre_vm>.<tailnet>.ts.net/Intranet/public/spui`. Si abre, el servidor está.
2. **Conectar la Pi:** primero el HDMI al TV (el TV prendido, en esa entrada), **después** la corriente a la Pi. En ese orden la Pi lee del TV las resoluciones que acepta. A los 30 a 60 segundos aparece SPUI en el TV.
3. **Que la Pi entre a la red.** En el panel, **Reproductores**: `spui-pi-01` tiene que pasar a **Conectado** en uno o dos minutos. Si no pasa:
   - **Si en el TV se ve el contenido** pero el panel no la ve: la Pi tiene red pero no llega a la VM. Revisar que la PC y la VM estén prendidas y con Tailscale conectado.
   - **Si el TV muestra la pantalla de espera o nada:** conectar el teclado a la Pi y apretar **Ctrl+Alt+F2**. Aparece una pantalla negra con `login:`. Entrar con `mateo` y tu contraseña, y escribir:
     ```bash
     nmcli device status              # wlan0 tiene que decir "connected" y "UNRaf"
     sudo nmcli connection up UNRaf   # si no está conectada: la conecta (pide tu contraseña)
     ```
     Si `connection up` da error de clave, la clave del Wi-Fi se cargó mal: volver a cargarla con `09` §6.3, desde esta misma consola. Para volver a SPUI: **Ctrl+Alt+F1**.
4. **Contenido en pantalla:** el TV muestra la playlist de respaldo a pantalla completa, sin bordes negros ni cursor del mouse.
5. **Alerta con sonido:**
   - En el panel, **Alertas → + Nueva alerta**. Título `Prueba`, un mensaje cualquiera, **¿A qué pantallas llega?: Todas las pantallas**.
   - **Guardar y activar** → confirmar.
   - El TV muestra la alerta en uno o dos segundos y suena el tono. Si no suena, revisar el volumen del TV y `09` §8.6.
   - En la tarjeta de la alerta, **Desactivar** → confirmar. El TV vuelve a la playlist y el sonido se corta.
   - **Más → Eliminar** la alerta de prueba.
6. **Cómo se apaga este TV (CP10 con TV):**
   - **Qué tipo de apagado usa.** En la computadora con Tailscale:
     ```powershell
     ssh -t mateo@spui-pi-01 "sudo journalctl -u spui -b --no-pager | grep 'Pantalla: apagado por'"
     ```
     La línea dice `apagado por cec` (el TV responde a HDMI-CEC y se va a apagar de verdad) o `apagado por senal` (la Pi corta la señal HDMI). Si dice `senal` y el TV tiene CEC en su menú (Anynet+ en Samsung, Bravia Sync en Sony, SimpLink en LG), activarlo, reiniciar el reproductor (`ssh -t mateo@spui-pi-01 "sudo systemctl restart spui"`) y volver a mirar.
   - **Un apagado de prueba.** En el panel, **Pantallas →** la del TV **→ Más → Energía →** en la fila de hoy, el **lápiz** (Editar; en esa ventana los botones son sólo íconos y el nombre aparece al pasar el mouse). «Encendida en un horario»: encendido 08:00, **apagado: la hora actual más 5 minutos**, brillo **30 %**. Guardar.
   - **Mirar el TV.** Desde que se guarda, la imagen se ve más oscura: un TV no deja bajar su brillo real, así que la Pi oscurece la imagen. A la hora de apagado:
     - con `cec`, el TV se apaga como con el control;
     - con `senal`, el TV muestra «sin señal» o se va solo a reposo: anotar si se fue a reposo y a los cuántos minutos.
   - **Volver al horario del piloto.** Energía → el lápiz de hoy → apagado **15:00**, brillo **100 %**. Guardar. El TV se vuelve a encender solo en unos segundos. Con `senal`, si el TV se fue a reposo, puede hacer falta prenderlo con el control: anotarlo.
   - Anotar en la tabla de §3, CP10: tipo de apagado, si se apagó a la hora, si volvió solo y cómo se vio el brillo.
7. **Para el Anexo C**, anotar:
   - ubicación (edificio y oficina);
   - conexión: Wi-Fi `UNRaf`;
   - marca y modelo del TV (están atrás, en la etiqueta);
   - fecha y hora en que quedó funcionando;
   - una **foto** del TV mostrando contenido.
8. **Bitácora:** una línea en `11` §10 con la instalación.

### 5.5. Registro diario

Un renglón por día en la tabla de abajo, también los días sin servidor. Lleva unos 5 minutos.

**1. Lo que se vio** (si estuviste en la oficina): ¿el TV mostraba contenido? ¿Se apagó a las 15:00?

**2. El journal de la Pi.** Desde la computadora con Tailscale, cambiando las fechas (el journal guarda varios días, `09` §6.1):
```powershell
ssh -t mateo@spui-pi-01 "sudo journalctl -u spui --since '2026-12-16 00:00' --until '2026-12-17 00:00' --no-pager | grep -E 'Sync OK|Usando caché|Sync falló|ENCENDER|APAGAR|Fuera de horario|ERROR|SPUI Client iniciado|certificate'"
```
Qué buscar:

| Línea | Qué significa |
|---|---|
| `Sync OK` | Habló con la VM. La primera y la última del día dicen entre qué horas hubo servidor |
| `Sync falló` o `Usando caché` | No llegó a la VM y siguió con lo guardado. Esperable con la PC apagada; **es incidente** si pasa con la PC prendida |
| `ENCENDER` / `APAGAR` | El horario energético. Tiene que haber un `ENCENDER` cerca de las 08:00 y un `APAGAR` a las 15:00 los días hábiles |
| `SPUI Client iniciado` | El reproductor arrancó. Fuera de un reinicio que hayas pedido, **es incidente**: se reinició solo |
| `ERROR` o `certificate` | **Incidente:** copiar la línea a Observaciones |

**3. El panel de la VM** (si estuvo prendido): en **Reproductores**, `spui-pi-01` Conectado; en **Más → Telemetría**, que la temperatura no haya pasado la línea roja de 80 °C.

**Cuenta como incidente:**
- el TV sin contenido, o en negro estando encendido, en horario de uso;
- un `SPUI Client iniciado` que no pediste;
- la Pi sin llegar a la VM estando la PC prendida;
- el TV que no se apagó o no se encendió a la hora;
- cualquier `ERROR`.

**El servidor apagado fuera de horario no es un incidente:** se anota en su columna.

| Fecha | Servidor disponible | Pantalla con contenido en horario | Encendido y apagado a la hora | Incidentes | Observaciones |
|---|---|---|---|---|---|
| 16/12 |Funciona |funciona |funciona |el brillo  se cambio varias veces y en pocas ocasiones el monitor por señal respondia correctamente, se bajo a 3% y quedo alli, no hubo forma de subirlo al 100% |asegurar que el cambio de brillo funciona sea cual sea la situacion de la pantalla |
| 17/12 | No (paro) | | | | |
| 18/12 | | | | | |
| 19–20/12 | No (fin de semana) | Apagada por horario | | | |
| 21/12 | | | | | |
| 22/12 | | | | | |
| 23/12 | | | | | |

### 5.6. Cierre (miércoles 23)

Con la tabla de §5.5 completa, escribir acá:
- **Período:** desde que quedó funcionando (§5.4, paso 7) hasta el cierre.
- **Horas con servidor:** sumando, día por día, desde el primer hasta el último `Sync OK` de los días con la PC prendida.
- **Resultado de OE3:** ¿hubo algún momento, en horario de uso, en que el TV quedó sin contenido? Si pasó, cuándo y por qué.
- **Incidentes:** cada uno con su causa y lo que se hizo.
- **Funcionamiento sin conexión:** cuántas horas operó sin servidor (el paro, las tardes después de las 15, el fin de semana) y si al volver la PC se resincronizó sola: el primer `Sync OK` después de un `Sync falló`.
- **CP10 con TV:** lo anotado en §5.4, paso 6.

Después, retirar la Pi (desenchufar la corriente; no hace falta apagarla antes) y avisar: los datos pasan a `archivo/ESTADO_DESARROLLO.md` y `archivo/DATOS_PARA_INFORME.md` para la v11, y el Anexo C sale de §5.4, paso 7.

## 6. Funciones de diciembre en la Pi real (vencidos, Historial, reinicio remoto y volumen)

**Qué demuestra:** que lo de las etapas 0 a 3 de la rama `feature/notificaciones` funciona en la Pi de verdad, endurecida y sin `sudo`: lo vencido sale de pantalla a la hora (también sin red), el Historial llega con lo que pasó durante un corte, el reinicio remoto del programa y del equipo vuelve y dice cómo quedó, o avisa cuando no se puede confirmar, y el volumen de cada pantalla se oye como se configuró (§6.8).

**Con qué:** la Pi del piloto, `spui-pi-01`, apuntando **un rato** al CMS de la PC de desarrollo (que tiene la rama), y después de vuelta a la VM (§6.6). Mientras apunta a la PC, el TV muestra el contenido de la base de desarrollo y no el del piloto: anotarlo en el registro del día (§5.5) como corte programado.

**Antes de empezar:**

| Qué | Cómo se comprueba |
|---|---|
| La PC de desarrollo prendida, con WAMP, Mosquitto y el servicio `spui-telemetria` | PowerShell: `Get-Service mosquitto, spui-telemetria` → los dos `Running` |
| La rama | `git -C c:\wamp64\www\intranet\apps\spui branch --show-current` → `feature/notificaciones` |
| Las migraciones aplicadas en la base de desarrollo | `php bin/console doctrine:migrations:status --id=spui` desde `c:\wamp64\www\intranet` → `New: 0` |
| Los assets al día | `RebuildAssets.exe` |
| Tailscale en la PC y en la Pi | En la PC: `tailscale ip -4` → `<ip_tailscale_del_host>`. La de la Pi: `ssh mateo@spui-pi-01 "tailscale ip -4"` → `<ip_tailscale_de_la_pi>` |
| Tu llave SSH en la Pi y la contraseña del usuario de administración (la pide `sudo`) | `ssh mateo@spui-pi-01 hostname` → `spui-pi-01`, sin pedir contraseña |

### 6.1. Preparar la PC (una vez)

**Apache y el firewall de Windows tienen que aceptar a la Pi por su IP de Tailscale** (`09` §16.2):

1. En `c:\wamp64\bin\apache\apache2.4.59\conf\extra\httpd-vhosts.conf`, dentro de `<Directory "c:/wamp64/www/intranet/public/">`, tiene que estar `Require ip <ip_tailscale_de_la_pi>`. Si falta, agregarla y en PowerShell como administrador: `Restart-Service wampapache64`.
2. PowerShell como administrador, para ver las dos reglas:
   ```powershell
   Get-NetFirewallRule -DisplayName 'SPUI - * (Tailscale)' | ForEach-Object { '{0} → {1}' -f $_.DisplayName, (($_ | Get-NetFirewallAddressFilter).RemoteAddress -join ',') }
   ```
   Las dos (`Apache desde Pi` y `Mosquitto TLS desde Pi`) tienen que terminar en `<ip_tailscale_de_la_pi>`. Si alguna tiene otra IP (el 18/12/2026 la del broker tenía la de la PC, y con eso no llega ningún comando ni alerta por MQTT), corregirla:
   ```powershell
   Set-NetFirewallRule -DisplayName 'SPUI - Mosquitto TLS desde Pi (Tailscale)' -RemoteAddress <ip_tailscale_de_la_pi>
   Set-NetFirewallRule -DisplayName 'SPUI - Apache desde Pi (Tailscale)' -RemoteAddress <ip_tailscale_de_la_pi>
   ```

### 6.2. Llevar el cliente nuevo a la Pi y pasarla a la PC

1. **El cliente nuevo** (instala también `spui-reiniciar`), desde la PC:
   ```powershell
   cd c:\wamp64\www\intranet\apps\spui\pi-client
   .\deploy.ps1 -PiHost spui-pi-01 -PiUser mateo
   ```
   `sudo` pide la contraseña una o dos veces. Al final dice el PID antes y después y que el servicio quedó `active`.
2. **Comprobar el reinicio remoto instalado:**
   ```powershell
   ssh -t mateo@spui-pi-01 "systemctl is-active spui-reiniciar.path; systemctl show spui -p RuntimeDirectory --value; systemctl show spui -p User --value; cat /opt/spui/VERSION"
   ```
   Tiene que decir `active`, `spui`, `spui` y el commit que subiste.
3. **Mirar adónde apunta cada configuración** (sin mostrar las claves):
   ```powershell
   ssh -t mateo@spui-pi-01 "sudo grep -E '^(SPUI_API_URL|MQTT_HOST|MQTT_PORT|MQTT_TLS)=' /etc/spui/spui.env.pc /etc/spui/spui.env.vm; grep -E 'intranet|spui-broker' /etc/hosts"
   ```
   `spui.env.pc` tiene que apuntar a `http://intranet/api/spui` y al broker `spui-broker.unraf.local` en el 8883; `spui.env.vm`, al nombre de Tailscale de la VM. En `/etc/hosts`, una línea `<ip_tailscale_del_host>  intranet spui-broker.unraf.local`. Si `spui.env.vm` no existe, la Pi nunca guardó la de la VM: antes del paso 4, `ssh -t mateo@spui-pi-01 "sudo cp -p /etc/spui/spui.env /etc/spui/spui.env.vm"`.
4. **Pasarla a la PC** (`09` §16.4) y abrirle el cortafuegos hacia la PC en el acto:
   ```powershell
   ssh -t mateo@spui-pi-01 "sudo cp -p /etc/spui/spui.env.pc /etc/spui/spui.env && sudo bash /opt/spui/hardening/endurecer.sh cortafuegos-refrescar && sudo systemctl restart spui"
   ```
5. **Que llegue:** a los 30 s,
   ```powershell
   ssh -t mateo@spui-pi-01 "journalctl -u spui -n 60 --no-pager | grep -E 'Sync OK|MQTT listener conectado|MQTT suscrito a: spui/comandos'"
   ```
   Las tres líneas. En el panel de la PC (`http://localhost/spui/reproductores`), `spui-pi-01` **Conectado**.

### 6.3. Historial (etapa 1)

1. **Lo del arranque.** Reproductores → `spui-pi-01` → **Más → Historial**. En uno o dos minutos aparecen, entre otros: «Arrancó. El programa se había detenido normalmente…» (el reinicio del paso 6.2.4), «Conectado a UNRaf (NN %).», «Pantalla detectada: …» y, del CMS, «Se conectó…». Los que la Pi anotó mientras apuntaba a la VM llegan también: la VM no los acepta y la Pi los guardó.
2. **Un corte de red.** En una terminal aparte:
   ```powershell
   ssh -t mateo@spui-pi-01
   ```
   y en la Pi:
   ```bash
   source /opt/spui/pruebas/red.sh && cortar drop 600
   ```
   Esperar **5 minutos** sin cerrar esa sesión. En ese tiempo: el TV sigue mostrando contenido; el panel pasa `spui-pi-01` a **Desconectado** (en 1 o 2 minutos, cuando el broker da por caída la conexión MQTT; si el broker no lo nota, a los 150 s sin heartbeat más la revisión de cada minuto); en **Más**, Reiniciar reproductor y Reiniciar equipo quedan atenuados con el motivo. Después, en la misma sesión:
   ```bash
   restaurar
   ```
3. **Lo que tiene que llegar al volver,** sin recargar la página del Historial: de la Pi, «Dejó de sincronizar con el servidor (el servidor no respondió): muestra lo que tenía guardado.» —con `cortar drop` el pedido se queda sin respuesta; sin Wi-Fi diría «sin red»— **dentro del minuto del corte** (lo nota el heartbeat, desde el 21/12/2026) y «Volvió a sincronizar con el servidor, después de N min.», con **N igual a lo que duró el corte**, más o menos un minuto, **con la hora en que pasaron**, no la de llegada; del CMS, «Se desconectó: sin señal desde las HH:MM.» y «Se conectó, después de N min sin señal.». Arriba, en **Últimas 24 h**, **Cortes: 1**.
4. **Exportar CSV:** baja un archivo que abre en Excel con esos eventos, en las columnas **Fecha**, **Hora** (con «≈» si es aproximada), **Tipo**, **Nivel**, **Qué pasó** y **Lo anotó**.

### 6.4. Reinicio remoto (etapa 2)

Para cada caso, mirar la tarjeta de `spui-pi-01` en Reproductores y anotar los tiempos. Desde el 20/12/2026 la tarjeta muestra un **chip** («Reinicio en curso», o de color si terminó con un problema); **al tocarlo se abre el detalle**, que avanza solo. Conviene dejarlo abierto durante cada caso.

1. **Reiniciar el programa.** **Más → Reiniciar reproductor → Reiniciar.** Aparece el chip **Reinicio en curso**; tocarlo. El detalle muestra los pasos: «Esperando que la Pi confirme…», en segundos «La Pi lo recibió y se está reiniciando…». El TV queda en negro unos 15 s y vuelve. Después «Volvió en N s…» y, al minuto, el resultado: **verde** («sin problemas nuevos», y si el TV no tiene CEC, «Sigue 1 que ya estaba antes del pedido», en la lista **Seguían de antes del pedido**) y el chip desaparece; o **ámbar** («con un problema nuevo: …», completo, sin «…») y el chip queda hasta tocar **Entendido**. En la Pi:
   ```powershell
   ssh -t mateo@spui-pi-01 "journalctl -u spui -n 200 --no-pager | grep -E 'reinicio pedido|Cerrando para reiniciar|SPUI Client iniciado'"
   ```
2. **Reiniciar el equipo** (pasados 2 minutos del anterior). **Más → Reiniciar equipo → Reiniciar equipo.** El TV queda en negro alrededor de un minuto y la Pi arranca de cero. Resultado como en el paso 1. Que lo hizo la unidad de root y no el reproductor:
   ```powershell
   ssh -t mateo@spui-pi-01 "sudo journalctl -b -1 -u spui-reiniciar.service --no-pager | tail -3; sudo -l -U spui"
   ```
   La primera parte muestra `spui-reiniciar.service` del arranque anterior; la segunda, que `spui` no puede correr nada con `sudo`.
3. **La Pi no puede confirmar** (pasados 2 minutos). Es el caso en que el reinicio pasa pero el CMS no se entera. En la sesión SSH de la Pi: `source /opt/spui/pruebas/red.sh && cortar drop 600`, y **enseguida** (en menos de un minuto) **Más → Reiniciar reproductor**. `cortar` bloquea sólo lo que **sale** de la Pi: el pedido le entra por la conexión MQTT que ya estaba abierta, así que **el TV se pone en negro unos 15 s y vuelve**, pero la Pi no puede avisar. El detalle queda en «Esperando que la Pi confirme…» y, en uno o dos minutos, pasa a **rojo**: «La Pi no confirmó el pedido en un minuto: … si vuelve y lo confirma, esto se actualiza solo» (sin referencias a la documentación), y el chip pasa a **Reinicio sin confirmar**. Esperar a ver ese rojo y `restaurar`. En uno o dos minutos llegan los eventos guardados: el chip vuelve a **Reinicio en curso** y el detalle pasa solo a «Volvió…» y al minuto da el resultado; en el Historial, «La Pi confirmó tarde el reinicio del programa…». Si el TV **no** se puso en negro, el pedido no llegó (la conexión MQTT ya se había cortado): el rojo es igual de correcto, y al `restaurar` queda en rojo.
4. **No vuelve** (pasados 2 minutos). Tener lista en una terminal `ssh -t mateo@spui-pi-01 "sudo systemctl stop spui"`. **Más → Reiniciar reproductor** y, apenas la tarjeta dice «La Pi lo recibió…», correr ese comando (systemd espera 10 s antes de volver a levantarlo; el `stop` lo cancela). A los 5 minutos del pedido, el chip pasa a **Reinicio: no volvió** (rojo) y el detalle dice «No volvió en 5 minutos». Después: `ssh -t mateo@spui-pi-01 "sudo systemctl start spui"`. Como la Pi guardó el pedido, al arrancar avisa que volvió por él: la tarjeta pasa a «Volvió…» y al minuto da el resultado (el reinicio se reabre: es lo esperado, y queda en el Historial como «La Pi confirmó tarde el reinicio…»).
5. **El Historial** de `spui-pi-01` muestra cada pedido, el «recibido» de la Pi, el arranque «después del reinicio … pedido desde el CMS» y el resultado, completo. Arriba, en **Reinicios**, los pedidos.
6. **Entendido.** Si algún caso terminó en ámbar o rojo, tocar el chip → **Entendido**: el modal se cierra, el chip desaparece y el Historial anota «Se marcó como visto el resultado del reinicio…» con quién fue.

### 6.5. Lo vencido sale de pantalla (etapa 0)

1. **Con red.** En el panel de la PC: **Contenidos → + Nuevo contenido**, tipo **QR**, título `Vence con red`, cualquier enlace, **Vence el:** dentro de 5 minutos. **Guardar** → la confirmación dice «Se va a mostrar hasta el …» → **Guardar**. Agregarlo a la playlist de respaldo de la pantalla del TV (**Playlists →** la de respaldo **→ Editar → Editar ítems → Agregar → Guardar → Guardar**). El QR entra en la rotación en segundos. **A la hora de vencimiento deja de aparecer** (unos segundos de diferencia), y en Contenidos su tarjeta dice **Vencido**. En la Pi: `journalctl -u spui -n 200 --no-pager | grep 'Sync OK'` muestra un sync a esa hora, sin esperar el intervalo.
2. **Sin red.** Otro QR igual, `Vence sin red`, que venza dentro de 6 minutos, en la misma playlist. Cuando ya se ve en el TV, en la sesión SSH: `cortar drop 600`. **A la hora de vencimiento deja de aparecer igual**, sin servidor. En la Pi: `journalctl -u spui -n 300 --no-pager | grep 'venció'` → «Vence sin red» venció (…): ya no se muestra. Después `restaurar`.
3. Sacar los dos QR de la playlist y eliminarlos.

### 6.6. Volver al piloto

1. **La Pi a la VM:**
   ```powershell
   ssh -t mateo@spui-pi-01 "sudo cp -p /etc/spui/spui.env.vm /etc/spui/spui.env && sudo bash /opt/spui/hardening/endurecer.sh cortafuegos-refrescar && sudo systemctl restart spui"
   ```
   Con la VM prendida, a los 30 s: `ssh -t mateo@spui-pi-01 "journalctl -u spui -n 60 --no-pager | grep -E 'Sync OK|MQTT listener conectado'"`, y en el panel de la VM `spui-pi-01` **Conectado** y el TV con el contenido del piloto.
2. **Qué cliente queda en la Pi.** El nuevo funciona con la VM: la VM todavía no tiene el Historial, así que la Pi guarda sus eventos (hasta 5000) y una vez anota en el journal `El CMS rechazó los eventos del historial (HTTP 404)`; no es un error. **Para que el piloto siga con la versión con la que empezó**, volver a desplegar la de su rama:
   ```powershell
   cd c:\wamp64\www\intranet\apps\spui
   git switch fix/contenidos-duracion-video
   cd pi-client; .\deploy.ps1 -PiHost spui-pi-01 -PiUser mateo
   cd ..; git switch feature/notificaciones
   ```
   (Las unidades `spui-reiniciar` quedan instaladas; sin el cliente nuevo nadie las usa.)
3. **Anotar:** en el registro del piloto (§5.5), el rato que la Pi apuntó a la PC; en la bitácora de `11` §10, los dos `deploy.ps1` con sus versiones; y los resultados de §6.3 a §6.5 en la tabla de abajo.

| Prueba | Resultado | Tiempos | Observaciones |
|---|---|---|---|
| 6.3 Historial: arranque y red | | | |
| 6.3 Historial: corte de 5 min | | | |
| 6.4.1 Reiniciar el programa | | Volvió en … s | |
| 6.4.2 Reiniciar el equipo | | Volvió en … s | |
| 6.4.3 La Pi no puede confirmar | | | |
| 6.4.4 No vuelve | | | |
| 6.5.1 QR vence con red | | Diferencia con la hora: … s | |
| 6.5.2 QR vence sin red | | Diferencia con la hora: … s | |

### 6.7. Con la VM de ensayo en lugar de la PC

Si en vez de pasar la Pi a la PC (§6.2, pasos 3 a 5) se lleva la rama a la VM, la Pi no cambia de servidor y las pruebas de §6.3 a §6.5 se hacen igual, en el panel de la VM (`https://<nombre_vm>.<tailnet>.ts.net/Intranet/public/spui`). **La VM es el servidor del piloto:** mientras tenga esta rama, el piloto corre con ella. Volver es el paso 5.

1. **En la PC** (PowerShell), el paquete con la rama:
   ```powershell
   cd C:\wamp64\www\intranet\apps\spui
   git status --short                                   # vacío
   git log -1 --oneline feature/notificaciones          # la versión que se lleva
   git bundle create D:\VMs\spui-app.bundle feature/notificaciones
   scp D:\VMs\spui-app.bundle <usuario>@<vm>:/tmp/
   ```
2. **En la VM** (`ssh <usuario>@<vm>`), la rama como una rama aparte (la del piloto queda intacta):
   ```bash
   cd /var/www/html/Intranet/apps/spui
   git branch --show-current                            # anotarla: es la vuelta atrás (fix/contenidos-duracion-video)
   git status --short                                   # tiene que salir vacío
   git fetch /tmp/spui-app.bundle feature/notificaciones:feature/notificaciones
   git switch feature/notificaciones && git log -1 --oneline   # la misma que en la PC
   ```
   **Si la VM ya estaba en `feature/notificaciones`** (se la llevó antes y ahora se lleva una versión nueva), el `fetch` de arriba da `refusing to fetch into branch … checked out`: git no actualiza así la rama en la que está parado. En ese caso, en lugar de esas dos líneas:
   ```bash
   git fetch /tmp/spui-app.bundle feature/notificaciones
   git merge --ff-only FETCH_HEAD && git log -1 --oneline       # la misma que en la PC
   ```
   La vuelta atrás sigue siendo la rama que se anotó la primera vez (`fix/contenidos-duracion-video`).
3. **En la VM, el permiso de la ruta nueva en el monorepo.** `config/packages/security.yaml` no está en este repo: no viene con la rama (`11` §1). Sin esto la Pi no puede mandar su Historial ni confirmar un reinicio:
   ```bash
   cd /var/www/html/Intranet
   grep -n 'reproductores/(sync' config/packages/security.yaml
   sed -i 's/(sync|heartbeat|telemetria)\$/(sync|heartbeat|telemetria|eventos)$/' config/packages/security.yaml
   grep -n 'reproductores/(sync' config/packages/security.yaml
   ```
   El primer `grep` muestra la regla con `(sync|heartbeat|telemetria)$`; el segundo, con `(sync|heartbeat|telemetria|eventos)$`. Si el segundo no cambió, editarla a mano con `nano config/packages/security.yaml`.
4. **En la VM, lo de siempre** (`11` §1.1), con tres migraciones nuevas (`evento_reproductor`, `comando_reproductor` y el volumen de `pantalla`):
   ```bash
   cd /var/www/html/Intranet
   sudo -u www-data php bin/console doctrine:migrations:migrate --id=spui -n
   sudo -u www-data php bin/console cache:clear --id=spui
   sudo -u www-data php bin/console asset-map:compile --id=spui
   sudo systemctl restart spui-telemetria
   ```
   **Comprobar,** desde la VM:
   ```bash
   for r in sync eventos; do curl -s -o /dev/null -w "$r %{http_code}\n" -X POST https://<nombre_vm>.<tailnet>.ts.net/Intranet/public/api/spui/reproductores/$r; done
   ```
   Los dos tienen que dar `401`. Un `302` en `eventos` es que falta el paso 3. En el panel (Ctrl+F5): Reproductores → **Más** tiene **Historial**, **Reiniciar reproductor** y **Reiniciar equipo**.
5. **La Pi,** que sigue apuntando a la VM: §6.2, pasos 1 y 2 (`deploy.ps1` y comprobar `spui-reiniciar`). A los dos minutos, en el Historial de `spui-pi-01` en la VM aparece «Arrancó…». Después, §6.3 a §6.5 y §6.8 a §6.15 en el panel de la VM.
6. **Volver la VM al piloto:**
   ```bash
   cd /var/www/html/Intranet/apps/spui
   git switch fix/contenidos-duracion-video
   cd /var/www/html/Intranet
   sudo -u www-data php bin/console cache:clear --id=spui
   sudo -u www-data php bin/console asset-map:compile --id=spui
   sudo systemctl restart spui-telemetria
   ```
   Las tablas nuevas quedan en la base y no molestan: el código del piloto no las usa. La regla de `security.yaml` también puede quedar. La Pi, como en §6.6, paso 2.
7. **Bitácora** (`11` §10): la versión que se llevó a la VM y a la Pi, y cuándo se volvió.

### 6.8. Volumen (etapa 3)

Con el TV en un volumen cómodo, que **no se toca** en toda la prueba: el del CMS es relativo a ese (100 % deja el del TV, 0 % es silencio).

1. **Un video con sonido en la pantalla.** Si la playlist de respaldo de la pantalla del TV no tiene uno: **Contenidos → + Nuevo contenido**, tipo **Video**, un archivo corto con sonido, **Guardar**, y agregarlo a esa playlist (**Playlists →** la de respaldo **→ Editar → Editar ítems → Agregar → Guardar → Guardar**).
2. **Contenido al 100, al 30 y al 0.** **Pantallas →** la del TV **→ Editar → Sonido**: **Volumen del contenido** en 100 → **Guardar**. Mientras suena el video, pasarlo a 30 → **Guardar**: en unos segundos baja **en el mismo video**, sin esperar al siguiente. Después 0 → **Guardar**: el video sigue y no suena. En la Pi:
   ```powershell
   ssh -t mateo@spui-pi-01 "journalctl -u spui -n 300 --no-pager | grep 'Volumen de la pantalla'"
   ```
   Una línea al arrancar el programa (con lo que tomó, aunque sea 100/100) y una por cada cambio: `contenido 30 %`, `contenido 0 %`. Un **Guardar** sin cambiar nada no agrega línea. En **Ver** de la pantalla, la sección **Sonido** dice «Sin sonido».
3. **Alertas al 100, al 30 y al 0,** con el contenido todavía en 0, así se oye sólo la alerta. **Alertas → + Nueva alerta**, título `Prueba de volumen`, un mensaje cualquiera, **¿A qué pantallas llega?: Todas las pantallas**, sin sonido propio (suena el tono del reproductor) → **Guardar y activar** → confirmar. Con **Volumen de las alertas** en 100 suena fuerte; pasarlo a 30 → **Guardar** con la alerta activa: la repetición siguiente suena más bajo; a 0, no suena. En la Pi:
   ```powershell
   ssh -t mateo@spui-pi-01 "journalctl -u spui -n 300 --no-pager | grep -E 'Volumen de la pantalla|Sonido de alerta reproduciendo'"
   ```
   Cada repetición dice `(volumen: 100 %)`, `(volumen: 30 %)` o `(volumen: 0 %)`, según el momento. En la tarjeta de la alerta, **Desactivar** → confirmar, y **Más → Eliminar**.
4. **Sin red se mantiene.** Con contenido en 30: en la sesión SSH de la Pi, `source /opt/spui/pruebas/red.sh && cortar drop 300`, y reiniciar el programa con `sudo systemctl restart spui` desde otra terminal. Al volver, el video suena al 30 (lo toma del caché) y el journal dice `contenido 30 %`. Después `restaurar`.
5. **Dejarla como estaba:** contenido y alertas al 100 (o lo que se quiera para el piloto) → **Guardar**. Si se subió un video para la prueba, sacarlo de la playlist.

Lo que **no** se prueba acá: un TV con el volumen del TV en 0 o muteado sigue mudo, haga lo que haga el CMS (`09` §8.6.1).

### 6.9. La campana (etapa 4)

**Qué demuestra:** que los avisos se abren y se cierran solos en el servidor y que la campana de cada navegador se actualiza sin recargar.

1. **La VM**, como en §6.7, pasos 1, 2 y 4. Hay una migración nueva (`Version20261221175133`: `aviso`, `aviso_lectura` y `reproductor.creado_en`). **Reiniciar `spui-telemetria` es obligatorio:** ahí corre la revisión de los avisos, y además desde esta versión el daemon ignora el `online` retenido del broker. No hay cambios en la Pi.
2. **La campana está en todas las páginas** (Ctrl+F5 la primera vez). El Dashboard ya **no** tiene el botón «Avisos». Abrir el panel de la VM en **dos navegadores**: la PC y el celular.
3. **Que la pantalla de `spui-pi-01` esté en horario de encendido** (Energía). Si no, el aviso de desconectado no se abre, a propósito.
4. **Un aviso nuevo:** `ssh -t mateo@spui-pi-01 "sudo systemctl stop spui"`. Anotar la hora. **En el mismo momento en que la tarjeta de `spui-pi-01` pasa a Desconectado** (1 a 3 minutos después; desde el 22/12/2026, ya no a los 5 minutos), sin recargar:
   - la campana de los dos navegadores muestra el número en **rojo**, que late;
   - al abrirla, «spui-pi-01 está desconectado», con «Sin señal desde las HH:MM» y la pantalla;
   - tocar el aviso lleva a Reproductores con `spui-pi-01` buscado, y ese aviso queda leído.
5. **Se cierra solo:** `ssh -t mateo@spui-pi-01 "sudo systemctl start spui"`. **En el momento en que la tarjeta vuelve a Conectado** (unos segundos después de arrancar) el aviso desaparece de la campana de los dos navegadores, sin recargar. Si el TV no tiene CEC, el aviso «informa un problema» **no** se cierra ni se vuelve a abrir con el reinicio.
6. **«Marcar todo como leído»** deja la campana sin número en ese navegador **y también en el otro**, sin recargar (es el mismo usuario).
7. **Sin broker no se rompe nada** (opcional): en la VM (`ssh mateo@spui-vm`), `sudo systemctl stop mosquitto`; recargar una página: la campana se ve igual, y pregunta sola cada 2 minutos. `sudo systemctl start mosquitto` al terminar.

**Qué no prueba:** la temperatura alta y la CPU alta (los cubre `tools/verificacion/avisos.php` con datos de prueba), ni «leído es de cada usuario» con dos personas reales (también lo cubre `avisos.php`).

### 6.10. Qué te aparece en la campana (etapa 5)

**Qué demuestra:** que cada usuario elige qué avisos ve, sin cambiar lo que ven los demás, y que la campana lo respeta en el momento.

1. **La VM**, como en §6.7, pasos 1, 2 y 4. Hay una migración nueva (`Version20261222134641`: `preferencia_notificacion`). Reiniciar `spui-telemetria` como siempre en §6.7 (esta etapa no cambia el daemon). No hay cambios en la Pi.
2. Abrir el panel de la VM en **dos navegadores** con tu usuario (la PC y el celular), Ctrl+F5 la primera vez. En el menú de tu nombre está **Ajustes de notificaciones**, y al pie de la campana, el enlace del mismo nombre: los dos llevan a la misma página, con todo en **Sí** y **Todos los edificios**.
3. **Un aviso abierto:** como en §6.9 paso 4, `ssh -t mateo@spui-pi-01 "sudo systemctl stop spui"` (con la pantalla en horario de encendido) y esperar a que la campana muestre «spui-pi-01 está desconectado».
4. **Apagar un tipo:** en la PC, **Conexión de reproductores → No** y **Guardar**. Sale «Ajustes de notificaciones guardados.» y, sin recargar:
   - la campana de la PC **y la del celular** ya no cuentan ese aviso;
   - al abrir la campana, el pie dice «1 aviso oculto por tus ajustes» (o más, si hay otros de ese tipo).
5. **De qué edificios:** volver a poner Conexión en **Sí**, elegir **Sólo estos edificios** y tocar **Guardar** sin elegir ninguno: el aviso «Elegí al menos un edificio…» aparece debajo de la lista y no se guarda nada. Elegir un edificio que **no** sea el de `spui-pi-01` y **Guardar**: el aviso desaparece de la campana. Elegir el de `spui-pi-01`: vuelve.
6. **Otro usuario no cambia** (si hay un segundo usuario con acceso a SPUI): con sus ajustes sin tocar, sigue viendo el aviso en todo momento.
7. **Al terminar:** `ssh -t mateo@spui-pi-01 "sudo systemctl start spui"`, y en Ajustes de notificaciones dejar todo en **Sí** y **Todos los edificios**, **Guardar**.

**Qué no prueba:** los avisos sin edificio («te aparecen siempre») ni «Marcar todo como leído» con avisos ocultos; los cubre `tools/verificacion/avisos.php` con datos de prueba.

### 6.11. La página Avisos y silenciar (etapa 6a)

**Qué demuestra:** que la historia de los avisos se ve y se filtra, y que silenciar un aviso lo saca de la campana de todos, con su motivo a la vista, sin recargar.

1. **La VM**, como en §6.7, pasos 1, 2 y 4. Hay una migración nueva (`Version20261222151443`: `aviso_silencio`). Reiniciar `spui-telemetria` como siempre. No hay cambios en la Pi.
2. Abrir el panel de la VM en **dos navegadores** (la PC y el celular), Ctrl+F5 la primera vez. En el menú lateral, bajo Operaciones, está **Avisos**; al pie de la campana, **Ver todos**. Los dos llevan a la misma página, con **Estado: Abiertos**.
3. **Un aviso abierto:** `ssh -t mateo@spui-pi-01 "sudo systemctl stop spui"` (con la pantalla en horario de encendido). Cuando la tarjeta del reproductor pase a Desconectado, en la página Avisos de los dos navegadores aparece «spui-pi-01 está desconectado», **sin recargar**, con «Se abrió el…» y «Lleva…».
4. **Silenciar sin motivo:** en la PC, **Silenciar** en ese aviso y **Guardar** sin escribir nada: el error aparece debajo del campo y el modal no se cierra.
5. **Silenciar:** escribir un motivo y **Guardar**. Sin recargar:
   - el aviso sale de «Abiertos» en los dos navegadores;
   - la campana de los dos ya no lo cuenta.
6. **Estado → Silenciados:** el aviso está ahí, con «Silenciado por <tu usuario> el …: «<el motivo>»», completo.
7. **Quitar silencio** (y confirmar): vuelve a «Abiertos» y a la campana de los dos navegadores. En **Estado → Todos**, la tarjeta muestra las dos líneas: el silencio y el silencio quitado.
8. **Filtros:** con **Edificio** en el de `spui-pi-01` el aviso está; con otro edificio, no. **Mostrar → Según mis ajustes** muestra lo mismo que tu campana. El botón **Ajustes de notificaciones**, arriba a la derecha, lleva a esa página.
9. **Se cierra solo:** `ssh -t mateo@spui-pi-01 "sudo systemctl start spui"`. Cuando vuelve a Conectado, el aviso sale de «Abiertos» y en **Estado → Cerrados** figura con «Se cerró el … · duró …».

**Qué no prueba:** que un aviso silenciado no se reabre con la revisión de cada minuto, ni que las cantidades de los filtros coincidan con la lista; los cubre `tools/verificacion/avisos.php`.

### 6.12. Pantallas, playlists, reglas y reinicios en la campana (etapa 6b-1)

**Qué demuestra:** que la campana avisa cuando una pantalla se queda sin nada para mostrar, cuando una playlist en uso no tiene contenidos, cuando una regla no llega a ninguna pantalla y cuando un reinicio termina mal o la Pi se reinicia sola; y que lo que se arregla en el panel cierra su aviso **en el momento de guardar**.

1. **La VM y la Pi:** `tools\despliegue\Llevar a la VM.cmd` (`11` §1.1). No hay migraciones; reinicia `spui-telemetria` porque cambió su código. Cuando pregunta por la Pi, **s** (cambió `deploy.ps1`): al final, la línea «SPUI Client iniciado (versión …)» tiene que traer **el commit que se acaba de llevar**, no el anterior.
2. **Preparación:** el panel de la VM en **dos navegadores** (la PC y el celular), Ctrl+F5. La pantalla de `spui-pi-01` en **horario de encendido** (Energía). En **Ajustes de notificaciones** están los 8 tipos, con los nuevos **Pantallas sin contenido**, **Programación** y **Acciones remotas**, todos en **Sí**, y **Todos los edificios**.
3. **Sin playlist de respaldo.** Anotar qué playlist de respaldo tiene la pantalla de `spui-pi-01` (Pantallas → **Editar**). Elegir **— ninguna: muestra la pantalla de espera —** y **Guardar**. **En el momento**, sin recargar, en las dos campanas: ««<la pantalla>» no tiene playlist de respaldo» (Atención). Si en ese momento ninguna regla de Programación está en horario con contenidos, además ««<la pantalla>» no tiene nada para mostrar» (Urgente), y el TV pasa a la pantalla de espera. Volver a poner la playlist anotada y **Guardar**: los avisos se van en el momento y el TV vuelve a lo suyo.
4. **Una playlist en uso sin contenidos.** Playlists → nueva, `Prueba 6b`, sin contenidos. Programación → nueva regla para la pantalla de `spui-pi-01`, con la playlist `Prueba 6b`, desde hoy, de 00:00 a 23:59, todos los días, **Guardar**. En el momento: «La playlist «Prueba 6b» no tiene contenidos para mostrar», con «No tiene contenidos.» y «La usa: una regla para la pantalla «<la pantalla>».». El TV sigue mostrando su playlist de respaldo (la regla no tiene nada que mostrar). **Eliminar** la regla: el aviso se va en el momento.
5. **Una regla que no llega a ninguna pantalla.** Edificios → nuevo, `Prueba 6b`, sin ubicaciones. Programación → nueva regla para el **edificio** `Prueba 6b`, con cualquier playlist que tenga contenidos, desde hoy, **Guardar**. En el momento, en «Programación»: «Una regla de «<la playlist>» no llega a ninguna pantalla», con «Es para el edificio «Prueba 6b», que no tiene pantallas.». **Eliminar** la regla: se va. Después, eliminar el edificio y la playlist `Prueba 6b`.
6. **Un reinicio que no volvió.** Como en §6.4, paso 4: tener lista `ssh -t mateo@spui-pi-01 "sudo systemctl stop spui"`, **Más → Reiniciar reproductor** y, apenas la tarjeta dice que la Pi lo recibió, correr el comando. A los 5 minutos del pedido, junto con el chip **Reinicio: no volvió**, en las dos campanas: ««spui-pi-01» no volvió del reinicio» (Urgente, **Acciones remotas**), con «No volvió en 5 minutos.». Abrir el chip y tocar **Entendido**: el chip y el aviso se van **juntos, en el momento**, también en el otro navegador. Después, `ssh -t mateo@spui-pi-01 "sudo systemctl start spui"` (la Pi avisa que volvió por el pedido y el reinicio se reabre, como en §6.4: es lo esperado).
7. **Se reinició solo.** Tres veces, con un minuto entre una y otra: `ssh -t mateo@spui-pi-01 "sudo systemctl kill -s KILL spui"` (el TV se pone en negro unos 15 s y vuelve: systemd lo levanta a los 10 s). Uno o dos minutos después del tercero, en las campanas: ««spui-pi-01» se reinició solo 3 veces en 24 horas» (Atención, **Problemas que informa la Pi**), con las tres horas y «el programa se cerró por un fallo», y «Mirá su Historial…». En el Historial, tres «Arrancó de nuevo: el programa anterior se cerró por un fallo». El aviso queda 24 horas: **Silenciarlo** desde Avisos con el motivo `Prueba de la etapa 6b-1`.

**Qué no prueba:** «Da señal pero no actualiza su contenido» (en la Pi real hace falta que el heartbeat llegue y el sync no, y eso no se puede provocar sin tocar el servidor), «no confirmó» y «no se pudo», y que la revisión del minuto no duplica nada; los cubre `tools/verificacion/avisos_contenido.php`, que además pasa por el sync real.

### 6.13. Vencimientos y alertas en la campana (etapa 6b-2)

**Qué demuestra:** que la campana avisa antes de que termine una regla o venza un QR que se está mostrando, con la anticipación que elige cada usuario, que avisa de nuevo cuando vence, y que avisa de una alerta por terminar.

1. **La VM:** `tools\despliegue\Llevar a la VM.cmd` (`11` §1.1). Hay una migración (`Version20261223113413`: `aviso.vence_en` y `preferencia_notificacion.anticipacion_dias`); el Resumen la nombra en «Migraciones». No cambió el cliente de la Pi: el script dice que no hace falta llevarlo.
2. **Preparación:** el panel de la VM en dos navegadores, Ctrl+F5. En **Ajustes de notificaciones**, los **10 tipos** (se suman **Contenidos y QR** y **Alertas**) y la sección **Lo que vence**, con **7** días antes.
3. **Un QR que vence pronto.** En Contenidos, un QR que se esté mostrando en el TV de `spui-pi-01` (está en su playlist de respaldo o en una regla en horario): **Editar**, **Vence el** dentro de 3 días, **Guardar** (y confirmar el aviso de qué va a pasar). En el momento, en las dos campanas: «El QR «‹título›» vence el ‹día› ‹dd/mm› a las ‹hh:mm›» (Atención, **Contenidos y QR**), con «Está en «‹playlist›» (…)».
4. **La anticipación.** En la PC, **Ajustes de notificaciones → Avisarme: 2** días antes, **Guardar**. El aviso del QR (vence en 3 días) se va de la campana **de los dos navegadores** —es tu usuario: la anticipación es de cada usuario, no de cada navegador— y el pie de la campana **no** dice que haya avisos ocultos por él. Volver a **7** y **Guardar**: vuelve, en los dos. (Que otro usuario con 7 días lo siga viendo lo cubre `avisos_vencimientos.php`.)
5. **Al vencer, avisa de nuevo.** En el mismo QR, **Vence el** dentro de **3 minutos**, **Guardar**: el aviso pasa a esa hora. A esa hora (en el minuto siguiente), el aviso «vence» se va y aparece «El QR «‹título›» venció el …», **nuevo y sin leer**, y el QR deja de verse en el TV. **Quitar el vencimiento** del QR (dejar **Vence el** vacío) y **Guardar**: el aviso se va y el QR vuelve al TV.
6. **Una regla que termina.** En Programación, una regla nueva para la pantalla de `spui-pi-01`, con una playlist con contenidos, **Horario: Todo el día**, **Vigente desde** hoy y **Hasta** pasado mañana, **Guardar**. En el momento: «La regla de «‹playlist›» termina el ‹día› ‹dd/mm›» (Atención, **Programación**). **Eliminar** la regla: se va.
7. **Una alerta por terminar.** En Alertas, una alerta para la pantalla de `spui-pi-01` con **Vence el** dentro de **30 minutos** (confirmar el aviso), y activarla (el TV la muestra). En el momento: «La alerta «‹título›» termina a las ‹hh:mm›» (**Informativo**, **Alertas**). **Desactivarla**: el aviso se va y el TV vuelve a lo suyo.

**Qué no prueba:** «alerta activa hace más de 12 horas», que un «venció» se cierre solo a los 7 días, que lo que no está en uso no avise, ni «Según mis ajustes» con la anticipación en la página Avisos; los cubre `tools/verificacion/avisos_vencimientos.php`.

### 6.14. El correo de avisos (etapa 8)

**Qué demuestra:** que con el correo activado te llega lo urgente en el momento y el reporte diario a tu hora, con enlaces que abren el panel, y que nada se repite.

1. **La VM:** `tools\despliegue\Llevar a la VM.cmd` (`11` §1.1). Hay una migración, `Version20261223131546`. El cliente de la Pi no cambió.
2. **Encender el correo en la VM:** `11` §1.2, pasos 1 a 3, con la dirección de la VM en `SPUI_URL_PUBLICA`. La VM corre en producción (`APP_ENV=prod`): el correo va a tu casilla de la intranet de verdad.
3. **Activarlo para vos:** en **Ajustes de notificaciones**, la sección **Correo** ya no dice que no está activado. **Recibir correos: Sí**, **Lo urgente, en el momento: Sí**, el reporte diario **a una hora dentro de 5 minutos** y **hoy** entre los días marcados, todos los tipos marcados, **Guardar**.
4. **A tu hora:** en el minuto siguiente a la hora elegida llega «[SPUI] Reporte del ‹dd/mm›: …». Mirarlo en la PC y en el celular (Gmail): encabezado SPUI, cada aviso completo, «Reproductores», y **Ver en el panel** abre el panel (desde un equipo con Tailscale). En la VM, `journalctl -u spui-telemetria -n 20 --no-pager` muestra «Correo: 0 urgente(s), 1 reporte(s) diario(s), 0 con error.». No vuelve a llegar ese día.
5. **Lo urgente:** con la pantalla en horario de encendido, `ssh -t mateo@spui-pi-01 "sudo systemctl stop spui"`. Cuando la tarjeta pasa a Desconectado, en el minuto siguiente llega «[SPUI] Urgente: «spui-pi-01» está desconectado». `ssh -t mateo@spui-pi-01 "sudo systemctl start spui"`: no llega ningún correo de que volvió (no existe, a propósito), y el desconectado no se repite.
6. **El reporte semanal:** en **Ajustes de notificaciones → Correo → Reporte semanal: Sí**, **Qué día:** hoy y **A qué hora:** dentro de 5 minutos, **Guardar**. A esa hora llega «[SPUI] Resumen semanal: del ‹dd/mm› al ‹dd/mm›», con **Reproductores** (el porcentaje y los cortes de `spui-pi-01` tienen que coincidir con el cuadro de su Historial, «Últimos 7 días»), **Avisos de la semana** (con el corte del paso 5), **Alertas** y **Escaneos de códigos QR**. Para ver una alerta y un escaneo, antes de la hora: activar y desactivar una alerta para la pantalla de `spui-pi-01`, y escanear un QR con el celular. `journalctl` muestra «… 1 semanal(es) …». No vuelve a llegar esa semana.
7. **Apagarlo para vos:** **Recibir correos: No**, **Guardar**: no llega nada más. Si no se va a seguir probando, apagar también el interruptor (`11` §1.2, «Apagarlo»).

**Qué no prueba:** los reintentos, el aviso «No se pudieron enviar los correos de avisos», que lo de atención espere al diario, los tipos apagados para el correo y que el reporte respete el día; los cubre `tools/verificacion/correo.php`, que no manda nada de verdad.

### 6.15. La hora de la Pi con un servidor atrasado (§9.3, opción B)

**Qué demuestra:** que una Pi sincronizada por internet no sigue a un servidor con el reloj corrido, y que lo anota en su Historial.

1. **La Pi:** `pi-client\deploy.ps1 -PiHost spui-pi-01` (o `Llevar a la VM.cmd` y **s** cuando pregunte por la Pi). El CMS no cambia. En la Pi, `timedatectl | grep synchronized` tiene que decir `System clock synchronized: yes`.
2. **Atrasar el reloj de la VM 12 minutos** (sólo en la VM de ensayo: mientras dure, las horas que anota el panel quedan corridas):
   ```bash
   sudo timedatectl set-ntp false
   sudo date -s "-12 minutes"
   date
   ```
3. **Con el próximo sync** (hasta 5 minutos: mientras el servidor esté atrasado rechaza los heartbeats con 429, ver `README.md`, hecho 40), en el **Historial** de `spui-pi-01`: un evento **Servidor**, de atención, «La hora del servidor difiere 12 min … de la de la Pi, que está sincronizada por internet: se usa la de la Pi. Revisá el reloj del servidor.». Una sola vez, no uno por heartbeat. La hora en vivo del TV (plantilla institucional) sigue coincidiendo con la del celular, no con la de la VM.
4. **Devolverle la hora a la VM:**
   ```bash
   sudo timedatectl set-ntp true
   sleep 30; timedatectl | grep synchronized
   ```
   Tiene que decir `System clock synchronized: yes`. Con el heartbeat siguiente, en el Historial: «La hora del servidor volvió a coincidir con la de la Pi.» (informativo).

**Qué no prueba:** una Pi **sin** NTP (recién arrancada sin internet), que sigue usando la hora del CMS como antes; lo cubren los tests del cliente (`tests/test_resiliencia.py`, `RelojTest`).

### 6.16. Si algo no anda

| Qué pasa | Qué mirar |
|---|---|
| Después de 6.2.4, la Pi no sincroniza (`Sync falló` o nada) | `curl -s -o /dev/null -w '%{http_code}\n' -X POST http://intranet/api/spui/reproductores/sync` desde la Pi: `401` es que llega. `403`: falta el `Require ip` de 6.1.1. `000`: el firewall de Windows (6.1.2) o el cortafuegos de la Pi (`sudo bash /opt/spui/hardening/endurecer.sh cortafuegos-refrescar`) |
| Sincroniza, pero no aparece `MQTT listener conectado` | La regla del 8883 de 6.1.2, y que `MQTT_HOST` de `spui.env.pc` sea `spui-broker.unraf.local`. Sin MQTT el reinicio da «La Pi no confirmó el pedido» |
| `Sync OK` pero 401 en el panel o «clave inválida» en el Dashboard | La clave de la Pi no es la de la base de desarrollo (se regeneró en la VM después del 04/12): **Más → Clave** en el panel de la PC y la nueva en `spui.env.pc` (`SPUI_API_KEY`). Al volver a la VM, la de `spui.env.vm` sigue sirviendo allá |
| El Historial no recibe nada | `journalctl -u spui -n 200 --no-pager \| grep -i historial` en la Pi, y `11` §9 |
| Reiniciar equipo da «No se pudo hacer» | `systemctl status spui-reiniciar.path` en la Pi (tiene que decir `active (waiting)`); si no, volver a correr 6.2.1 |
| La red no vuelve después de `cortar` | `restaurar` en la misma sesión; si se cerró, `sudo nft delete table inet spui_prueba`. Igual vuelve sola al vencer el tiempo del `cortar` |

## 7. Prueba final de diciembre, en la Pi real con la VM (plan, §9.2)

**Qué demuestra:** que todo lo de diciembre anda junto y en la versión que pasa a `dev`, en la Pi real con la VM:
- etapa 0: lo vencido sale de pantalla, también sin red;
- etapa 1: el Historial;
- etapa 2: el reinicio remoto;
- etapa 3: el volumen;
- etapas 4 a 6: la campana, los ajustes, la página Avisos y los revisores;
- etapas 8 y 9: el correo;
- §9.1: nada cortado con «…»;
- §9.3: la hora de la Pi con un servidor atrasado.

Cada etapa ya se probó por separado (§4, del 20 al 23/12/2026). Esta corrida las repite de una vez sobre la versión final, y suma el reloj, que no se había probado. También hace CP10 con un TV sin CEC (§7.7). **No entra la etapa 7** (dos salidas HDMI): no está hecha.

**Con qué:**
- la Pi `spui-pi-01` conectada a un TV;
- la VM de ensayo;
- la PC con la rama `fix/reloj-pi-ntp`;
- el celular con Tailscale;
- tu casilla de correo.

**Cuánto lleva:** unas dos horas y media, casi todo esperando a que llegue una hora. Anotá la hora de cada paso en la tabla de §7.10.

**El orden importa:**
- **el reloj (§7.8) va último,** porque corre la hora de la VM;
- **el apagado del TV (§7.7) va casi al final,** porque deja la pantalla fuera de horario;
- **todo lo anterior necesita la pantalla en horario de encendido:** sin eso, no se abre el aviso de desconectado, a propósito.

**Tres terminales abiertas:**
- **(A)** una sesión en la Pi, `ssh -t mateo@spui-pi-01`, para cortar y restaurar la red;
- **(B)** PowerShell en la PC, para los comandos sueltos a la Pi;
- **(C)** una sesión en la VM, `ssh mateo@spui-vm`.

### 7.1. Preparación

1. **La versión,** en la PC:
   ```powershell
   cd C:\wamp64\www\intranet\apps\spui
   git switch fix/reloj-pi-ntp
   git status --short        # vacío
   ```
   Doble clic en `tools\despliegue\Llevar a la VM.cmd`, con la rama que propone (`fix/reloj-pi-ntp`). No hay migraciones nuevas.

   Cuando pregunte por la Pi, responder **s**. El Resumen tiene que estar todo bien, y la línea «SPUI Client iniciado (versión …)» tiene que traer el commit que se llevó.
2. **La Pi,** desde (B):
   ```powershell
   ssh -t mateo@spui-pi-01 "cat /opt/spui/VERSION; systemctl is-active spui spui-reiniciar.path; timedatectl | grep synchronized; journalctl -u spui -n 300 --no-pager | grep 'Pantalla: apagado por' | tail -1; sudo bash /opt/spui/hardening/endurecer.sh estado"
   ```
   Tiene que mostrar:
   - el commit;
   - `active` dos veces;
   - `System clock synchronized: yes`;
   - la línea de la pantalla. Con un TV sin CEC dice `apagado por senal`: anotarlo para §7.7;
   - en el estado del endurecimiento, las mismas medidas aplicadas que antes del deploy.
3. **El panel de la VM en dos navegadores,** la PC y el celular, con Ctrl+F5 la primera vez.
   - **Nada cortado (§9.1):** en el celular, el nombre de tu usuario arriba, los chips de las tarjetas de **Reproductores** y los pies del **Dashboard** se leen completos. Si un texto no entra, baja de renglón: ninguno termina en «…».
4. **Horario de encendido:** **Pantallas →** la del TV **→ Más → Energía**.
   - Si hoy no está encendida hasta la noche: el **lápiz** de hoy → **apagado 23:59** → **Guardar**.
   - Anotá el horario que tenía, para dejarlo igual al final.
5. **Ajustes de notificaciones**, con tu usuario:
   - todos los tipos en **Sí**;
   - **Todos los edificios**;
   - **Avisarme: 7** días antes;
   - en **Correo**: **Recibir correos: Sí** y **Lo urgente, en el momento: Sí**. El diario y el semanal se programan en §7.6.

   Tocá **Guardar**.
   - **Si la sección Correo dice que el envío no está activado en el servidor,** el interruptor de la VM está apagado. Encenderlo: `11` §1.2.
   - **Si revocaste la contraseña de aplicación de Gmail,** no va a salir ningún correo. Generá otra y ponela en `MAILER_DSN` (`11` §1.2).
6. **Que el diario y el semanal no figuren ya como enviados.** Salen una vez por día y una por semana, a propósito. En (C):
   ```bash
   cd /var/www/html/Intranet
   date +'hoy: %F  semana: %G-W%V'
   sudo -u www-data php bin/console dbal:run-sql --id=spui "SELECT id, tipo, clave, estado, enviado_en FROM envio_correo WHERE tipo <> 'urgente' ORDER BY id DESC LIMIT 6"
   ```
   Puede aparecer un `diario` con la clave de hoy o un `semanal` con la de esta semana (por ejemplo, `2026-W53`). Si aparece, borrá sólo esos, con sus `id`:
   ```bash
   sudo -u www-data php bin/console dbal:run-sql --id=spui "DELETE FROM envio_correo WHERE id IN (<id>, <id>)"
   ```

### 7.2. Lo vencido, un corte de red y la campana (etapas 0, 1, 4, 6b-2 y 8)

1. **Un QR que vence con red:**
   1. **Contenidos → + Nuevo contenido**. Tipo **QR**, título `Final con red`, cualquier enlace y **Vence el** dentro de **4 minutos**.
   2. **Guardar**. La confirmación dice «Se va a mostrar hasta el …»: **Guardar**.
   3. Agregalo a la playlist de respaldo de la pantalla del TV: **Playlists →** la de respaldo **→ Editar → Editar ítems → Agregar → Guardar → Guardar**.

   Qué tiene que pasar:
   - **En el momento, en las dos campanas:** «El QR «Final con red» vence el …» (Atención, **Contenidos y QR**).
   - **En el TV:** el QR entra en la rotación en segundos.
2. **Otro QR, que va a vencer sin red:** igual que el anterior, con el título `Final sin red` y **Vence el** dentro de **9 minutos** desde ahora. Va en la misma playlist.
3. **A la hora del primero:**
   - `Final con red` deja de verse en el TV;
   - su tarjeta en Contenidos dice **Vencido**;
   - en las campanas se va «vence» y aparece «El QR «Final con red» venció el …», nuevo y sin leer.
4. **El corte.** Esperá a que `Final sin red` ya se haya visto en el TV. Entonces, en (A):
   ```bash
   source /opt/spui/pruebas/red.sh && cortar drop 600
   ```
   Anotá la hora. Sin cerrar esa sesión, tiene que pasar esto:
   - **El TV sigue mostrando contenido.**
   - **En 1 a 3 minutos,** la tarjeta de `spui-pi-01` pasa a **Desconectado**. Sin recargar, las dos campanas muestran el número rojo que late y «spui-pi-01 está desconectado». En **Más**, **Reiniciar reproductor** y **Reiniciar equipo** quedan atenuados, con el motivo.
   - **En el minuto siguiente** llega el correo «[SPUI] Urgente: «spui-pi-01» está desconectado».
   - **A la hora del segundo QR,** `Final sin red` deja de verse en el TV, sin servidor.
5. **Un minuto después de ese vencimiento,** en (A): `restaurar`.
6. **Al volver,** sin recargar ninguna página:
   - La tarjeta pasa a **Conectado**, y el aviso de desconectado se va de las dos campanas. No llega ningún correo de que volvió: no existe, a propósito.
   - El **Historial** de `spui-pi-01` muestra:
     - de la Pi, «Dejó de sincronizar con el servidor (el servidor no respondió)…», **dentro del minuto del corte**;
     - de la Pi, «Volvió a sincronizar con el servidor, después de N min.», con N igual a lo que duró el corte, más o menos un minuto;
     - del CMS, «Se desconectó: sin señal desde las HH:MM.» y «Se conectó, después de N min sin señal.»;
     - cada evento con la hora en que pasó, no con la hora en que llegó;
     - arriba, en **Últimas 24 h**, un corte más que antes.
   - En la Pi, desde (B), `ssh -t mateo@spui-pi-01 "journalctl -u spui -n 400 --no-pager | grep 'venció'"` muestra «Final sin red» venció (…): ya no se muestra.
7. **Exportar CSV,** desde el Historial. Abrilo en Excel: tiene que tener las columnas **Fecha**, **Hora** (con «≈» si es aproximada), **Tipo**, **Nivel**, **Qué pasó** y **Lo anotó**.
8. **Limpieza:** sacá los dos QR de la playlist y eliminalos.

### 7.3. Lo que ve cada uno y la página Avisos (etapas 5 y 6a)

1. **Abrir un aviso.** Desde (B): `ssh -t mateo@spui-pi-01 "sudo systemctl stop spui"`. Esperá a que las campanas muestren «spui-pi-01 está desconectado».
   - Llega otro correo urgente, porque es otra desconexión.
2. **Ajustes de notificaciones,** en la PC:
   1. **Conexión de reproductores: No → Guardar.** Sin recargar, la campana de los dos navegadores ya no cuenta ese aviso. Al abrirla, el pie dice «1 aviso oculto por tus ajustes» (o más, si hay otros de ese tipo).
   2. Volvé a ponerla en **Sí**. Elegí **Sólo estos edificios** y tocá **Guardar** sin marcar ninguno: el error «Elegí al menos un edificio…» aparece debajo de la lista y no se guarda nada.
   3. Marcá un edificio que **no** sea el de `spui-pi-01` y tocá **Guardar**: el aviso desaparece de las campanas. Marcá el de `spui-pi-01`: vuelve.
   4. Al terminar: **Todos los edificios → Guardar**.
3. **La página Avisos** (menú lateral, **Operaciones → Avisos**):
   1. El aviso está en **Abiertos**, con «Se abrió el…» y «Lleva…».
   2. **Silenciar** y **Guardar** sin escribir nada: el error aparece debajo del campo y el modal no se cierra.
   3. Escribí el motivo `Prueba final` y tocá **Guardar**. Sin recargar, el aviso sale de **Abiertos** y de las campanas, en los dos navegadores.
   4. **Estado → Silenciados:** el aviso está ahí, con «Silenciado por <tu usuario> el …: «Prueba final»», completo.
   5. **Quitar silencio** (y confirmar): vuelve a **Abiertos** y a las dos campanas.
4. **Se cierra solo.** Desde (B): `ssh -t mateo@spui-pi-01 "sudo systemctl start spui"`. Cuando la tarjeta vuelve a **Conectado**, el aviso pasa a **Estado → Cerrados**, con «Se cerró el … · duró …».

### 7.4. Reinicio remoto y sus avisos (etapas 2 y 6b-1)

Dejá **2 minutos** entre un caso y el siguiente. En cada caso, tocá el chip de la tarjeta de `spui-pi-01` para abrir el detalle, y dejalo abierto: avanza solo. El TV no responde a CEC ni a DDC/CI. Por eso, en el resultado, esos dos problemas aparecen en **Seguían de antes del pedido**, y el resultado no pasa a ámbar por ellos.

1. **Reiniciar el programa:** **Más → Reiniciar reproductor → Reiniciar**.
   - Aparece el chip **Reinicio en curso**. El detalle muestra «Esperando que la Pi confirme…» y, en segundos, «La Pi lo recibió y se está reiniciando…».
   - El TV queda en negro unos 15 s y vuelve.
   - Después dice «Volvió en N s…», y al minuto da el resultado en **verde**, «sin problemas nuevos». El chip desaparece.
2. **Reiniciar el equipo:** **Más → Reiniciar equipo → Reiniciar equipo**.
   - El TV queda en negro alrededor de un minuto.
   - El resultado es como en el caso 1.
   - Para comprobar que el reinicio lo hizo la unidad de root y no el reproductor, desde (B):
     ```powershell
     ssh -t mateo@spui-pi-01 "sudo journalctl -b -1 -u spui-reiniciar.service --no-pager | tail -3; sudo -l -U spui"
     ```
     La primera parte muestra `spui-reiniciar.service` en el arranque anterior. La segunda muestra que `spui` no puede correr nada con `sudo`.
3. **La Pi no puede confirmar:**
   1. En (A), `source /opt/spui/pruebas/red.sh && cortar drop 600`, y **enseguida** (en menos de un minuto) **Más → Reiniciar reproductor**.
   2. El TV se pone en negro unos 15 s y vuelve, pero la Pi no puede avisar.
   3. En uno o dos minutos el detalle pasa a **rojo**: «La Pi no confirmó el pedido en un minuto: …». El chip pasa a **Reinicio sin confirmar**.
   4. Cuando lo veas, `restaurar`. En uno o dos minutos el chip vuelve a **Reinicio en curso** y el detalle pasa solo a «Volvió…» y al resultado. En el Historial aparece «La Pi confirmó tarde el reinicio del programa…».
   5. Si el TV **no** se puso en negro, el pedido no llegó: la conexión MQTT ya estaba cortada. El rojo es igual de correcto, y queda rojo después de `restaurar`.
4. **No vuelve, con su aviso urgente:**
   1. Tené lista en (B) `ssh -t mateo@spui-pi-01 "sudo systemctl stop spui"`.
   2. **Más → Reiniciar reproductor**. Apenas el detalle dice que la Pi lo recibió, corré ese comando.
   3. **A los 5 minutos del pedido:**
      - el chip pasa a **Reinicio: no volvió**, y el detalle dice «No volvió en 5 minutos»;
      - las dos campanas muestran ««spui-pi-01» no volvió del reinicio» (Urgente, **Acciones remotas**);
      - llega un correo urgente por eso.
   4. Abrí el chip y tocá **Entendido**. El chip y el aviso se van **juntos, en el momento**, también en el otro navegador. El Historial anota «Se marcó como visto el resultado del reinicio…», con tu usuario.
   5. `ssh -t mateo@spui-pi-01 "sudo systemctl start spui"`. La Pi avisa que volvió por el pedido, y el reinicio se reabre con su resultado: es lo esperado («La Pi confirmó tarde…»).
5. **Se reinició solo:**
   1. Tres veces, con un minuto entre una y otra: `ssh -t mateo@spui-pi-01 "sudo systemctl kill -s KILL spui"`. Cada vez, el TV se pone en negro unos 15 s y vuelve.
   2. Uno o dos minutos después del tercero, las campanas muestran ««spui-pi-01» se reinició solo 3 veces en 24 horas» (Atención), con las tres horas.
   3. En el Historial, aparecen tres «Arrancó de nuevo: el programa anterior se cerró por un fallo».
   4. Silencialo desde **Avisos**, con el motivo `Prueba final`.

### 7.5. Pantallas, reglas, volumen y alertas (etapas 3, 6b-1 y 6b-2)

Cada aviso de esta sección se abre y se cierra **en el momento de guardar**, en las dos campanas.

1. **Sin playlist de respaldo:**
   1. En **Pantallas →** la del TV **→ Editar**, anotá su playlist de respaldo.
   2. Elegí **— ninguna: muestra la pantalla de espera —** y tocá **Guardar**. Aparece ««<la pantalla>» no tiene playlist de respaldo». Si ninguna regla está en horario, también aparece «… no tiene nada para mostrar» (Urgente), y el TV pasa a la pantalla de espera.
   3. Volvé a poner la playlist anotada y tocá **Guardar**: los avisos se van, y el TV vuelve a lo suyo.
2. **Una playlist en uso sin contenidos:**
   1. **Playlists →** nueva, `Prueba final`, sin contenidos.
   2. **Programación →** nueva regla para la pantalla del TV, con esa playlist, desde hoy, de 00:00 a 23:59, todos los días, y **Guardar**. Aparece «La playlist «Prueba final» no tiene contenidos para mostrar».
   3. **Eliminar** la regla: el aviso se va.
3. **Una regla que no llega a ninguna pantalla:**
   1. **Edificios →** nuevo, `Prueba final`, sin ubicaciones.
   2. **Programación →** una regla para el **edificio** `Prueba final`, con una playlist que tenga contenidos, desde hoy, y **Guardar**. Aparece «Una regla de «…» no llega a ninguna pantalla».
   3. **Eliminar** la regla: el aviso se va.
   4. Eliminá el edificio y la playlist `Prueba final`.
4. **Una regla que termina:**
   1. **Programación →** una regla para la pantalla del TV, con una playlist con contenidos, **Horario: Todo el día**, **Vigente desde** hoy y **Hasta** pasado mañana, y **Guardar**. Aparece «La regla de «…» termina el …» (Atención, **Programación**).
   2. **Eliminar** la regla: el aviso se va.
5. **Volumen del contenido:**
   1. Dejá el volumen del TV en un nivel cómodo, y **no lo toques** hasta el final del paso 6.
   2. Si la playlist de respaldo no tiene un video con sonido, subí uno corto (**Contenidos → + Nuevo contenido → Video**) y agregalo.
   3. **Pantallas →** la del TV **→ Editar → Sonido**. **Volumen del contenido** en **100** → **Guardar**.
   4. Mientras suena el video, pasalo a **30** → **Guardar**: baja en segundos, en el mismo video.
   5. Pasalo a **0** → **Guardar**: el video sigue y no suena.
   6. Desde (B), `ssh -t mateo@spui-pi-01 "journalctl -u spui -n 300 --no-pager | grep 'Volumen de la pantalla'"` muestra `contenido 30 %` y `contenido 0 %`.
6. **Una alerta que termina, y su volumen.** Con el contenido todavía en 0, así se oye sólo la alerta:
   1. **Alertas → + Nueva alerta**, título `Prueba final`, un mensaje, sólo la pantalla del TV, sin sonido propio y **Vence el** dentro de **30 minutos** → **Guardar y activar** → confirmar.
   2. El TV la muestra y suena el tono. En las campanas aparece «La alerta «Prueba final» termina a las …» (**Informativo**, **Alertas**).
   3. Con la alerta activa, en la pantalla, **Volumen de las alertas** a **30** → **Guardar**: la repetición siguiente suena más bajo.
   4. **Volumen de las alertas** a **0** → **Guardar**: deja de sonar.
   5. Desde (B), `ssh -t mateo@spui-pi-01 "journalctl -u spui -n 300 --no-pager | grep 'Sonido de alerta reproduciendo'"` muestra `(volumen: 100 %)`, `(volumen: 30 %)` y `(volumen: 0 %)`.
   6. **Desactivar** la alerta: el aviso se va, y el TV vuelve a lo suyo. **No la elimines todavía:** el reporte semanal de §7.6 la cuenta.
7. **Dejar el sonido como estaba:** contenido y alertas en **100**, o lo que tenían → **Guardar**.

### 7.6. El correo: diario y semanal (etapas 8 y 9)

1. **Un escaneo, para el reporte semanal.** Escaneá con el celular un QR **vigente** que se esté mostrando en el TV. Un QR vencido no cuenta.
   - Si no hay ninguno: creá uno sin vencimiento en la playlist de respaldo, y sacalo después.
2. **Programarlos:** en **Ajustes de notificaciones → Correo**:
   - el **reporte diario**, a una hora dentro de **5 minutos**, con **hoy** marcado;
   - **Reporte semanal: Sí**, **Qué día:** hoy, **A qué hora:** dentro de **7 minutos**.

   Tocá **Guardar**.
3. **El diario:** en el minuto siguiente a su hora llega «[SPUI] Reporte del ‹dd/mm›: …».
   - Miralo en la PC y en el celular: cada aviso completo, **Reproductores**, y **Ver en el panel** abre el panel.
   - En (C), `journalctl -u spui-telemetria -n 30 --no-pager | grep Correo` muestra «… 1 reporte(s) diario(s) …».
4. **El semanal:** a su hora llega «[SPUI] Resumen semanal: del ‹dd/mm› al ‹dd/mm›». Tiene que tener:
   - **Reproductores:** el porcentaje y los cortes de `spui-pi-01` coinciden con el cuadro «Últimos 7 días» de su Historial;
   - **Avisos de la semana:** con las desconexiones y los reinicios de esta prueba;
   - **Alertas:** `Prueba final`;
   - **Escaneos de códigos QR:** el del paso 1.
5. **No se repiten:**
   1. En (C), `sudo systemctl restart spui-telemetria`.
   2. Esperá 3 minutos: no llega ningún diario ni semanal más.
6. **Al terminar:**
   - **Alertas →** `Prueba final` **→ Más → Eliminar**.
   - En **Ajustes de notificaciones → Correo**, **Recibir correos: No → Guardar**. Así, el salto de hora de §7.8 no te manda correos.

### 7.7. Apagado programado con el TV (CP10 con un TV sin CEC)

1. **Un apagado de prueba:** **Pantallas →** la del TV **→ Más → Energía →** el **lápiz** de hoy.
   - **Encendida en un horario**, con apagado a la **hora actual más 5 minutos** y brillo **30 %** → **Guardar**.
   - Desde que se guarda, la imagen se ve más oscura: este TV no deja bajar su brillo real, así que la Pi oscurece la imagen.
2. **A la hora de apagado:** el TV muestra «sin señal», o se va solo a reposo. Si se va a reposo, anotá a los cuántos minutos. Desde (B):
   ```powershell
   ssh -t mateo@spui-pi-01 "journalctl -u spui -n 300 --no-pager | grep -E 'pantalla por|Brillo'"
   ```
   Tiene que aparecer `APAGAR pantalla por senal (horario energético).`.
3. **Volver:** **Energía →** el lápiz de hoy → apagado **23:59** y brillo **100 %** → **Guardar**.
   - En unos segundos, la Pi manda la señal de nuevo, y en el journal aparece `ENCENDER pantalla por senal`.
   - Si el TV se había ido a reposo, puede que haya que prenderlo con el control. Anotalo: con un TV sin CEC, la Pi no puede encenderlo.
4. **Anotar** en la tabla de §3, CP10: el TV (marca y modelo), el tipo de apagado `senal`, si se apagó a la hora, si volvió solo y cómo se vio el brillo al 30 %.

### 7.8. La hora de la Pi con un servidor atrasado (§9.3)

1. **Que la Pi tenga NTP.** Desde (B), `ssh -t mateo@spui-pi-01 "timedatectl | grep synchronized"` tiene que dar `System clock synchronized: yes`.
2. **Atrasar el reloj de la VM 12 minutos.** Hacelo sólo en la VM de ensayo: mientras dure, las horas que anota el panel quedan corridas. En (C):
   ```bash
   sudo timedatectl set-ntp false
   sudo date -s "-12 minutes"
   date
   ```
3. **Con el próximo sync** (hasta 5 minutos: mientras el servidor esté atrasado rechaza los heartbeats con 429, y por eso el panel puede marcarla Desconectada un rato; ver `README.md`, hecho 40), en el **Historial** de `spui-pi-01`:
   - aparece un evento **Servidor**, de atención: «La hora del servidor difiere 12 min … de la de la Pi, que está sincronizada por internet: se usa la de la Pi. Revisá el reloj del servidor.»;
   - aparece **una sola vez**, no uno por cada heartbeat;
   - la hora en vivo del TV, en la plantilla institucional, sigue coincidiendo con la del celular, no con la de la VM.
4. **Devolverle la hora,** en (C):
   ```bash
   sudo timedatectl set-ntp true
   sleep 30; timedatectl | grep synchronized
   ```
   Tiene que decir `System clock synchronized: yes`. Con el heartbeat siguiente, el Historial anota «La hora del servidor volvió a coincidir con la de la Pi.» (informativo).
   - Al adelantarse 12 minutos de golpe, la VM puede ver el último heartbeat como viejo, y marcar a `spui-pi-01` **Desconectado** durante un minuto, con su aviso. Es por el salto de la hora, no un problema de la Pi.

### 7.9. Al terminar

- **Energía:** el horario de hoy, como estaba antes de §7.1.
- **Ajustes de notificaciones:** como los quieras dejar. **Recibir correos** quedó en **No**.
- **El aviso «se reinició solo 3 veces»** se cierra solo a las 24 horas.
- **Pasame** la tabla de abajo y el `cat /opt/spui/VERSION`. Con eso:
  - lo registro en §4 y en la bitácora de `11` §10;
  - si me das el OK, la rama pasa a `dev`.

### 7.10. Registro

| Paso | Resultado | Hora o tiempo | Observaciones |
|---|---|---|---|
| 7.1 Versión en la VM y en la Pi | | Commit: … | |
| 7.1.3 Nada cortado en el celular | | | |
| 7.2.3 QR vence con red | | Diferencia con la hora: … s | |
| 7.2.4 Corte: desconectado, campana y correo urgente | | Desconectado a los … min | |
| 7.2.4 QR vence sin red | | Diferencia con la hora: … s | |
| 7.2.6 Historial del corte y CSV | | Corte de … min, anotado … min | |
| 7.3.2 Ajustes: tipo y edificios | | | |
| 7.3.3 Avisos: silenciar y quitar | | | |
| 7.4.1 Reiniciar el programa | | Volvió en … s | |
| 7.4.2 Reiniciar el equipo | | Volvió en … s | |
| 7.4.3 La Pi no puede confirmar | | | |
| 7.4.4 No vuelve, aviso urgente y Entendido | | | |
| 7.4.5 Se reinició solo 3 veces | | | |
| 7.5.1–7.5.4 Avisos de pantalla, playlist y reglas | | | |
| 7.5.5 Volumen del contenido 100, 30 y 0 | | | |
| 7.5.6 Alerta que termina y su volumen | | | |
| 7.6.3 Correo diario | | Llegó a las … | |
| 7.6.4 Correo semanal | | Llegó a las … | |
| 7.6.5 No se repiten | | | |
| 7.7 CP10 con TV sin CEC | | | Marca y modelo: … |
| 7.8 Reloj de la VM atrasado 12 min | | | |

**Qué no repite** (cada uno ya está probado, y no cambió desde su prueba):
- **El volumen sin red:** 18/12/2026.
- **R1:** 04/12/2026.
- **Los CP por log:** CP01 y CP03 a CP09, de noviembre (§1.2).
- **Lo que cubren las verificaciones del CMS:** `avisos.php`, `avisos_contenido.php`, `avisos_vencimientos.php` y `correo.php`, de `verificar.ps1`.
- **Una Pi sin NTP:** la cubren los tests del cliente, `RelojTest`.
