# 09 — Instalación de la Raspberry Pi desde cero

**SPUI — Sistema de Pantallas Informativas Universitarias (UNRaf)**

Guía operativa para dejar una Raspberry Pi funcionando como **reproductor** SPUI: formateo de la microSD, instalación del SO, red, y puesta en marcha del cliente Python.

**Antes de empezar, leer:**
- `README.md` — nomenclatura y hechos operativos que se olvidan seguido
- `08_pendientes_vm.md` — estado real del servidor (Apache, Mosquitto, firewall) y qué falta abrirle al reproductor
- `07_manual_uso_cms.md` — cómo cargar los datos en el CMS

> **Nota:** `08_pendientes_vm.md` cubre el servidor, en desarrollo (§4) y en la VM de la intranet (§1 a §3).

**Dos servidores posibles.** La Pi puede hablar con dos tipos de CMS, y los pasos 7, 11 y 16 tienen un camino para cada uno:

- **Servidor:** la VM de la intranet, o la VM local que la ensaya (`08` §4.1). HTTPS con un certificado público, SPUI bajo `/Intranet/public/` y el broker en el puerto 8883 del mismo nombre. **Es el caso del piloto.**
- **Desarrollo:** WAMP en una PC. HTTP sin prefijo, con el broker con su CA propia (`spui-broker.unraf.local`).

> **Verificada contra la Pi del banco el 04/12/2026** (Raspberry Pi 4 Rev 1.5, Bookworm, kernel 6.12, cliente `2714363`). Lo que esa Pi tiene aplicado está en §17.

---

## 0. Datos de tu entorno — completar antes de empezar

Las direcciones IP de esta instalación **cambian**: tanto el host del CMS como la Pi las reciben por DHCP, y además dependen de en qué red estés (casa, campus, otra). Por eso en toda la guía se usan **placeholders**, nunca IPs concretas.

Completá esta tabla una vez y usala como referencia cada vez que aparezca un placeholder:

| Placeholder | Qué es | Cómo obtenerlo | Tu valor |
|---|---|---|---|
| `<tu_usuario>` | Usuario del sistema de la Pi | El que definiste en el Imager (paso 5). Confirmar con `whoami` | |
| `<ip_de_la_pi>` | IP de la Raspberry Pi | En la Pi: `hostname -I` · o escaneando la red con Fing | |
| `<ip_del_host>` | IP de la PC donde corre WAMP (el CMS y Mosquitto) | En Windows: `ipconfig` → IPv4 de la interfaz activa | |
| `<servidor>` | Nombre del servidor del CMS, tal como figura en su certificado (caso servidor) | La URL con la que se entra al panel, sin `https://` ni la ruta. Nunca una IP | |
| `<mac_de_la_pi>` | MAC de la Pi (para reserva DHCP) | En la Pi: `cat /sys/class/net/wlan0/address` — devuelve solo la MAC, nada más. Si estás por cable, cambiar `wlan0` por `eth0` | |

**Para obtener la MAC sin saber de antemano qué interfaz estás usando**, este comando lista todas las interfaces con su MAC:

```bash
for i in /sys/class/net/*/address; do echo "$(basename $(dirname $i)): $(cat $i)"; done
```

Salida típica: `eth0: dc:a6:32:...`, `wlan0: dc:a6:32:...`, `lo: 00:00:00:00:00:00` (ignorar `lo`, es la interfaz local). Usá la MAC de la interfaz por la que la Pi está conectada — confirmala con `ip route show default`, que indica cuál se está usando.

> **Ninguna de estas IPs es estable.** Si el sistema "deja de andar" sin haber tocado nada, lo primero a revisar es si alguna cambió — ver paso 11.1 (mapeo por nombre) y el troubleshooting del paso 14.

**En el caso servidor** la Pi usa el nombre real del servidor (`<servidor>`) y no hace falta nada de esto.

**En desarrollo, para no depender de la IP del host:** en la Pi se mapea el nombre `intranet` a `<ip_del_host>` en `/etc/hosts` (paso 11.1). Así toda la configuración del cliente apunta a `intranet`, y cuando la IP cambie solo hay que corregir **una línea**, no la configuración entera. Lo definitivo en producción es un nombre DNS real resoluble en la red.

---

## 1. Requisitos de hardware

| Ítem | Especificación | Notas |
|---|---|---|
| Placa | Raspberry Pi 4 Model B — 4 GB RAM | La usada en el banco de pruebas |
| microSD | 16 GB mínimo, clase 10 / A1 o A2 | 32 GB recomendado por la caché de media |
| Fuente | 5V / 3A USB-C | Fuentes flojas causan reinicios y corrupción de SD |
| Cable video | Micro-HDMI a HDMI | La Pi 4 tiene dos micro-HDMI; usar **HDMI0** (el más cercano al USB-C). **El conector micro-HDMI es físicamente frágil** — un cable/conversor que queda flojo o se mueve puede generar desconexiones intermitentes de milisegundos que el driver de video no siempre recupera solo (pantalla se queda en negro/sin señal hasta reiniciar) — ver §14.2. Asegurar el conector (cinta, soporte, sin tensión del cable) y evitar mover el equipo con todo conectado |
| Pantalla | Monitor o TV con HDMI | 1920×1080 recomendado. Para que el horario energético apague el TV de verdad, tiene que tener **HDMI-CEC** habilitado (suele llamarse Anynet+, Bravia Sync, SimpLink, etc. en el menú del TV). Sin CEC se corta la señal: un monitor entra en reposo y un TV muestra "sin señal". Comprobarlo con `echo 'pow 0' \| cec-client -s -d 1`: si responde `power status: on`, hay CEC; si dice `unknown`, no. **No hace falta ninguna pantalla en particular:** el brillo usa DDC/CI si la pantalla lo tiene (la mayoría de los monitores; se comprueba con `sudo ddcutil detect`) y si no, se oscurece la imagen |
| Red | Ethernet (preferido) o WiFi | Ethernet evita caídas y reautenticación |
| Disipación | Case con ventilador o disipadores | Umbral de alerta del sistema: 80 °C |

---

## 2. Requisitos de software

| Componente | Versión | Dónde se instala |
|---|---|---|
| Raspberry Pi OS Lite 64-bit (Bookworm) | — | En la SD (paso 4) |
| X11 mínimo + Openbox | — | En la Pi (paso 8) — necesario para VLC |
| Python | 3.11+ | Viene con Bookworm |
| VLC | 3.x | Lo instala `install.sh` |
| `requests`, `paho-mqtt`, `python-vlc`, `psutil`, `Pillow`, `pygame-ce` | ver `pi-client/requirements.txt` | Lo instala `install.sh`, en un entorno virtual |
| `cec-utils`, `ddcutil` | — | Lo instala `install.sh`: apagar el TV por CEC y el brillo por DDC/CI |
| `nftables` | — | **Sólo para las pruebas** de `10_pruebas.md` (cortan la red): `sudo apt install -y nftables` |
| Raspberry Pi Imager | última | En tu PC Windows |

---

## 3. Formatear / limpiar la microSD

Si la tarjeta ya fue usada, conviene borrarla del todo antes de grabar.

### Opción A — Raspberry Pi Imager (recomendada)

1. Instalá **Raspberry Pi Imager** desde [raspberrypi.com/software](https://www.raspberrypi.com/software/).
2. Insertá la microSD en el lector.
3. **Choose OS** → bajar hasta **"Erase"** (en *Utility images*) → formateo completo.
4. **Choose Storage** → seleccioná la microSD (verificá bien cuál es).
5. **Write** → confirmá. Esto borra todo.

### Opción B — SD Card Formatter

Descargar de [sdcard.org](https://www.sdcard.org/downloads/formatter/), elegir la unidad y usar **"Overwrite Format"**.

### Opción C — `diskpart` (si las anteriores no la reconocen)

```
diskpart
list disk            ← identificá la microSD POR SU TAMAÑO
select disk N        ← ¡verificar dos veces antes de confirmar!
clean
convert mbr
exit
```

> `select disk` mal elegido borra el disco de tu PC. Confirmá el tamaño en `list disk`.

---

## 4. Grabar el sistema operativo

1. Abrí Raspberry Pi Imager con la SD ya limpia.
2. **Choose Device** → Raspberry Pi 4.
3. **Choose OS** → *Raspberry Pi OS (other)* → **Raspberry Pi OS Lite (64-bit)**.
4. **Choose Storage** → la microSD.
5. Click en el **engranaje ⚙ / "Edit Settings"** — configurá acá el arranque headless (paso 5) antes de escribir.
6. **Write** → confirmá.

---

## 5. Configuración inicial (en el Imager, antes de escribir)

En **"Edit Settings"**, pestaña *General*:

- **Hostname:** `spui-pi-01` (único por reproductor; es el que vas a registrar en el CMS)
- **Username / Password:** definí tu usuario y contraseña propios.
  > Raspberry Pi OS Bookworm **no crea un usuario `pi`**. El usuario es el que definas acá — anotalo, es el que vas a usar por SSH y el que va a correr el servicio. En esta guía aparece como `<tu_usuario>`.
- **Enable SSH** (pestaña *Services*) → autenticación por contraseña
- **WiFi:** SSID, contraseña y país — solo si no vas a usar cable
- **Locale:** zona horaria `America/Argentina/Buenos_Aires`, teclado `es`

Guardá y recién ahí escribí la imagen.

---

## 6. Primer arranque y acceso por SSH

1. Poné la SD en la Pi, conectá HDMI, red y alimentación.
2. Esperá 1–2 minutos (el primer boot expande el filesystem y reinicia).
3. Averiguá la IP con un escáner de red (Fing) o desde el router.
4. Conectate:
   ```
   ssh <tu_usuario>@<ip_de_la_pi>
   ```
   Los dos valores salen de la tabla del paso 0.

   La contraseña **no va en el comando**: SSH la pide de forma interactiva y no muestra nada mientras la escribís (ni asteriscos). Es normal.

   **Primera conexión:** SSH muestra el fingerprint del host y pregunta `Are you sure you want to continue connecting (yes/no/[fingerprint])?`. Hay que escribir **`yes` completo** (no `y`, no Enter vacío) — cualquier otra cosa corta con `Host key verification failed`.

> `ssh <usuario>@spui-pi-01.local` puede fallar: depende de mDNS, que Windows no resuelve sin Bonjour y que muchas redes WiFi institucionales bloquean. Conectar por IP es lo confiable. Ver `archivo/tips_conectividad_acceso.md` (copia local).

5. Actualizá el sistema:
   ```bash
   sudo apt update && sudo apt full-upgrade -y
   sudo reboot
   ```

### 6.1. Activar el journal persistente (hacerlo ahora, antes de que haga falta)

Por defecto, `journalctl` en esta instalación **solo guarda en RAM**: un corte de luz o un
`reboot` duro borra todo el historial, y si algo falla justo antes de eso, la evidencia
desaparece con el equipo (ver §14.2 — así se perdió el log de un incidente real). Activarlo
ahora es gratis y no tiene contras:

**Crear la carpeta no alcanza:** Raspberry Pi OS (Bookworm) trae una configuración propia con
`Storage=volatile`, que fuerza el journal en memoria aunque exista `/var/log/journal`. Pasó el
16/12/2026 con la Pi del piloto: la carpeta estaba creada y el journal seguía sin guardarse. Hay
que pisar esa configuración con un archivo propio, que se lee después:

```bash
sudo mkdir -p /var/log/journal /etc/systemd/journald.conf.d
echo -e "[Journal]\nStorage=persistent" | sudo tee /etc/systemd/journald.conf.d/90-spui-persistente.conf
sudo systemctl restart systemd-journald
sudo journalctl --flush          # pasa a disco lo que ya estaba en memoria
```

Verificar que quedó activo:
```bash
ls /var/log/journal              # una carpeta con un nombre largo (letras y números)
systemd-analyze cat-config systemd/journald.conf | grep -i storage
                                 # Storage=volatile arriba y Storage=persistent abajo: gana la de abajo
journalctl --list-boots          # después de un par de reinicios, más de un BOOT ID
```
Si `ls` sale vacío o `--list-boots` muestra siempre un solo arranque, no está persistiendo.

### 6.2. Sobre la IP de la Pi

La Pi toma IP por DHCP. Para que no cambie: reserva DHCP por MAC si tenés acceso al router (lo correcto), o IP estática desde la Pi con `nmcli` si no lo tenés.

Anotá la IP que quede — **la vas a necesitar en el paso 7** para abrirle el paso en el firewall del servidor.

### 6.3. Dejar cargada la Wi-Fi del lugar donde va a quedar

La Pi guarda varias redes y se conecta sola a la que tenga al alcance. Se puede preparar en casa o en el escritorio y llevarla ya lista: al enchufarla en el campus se conecta sin teclado ni monitor. Por SSH, en la red donde esté ahora:

```bash
# Pide la clave sin mostrarla ni dejarla en el historial
read -rsp "Clave de la red: " CLAVE; echo
sudo nmcli connection add type wifi ifname wlan0 con-name "<nombre_red>" ssid "<nombre_red>" \
  wifi-sec.key-mgmt wpa-psk wifi-sec.psk "$CLAVE" connection.autoconnect yes connection.autoconnect-priority 10 \
  802-11-wireless.powersave 2
unset CLAVE
nmcli -f NAME,AUTOCONNECT,AUTOCONNECT-PRIORITY connection show   # tiene que aparecer junto a la de ahora
```

**`802-11-wireless.powersave 2` desactiva el ahorro de energía del Wi-Fi** en esa red, y es obligatorio. Con el ahorro activado (lo que trae Raspberry Pi OS), la radio se duerme entre paquetes y, con señal floja, la Pi se desconecta al rato de arrancar: pasó el 16/12/2026 en la UNRaf, con señal del 47 %, a los 10 minutos (`11_mantenimiento.md`, bitácora). Para una red que ya estaba cargada:

```bash
sudo nmcli connection modify "<nombre_red>" 802-11-wireless.powersave 2   # queda guardado
sudo iw dev wlan0 set power_save off                                      # lo apaga ya, sin reiniciar
/usr/sbin/iw dev wlan0 get power_save                                     # tiene que decir: Power save: off
```

Para ver la calidad de la señal: `nmcli -f IN-USE,SSID,SIGNAL,CHAN device wifi list` (la marcada con `*` es la actual). Menos de 50 % es floja: si se puede, acercar la Pi al punto de acceso o usar cable.

- No hace falta estar en esa red para cargarla. Con prioridad 10, si alcanza las dos, elige esa.
- Las redes del campus relevadas (clave fija, sin portal) están en `08_pendientes_vm.md` §2. Con un portal de usuario y contraseña esto no alcanza.
- Por cable no hace falta nada: toma IP sola.
- **Al llegar**, sin SSH todavía: si el panel la muestra **Conectado**, entró. Si no, conectarle teclado y monitor y revisar con `nmcli device status`.
- **Si el servidor es la VM de ensayo, que se alcanza por Tailscale,** la Pi tiene que tener su nombre en `/etc/hosts` **antes** de llevarla (§16.5). Sin eso, al conectarse a otra Wi-Fi puede perder el DNS de Tailscale: entra por SSH pero no resuelve el servidor (`NameResolutionError` en `journalctl -u spui`), sigue con su caché y el panel la muestra Desconectada. El arreglo del momento es `sudo systemctl restart tailscaled`; el de fondo, §16.5.

---

## 7. Abrirle el paso a la Pi en el servidor del CMS

### 7.1. Caso servidor (VM de la intranet o VM de ensayo)

**En el servidor no se agrega nada por cada Pi.** Apache no filtra por IP, y la Pi se identifica con su API key. Lo que tiene que estar, una sola vez, es el cortafuegos del servidor abierto al 443 (HTTPS) y al 8883 (MQTT con TLS) desde la red de las pantallas: `08_pendientes_vm.md` §3.

**Verificar desde la Pi** (por SSH):
```bash
curl -s -o /dev/null -w '%{http_code}\n' -X POST https://<servidor>/Intranet/public/api/spui/reproductores/sync
```
- **401** → ✅ llegó a Symfony y pide la API key.
- **`SSL certificate problem`** → el reloj de la Pi está atrasado (§11.3) o el nombre no es el del certificado.
- **Timeout** → el cortafuegos del servidor o la red no dejan pasar.

### 7.2. Caso desarrollo (WAMP en una PC)

**Esto se hace en la PC donde corre WAMP, no en la Pi.** Sin esto, la Pi no puede llegar al CMS ni al broker MQTT.

Hay que agregar la IP real de la Pi en Apache y en el firewall.

**a) Averiguá la IP del host (donde corre WAMP)** — en Windows:
```powershell
ipconfig
```
Anotá la IPv4 de la interfaz activa — ese es tu `<ip_del_host>` (tabla del paso 0).


**b) Apache** — editar `c:\wamp64\bin\apache\apache2.4.59\conf\extra\httpd-vhosts.conf`, en el bloque `<Directory "c:/wamp64/www/intranet/public/">`:
```apache
Require local
Require ip 192.168.56.0/24
Require ip <ip_de_la_pi>        ← agregar esta línea
```
> Ese archivo lo comparten todas las apps del monolito. Poner la IP exacta de la Pi, no la subred entera.

Reiniciar Apache: ícono de WAMP → *Restart All Services*.

**c) Firewall de Windows** — PowerShell **como administrador**:
```powershell
netsh advfirewall firewall add rule name="SPUI - Apache desde Pi" dir=in action=allow protocol=TCP localport=80 remoteip=<ip_de_la_pi>
netsh advfirewall firewall add rule name="SPUI - Mosquitto TLS desde Pi" dir=in action=allow protocol=TCP localport=8883 remoteip=<ip_de_la_pi>
```

El broker sólo acepta la red por 8883 con TLS: el 1883 escucha únicamente en el propio servidor (desde el 28/10/2026, `config/mosquitto/mosquitto.conf`). Una regla para el 1883 no sirve de nada.

**d) Verificá desde la Pi** (por SSH):
```bash
curl -i -X POST http://<ip_del_host>/api/spui/reproductores/sync
```
Tiene que devolver **401** con un JSON pidiendo la API key. Eso confirma que la petición llegó a Symfony.
- **Timeout** → firewall o Apache no escucha
- **403** → falta la línea `Require ip`
- **401** → ✅ todo bien, seguí

---

## 8. Entorno gráfico mínimo (necesario para VLC)

Raspberry Pi OS Lite no trae entorno gráfico. `python-vlc` necesita X11 para dibujar; sin él, el cliente arranca igual pero en **modo simulación** (loguea lo que reproduciría, pantalla vacía).

### 8.1. Instalar paquetes

```bash
sudo apt install -y xserver-xorg xinit x11-xserver-utils openbox unclutter x11-utils
```

| Paquete | Para qué |
|---|---|
| `xserver-xorg` | El servidor gráfico X11 |
| `xinit` | Provee `startx`, que lo arranca |
| `x11-xserver-utils` | Trae `xset` (desactivar salvapantallas) |
| `openbox` | Gestor de ventanas mínimo — VLC necesita uno para ir a fullscreen |
| `unclutter` | Esconde el cursor del mouse |
| `x11-utils` | Trae `xdpyinfo`, que usa `diagnostico.py` para comprobar la pantalla |

**Y los módulos de salida de vídeo de VLC:**

```bash
sudo apt install -y vlc vlc-plugin-base
```

> **Por qué explícito:** en Raspberry Pi OS **Lite** el paquete `vlc` no siempre arrastra
> los módulos de salida de vídeo, porque el sistema base no tiene entorno gráfico. Sin
> ellos VLC abre el archivo, no encuentra dónde dibujarlo y lo cierra al instante: el
> cliente informa "Reproduciendo" y **la pantalla queda en negro**, sin ningún error.
> `install.sh` ya los instala y avisa si faltan.
>
> Para comprobar que están:
> ```bash
> ls /usr/lib/*/vlc/plugins/video_output/ | head
> ```
> Tiene que listar varios `.so` (`libxcb_x11_plugin.so`, `libgles2_plugin.so`, …). Si el
> directorio no existe o está vacío:
> ```bash
> sudo apt install --reinstall vlc-plugin-base
> ```

### 8.2. Autologin en consola (`raspi-config`)

```bash
sudo raspi-config
```

Se navega con flechas y Enter. Ruta verificada en Bookworm Lite:

1. `1 System Options` → Enter
2. `S5 Boot` → elegir **`Console`** (*Text console*). **No** elegir `Desktop`: en Lite no hay escritorio instalado.
3. Volver atrás (`Esc`) → `S6 Auto Login` → responder **`Yes`** a *"Would you like to automatically login to the console?"*
4. Salir con `Finish`. Si ofrece reiniciar, elegí **No** (reiniciamos al final).

> Si tu menú no coincide con esto, pasá lo que ves antes de seguir — la estructura de `raspi-config` cambia entre versiones.

**Cómo verificar que quedó activo** (sin reiniciar):

```bash
systemctl cat getty@tty1 | grep -i autologin
```

Tiene que aparecer una línea `ExecStart=... --autologin <tu_usuario> ...`. Si no aparece
nada, el autologin **no** está configurado: tras un reinicio nadie inicia sesión en la
consola, `~/.bashrc` no se ejecuta, `startx` no arranca y **el monitor queda sin señal**.

Otra comprobación útil, ésta después de reiniciar:

```bash
pgrep -a Xorg
```

Si devuelve un proceso, X11 arrancó solo y está todo bien. Si no devuelve nada, revisá el
autologin y el bloque de `~/.bashrc` del paso 8.3.

### 8.3. Arrancar X11 automáticamente al iniciar sesión

Esto va en `~/.bashrc`, que Linux ejecuta al iniciar sesión en la terminal. `~` es tu carpeta personal (`/home/<tu_usuario>`).

> **Ojo:** `~/.bashrc` es un archivo de configuración, no un programa. Si escribís `~/.bashrc` solo en la terminal, bash intenta *ejecutarlo* y da `Permission denied`. Se edita o se le agrega contenido, nunca se "corre".

Copiá y pegá este bloque completo (incluidas las líneas `EOF`) y Enter:

```bash
cat >> ~/.bashrc << 'EOF'

if [ -z "$DISPLAY" ] && [ "$(tty)" = "/dev/tty1" ]; then
  startx -- -nocursor
fi
EOF
```

`cat >> archivo << 'EOF' … EOF` agrega el texto al final del archivo (`>>` = agregar sin borrar lo existente). No abre ningún editor.

Verificá:
```bash
tail -5 ~/.bashrc
```

Qué hace: al iniciar sesión en la consola física (`tty1`, la del HDMI) y si no hay entorno gráfico activo, arranca X11 sin cursor. Combinado con el autologin de 8.2, todo el arranque pasa solo.

### 8.4. Crear `~/.xinitrc`

`startx` busca este archivo para saber qué ejecutar:

```bash
cat > ~/.xinitrc << 'EOF'
#!/bin/sh
xset s off
xset s noblank
xset -dpms
unclutter -idle 0.5 -root &
exec openbox-session
EOF
```

Acá va un solo `>` porque **creamos** el archivo desde cero (con `>>` agregaríamos a uno existente).

| Línea | Qué hace |
|---|---|
| `xset s off` / `xset s noblank` | Desactivan el salvapantallas |
| `xset -dpms` | Desactiva el ahorro de energía del HDMI |
| `unclutter -idle 0.5 -root &` | Esconde el cursor; `&` lo deja en segundo plano |
| `exec openbox-session` | Arranca Openbox — acá VLC podrá abrir su ventana |

Permiso de ejecución:
```bash
chmod +x ~/.xinitrc
cat ~/.xinitrc      # verificar contenido
```

### 8.5. Quitarle el marco de ventana a VLC (Openbox)

Sin esto el contenido se ve **dentro de una ventana**, con su barra de título y los
botones de minimizar y cerrar — como si alguien hubiera abierto un visor de imágenes.
En una cartelera eso no puede verse.

El cliente ya le pide a VLC pantalla completa y sin bordes, pero el marco lo dibuja
Openbox, así que hay que decírselo también a él:

```bash
mkdir -p ~/.config/openbox
cat > ~/.config/openbox/rc.xml << 'EOF'
<?xml version="1.0" encoding="UTF-8"?>
<openbox_config xmlns="http://openbox.org/3.4/rc">
  <applications>
    <!-- Cualquier ventana de VLC: sin decoración, pantalla completa,
         siempre al frente y sin aparecer en la barra de tareas. -->
    <application class="vlc">
      <decor>no</decor>
      <fullscreen>yes</fullscreen>
      <maximized>yes</maximized>
      <layer>above</layer>
      <skip_taskbar>yes</skip_taskbar>
      <skip_pager>yes</skip_pager>
    </application>
    <!-- La ventana del TV (noviembre 2026), donde se dibuja todo menos el
         video: lo mismo que VLC. -->
    <application class="spui">
      <decor>no</decor>
      <fullscreen>yes</fullscreen>
      <maximized>yes</maximized>
      <layer>above</layer>
      <skip_taskbar>yes</skip_taskbar>
      <skip_pager>yes</skip_pager>
    </application>
  </applications>
</openbox_config>
EOF
```

Aplicar los cambios. Openbox corre en la sesión gráfica de la Pi, no en la de SSH,
así que hay que indicarle a qué pantalla hablarle:

```bash
DISPLAY=:0 openbox --reconfigure
```

```bash
sudo systemctl restart spui
```

> Si `openbox --reconfigure` (sin el `DISPLAY=:0`) devuelve
> **`Failed to open the display from the DISPLAY environment variable`**, es exactamente
> esto: por SSH no hay pantalla asociada. Con el prefijo funciona.
>
> Si además aparece **`Unable to make directory '/home/<usuario>/.cache/openbox'`**, es un
> aviso de permisos que no impide que la regla se aplique. Para que no vuelva a salir:
> ```bash
> mkdir -p ~/.cache && sudo chown -R "$USER:$USER" ~/.cache
> ```

**La alternativa más simple y segura:** reiniciar la Pi. Openbox lee `rc.xml` al arrancar,
así que no hace falta ningún comando.
```bash
sudo reboot
```

> **Cómo saber si funcionó:** el contenido tiene que ocupar **toda** la pantalla, sin
> barra de título arriba ni bordes. Una imagen más chica que la pantalla se agranda
> conservando su proporción; si no coincide con la relación de aspecto del monitor,
> las franjas que sobran quedan en negro (nunca recortada).

### 8.6. Audio por HDMI (para que se escuchen las alertas sonoras)

El sonido de las alertas **sale siempre por HDMI, hacia los parlantes del TV** — no por el jack
de 3.5mm de la Pi. Es la arquitectura pensada del sistema: cada reproductor termina conectado a
un TV con parlantes propios, no a un monitor de PC con un parlante aparte. Por eso esta guía no
configura audio analógico en ningún paso: si en algún momento usaste `raspi-config` → *System
Options* → *Audio* para forzar "Headphones", volvé a dejarlo en **HDMI** o **Auto** — "Headphones"
apunta al jack de la Pi, que en esta arquitectura no tiene nada conectado.

**Por qué hace falta un paso aparte (no "simplemente anda"):** el dispositivo ALSA crudo de HDMI
(`hw:X,0`) sólo acepta audio ya empaquetado en tramas **IEC958** — así transporta HDMI el audio
digital a nivel de hardware. La conversión automática de `plughw:X,0` (que sí ajusta formato, tasa
y canales) **no sabe hacer ese empaquetado**: falla con `Sample format not available for
playback: Invalid argument` aunque los valores pedidos sean exactamente los que el TV declara
soportar. El paquete `alsa-lib` sí trae, por tarjeta, una definición ya armada que hace ese
empaquetado correctamente — el nombre de dispositivo `hdmi:CARD=<id>,DEV=0` — y es la que hay que
usar, no `hw:` ni `plughw:` directo.

**Pasos (con el TV ya conectado por HDMI y encendido):**

1. **Identificar la tarjeta ALSA del puerto HDMI conectado:**
   ```bash
   aplay -l
   ```
   Va a listar `card 0: vc4hdmi0 [vc4-hdmi-0], ...` y `card 1: vc4hdmi1 [vc4-hdmi-1], ...` — una
   por cada puerto micro-HDMI de la Pi 4. Si usaste **HDMI0** (recomendado, tabla del paso 1), la
   tarjeta suele ser `vc4hdmi0`. Para confirmar cuál está realmente conectado en vez de asumirlo:
   ```bash
   cat /sys/class/drm/*/status
   ```
   Va a devolver `connected` / `disconnected` / `unknown` en el mismo orden que las tarjetas de
   `aplay -l` — la que diga `connected` es la que hay que usar.

2. **(Recomendado) Desactivar el driver de audio analógico legacy**, que no se usa en esta
   arquitectura y puede dejar las tarjetas numeradas de forma confusa:
   ```bash
   sudo nano /boot/firmware/config.txt
   ```
   Comentar la línea `dtparam=audio=on` (agregarle `#` adelante, no borrarla) y reiniciar:
   ```bash
   sudo reboot
   ```
   Después de esto, `aplay -l` va a mostrar **solo** las dos tarjetas HDMI, ya sin `card 0: ...
   Headphones`, así que conviene repetir el paso 1 para confirmar la numeración final.

3. **Probar el dispositivo correcto** (reemplazando `vc4hdmi0` por el nombre real que confirmaste
   en el paso 1):
   ```bash
   speaker-test -c2 -D hdmi:CARD=vc4hdmi0,DEV=0 -t sine -f 440 -l 1
   ```
   Tiene que escucharse un tono corto por el TV. Si en cambio da error, ver §8.6.1.

4. **Configurar la app** para que VLC use ese mismo dispositivo — en `/etc/spui/spui.env`
   (editalo con `sudo nano`, paso 11.2):
   ```
   SPUI_AOUT_DEVICE=hdmi:CARD=vc4hdmi0,DEV=0
   ```
   Mismo valor que probó bien en el paso 3 — si tu tarjeta conectada resultó ser `vc4hdmi1`, va
   `CARD=vc4hdmi1`. Sin esta variable, VLC usa el dispositivo ALSA "default" del sistema, que
   **no** hace el empaquetado IEC958 correctamente salvo que también se reconfigure a nivel
   sistema — más simple apuntar la app directo al dispositivo que ya funciona.

5. **Reiniciar el servicio y probar con una alerta real:**
   ```bash
   sudo systemctl restart spui
   journalctl -u spui -f
   ```
   Activá una alerta desde el CMS (`/spui/alertas`) y confirmá que se escuche.

**Sobre la repetición del sonido:** mientras la alerta sigue activa, el sonido se repite en
cuanto termina de reproducirse (no cada 20 segundos fijos como en versiones anteriores). Si
querés una pausa entre repeticiones (por ejemplo para que no suene como una sirena continua),
agregá en `spui.env`:
```
SPUI_ALERTA_SONIDO_INTERVALO_SEG=2
```
Sin esta variable, la pausa es 0 (repite pegado). El nombre de la variable quedó igual por
compatibilidad, pero **ahora cuenta desde que el sonido termina, no desde que empieza**.

**El volumen del TV, al instalar** (desde el 18/12/2026): dejarlo en un nivel cómodo para el
lugar, con un video y una alerta de prueba, y **no tocarlo más**. El volumen de cada pantalla se
ajusta desde el CMS (Pantallas → Editar → Sonido, `07` §2.3), de 0 a 100 % **por debajo** de ese
nivel: el CMS puede bajar el sonido, no subirlo más allá del TV. `SPUI_ALERTA_SONIDO_VOLUMEN`
en `spui.env` ya no hace falta: sólo se usa si el CMS no manda el volumen (un CMS anterior).

#### 8.6.1. Troubleshooting de audio

| Síntoma | Causa | Solución |
|---|---|---|
| `Sample format not available for playback: Invalid argument` con `hw:X,0` o `plughw:X,0` | Es esperado — esos dispositivos no hacen el empaquetado IEC958 que HDMI necesita | Usar `hdmi:CARD=<id>,DEV=0` (paso 3), nunca `hw:`/`plughw:` directo |
| `Playback open error: -524, Unknown error 524` | La tarjeta que estás probando no tiene nada conectado en ese puerto físico | Confirmar con `cat /sys/class/drm/*/status` cuál dice `connected` (paso 1) y usar esa |
| Después de comentar `dtparam=audio=on`, el mismo comando que antes andaba ahora da -524 | Las tarjetas se **renumeraron** al desaparecer la vieja `card 0: Headphones` | Repetir `aplay -l` y usar el índice/nombre nuevo — por eso el paso 2 pide repetir el paso 1 después |
| `speaker-test` con `hdmi:CARD=...` funciona pero la alerta sigue muda | Falta `SPUI_AOUT_DEVICE` en `spui.env`, o tiene un valor distinto al que probó bien | Paso 4 + `sudo systemctl restart spui` |
| El TV no tiene volumen propio o está muteado en su control remoto | El audio llega correcto desde la Pi, el TV lo descarta | Revisar volumen/mute del TV, no de la Pi |
| Querés confirmar si el TV realmente declara soporte de audio por HDMI | Poco común que no lo declare, pero pasa en algunos monitores de PC usados para pruebas de banco | `sudo apt install -y edid-decode` y `sudo edid-decode /sys/class/drm/<conector-connected>/edid` — buscar "Audio Data Block" con Linear PCM |

---

## 9. Cargar los datos mínimos en el CMS

**En el navegador de tu PC**, no en la Pi. Detalle completo en `07_manual_uso_cms.md`; el camino corto:

1. **Edificio** (`/spui/edificios`)
2. **Ubicación** (`/spui/ubicaciones`) — dentro del edificio
3. **Pantalla** (`/spui/pantallas`) — nombre, ubicación, MAC, resolución
4. **Reproductor** (`/spui/reproductores`) → *Registrar*:
   - Solo pide **hostname** (el mismo del paso 5, ej. `spui-pi-01`) y **versión de firmware** (opcional).
   - Al guardar, un modal muestra la **API key de 64 caracteres una sola vez**. **Copiala ahora** — solo se guarda el hash, no es recuperable. Si la perdés: botón *Regenerar clave* (invalida la anterior).
5. **Volver a Pantallas** → editar la pantalla → campo **"Reproductor (Raspberry Pi)"** → asignarle el reproductor recién creado.
   > La asignación se hace **desde la Pantalla**, no desde el Reproductor. El formulario de Reproductor no tiene selector de pantalla.
6. **Contenido** (`/spui/contenidos`) → crear y **publicarlo** (en borrador no se puede usar).
7. **Playlist** (`/spui/playlists`) → crearla y agregarle el contenido.
8. **Volver a la Pantalla** → asignar esa playlist como **playlist de respaldo (fallback)**.
   > Para la primera prueba es más simple que crear una regla de programación: el fallback se reproduce siempre que no haya programación activa.

---

## 10. Instalar el cliente en la Pi

Copiá la carpeta `pi-client/` a la Pi. **Desde tu PC** (PowerShell):

```powershell
cd C:\wamp64\www\intranet\apps\spui
scp -r pi-client <tu_usuario>@<ip_de_la_pi>:~/pi-client
```

`scp -r origen usuario@ip:destino` copia recursivamente por SSH; pide la misma contraseña que el login.

**En la Pi** (por SSH):

```bash
cd ~/pi-client
chmod +x install.sh
./install.sh
```

`chmod +x` da permiso de ejecución; el `./` indica "este archivo, en la carpeta actual".

> **No usar `sudo ./install.sh`.** El script detecta tu usuario con `whoami` para configurar permisos y el servicio systemd; corriéndolo como root se configuraría mal. Pide `sudo` internamente donde hace falta.

El script:
1. Instala vía `apt` VLC, Python 3 y venv, `cec-utils` y `ddcutil`. Deja cargado el módulo `i2c-dev` en cada arranque y suma tu usuario al grupo `i2c`, para que el cliente maneje el brillo del monitor
2. Crea el entorno virtual e instala `requirements.txt` (entre otros, `pygame-ce`: la ventana donde se dibujan las plantillas y el cronograma; trae su propio SDL2, no necesita nada de `apt`)
3. Copia el cliente a `/opt/spui`, dejándolo igual a la carpeta copiada: borra lo que ya no existe (salvo el `venv`), el caché de desarrollo `cache/` y los `__pycache__`
4. Crea `/etc/spui/spui.env` con placeholders
5. Instala y habilita el servicio `spui.service`
6. Instala y habilita `spui-reiniciar.path` y `spui-reiniciar.service` (desde el 18/12/2026), para que el CMS pueda reiniciar el equipo sin darle `sudo` al reproductor: el reproductor deja un archivo en `/run/spui` (que systemd le crea con `RuntimeDirectory=spui` en `spui.service`) y esa unidad, de root, reinicia. Para ver que está escuchando: `systemctl status spui-reiniciar.path` tiene que decir `active (waiting)`. Ver `07` §2.4, «Reiniciar reproductor» y «Reiniciar equipo».

---

## 11. Configurar la conexión al CMS

### 11.1. Resolver el nombre del servidor

**Caso servidor: no hay nada que hacer.** La Pi usa el nombre real del servidor (`<servidor>`), que resuelve el DNS (o Tailscale, en la VM de ensayo). Su certificado es público, así que la Pi lo valida con las autoridades certificantes del sistema: no se copia ningún `ca.crt`. Seguir en 11.2.

**Caso desarrollo:** la IP del host cambia (DHCP). Para no tener que editar la config cada vez, mapear un nombre en la Pi:

```bash
echo "<ip_del_host>  intranet spui-broker.unraf.local" | sudo tee -a /etc/hosts
```

Así `SPUI_API_URL` apunta a `intranet` y cuando la IP del host cambie solo hay que corregir esta línea. (Lo definitivo en producción es un nombre DNS real — ver `08_pendientes_vm.md` §4.)

`spui-broker.unraf.local` es el nombre que figura en el certificado del broker. La Pi se conecta al broker por ese nombre y no por la IP: con la IP, la verificación del certificado falla y no hay alertas.

**Copiar el certificado de la CA del broker** (desde la PC, en la carpeta de la app):

```powershell
scp config\mosquitto\certs\ca.crt <usuario>@<ip_de_la_pi>:/tmp/ca.crt
```

Y en la Pi:

```bash
sudo mv /tmp/ca.crt /etc/spui/ca.crt && sudo chmod 644 /etc/spui/ca.crt
```

> Sólo `ca.crt`. `ca.key` y `server.key` no salen nunca del servidor.

### 11.2. Editar el archivo de entorno

```bash
sudo nano /etc/spui/spui.env
```

`sudo` hace falta porque el archivo pertenece a root. `nano` es el editor de terminal: se mueve con las flechas, se borra con Backspace.

Valores a completar, **caso servidor**:

```
SPUI_API_URL=https://<servidor>/Intranet/public/api/spui
SPUI_API_KEY=<la API key copiada en el paso 9>
MQTT_HOST=<servidor>
MQTT_PORT=8883
MQTT_TLS=true
MQTT_CA_CERT=
SPUI_MQTT_SALT=<el mismo SPUI_MQTT_SALT que tiene el CMS>
```

**Caso desarrollo:**

```
SPUI_API_URL=http://intranet/api/spui
SPUI_API_KEY=<la API key copiada en el paso 9>
MQTT_HOST=spui-broker.unraf.local
MQTT_PORT=8883
MQTT_TLS=true
MQTT_CA_CERT=/etc/spui/ca.crt
SPUI_MQTT_SALT=<el mismo SPUI_MQTT_SALT que tiene el CMS>
```

> ⚠️ **`SPUI_API_URL` termina en `/api/spui`, sin `/reproductores`** — el cliente concatena el resto solo (`sync.py`). En el servidor lleva el prefijo `/Intranet/public/`: sin él, Apache devuelve 404.
>
> ⚠️ **`MQTT_HOST` es un nombre, nunca una IP:** el del servidor, o en desarrollo el del broker que se agregó al `/etc/hosts` en el paso 11.1. Una IP no coincide con el certificado, y el default `127.0.0.1` apuntaría a la propia Pi, donde no hay broker.
>
> Si `<servidor>` es la **VM de ensayo**, con su nombre de Tailscale: además, §16.5.
>
> ⚠️ **`MQTT_CA_CERT` vacío** quiere decir "las autoridades certificantes del sistema": es lo correcto con un certificado público (Let's Encrypt). Sólo en desarrollo apunta al `ca.crt` propio del broker.
>
> ⚠️ **`SPUI_MQTT_SALT` tiene que ser idéntico al del CMS.** El broker no acepta conexiones anónimas: el usuario de la Pi es `spui-repro-<id>` y su contraseña se calcula sola a partir de la API key y este salt, así que no hay usuario ni contraseña MQTT para cargar a mano. Con el salt mal copiado, el broker la rechaza y la Pi sigue sincronizando por HTTP, pero **sin alertas instantáneas ni telemetría**. El valor lo tiene quien administra el CMS (está en su `.env.local.php`).
>
> 🔒 **MQTT va sólo por TLS** (puerto 8883). Si el certificado no se puede validar (en desarrollo, `ca.crt` falta o no coincide con el del broker), la Pi sincroniza por HTTP pero no recibe alertas instantáneas. El 1883 sin cifrar no es una alternativa: el broker no lo escucha desde la red.
>
> 🔊 **Para que se escuchen las alertas sonoras** hace falta agregar acá `SPUI_AOUT_DEVICE` — ver §8.6, es un paso aparte porque necesita el TV ya conectado para identificar el dispositivo correcto.

**Guardar y salir de nano:** `Ctrl+O` → `Enter` → `Ctrl+X`.
Para salir sin guardar: `Ctrl+X` y responder `N`.

Verificar:
```bash
sudo cat /etc/spui/spui.env
```

### 11.3. La hora

Con HTTPS, **la Pi necesita la hora bien** para aceptar el certificado del servidor. No tiene reloj con pila: al arrancar vuelve a la hora con la que se apagó, y la corrige por NTP. Si esa hora quedó antes de la fecha de emisión del certificado (por ejemplo, estuvo apagada mientras se renovaba), rechaza al servidor con `certificate is not yet valid` y no sincroniza ni recibe alertas hasta que NTP la corrija. Mientras tanto sigue mostrando lo que tiene en caché (R1, `10_pruebas.md`, 04/12/2026). Un atraso de horas sí lo corrige el CMS solo (`06` §5).

```bash
timedatectl | grep -E 'synchronized|NTP service'
```

Tiene que decir `System clock synchronized: yes` y `NTP service: active`. Si la red no deja salir a NTP, la Pi tiene que usar un servidor de hora interno: `08_pendientes_vm.md` §2, "La hora (NTP)".

---

## 12. Levantar el consumidor de telemetría (en el servidor)

**En el servidor del CMS.** En la VM es el servicio `spui-telemetria` de systemd (`08_pendientes_vm.md` §3). En la PC de desarrollo, si ya está instalado como servicio (`config/servicios/instalar-servicio-telemetria.ps1`, ver `08_pendientes_vm.md` §4), no hay nada que hacer. Si no, para probar alcanza con una consola aparte:

```
cd c:\wamp64\www\intranet
php bin/console spui:mqtt:subscribe --id=spui
```

⚠️ **Sin este proceso corriendo, la telemetría no llega a la base de datos** aunque la Pi la publique correctamente, y el CMS tampoco marca como desconectado a un reproductor que se apaga (ese mantenimiento corre dentro del mismo proceso). El flag `--id=spui` es obligatorio (el monolito no sabe qué app cargar por consola).

Si lo corrés a mano, dejá esa consola abierta mientras probás.

---

## 13. Arrancar el cliente y verificar

En la Pi:

```bash
sudo systemctl start spui       # arranca el servicio ahora
sudo systemctl status spui      # estado: 'active (running)' en verde; salir con q
journalctl -u spui -f           # logs en vivo; salir con Ctrl+C
```

Confirmar que arranca solo en cada boot (el instalador ya lo habilitó):
```bash
sudo systemctl is-enabled spui  # debe responder: enabled
```

### Checklist de verificación end-to-end

Adaptado de `08_pendientes_vm.md` §5 — con hardware real, ahora **sí** aplican las pruebas de temperatura y HDMI:

| # | Qué probar | Qué tiene que pasar |
|---|---|---|
| 1 | `curl` con la API key al `/sync` desde la Pi | JSON con `pantallas[]` |
| 2 | `journalctl -u spui -f` | "Sync OK", prefetch de archivos, player reproduciendo |
| 3 | Monitor conectado a la Pi | Contenido en pantalla, fullscreen, sin cursor |
| 4 | Dashboard del CMS (`/spui`) | El reproductor pasa a **conectado**, heartbeat cada ~60 s |
| 5 | Activar una alerta desde `/spui/alertas` | Aparece en el log de la Pi casi al instante, con imagen/texto en pantalla y sonido audible por el TV (ver §8.6 si no se escucha) |
| 6 | Consola de `spui:mqtt:subscribe` | Líneas con temperatura, RAM y disco cada ~60 s |
| 7 | `/spui/reproductores/{id}/telemetria` | Los gráficos se llenan. **Con Pi real la temperatura es un valor verdadero** (en VM venía vacía) |
| 8 | Configurar energía con hora de apagado ya pasada | El log dice "Fuera de horario: pantalla apagada" |
| 9 | Desconectar la red de la Pi | Sigue reproduciendo desde caché; al reconectar sincroniza solo |

La prueba 9 valida el requisito de resiliencia offline exigido por el jurado.

### Pruebas automáticas del cliente

No necesitan red ni pantalla, y no tocan el caché real (trabajan en una carpeta temporal). Correrlas después de instalar o de actualizar el cliente:

```bash
cd /opt/spui && /opt/spui/venv/bin/python3 -m unittest discover -s tests -v
```

Tiene que terminar en `OK`. Cubren el caché de media (una descarga cortada o un archivo alterado nunca se reproducen), la reproducción y las alertas, la resiliencia sin red, el horario energético y el brillo, la resolución, el dibujo del TV y el cronograma, y el intervalo de sync.

### Reinicio final

```bash
sudo reboot
```

Confirmá que todo levanta solo: autologin → X11 → Openbox → servicio spui → VLC en pantalla, sin intervención manual.

---

## 14. Troubleshooting

| Síntoma | Causa probable | Solución |
|---|---|---|
| `curl` al `/sync` da **timeout** | Servidor: su cortafuegos o la red. Desarrollo: firewall de Windows o Apache no acepta la IP de la Pi | Servidor: §7.1. Desarrollo: §7.2 (b) y (c) |
| `curl` al `/sync` da **403** | Desarrollo: falta `Require ip <ip_de_la_pi>` en `httpd-vhosts.conf` | §7.2 (b) + reiniciar Apache |
| `curl` al `/sync` da **404** en el servidor | Falta el prefijo `/Intranet/public/` en la URL | §11.2 |
| `certificate is not yet valid` en el log | El reloj de la Pi está antes de la fecha del certificado del servidor | §11.3: que NTP sincronice |
| `curl` al `/sync` da **401** | Es lo esperado sin API key — no es un error | Seguir adelante |
| **429** en los logs del cliente | Rate limit: 4 sync/min, 3 heartbeat/min por reproductor | Esperar; no lanzar `curl` repetidos mientras el servicio corre |
| Servicio se reinicia en loop | `/etc/spui/spui.env` con placeholders sin completar | `sudo cat /etc/spui/spui.env` y completar (paso 11) |
| `SPUI_API_KEY no configurada` en el log | Falta la key en el env | Paso 11.2 |
| Sync OK, log dice **`Modo SIMULACIÓN`** | X11 no está corriendo → el cliente ni intenta usar VLC | Paso 8; verificar con `pgrep -a Xorg` |
| Sync OK, log dice **`VLC listo`** pero la pantalla sigue negra **con el monitor encendido/con señal** | VLC eligió una salida de vídeo que no dibuja | Ver §14.1 |
| El monitor se queda **sin señal y entra en standby solo** (no es "negra con señal") | El driver de video no reactivó la salida después de una desconexión HDMI momentánea (cable/conversor flojo) | Ver §14.2 |
| Reproductor **conectado** pero telemetría vacía | `spui:mqtt:subscribe` no está corriendo, o la Pi no logra autenticarse en el broker | Paso 12. Si el log de la Pi dice `Not authorized`: `SPUI_MQTT_SALT` distinto al del CMS (paso 11.2) |
| Alertas no llegan al instante (sí en el próximo sync) | Sin conexión MQTT desde la Pi | Verificar `MQTT_HOST` (`spui-broker.unraf.local` en el `/etc/hosts`, no `127.0.0.1`), `/etc/spui/ca.crt`, `SPUI_MQTT_SALT` (paso 11.2) y la regla de firewall del puerto 8883 |
| `Not authorized` / `Connection refused` en el log de MQTT | El broker rechaza las credenciales: salt distinto, o el usuario `spui-repro-<id>` no existe en el broker | Corregir `SPUI_MQTT_SALT`; si el salt está bien, regenerar la clave del reproductor desde el CMS (recrea su usuario MQTT). Detalle en `config/mosquitto/README.md`, *Diagnóstico* |
| Dejó de sincronizar sin haber tocado nada | La IP del host cambió (DHCP) | Actualizar la línea de `/etc/hosts` (paso 11.1) y las reglas del paso 7 |
| Pantalla en negro con servicio `active (running)` | Ahorro de energía HDMI | Verificar que `~/.xinitrc` tenga `xset -dpms` y `xset s off` |
| `Permission denied` al escribir `~/.bashrc` en la terminal | Se intentó ejecutar un archivo de configuración | No se "corre": se edita con `nano` o se le agrega con `cat >>` (paso 8.3) |
| `Host key verification failed` | Se respondió algo distinto de `yes` al fingerprint | Reintentar y escribir `yes` completo |
| `REMOTE HOST IDENTIFICATION HAS CHANGED` | Se reflasheó la SD: clave SSH nueva | `ssh-keygen -R <ip>` en tu PC y reconectar |
| Temperatura > 80 °C sostenida | Disipación insuficiente | Ventilador/disipadores; revisar ventilación del case |
| Alerta se ve en pantalla (imagen/texto) pero **no se escucha sonido** | Falta `SPUI_AOUT_DEVICE` en `spui.env`, o VLC está usando el dispositivo ALSA "default" que no empaqueta el audio en IEC958 como HDMI necesita | §8.6 — configurar `SPUI_AOUT_DEVICE=hdmi:CARD=<id>,DEV=0` |
| **Franjas negras** arriba y abajo (o a los costados) en un TV 16:9; `DISPLAY=:0 xrandr` dice `1024x768` y `0mm x 0mm` | La Pi no pudo leer el EDID del TV (sus resoluciones) y arrancó en un modo de resguardo 4:3. La Pi conserva la proporción 16:9 del contenido y rellena con negro. Sin EDID tampoco suele andar el CEC | Con el TV encendido y en esa entrada HDMI, `sudo reboot`. Si sigue igual, probar el otro HDMI del TV o el cable, y si no, forzar el modo: agregar ` video=HDMI-A-1:1920x1080M@60D` al final de la única línea de `/boot/firmware/cmdline.txt` y reiniciar. Con eso el arranque ya sale en 1920×1080, pero X igual elige 1024×768: agregar `SPUI_RESOLUCION=1920x1080` a `/etc/spui/spui.env` y `sudo systemctl restart spui`. El cliente la pone al arrancar y después de cada encendido por horario (caso real: TV de 42", 03/11/2026). Después volver el formato del TV a 16:9 si se le había puesto zoom. Sin EDID tampoco hay CEC: `echo 'pow 0' | cec-client -s -d 1` da `errno=64` y `power status: unknown`, porque la dirección CEC de la Pi sale del EDID; el horario energético usa el corte de señal |

### 14.1. Pantalla negra aunque el log diga que está reproduciendo

El caso más engañoso: el log muestra `VLC listo` y `Reproduciendo [imagen] ... (permanente)`,
sin ningún error, y el monitor está en negro.

**Cómo distinguir las dos causas posibles, en un solo comando:**

```bash
DISPLAY=:0 xwininfo -root -children | head -20
```

| Qué muestra | Qué significa | Solución |
|---|---|---|
| Una ventana de **1920x1080** (o el tamaño de tu pantalla) | VLC creó la ventana pero **dibuja en un destino inválido** | Es la salida de vídeo: seguir abajo |
| **Ninguna** ventana de ese tamaño | VLC no llegó a crear la ventana | Revisar X11 (paso 8) y el gestor de ventanas |

**Si la ventana existe pero está negra**, VLC eligió un módulo de salida que no funciona en esta
Pi. Por defecto el cliente fuerza `xcb_x11`, que es el más compatible; si aun así falla, probá
otro agregando esta línea a `/etc/spui/spui.env`:

```
SPUI_VOUT=xcb_xv
```

```bash
sudo systemctl restart spui
```

Alternativas en orden de compatibilidad: `xcb_x11` (por defecto) → `xcb_xv` → `gl` → `glx`.
El log dice cuál se está usando:

```
VLC listo (salida de vídeo: xcb_x11) — el contenido se va a mostrar en pantalla.
```

**Si lo negro es un texto, una imagen, un QR o el cronograma** (desde noviembre 2026 no los
muestra VLC sino la ventana del TV, `spui/ventana.py`), buscá en el log
`Ventana del TV abierta: 1920x1080`. Para descartar la ventana, agregá `SPUI_VENTANA=false`
a `/etc/spui/spui.env` y reiniciá el servicio: vuelve al método anterior (cada pantalla
como imagen de VLC, sin animación). Si con eso se ve, el problema es la ventana: avisar con
el log. No actives `SPUI_ACELERACION=1` para probar: es justamente lo que puede dejarla en
negro.

> **Por qué pasa:** VLC trae más de veinte módulos de salida y, sin `--vout` explícito, elige
> uno solo. En la Pi 4 elegía uno basado en OpenGL (`gl` / `egl_x11`) que crea la ventana pero
> no llega a dibujar — e informa `State.Playing` igual, sin ningún error. Por eso el log decía
> que todo estaba bien.

### 14.2. El monitor se queda sin señal y entra en standby (no solo "pantalla negra")

Caso distinto del §14.1: acá **el monitor mismo indica que no hay señal** (entra en su propio
modo de espera/standby), no que hay una imagen negra con la señal activa. El log del servicio
`spui` puede seguir mostrando actividad normal (sync, alertas, etc.) — el problema está en la
capa de video, por debajo de la app.

**Causa real detectada (agosto 2026):** una desconexión eléctrica momentánea del cable/conversor
micro-HDMI (por moverse, quedar flojo, o vibración) dispara un evento de "hotplug" que el driver
`vc4-hdmi` no siempre recupera solo — vuelve a detectar el monitor (se puede ver en el log de
Xorg, ver abajo) pero no reactiva la salida de video, y la pantalla queda sin señal hasta que se
reinicia el equipo.

**Cómo confirmar que es esto** (necesita el journal persistente del paso 6.1 activo, o revisar
`/var/log/Xorg.0.log.old` si todavía no se reinició el equipo desde el incidente):

```bash
sudo cat /var/log/Xorg.0.log.old 2>/dev/null | grep -A5 "EDID vendor"
```

Si aparecen **varios bloques** de `EDID vendor "..." ... Printing DDC gathered Modelines` con
marcas de tiempo bien separadas (no todos juntos al arrancar), eso confirma re-negociaciones de
HDMI en pleno funcionamiento — el patrón de un hotplug intermitente, no un arranque normal.

**Mitigación (dos partes, no son excluyentes):**

1. **Física — asegurar el conector.** El micro-HDMI de la Pi 4 es frágil y no tiene traba; un
   cable con algo de tensión o un golpe al mover el equipo alcanza para generar el blip. Fijar el
   cable/conversor con cinta o un soporte, dejar longitud de sobra sin tensión, y evitar mover el
   equipo con todo conectado.
2. **Software — que el driver ignore los blips.** En `/boot/firmware/config.txt`:
   ```
   hdmi_force_hotplug=1
   ```
   ```bash
   sudo reboot
   ```
   Esto le indica al kernel que trate el HDMI como siempre conectado, evitando que reaccione
   (mal) a una desconexión de milisegundos.

> **Nota:** no se pudo confirmar todavía si este comportamiento es específico del monitor de
> pruebas (un Philips de escritorio) o si se repite igual en un TV, el hardware real de
> producción. Si vuelve a pasar con un TV conectado, documentarlo acá.

---

## 15. Rutas en la Pi

| Ruta | Contenido |
|---|---|
| `/opt/spui` | Código del cliente Python |
| `/etc/spui/spui.env` | Configuración (API URL, API key, MQTT y su salt) |
| `/etc/spui/spui.env.pc`, `/etc/spui/spui.env.vm` | Sólo en la Pi del banco: la configuración de cada servidor, para cambiar de uno a otro (§16.4) |
| `/var/cache/spui` | Caché de media descargada |
| `/var/cache/spui/spui.db` | SQLite: último sync (contenido, playlist, programación) |
| `/var/log/spui-client.log` | Log del cliente |
| `/etc/systemd/system/spui.service` | Unit de systemd |
| `~/.xinitrc` | Qué ejecuta X11 al arrancar |
| `/etc/hosts` | Sólo desarrollo: `intranet` y `spui-broker.unraf.local` → IP del CMS (la de Tailscale, si se usa §16) |
| `/etc/spui/ca.crt` | Sólo desarrollo: certificado de la CA propia del broker. En el caso servidor no se usa |
| `/etc/modules-load.d/spui-i2c.conf` | Carga `i2c-dev` al arrancar, para el brillo por DDC/CI (lo crea `install.sh`) |
| `/opt/spui/hardening/endurecer.sh` | Endurecimiento del reproductor (§18) |
| `/var/lib/spui-endurecer/` | Qué pasos de §18 se aplicaron, sus respaldos y la vuelta atrás pendiente |
| `/etc/spui/cortafuegos.nft`, `/usr/local/sbin/spui-endurecer` | El cortafuegos de §18 y la copia del script que lo mantiene al arrancar |
| `/var/lib/spui-endurecer/cortafuegos-servidor.nft` | Las direcciones del servidor del último refresco del cortafuegos, para el próximo arranque (§18.5) |
| `/var/log/spui-actualizaciones.log` | Cada revisión de actualizaciones de §18.3 |
| `/opt/spui/pruebas/` | Scripts de las pruebas de `10_pruebas.md` (CP05 a CP09, R1); necesitan `nftables` |
| `/opt/spui/remoto/espejo.sh` | Espejo remoto de la pantalla, sólo desarrollo (§16.3) |

---

## 16. Acceso remoto de desarrollo (Tailscale y espejo de pantalla)

**Sólo para desarrollo.** Sirve para seguir trabajando con la Pi cuando está en otro lugar que la PC del CMS (por ejemplo, la Pi en casa y la PC en el trabajo): la Pi sigue sincronizando con el CMS, se entra por SSH y se ve y escucha lo que sale por HDMI. No forma parte del despliegue en el campus.

**Cómo funciona.** Tailscale arma una red privada entre la PC y la Pi por encima de internet. Cada equipo recibe una IP `100.x.y.z` que **no cambia** aunque cambie la red o el DHCP (`<ip_tailscale_del_host>`, `<ip_tailscale_de_la_pi>`, ver `README.md` §4). No hay que abrir puertos en ningún router ni tener IP fija: los dos equipos salen hacia internet, y si una red bloquea el tráfico directo, Tailscale pasa por sus relays por HTTPS (más lento, pero anda).

> ⚠️ **Consultar con sistemas antes de usarlo en una red institucional.** Técnicamente no necesita nada de la red, pero una VPN puede estar fuera de su política.
>
> ⚠️ **Las pruebas de la tesis (`10_pruebas.md`) se corren en la red local y con el espejo apagado.** Por Tailscale las latencias incluyen internet, y la captura del espejo usa CPU de la Pi.

### 16.1. Instalar Tailscale (la primera vez, con la Pi y la PC en la misma red)

**En la PC:** instalar Tailscale para Windows desde `https://tailscale.com/download` e iniciar sesión (crea la cuenta la primera vez). Anotar su IP: `tailscale ip -4` → `<ip_tailscale_del_host>`.

**En la Pi** (por SSH, todavía por la red local):

```bash
curl -fsSL https://tailscale.com/install.sh | sh
sudo tailscale up
```

`tailscale up` imprime un enlace: abrirlo en el navegador de la PC con la misma cuenta. Después:

```bash
tailscale ip -4          # → <ip_tailscale_de_la_pi>
tailscale ping <ip_tailscale_del_host>
```

En la consola web de Tailscale (*Machines*), desactivar **Key expiry** en los dos equipos. Si no, cada 180 días piden volver a iniciar sesión, y la Pi sin teclado queda afuera hasta volver.

### 16.2. Apuntar la Pi a la PC de desarrollo por Tailscale

(Para la VM de ensayo no hace falta nada de esto: la Pi usa su nombre de Tailscale como `<servidor>`, §11.2, y para pasar de una a otra está §16.4.)

**En la PC**, para que Apache y el firewall acepten a la Pi por su IP de Tailscale:

1. En `httpd-vhosts.conf` (§7.2 b), agregar `Require ip <ip_tailscale_de_la_pi>` y reiniciar Apache: PowerShell como administrador → `Restart-Service wampapache64`. *Restart All Services* de WAMP puede no reiniciarlo (28/10/2026): si la Pi sigue recibiendo 403 y `apache_error.log` dice `client denied by server configuration` con su IP `100.x`, Apache sigue con la configuración vieja.
2. PowerShell como administrador:
   ```powershell
   netsh advfirewall firewall add rule name="SPUI - Apache desde Pi (Tailscale)" dir=in action=allow protocol=TCP localport=80 remoteip=<ip_tailscale_de_la_pi>
   netsh advfirewall firewall add rule name="SPUI - Mosquitto TLS desde Pi (Tailscale)" dir=in action=allow protocol=TCP localport=8883 remoteip=<ip_tailscale_de_la_pi>
   ```

**En la Pi**, cambiar la línea del paso 11.1 en `/etc/hosts` por la IP de Tailscale de la PC (una sola línea con los dos nombres; borrar la vieja):

```
<ip_tailscale_del_host>  intranet spui-broker.unraf.local
```

```bash
sudo systemctl restart spui
curl -s -o /dev/null -w '%{http_code}\n' -X POST http://intranet/api/spui/reproductores/sync   # 401
journalctl -u spui -n 30 --no-pager | grep -E 'Sync OK|MQTT listener conectado'
```

El certificado del broker va por nombre, no por IP, así que no hay que reemitirlo. Desde ahí la Pi encuentra al CMS esté la PC donde esté, sin volver a tocar este archivo cuando cambie su IP.

**Desde la PC, en cualquier red:** `ssh <tu_usuario>@<ip_tailscale_de_la_pi>` y `.\deploy.ps1 -PiHost <ip_tailscale_de_la_pi>`.

### 16.3. Espejo de pantalla: ver y escuchar lo que sale por HDMI

`pi-client/remoto/espejo.sh` transmite la pantalla de la Pi (720p, 12 cuadros/s) con su sonido, sólo por Tailscale. **Nunca arranca solo**: se prende y se apaga a mano.

- **Imagen:** captura la pantalla X11 donde dibuja el reproductor (videos, imágenes, textos, alertas, pantalla de espera).
- **Sonido:** mientras está prendido, el reproductor manda el audio a una placa de sonido virtual (`snd-aloop`). De ahí lo leen dos programas a la vez: `alsaloop`, que lo pasa al HDMI de siempre (el monitor sigue sonando), y la transmisión. No se copia directo a las dos placas con el plugin `multi` de ALSA: tienen relojes distintos y `multi` no lo compensa (underruns en cadena, probado el 28/10/2026).
- **No muestra** lo que hace el monitor por su cuenta: apagado por horario (CEC o corte de señal) y brillo por DDC/CI.

Una vez, en la Pi (requiere `SPUI_AOUT_DEVICE` en `spui.env`, §8.6):

```bash
bash /opt/spui/remoto/espejo.sh instalar
```

Cada vez que se quiera mirar:

```bash
bash /opt/spui/remoto/espejo.sh on
bash /opt/spui/remoto/espejo.sh probar      # opcional: tono de ~5 s, tiene que sonar en el monitor
```

En la PC: VLC → *Medio* → *Abrir ubicación de red* → `http://<ip_tailscale_de_la_pi>:8090`. Llega con 1–3 s de demora; es normal.

Apagarlo cuando no se lo mira: la captura usa CPU y **sube la temperatura de la Pi** (se notó el 29/10/2026, con la Pi a unos 70 °C) y, mientras está prendido, el monitor suena por un camino más largo (placa virtual y `alsaloop`). Un reinicio de la Pi lo apaga solo y deja el sonido normal: el cambio que hace `on` vive en `/run`, que se vacía al arrancar. Para terminar (deja el sonido exactamente como en `spui.env`):

```bash
bash /opt/spui/remoto/espejo.sh off
```

`bash /opt/spui/remoto/espejo.sh estado` dice qué está prendido. Los errores quedan en `journalctl -u spui-espejo` (transmisión) y `journalctl -u spui-espejo-sonido` (sonido al monitor).

| Síntoma | Causa probable | Qué hacer |
|---|---|---|
| `on` dice que el sonido al monitor no arrancó, o `probar` no suena | `alsaloop` no pudo abrir el HDMI o la placa virtual | `espejo.sh off` deja todo como estaba; pasar `journalctl -u spui-espejo-sonido -n 30 --no-pager` |
| Con el espejo prendido, el monitor dejó de sonar | Ídem | Ídem |
| VLC no abre la dirección | La transmisión no está esperando | `espejo.sh estado` y `journalctl -u spui-espejo -n 30` |
| Los videos de SPUI se traban con el espejo prendido | Falta de CPU | Apagarlo; con él apagado no hay ninguna carga |

### 16.4. Cambiar la Pi de servidor: la PC o la VM de ensayo

La Pi del banco guarda la configuración de cada servidor en un archivo aparte, y se cambia copiando el que corresponda. Desde el 04/12/2026 apunta a la VM.

```bash
# Una sola vez: guardar la configuración actual con su nombre
sudo cp -p /etc/spui/spui.env /etc/spui/spui.env.vm      # si hoy apunta a la VM

# Pasar a la PC de desarrollo
sudo cp -p /etc/spui/spui.env.pc /etc/spui/spui.env && sudo systemctl restart spui

# Pasar a la VM
sudo cp -p /etc/spui/spui.env.vm /etc/spui/spui.env && sudo systemctl restart spui
```

- **El reproductor tiene que existir en los dos CMS con la misma API key.** En la VM de ensayo es así porque su base se copió de la de desarrollo. En un servidor con la base vacía, se lo da de alta ahí (§9) y se usa su API key nueva.
- **Su usuario del broker también.** En un broker nuevo se crea a mano una vez: `08_pendientes_vm.md` §3, paso 3.
- **Con el cortafuegos de §18**, la Pi sólo puede salir hacia el servidor que dice `spui.env`. El cambio lo toma sola en hasta 5 minutos; para que sea al instante: `sudo bash /opt/spui/hardening/endurecer.sh cortafuegos-refrescar`.
- **Con la VM**, la Pi necesita su nombre en `/etc/hosts` (§16.5).
- **Verificar** con `journalctl -u spui -n 30 --no-pager | grep -E 'Sync OK|MQTT listener conectado'`.

### 16.5. La VM de ensayo por Tailscale: su nombre en `/etc/hosts`

**Por qué (02/01/2027).** La Pi llega a la VM de ensayo por su nombre de Tailscale (`<servidor>`, el `*.ts.net`), y ese nombre lo resuelve el DNS de Tailscale. Pero en Raspberry Pi OS quien escribe `/etc/resolv.conf` es NetworkManager, y lo reescribe cada vez que se conecta a una red: la Pi pasó a otra Wi-Fi, NetworkManager puso los DNS del router y quitó el de Tailscale (`100.100.100.100`). Tailscale siguió conectado (había SSH), pero el cliente no resolvía el servidor (`NameResolutionError` en el heartbeat y el sync): siguió con su caché, no tomó cambios del panel y la VM la marcó Desconectada. `sudo systemctl restart tailscaled` lo arregló, porque Tailscale vuelve a escribir su DNS al arrancar, pero se repetiría con cada cambio o reconexión de la Wi-Fi.

**El arreglo de fondo:** el nombre de la VM con su IP de Tailscale en `/etc/hosts`, que se consulta antes que cualquier DNS. Esa IP no cambia aunque cambie la red (§16), el nombre sigue siendo el del certificado, y el cortafuegos de §18 también la toma, porque resuelve el servidor con `getent`, que lee `/etc/hosts`. Cambiar de Wi-Fi deja de importar. Con el servidor de la intranet no hace falta: su nombre lo resuelve el DNS común.

**La IP de la VM:** en la VM, `tailscale ip -4` → `<ip_tailscale_de_la_vm>`.

**En la Pi:**

```bash
grep -n "<servidor>" /etc/hosts        # si ya hay una línea con ese nombre, corregirla en vez de sumar otra
echo "<ip_tailscale_de_la_vm> <servidor>" | sudo tee -a /etc/hosts
getent hosts <servidor>                # tiene que dar <ip_tailscale_de_la_vm>
sudo bash /opt/spui/hardening/endurecer.sh cortafuegos-refrescar   # sólo con el cortafuegos de §18
journalctl -u spui -n 30 --no-pager | grep -E 'Sync OK|MQTT listener conectado'
```

- **Si la VM se vuelve a registrar en Tailscale** (otra cuenta, o se borró el equipo en la consola), su IP cambia: corregir la línea.
- **Para comprobar que ya no depende del DNS,** cambiar de Wi-Fi (o `sudo nmcli connection up "<nombre_conexion>"`) y, al minuto, el mismo `journalctl`: tiene que seguir el `Sync OK`.

---

## 17. La Pi del banco hoy (04/12/2026)

Lo que tiene aplicado la Pi de pruebas, además de lo que deja `install.sh`. Es la base contra la que se hace el hardening.

| Qué | Estado | Dónde se explica |
|---|---|---|
| Sistema | Raspberry Pi OS Lite 64 bits (Bookworm), kernel 6.12, Pi 4 Rev 1.5 | §2 |
| Usuario | El de login, en el grupo `sudo` **sin contraseña** (`/etc/sudoers.d/010_pi-nopasswd`, de fábrica), y en `i2c`, `video` y `audio`. El servicio corre con ese usuario | Hardening |
| Arranque gráfico | Autologin en tty1, `startx` desde `~/.bashrc`, `~/.xinitrc` y `~/.config/openbox/rc.xml` como en §8 | §8.2 a §8.5 |
| `config.txt` | `dtparam=audio` comentado, `hdmi_force_hotplug=1` | §8.6, §14.2 |
| `cmdline.txt` | `video=HDMI-A-1:1920x1080M@60D` | §14 (TV sin EDID) |
| `spui.env` | Caso servidor, apuntando a la VM de ensayo; `SPUI_AOUT_DEVICE=hdmi:CARD=vc4hdmi0,DEV=0`, `SPUI_RESOLUCION=1920x1080` | §11.2, §8.6, §14 |
| Journal persistente | Sí | §6.1 |
| Hora | NTP activo y sincronizado | §11.3 |
| Paquetes sumados | `tailscale`, `nftables` | §16, §2 |
| SSH | Puerto 22 en todas las interfaces, con contraseña. Sin llaves cargadas | Hardening |
| Cortafuegos | Ninguno propio: sólo las reglas que pone Tailscale para su interfaz | Hardening |
| Puertos que escuchan | SSH (22), mDNS de `avahi-daemon` (5353/udp) y Tailscale | Hardening |
| Servicios de fábrica que SPUI no usa | `bluetooth`, `hciuart`, `avahi-daemon`, `ModemManager`, `triggerhappy` | Hardening |
| Actualizaciones automáticas | No (`unattended-upgrades` no instalado) | Hardening |

---

## 18. Endurecimiento del reproductor (hardening)

**Para qué.** La Pi queda en un pasillo, conectada a la red de la universidad, con la API key de su pantalla. Endurecerla es cerrarle lo que no usa y achicar el daño si alguien llega a entrar. Lo que se ve en la pantalla no cambia. Son las medidas que el Informe promete para el piloto (§9.9, citando a Scarfone et al., 2008).

| Medida | Qué hace | Paso |
|---|---|---|
| Usuario de servicio sin `sudo` | El reproductor corre con el usuario `spui`: sin contraseña, sin `sudo` y sin SSH. Es el único que lee `spui.env`. El administrador sigue siendo `<tu_usuario>` | `usuario` |
| `sudo` con contraseña | Se quita el `sudo` sin contraseña que trae Raspberry Pi OS | `sudo-clave` |
| Cortafuegos | **Entra** sólo el SSH de gestión, desde la red local (y Tailscale, si está). **Sale** sólo hacia el servidor del CMS (443 y 8883), más DNS, DHCP y NTP. Las direcciones del servidor quedan guardadas para el arranque (§18.5) | `cortafuegos` |
| SSH sólo con llave pública | La contraseña deja de servir para entrar por SSH | `ssh-llave` |
| Servicios que no se usan, apagados | Bluetooth, `avahi` (anuncia la Pi en la red), `ModemManager`, `triggerhappy` | `servicios` |
| Actualizaciones de seguridad | **A mano**, con una rutina mensual (§18.3): no se aplican solas, para no dejar una pantalla sin servicio sin que nadie lo note | `actualizaciones` |

Todo lo hace `pi-client/hardening/endurecer.sh`, que `install.sh` deja en `/opt/spui/hardening/`. Se corre **desde tu usuario, con sudo**, un paso por vez:

```bash
sudo bash /opt/spui/hardening/endurecer.sh <paso>
sudo bash /opt/spui/hardening/endurecer.sh estado      # cómo está cada medida
```

### 18.1. La vuelta atrás automática

La Pi no tiene teclado: un error en el SSH o en el cortafuegos la dejaría inaccesible. Por eso los pasos `usuario`, `sudo-clave`, `cortafuegos` y `ssh-llave` **programan su propia reversión a los 10 minutos** antes de cambiar nada:

1. El paso se aplica y dice a qué hora se revierte.
2. Abrís una **sesión SSH nueva** (sin cerrar la anterior) y comprobás lo que el paso pide: la pantalla, `sudo`, un `Sync OK`, la llave.
3. Si anda: `sudo bash /opt/spui/hardening/endurecer.sh confirmar`.
4. Si no anda, o te quedaste afuera: no hagas nada. A los 10 minutos todo vuelve a como estaba.

No se puede empezar otro paso mientras uno espera confirmación. Un paso ya confirmado se deshace con `<paso>-deshacer`.

### 18.2. El orden

Con la Pi en la red local y el monitor a la vista. Cada paso, con su comprobación, antes de seguir:

| # | Paso | Antes | Comprobar |
|---|---|---|---|
| 1 | `llaves` | Desde **cada PC** de la que vayas a entrar, y una llave de **respaldo** guardada aparte (pendrive): `type $env:USERPROFILE\.ssh\id_ed25519.pub \| ssh <tu_usuario>@<ip_de_la_pi> "mkdir -p ~/.ssh && cat >> ~/.ssh/authorized_keys"` (sin llave en la PC: `ssh-keygen -t ed25519`) | `ssh <tu_usuario>@<ip_de_la_pi>` entra **sin pedir contraseña** |
| 2 | `servicios` | — | `estado` dice "apagados" |
| 3 | `usuario` | — | La pantalla se apaga unos segundos y vuelve con el contenido. `journalctl -u spui -f` sin errores |
| 4 | `sudo-clave` | Saber la contraseña de `<tu_usuario>` (el paso la pide) | En la sesión nueva, `sudo -k; sudo true` pide la contraseña |
| 5 | `cortafuegos` | `nftables` instalado | El paso muestra la API en **401** y otro sitio **bloqueado**. Un `Sync OK` nuevo en el log |
| 6 | `ssh-llave` | El paso 1 comprobado | Con la llave entra; `ssh -o PubkeyAuthentication=no <tu_usuario>@<ip_de_la_pi>` da `Permission denied (publickey)` |

**Qué cambia para el administrador:**
- Entrás con tu usuario y tu llave, como siempre. Nadie entra como `spui`.
- `sudo` pide tu contraseña.
- `deploy.ps1` abre la terminal para que la escribas.
- Los logs se ven igual: `journalctl -u spui -f`.
- `install.sh` detecta el usuario `spui` y le deja el servicio a él.
- `espejo.sh instalar` también lo detecta.

**Si se pierden todas las llaves** después del paso 6, no se puede entrar por SSH. Queda conectar un teclado a la Pi y entrar por la consola, o reinstalar la Pi con esta guía. Por eso existe la llave de respaldo.

### 18.3. Rutina de actualizaciones

Una vez por mes, fuera del horario de uso:

```bash
sudo bash /opt/spui/hardening/endurecer.sh actualizaciones
```

**Qué hace, en orden:**
1. Abre la salida a los repositorios. Con el cortafuegos la Pi no puede salir a internet. Si nadie la cierra, esa salida se cierra sola a los 30 minutos.
2. Muestra qué hay para actualizar y cuántas son de seguridad.
3. Si confirmás, las aplica **en un servicio aparte** (`spui-actualizar`) y te va mostrando el avance.
   - **Si se corta la conexión SSH, sigue sola.** Pasa al actualizar `tailscale` si entraste por Tailscale. Sin esto, `apt` moriría a mitad de camino.
   - Para volver a verla desde otra sesión: `sudo tail -f /var/log/spui-actualizaciones-detalle.log`.
   - Mientras corre, la salida a internet queda abierta hasta 2 horas, por si la descarga es lenta. Al terminar la cierra el mismo servicio.
4. Reinicia el reproductor y muestra sus últimas líneas.
5. **Avisa si hace falta reiniciar la Pi:** si se instaló un kernel más nuevo que el que corre, o si cambió el firmware o el programa de arranque (`rpi-eeprom`, que se graba en ese reinicio). **Durante ese reinicio no hay que cortar la corriente.** Mientras falte, `estado` lo muestra en la línea `reinicio`.
6. Deja cada revisión anotada en `/var/log/spui-actualizaciones.log`, con el reinicio pendiente si lo hay. El detalle completo de la última corrida queda en `/var/log/spui-actualizaciones-detalle.log`.

Si `apt` falla, el resultado lo dice y sugiere `sudo dpkg --configure -a && sudo apt-get -f install`.

**La primera vez, mejor por la red local que por Tailscale**, y con la pantalla a la vista para verla volver después del reinicio. Si se entró por Tailscale y se corta, se vuelve a entrar y se mira el detalle.

Después, el checklist de §13. **Con varias Pi, actualizar primero una**, mirarla un día, y después el resto.

### 18.4. En una Pi nueva

Después de §13, con todo andando, se aplican los mismos seis pasos de §18.2. Si después se reinstala el cliente (`install.sh` o `deploy.ps1`), el endurecimiento se conserva.

### 18.5. Las direcciones del servidor en el cortafuegos

El cortafuegos deja salir sólo hacia las direcciones del servidor, y las saca de resolver los nombres de `spui.env` (`SPUI_API_URL` y `MQTT_HOST`):

- **Cada 5 minutos** las pone al día `spui-cortafuegos-servidor.timer`. Si el servidor cambia de dirección, la Pi lo toma sola en ese plazo. Para que sea al instante: `sudo bash /opt/spui/hardening/endurecer.sh cortafuegos-refrescar`.
- **Si el nombre no se resuelve**, reintenta cada 15 s durante 4 minutos, sin borrar las que tenía.
- **Cada vez que cambian, las guarda** en `/var/lib/spui-endurecer/cortafuegos-servidor.nft`, y al arrancar se cargan junto con el cortafuegos. Así la Pi llega al servidor desde el primer momento, aunque el nombre tarde en resolverse. Con Tailscale tarda más de 20 s.

**Por qué (19/12/2026):** antes, el cortafuegos arrancaba con la lista vacía y la completaba recién a los 20 s. Si en ese momento el nombre no se resolvía, la Pi quedaba hasta 5 minutos sin servidor después de cada encendido, y el panel la mostraba **Desconectado** aunque respondiera por SSH. Además, el refresco terminaba en error cuando el servidor no tenía dirección IPv6, que es lo normal: cargaba las direcciones, pero no lo anotaba y quedaba como `failed`.

**Para llevarlo a una Pi que ya tiene el cortafuegos** (las unidades de systemd cambiaron, así que no alcanza con `deploy.ps1`):

1. Desde la PC, `deploy.ps1` (`11_mantenimiento.md` §3).
2. En la Pi, con la vuelta atrás de §18.1:
   ```bash
   sudo bash /opt/spui/hardening/endurecer.sh cortafuegos
   ```
   Tiene que mostrar «Servidor: … → <ip_del_servidor>», la API en **401** y otro sitio **bloqueado**.
3. En una **sesión SSH nueva**: `sudo bash /opt/spui/hardening/endurecer.sh confirmar`.
4. Comprobar:
   ```bash
   sudo cat /var/lib/spui-endurecer/cortafuegos-servidor.nft
   sudo systemctl start spui-cortafuegos-servidor.service; systemctl is-failed spui-cortafuegos-servidor.service
   journalctl -u spui-cortafuegos-servidor -n 3 --no-pager -o cat
   ```
   Lo esperado: una línea `add element inet spui_fw servidor4 { <ip_del_servidor> }`, después `inactive` (terminó bien, ya no `failed`) y «Servidor: … → <ip_del_servidor>».
5. **El arranque:** `sudo reboot`. Cuando vuelva:
   ```bash
   journalctl -b -u spui -u spui-cortafuegos-servidor --no-pager -o short-precise | grep -E 'Started spui.service|Servidor:|No se pudo resolver|MQTT listener conectado|Sync OK' | head -6
   ```
   `MQTT listener conectado` y el primer `Sync OK` tienen que aparecer **alrededor de un minuto** después de `Started spui.service`, aunque haya un «No se pudo resolver» en el medio. Antes de esta corrección, en ese caso tardaban hasta 5 minutos más.
