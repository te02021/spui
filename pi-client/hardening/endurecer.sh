#!/bin/bash
# SPUI — Endurecimiento del reproductor (hardening), diciembre 2026.
#
# Las medidas que el Informe (§9.9) promete para el piloto, un paso por vez:
#
#   llaves              muestra las llaves SSH cargadas y arregla sus permisos
#   servicios           apaga lo que SPUI no usa (Bluetooth, avahi, ModemManager, triggerhappy)
#   usuario             el reproductor pasa a correr con el usuario "spui", sin sudo   [*]
#   sudo-clave          sudo le pide la contraseña al administrador                   [*]
#   cortafuegos         sólo entra el SSH de gestión; sólo sale hacia el servidor      [*]
#   ssh-llave           SSH sólo con llave, sin contraseña                             [*]
#   actualizaciones     rutina manual: ver, aplicar aparte (sigue si se corta el SSH) y avisar si hay que reiniciar
#   estado              cómo está cada medida
#   confirmar           cancela la vuelta atrás pendiente: el paso queda aplicado
#   <paso>-deshacer     deshace un paso ya confirmado (servicios, usuario, sudo-clave, cortafuegos, ssh-llave)
#
# [*] Vuelta atrás automática: antes de aplicar, se programa su reversión a los
#     10 minutos. Si después del cambio se puede abrir una sesión SSH NUEVA (y la
#     pantalla sigue andando), se corre "confirmar". Si no, a los 10 minutos todo
#     vuelve solo a como estaba. Mismo mecanismo que pruebas/red.sh.
#
# Uso, siempre con sudo y desde el usuario administrador (no como spui):
#   sudo bash /opt/spui/hardening/endurecer.sh <paso>
#
# Documentación: docs/09_instalacion_raspberry.md §18.

set -euo pipefail

ESTADO=/var/lib/spui-endurecer
RESPALDO=$ESTADO/respaldo
REVERTIR=$ESTADO/revertir.sh
UNIDAD_REVERTIR=spui-endurecer-revertir
MINUTOS_REVERTIR=10

SERVICIO_USUARIO=spui
ENV_SPUI=/etc/spui/spui.env
UNIDAD_SPUI=/etc/systemd/system/spui.service
AUTOLOGIN=/etc/systemd/system/getty@tty1.service.d/autologin.conf
UNIDADES_ESPEJO="/etc/systemd/system/spui-espejo.service /etc/systemd/system/spui-espejo-sonido.service"
NOPASSWD=/etc/sudoers.d/010_pi-nopasswd
SSHD_DROPIN=/etc/ssh/sshd_config.d/00-spui.conf
FW_TABLA=spui_fw
FW_ARCHIVO=/etc/spui/cortafuegos.nft
FW_COPIA=/usr/local/sbin/spui-endurecer
FW_UNIDAD=/etc/systemd/system/spui-cortafuegos.service
FW_REFRESCO=/etc/systemd/system/spui-cortafuegos-servidor
FW_GUARDADO=$ESTADO/cortafuegos-servidor.nft
REGISTRO_ACT=/var/log/spui-actualizaciones.log
DETALLE_ACT=/var/log/spui-actualizaciones-detalle.log
SERVICIOS_SOBRAN="bluetooth.service hciuart.service avahi-daemon.socket avahi-daemon.service ModemManager.service triggerhappy.socket triggerhappy.service"

error() { echo "ERROR: $*" >&2; exit 1; }
aviso() { echo "AVISO: $*" >&2; }
titulo() { echo; echo "== $*"; }

preguntar_si() {
    local r
    read -r -p "$1 (si/no): " r < /dev/tty
    [ "$r" = si ]
}

requiere_root() {
    [ "$(id -u)" = 0 ] || error "correlo con sudo: sudo bash $0 ${1:-}"
}

# El administrador: quien corrió sudo. Nunca root a secas ni el usuario del reproductor.
administrador() {
    local a=${SUDO_USER:-}
    [ -n "$a" ] && [ "$a" != root ] || error "correlo con sudo desde tu usuario (no como root directo)"
    [ "$a" != "$SERVICIO_USUARIO" ] || error "el usuario $SERVICIO_USUARIO no administra: entrá con el tuyo"
    echo "$a"
}

# ─── Vuelta atrás automática ────────────────────────────────────────────────

pendiente() { systemctl is-active --quiet "$UNIDAD_REVERTIR.timer"; }

no_pendiente() {
    if pendiente; then
        error "hay un paso sin confirmar (se revierte solo en unos minutos). Confirmalo o esperá: sudo bash $0 confirmar"
    fi
}

# $1 = nombre del paso; el contenido de la reversión llega por stdin.
programar_reversion() {
    local paso=$1
    mkdir -p "$ESTADO"
    {
        echo '#!/bin/bash'
        echo "# Vuelta atrás automática del paso '$paso' ($(date '+%d/%m/%Y %H:%M'))."
        echo 'exec > >(systemd-cat -t spui-endurecer) 2>&1'
        echo "echo 'Revirtiendo el paso $paso: no se confirmó a tiempo.'"
        cat
        echo "rm -f $ESTADO/$paso.aplicado"
        echo "mv -f $REVERTIR $REVERTIR.ejecutado 2>/dev/null || true"
        echo "echo 'Paso $paso revertido.'"
    } > "$REVERTIR"
    chmod 700 "$REVERTIR"
    systemd-run --quiet --collect --unit="$UNIDAD_REVERTIR" --on-active="${MINUTOS_REVERTIR}min" /bin/bash "$REVERTIR" \
        || error "no se pudo programar la vuelta atrás: no se aplica nada"
    echo "Vuelta atrás programada: si no confirmás, a las $(date -d "+$MINUTOS_REVERTIR min" +%H:%M) todo vuelve a como estaba."
}

marcar_aplicado() { mkdir -p "$ESTADO"; date '+%d/%m/%Y %H:%M' > "$ESTADO/$1.aplicado"; }

recordar_confirmar() {
    cat <<EOF

AHORA: abrí una sesión SSH NUEVA (sin cerrar esta)${1:+ y $1}.
  Si anda:     sudo bash $0 confirmar
  Si no anda:  no hagas nada; a los $MINUTOS_REVERTIR minutos vuelve solo. O ya mismo: sudo bash $REVERTIR
EOF
}

confirmar() {
    requiere_root confirmar
    pendiente || { echo "No hay ningún paso esperando confirmación."; return 0; }
    systemctl stop "$UNIDAD_REVERTIR.timer"
    mv -f "$REVERTIR" "$REVERTIR.confirmado-$(date +%Y%m%d-%H%M)"
    echo "Confirmado: el paso queda aplicado y ya no se revierte."
}

# ─── Pantalla: cerrar la sesión de la consola y volver a abrirla ─────────────

# Cierra la sesión gráfica de tty1 (la del HDMI) y deja que el autologin abra
# la nueva, con el usuario que diga autologin.conf. Espera a que X arranque.
reabrir_consola() {
    local s
    systemctl stop spui || true
    for s in $(loginctl list-sessions --no-legend | awk '$5 == "tty1" {print $1}'); do
        loginctl terminate-session "$s" || true
    done
    for _ in $(seq 1 20); do [ -e /tmp/.X11-unix/X0 ] || break; sleep 1; done
    systemctl daemon-reload
    systemctl restart getty@tty1
    for _ in $(seq 1 60); do [ -e /tmp/.X11-unix/X0 ] && break; sleep 1; done
    sleep 3
    systemctl start spui
}

# ─── Paso: llaves ───────────────────────────────────────────────────────────

llaves() {
    requiere_root llaves
    local a casa archivo
    a=$(administrador)
    casa=$(getent passwd "$a" | cut -d: -f6)
    archivo=$casa/.ssh/authorized_keys
    mkdir -p "$casa/.ssh"
    touch "$archivo"
    chown -R "$a:$(id -gn "$a")" "$casa/.ssh"
    chmod 700 "$casa/.ssh"
    chmod 600 "$archivo"
    titulo "Llaves que pueden entrar como $a ($archivo)"
    if [ -s "$archivo" ]; then
        ssh-keygen -lf "$archivo" || aviso "hay líneas que no son llaves válidas"
    else
        echo "(ninguna)"
    fi
    cat <<EOF

Para sumar una llave, desde la PC (PowerShell), una por cada PC desde la que entrés
y otra de respaldo guardada aparte:
  type \$env:USERPROFILE\\.ssh\\id_ed25519.pub | ssh $a@<ip_de_la_pi> "cat >> ~/.ssh/authorized_keys"
Si la PC no tiene llave todavía:  ssh-keygen -t ed25519
Después, comprobar desde la PC que entra SIN pedir contraseña:  ssh $a@<ip_de_la_pi>
EOF
}

# ─── Paso: servicios ────────────────────────────────────────────────────────

servicios() {
    requiere_root servicios
    local u antes=$ESTADO/servicios.antes
    mkdir -p "$ESTADO"
    [ -f "$antes" ] || : > "$antes"
    for u in $SERVICIOS_SOBRAN; do
        systemctl cat "$u" > /dev/null 2>&1 || continue
        if systemctl is-enabled --quiet "$u" 2>/dev/null; then
            grep -qx "$u" "$antes" || echo "$u" >> "$antes"
            systemctl disable --now "$u" 2>&1 | grep -v '^Removed' || true
            echo "apagado: $u"
        else
            systemctl stop "$u" 2>/dev/null || true
            echo "ya estaba apagado: $u"
        fi
    done
    marcar_aplicado servicios
    echo "Listo. Deshacer: sudo bash $0 servicios-deshacer"
}

servicios_deshacer() {
    requiere_root servicios-deshacer
    local u antes=$ESTADO/servicios.antes
    [ -s "$antes" ] || { echo "No hay nada que deshacer."; return 0; }
    while read -r u; do
        systemctl enable --now "$u" && echo "prendido: $u"
    done < "$antes"
    rm -f "$antes" "$ESTADO/servicios.aplicado"
}

# ─── Paso: usuario ──────────────────────────────────────────────────────────

usuario_actual() { systemctl show spui -p User --value; }

# Lo que deja la Pi corriendo con el usuario $1 (spui o el administrador).
# Lo usan aplicar, deshacer y la vuelta atrás: tiene que ser idempotente.
escribir_dueno() {
    cat <<EOF
U=$1
UID_U=\$(id -u "\$U"); G=\$(id -gn "\$U"); CASA=\$(getent passwd "\$U" | cut -d: -f6)
chown -R "\$U:\$G" /opt/spui /var/cache/spui
chown "\$U:\$G" /var/log/spui-client.log 2>/dev/null || true
for f in $ENV_SPUI $ENV_SPUI.*; do [ -f "\$f" ] && chown root:"\$([ "\$U" = $SERVICIO_USUARIO ] && echo $SERVICIO_USUARIO || echo root)" "\$f" && chmod 640 "\$f"; done
sed -i -e "s/^User=.*/User=\$U/" -e "s/^Group=.*/Group=\$G/" \\
       -e "s#^Environment=XDG_RUNTIME_DIR=.*#Environment=XDG_RUNTIME_DIR=/run/user/\$UID_U#" \\
       -e "s#^Environment=HOME=.*#Environment=HOME=\$CASA#" $UNIDAD_SPUI
for f in $UNIDADES_ESPEJO; do [ -f "\$f" ] && sed -i "s/^User=.*/User=\$U/" "\$f"; done
sed -i -E "s/--autologin [^ ]+/--autologin \$U/" $AUTOLOGIN
EOF
}

usuario() {
    requiere_root usuario
    no_pendiente
    local a casa u grupos g
    a=$(administrador)
    casa=$(getent passwd "$a" | cut -d: -f6)
    u=$SERVICIO_USUARIO
    [ -f "$AUTOLOGIN" ] || error "no encuentro $AUTOLOGIN: el autologin no está configurado como en docs/09 §8.2"
    [ -f "$casa/.xinitrc" ] || error "no encuentro $casa/.xinitrc (docs/09 §8.4)"
    [ "$(usuario_actual)" != "$u" ] || { echo "El reproductor ya corre como $u."; return 0; }

    titulo "1/4 Usuario $u (sin contraseña, sin sudo, no entra por SSH)"
    if ! id "$u" > /dev/null 2>&1; then
        useradd --create-home --shell /bin/bash --user-group --comment "SPUI reproductor" "$u"
    fi
    passwd -l "$u" > /dev/null
    grupos=""
    for g in audio video render input i2c gpio; do getent group "$g" > /dev/null && grupos="$grupos,$g"; done
    usermod -aG "${grupos#,}" "$u"
    id "$u"

    titulo "2/4 Su sesión gráfica (copia de la de $a)"
    local cu
    cu=$(getent passwd "$u" | cut -d: -f6)
    install -o "$u" -g "$u" -m 755 "$casa/.xinitrc" "$cu/.xinitrc"
    if [ -f "$casa/.config/openbox/rc.xml" ]; then
        install -d -o "$u" -g "$u" "$cu/.config" "$cu/.config/openbox"
        install -o "$u" -g "$u" -m 644 "$casa/.config/openbox/rc.xml" "$cu/.config/openbox/rc.xml"
    fi
    [ -f "$casa/.asoundrc" ] && install -o "$u" -g "$u" -m 644 "$casa/.asoundrc" "$cu/.asoundrc"
    if ! grep -q startx "$cu/.bashrc" 2>/dev/null; then
        cat >> "$cu/.bashrc" <<'EOF'

if [ -z "$DISPLAY" ] && [ "$(tty)" = "/dev/tty1" ]; then
  startx -- -nocursor
fi
EOF
        chown "$u:$u" "$cu/.bashrc"
    fi
    echo "ok"

    titulo "3/4 Respaldo y vuelta atrás"
    mkdir -p "$RESPALDO"
    cp -a "$UNIDAD_SPUI" "$RESPALDO/spui.service"
    cp -a "$AUTOLOGIN" "$RESPALDO/autologin.conf"
    { escribir_dueno "$a"; echo "$(declare -f reabrir_consola)"; echo reabrir_consola; } | programar_reversion usuario

    titulo "4/4 El reproductor pasa a $u (la pantalla se apaga unos segundos)"
    bash -c "$(escribir_dueno "$u")"
    reabrir_consola
    marcar_aplicado usuario
    sleep 10
    echo "Corre como: $(usuario_actual) · servicio: $(systemctl is-active spui)"
    journalctl -u spui -o cat --no-pager --since '-40 sec' | grep -E 'VLC listo|Ventana del TV|Sync OK|Reproduciendo|ERROR' | tail -5 || true
    recordar_confirmar "mirá que la pantalla muestre el contenido"
}

usuario_deshacer() {
    requiere_root usuario-deshacer
    no_pendiente
    local a
    a=$(administrador)
    [ "$(usuario_actual)" != "$a" ] || { echo "El reproductor ya corre como $a."; return 0; }
    bash -c "$(escribir_dueno "$a")"
    reabrir_consola
    rm -f "$ESTADO/usuario.aplicado"
    echo "El reproductor volvió a correr como $a. El usuario $SERVICIO_USUARIO queda creado, sin uso (borrarlo: sudo userdel -r $SERVICIO_USUARIO)."
}

# ─── Paso: sudo-clave ───────────────────────────────────────────────────────

sudo_clave() {
    requiere_root sudo-clave
    no_pendiente
    local a
    a=$(administrador)
    [ -f "$NOPASSWD" ] || { echo "No está $NOPASSWD: sudo ya pide contraseña."; return 0; }
    [ "$(passwd -S "$a" | awk '{print $2}')" = P ] \
        || error "$a no tiene contraseña. Ponele una primero: sudo passwd $a"
    titulo "Comprobar que sabés la contraseña de $a"
    echo "Escribila (no se ve mientras la escribís):"
    sudo -u "$a" su "$a" -c true < /dev/tty \
        || error "contraseña incorrecta: no se aplica nada. Si no la recordás: sudo passwd $a"
    mkdir -p "$RESPALDO"
    cp -a "$NOPASSWD" "$RESPALDO/010_pi-nopasswd"
    echo "cp -a $RESPALDO/010_pi-nopasswd $NOPASSWD" | programar_reversion sudo-clave
    rm -f "$NOPASSWD"
    visudo -c > /dev/null || { cp -a "$RESPALDO/010_pi-nopasswd" "$NOPASSWD"; error "sudoers quedó inválido: se restauró"; }
    marcar_aplicado sudo-clave
    echo "Listo: sudo le pide la contraseña a $a."
    recordar_confirmar "probá:  sudo -k; sudo true  (tiene que pedirte la contraseña)"
}

sudo_clave_deshacer() {
    requiere_root sudo-clave-deshacer
    [ -f "$RESPALDO/010_pi-nopasswd" ] || error "no hay respaldo de $NOPASSWD"
    cp -a "$RESPALDO/010_pi-nopasswd" "$NOPASSWD"
    visudo -c > /dev/null
    rm -f "$ESTADO/sudo-clave.aplicado"
    echo "sudo vuelve a no pedir contraseña."
}

# ─── Paso: cortafuegos ──────────────────────────────────────────────────────

# Nombres del servidor según spui.env: el de la API y el del broker.
hosts_servidor() {
    local url
    url=$(grep -E '^SPUI_API_URL=' "$ENV_SPUI" | tail -1 | cut -d= -f2- | tr -d "\"'")
    {
        echo "$url" | sed -E 's#^[a-zA-Z]+://##; s#[/:].*$##'
        grep -E '^MQTT_HOST=' "$ENV_SPUI" | tail -1 | cut -d= -f2- | tr -d "\"'"
    } | grep . | sort -u
}

con_tailscale() { systemctl is-enabled --quiet tailscaled 2>/dev/null; }

reglas() {
    local ts_entrada="" ts_salida=""
    if con_tailscale; then
        ts_entrada='udp dport 41641 accept comment "Tailscale: conexion directa"
        iifname "tailscale0" tcp dport { 22, 8090 } accept comment "gestion por Tailscale: SSH y espejo"'
        ts_salida='meta skuid 0 accept comment "procesos del sistema (root): Tailscale"'
    fi
    cat <<EOF
# SPUI — cortafuegos del reproductor (pi-client/hardening/endurecer.sh cortafuegos).
# Generado: no editar a mano. Tabla propia: no toca las de Tailscale.
table inet $FW_TABLA
delete table inet $FW_TABLA
table inet $FW_TABLA {
    # Las direcciones del servidor (API y broker). Al arrancar se cargan las del
    # último refresco ($FW_GUARDADO); después las pone al día
    # "cortafuegos-refrescar" a partir de spui.env, cada 5 minutos.
    set servidor4 { type ipv4_addr; }
    set servidor6 { type ipv6_addr; }

    chain entrada {
        type filter hook input priority filter; policy drop;
        ct state established,related accept
        ct state invalid drop
        iifname "lo" accept
        meta l4proto { icmp, ipv6-icmp } accept
        udp dport { 68, 546 } accept comment "DHCP"
        tcp dport 22 ip saddr { 10.0.0.0/8, 172.16.0.0/12, 192.168.0.0/16 } accept comment "SSH de gestion, red local"
        tcp dport 22 ip6 saddr { fe80::/10, fc00::/7 } accept comment "SSH de gestion, red local IPv6"
        $ts_entrada
        limit rate 6/minute log prefix "spui-fw entrada: "
    }

    chain salida {
        type filter hook output priority filter; policy drop;
        ct state established,related accept
        oifname "lo" accept
        meta l4proto { icmp, ipv6-icmp } accept
        udp dport { 53, 67, 123, 547 } accept comment "DNS, DHCP y NTP"
        tcp dport 53 accept comment "DNS"
        ip daddr @servidor4 tcp dport { 80, 443, 8883 } accept comment "servidor del CMS: API y broker"
        ip6 daddr @servidor6 tcp dport { 80, 443, 8883 } accept comment "servidor del CMS: API y broker"
        $ts_salida
        limit rate 6/minute log prefix "spui-fw salida: "
    }
}
EOF
}

# Resuelve el servidor y carga sus direcciones en el cortafuegos.
# Devuelve 0 si las cargó (o si no hay cortafuegos) y 1 si no pudo resolverlo:
# ahí quedan las que había, que después de arrancar son las guardadas.
refrescar_una_vez() {
    nft list table inet "$FW_TABLA" > /dev/null 2>&1 || return 0
    local h ips4="" ips6="" ip cambios guardar
    for h in $(hosts_servidor); do
        for ip in $(getent ahostsv4 "$h" | awk '{print $1}' | sort -u); do ips4="$ips4${ips4:+, }$ip"; done
        for ip in $(getent ahostsv6 "$h" | awk '$1 ~ /:/ && $1 !~ /^::ffff:/ {print $1}' | sort -u); do ips6="$ips6${ips6:+, }$ip"; done
    done
    # Sin resolver nada (sin red, DNS caído) se conservan las de antes: vaciar
    # el conjunto dejaría al reproductor sin servidor justo cuando vuelve la red.
    [ -n "$ips4$ips6" ] || return 1
    # Con "if" y no con "[ … ] && echo": con pipefail, la línea de IPv6 sin
    # direcciones (lo normal) terminaba en 1 y cortaba el script después de
    # cargar las IPv4, sin el "Servidor: …" y con el servicio en "failed"
    # (19/12/2026, desde 3395dae).
    guardar=""
    if [ -n "$ips4" ]; then guardar="add element inet $FW_TABLA servidor4 { $ips4 }"; fi
    if [ -n "$ips6" ]; then guardar="$guardar${guardar:+$'\n'}add element inet $FW_TABLA servidor6 { $ips6 }"; fi
    cambios="flush set inet $FW_TABLA servidor4"$'\n'"flush set inet $FW_TABLA servidor6"$'\n'"$guardar"
    printf '%s\n' "$cambios" | nft -f -
    # Para el próximo arranque: el cortafuegos se crea con el conjunto vacío y
    # el nombre del servidor puede tardar en resolverse (con Tailscale, más de
    # 20 s). Sin esto, la Pi quedaba hasta 5 minutos sin llegar al servidor
    # después de cada encendido (19/12/2026). Se escribe sólo si cambió: la
    # tarjeta SD no tiene por qué recibir una escritura cada 5 minutos.
    if [ ! -f "$FW_GUARDADO" ] || [ "$(cat "$FW_GUARDADO")" != "$guardar" ]; then
        mkdir -p "$ESTADO"
        printf '%s\n' "$guardar" > "$FW_GUARDADO.nuevo"
        chmod 644 "$FW_GUARDADO.nuevo"
        mv -f "$FW_GUARDADO.nuevo" "$FW_GUARDADO"
    fi
    echo "Servidor: $(hosts_servidor | paste -sd' ') → ${ips4}${ips6:+, $ips6}"
}

# A mano (y desde el paso "cortafuegos"): una sola vez.
cortafuegos_refrescar() {
    requiere_root cortafuegos-refrescar
    refrescar_una_vez || echo "No se pudo resolver el servidor ($(hosts_servidor | paste -sd' ')): se conservan las direcciones anteriores." >&2
}

# Lo que corre el temporizador. Si el nombre todavía no se resuelve (al
# arrancar, Tailscale tarda en responder), reintenta cada 15 s durante 4
# minutos en lugar de esperar 5 minutos al próximo turno. Mientras tanto
# valen las direcciones guardadas en el último refresco.
cortafuegos_refrescar_servicio() {
    requiere_root cortafuegos-refrescar-servicio
    local intento
    for intento in $(seq 1 16); do
        refrescar_una_vez && return 0
        if [ "$intento" = 1 ]; then
            echo "No se pudo resolver el servidor ($(hosts_servidor | paste -sd' ')): se reintenta cada 15 s; mientras, siguen las direcciones $( [ -s "$FW_GUARDADO" ] && echo 'guardadas' || echo 'anteriores')." >&2
        fi
        sleep 15
    done
    echo "Sigue sin resolverse el servidor: se vuelve a probar en 5 minutos." >&2
}

instalar_unidades_fw() {
    install -m 755 "$0" "$FW_COPIA"
    cat > "$FW_UNIDAD" <<EOF
[Unit]
Description=SPUI: cortafuegos del reproductor
DefaultDependencies=no
Before=network-pre.target
Wants=network-pre.target

[Service]
Type=oneshot
RemainAfterExit=yes
ExecStart=/usr/sbin/nft -f $FW_ARCHIVO
# Las direcciones del servidor del último refresco; sin el archivo, se sigue igual.
ExecStart=-/usr/sbin/nft -f $FW_GUARDADO
ExecStop=/usr/sbin/nft delete table inet $FW_TABLA

[Install]
WantedBy=multi-user.target
EOF
    cat > "$FW_REFRESCO.service" <<EOF
[Unit]
Description=SPUI: direcciones del servidor en el cortafuegos
After=spui-cortafuegos.service network-online.target

[Service]
Type=oneshot
ExecStart=/bin/bash $FW_COPIA cortafuegos-refrescar-servicio
TimeoutStartSec=6min
EOF
    cat > "$FW_REFRESCO.timer" <<EOF
[Unit]
Description=SPUI: refrescar las direcciones del servidor en el cortafuegos

[Timer]
OnBootSec=20s
OnUnitActiveSec=5min

[Install]
WantedBy=timers.target
EOF
    systemctl daemon-reload
    systemctl enable spui-cortafuegos.service spui-cortafuegos-servidor.timer > /dev/null 2>&1
    systemctl start spui-cortafuegos-servidor.timer
}

quitar_fw() {
    cat <<EOF
nft delete table inet $FW_TABLA 2>/dev/null || true
systemctl disable --now spui-cortafuegos-servidor.timer spui-cortafuegos.service 2>/dev/null || true
rm -f $FW_UNIDAD $FW_REFRESCO.service $FW_REFRESCO.timer $FW_ARCHIVO $FW_GUARDADO
systemctl daemon-reload
EOF
}

cortafuegos() {
    requiere_root cortafuegos
    no_pendiente
    administrador > /dev/null
    command -v nft > /dev/null || error "falta nftables: sudo apt install -y nftables"
    [ -n "$(hosts_servidor)" ] || error "no encuentro SPUI_API_URL ni MQTT_HOST en $ENV_SPUI"
    if systemctl is-enabled --quiet nftables 2>/dev/null; then
        error "el servicio nftables está habilitado: su configuración borra todas las reglas al arrancar (también las de Tailscale). Revisarlo antes de seguir."
    fi
    titulo "Reglas"
    reglas > "$FW_ARCHIVO.nuevo"
    nft -c -f "$FW_ARCHIVO.nuevo" || error "las reglas no validan: no se aplica nada"
    mv "$FW_ARCHIVO.nuevo" "$FW_ARCHIVO"
    chmod 644 "$FW_ARCHIVO"
    echo "Entrada: SSH desde la red local$(con_tailscale && echo ' y Tailscale'). Salida: DNS, DHCP, NTP y el servidor ($(hosts_servidor | paste -sd' '))$(con_tailscale && echo ', más los procesos del sistema (Tailscale)')."
    quitar_fw | programar_reversion cortafuegos
    nft -f "$FW_ARCHIVO"
    cortafuegos_refrescar
    instalar_unidades_fw
    marcar_aplicado cortafuegos
    titulo "Comprobación"
    sleep 2
    local url
    url=$(grep -E '^SPUI_API_URL=' "$ENV_SPUI" | tail -1 | cut -d= -f2- | tr -d "\"'")
    # Como un usuario común (nobody): root sale libre si hay Tailscale, y la prueba
    # tiene que pasar por las mismas reglas que el reproductor.
    local codigo
    codigo=$(runuser -u nobody -- curl -s -o /dev/null -w '%{http_code}' --max-time 10 -X POST "$url/reproductores/sync" || true)
    echo "API del servidor: $codigo $( [ "$codigo" = 401 ] && echo '✔ (llega)' || echo '✘ tenía que dar 401')"
    codigo=$(runuser -u nobody -- curl -s -o /dev/null -w '%{http_code}' --max-time 5 https://example.com || true)
    echo "Cualquier otro sitio: $( [ "$codigo" = 000 ] && echo 'bloqueado ✔' || echo "✘ salió ($codigo)")"
    recordar_confirmar "mirá en el log del reproductor un 'Sync OK' nuevo: journalctl -u spui -f"
}

cortafuegos_deshacer() {
    requiere_root cortafuegos-deshacer
    bash -c "$(quitar_fw)"
    rm -f "$ESTADO/cortafuegos.aplicado"
    echo "Cortafuegos quitado."
}

# ─── Paso: ssh-llave ────────────────────────────────────────────────────────

ssh_llave() {
    requiere_root ssh-llave
    no_pendiente
    local a casa
    a=$(administrador)
    casa=$(getent passwd "$a" | cut -d: -f6)
    [ -s "$casa/.ssh/authorized_keys" ] || error "$a no tiene ninguna llave cargada: primero 'llaves'"
    echo "Llaves de $a:"
    ssh-keygen -lf "$casa/.ssh/authorized_keys"
    preguntar_si "¿Ya entraste a la Pi con la llave, en otra ventana, SIN que te pidiera contraseña?" \
        || error "primero comprobá la llave: ssh $a@<ip_de_la_pi> no tiene que pedir contraseña"
    cat > "$SSHD_DROPIN.nuevo" <<EOF
# SPUI — SSH sólo con llave (pi-client/hardening/endurecer.sh ssh-llave).
# 00- para leerse primero: en sshd gana el primer valor que aparece.
PubkeyAuthentication yes
PasswordAuthentication no
KbdInteractiveAuthentication no
PermitRootLogin no
DenyUsers $SERVICIO_USUARIO
EOF
    mv "$SSHD_DROPIN.nuevo" "$SSHD_DROPIN"
    if ! sshd -t; then rm -f "$SSHD_DROPIN"; error "la configuración de SSH no valida: se quitó"; fi
    printf 'rm -f %s\nsystemctl reload ssh\n' "$SSHD_DROPIN" | programar_reversion ssh-llave
    systemctl reload ssh
    marcar_aplicado ssh-llave
    sshd -T | grep -E '^(passwordauthentication|permitrootlogin|pubkeyauthentication) '
    recordar_confirmar "comprobá desde la PC que con la llave entra, y que sin ella NO:  ssh -o PubkeyAuthentication=no $a@<ip_de_la_pi>  → 'Permission denied (publickey)'"
}

ssh_llave_deshacer() {
    requiere_root ssh-llave-deshacer
    rm -f "$SSHD_DROPIN"
    sshd -t && systemctl reload ssh
    rm -f "$ESTADO/ssh-llave.aplicado"
    echo "SSH vuelve a aceptar contraseña."
}

# ─── Rutina de actualizaciones (manual) ─────────────────────────────────────

ventana_cerrar() {
    local h
    for h in $(nft -a list chain inet "$FW_TABLA" salida 2>/dev/null | grep 'ventana-actualizaciones' | sed -E 's/.*# handle ([0-9]+).*/\1/'); do
        nft delete rule inet "$FW_TABLA" salida handle "$h"
    done
}

# Cierre automático de la ventana: red de seguridad por si nadie la cierra.
programar_cierre_ventana() {
    systemctl stop spui-ventana-actualizaciones.timer 2>/dev/null || true
    systemd-run --quiet --collect --unit=spui-ventana-actualizaciones --on-active="$1min" \
        /bin/bash "$FW_COPIA" ventana-cerrar 2>/dev/null \
        || aviso "no se pudo programar el cierre automático: se cierra al terminar"
}

version_paquete() { dpkg-query -W -f='${Version}' "$1" 2>/dev/null || true; }

# Kernel instalado más nuevo que el que está corriendo, del mismo tipo
# (rpi-v8 en la Pi 4, rpi-2712 en la Pi 5). No se usa /var/run/reboot-required:
# en Raspberry Pi OS el paquete del kernel no siempre lo crea.
kernel_nuevo() {
    local corre sabor nuevo
    corre=$(uname -r)
    sabor=${corre##*+rpt-}
    [ "$sabor" != "$corre" ] || return 0
    nuevo=$(ls -1 /lib/modules 2>/dev/null | grep -E -- "-${sabor}\$" | sort -V | tail -1 || true)
    if [ -n "$nuevo" ] && [ "$nuevo" != "$corre" ]; then echo "$nuevo"; fi
}

# Motivos para reiniciar; vacío si no hace falta. $1 y $2: versiones de
# raspi-firmware y rpi-eeprom antes de actualizar.
motivos_reinicio() {
    local m="" k
    k=$(kernel_nuevo)
    [ -z "$k" ] || m="kernel $(uname -r) → $k"
    [ "$(version_paquete raspi-firmware)" = "$1" ] || m="${m:+$m; }firmware"
    [ "$(version_paquete rpi-eeprom)" = "$2" ] || m="${m:+$m; }programa de arranque (rpi-eeprom, se graba al reiniciar)"
    [ ! -f /var/run/reboot-required ] || [ -n "$m" ] || m="lo pide el sistema"
    echo "$m"
}

actualizaciones() {
    requiere_root actualizaciones
    administrador > /dev/null
    local propio
    propio=$(readlink -f "$0")
    if systemctl is-active --quiet spui-actualizar; then
        error "ya hay una actualización corriendo. Para seguirla: sudo tail -f $DETALLE_ACT"
    fi
    # La copia que usan los servicios del cortafuegos, al día con esta versión.
    if [ -f "$FW_COPIA" ] && ! cmp -s "$propio" "$FW_COPIA"; then
        install -m 755 "$propio" "$FW_COPIA"
    fi
    FW_VENTANA=no
    if nft list table inet "$FW_TABLA" > /dev/null 2>&1; then
        FW_VENTANA=si
        titulo "Abriendo la salida a los repositorios (se cierra sola en 30 minutos)"
        nft insert rule inet "$FW_TABLA" salida tcp dport { 80, 443 } accept comment \"ventana-actualizaciones\"
        programar_cierre_ventana 30
    fi
    trap '[ "$FW_VENTANA" = si ] && ventana_cerrar && systemctl stop spui-ventana-actualizaciones.timer 2>/dev/null; true' EXIT

    titulo "Buscando actualizaciones"
    apt-get update -qq
    local lista seguridad total
    lista=$(apt list --upgradable 2>/dev/null | tail -n +2)
    if [ -z "$lista" ]; then
        echo "No hay actualizaciones."
        echo "$(date '+%d/%m/%Y %H:%M') revisado: sin actualizaciones" >> "$REGISTRO_ACT"
        return 0
    fi
    total=$(echo "$lista" | wc -l)
    seguridad=$(echo "$lista" | grep -c -- '-security' || true)
    echo "$lista"
    echo
    echo "$total para actualizar, $seguridad de seguridad."
    echo "Conviene hacerlo fuera del horario de uso: el reproductor puede cortarse unos segundos si se actualiza VLC o X."
    if ! preguntar_si "¿Aplicarlas ahora?"; then
        echo "$(date '+%d/%m/%Y %H:%M') revisado: $total pendientes ($seguridad de seguridad), no se aplicaron" >> "$REGISTRO_ACT"
        return 0
    fi

    # Se aplican en un servicio aparte, no en esta sesión: si la conexión SSH se
    # corta (pasa al actualizar tailscale, si se entró por Tailscale), apt no
    # muere a mitad de camino y deja el sistema a medio actualizar.
    : > "$DETALLE_ACT"
    systemd-run --quiet --collect --unit=spui-actualizar \
        -p StandardOutput=append:"$DETALLE_ACT" -p StandardError=append:"$DETALLE_ACT" \
        /bin/bash "$propio" actualizaciones-aplicar "$total" "$seguridad" \
        || error "no se pudo lanzar la actualización: no se aplicó nada"
    # Desde acá la ventana es del servicio: la cierra él al terminar, aunque esta
    # sesión se corte. El cierre automático se estira por si la descarga es lenta.
    if [ "$FW_VENTANA" = si ]; then
        FW_VENTANA=no
        programar_cierre_ventana 120
    fi
    titulo "Aplicando (corre aparte: si se corta la conexión, sigue sola)"
    echo "Para volver a verla desde otra sesión: sudo tail -f $DETALLE_ACT"
    echo
    tail -n +1 -f "$DETALLE_ACT" &
    local cola=$!
    while systemctl is-active --quiet spui-actualizar; do sleep 2; done
    sleep 1
    kill "$cola" 2>/dev/null || true
    wait "$cola" 2>/dev/null || true
}

# Lo que corre aparte (lo lanza actualizaciones). No usarlo a mano.
actualizaciones_aplicar() {
    requiere_root actualizaciones-aplicar
    local total=${1:-?} seguridad=${2:-?} fw ee resultado motivos linea
    fw=$(version_paquete raspi-firmware)
    ee=$(version_paquete rpi-eeprom)
    echo "Inicio: $(date '+%d/%m/%Y %H:%M:%S')"
    # Sin preguntas: si un paquete trae una configuración nueva para un archivo
    # que se cambió a mano, se conserva la de la Pi.
    if DEBIAN_FRONTEND=noninteractive apt-get full-upgrade -y \
        -o Dpkg::Options::=--force-confdef -o Dpkg::Options::=--force-confold; then
        resultado=ok
    else
        resultado=error
    fi
    ventana_cerrar
    systemctl stop spui-ventana-actualizaciones.timer 2>/dev/null || true

    titulo "Después de actualizar"
    systemctl restart spui || true
    sleep 15
    echo "Reproductor: $(systemctl is-active spui || true)"
    journalctl -u spui -o cat --no-pager --since '-20 sec' | grep -E 'Sync OK|VLC listo|ERROR' | tail -3 || true
    motivos=$(motivos_reinicio "$fw" "$ee")

    if [ "$resultado" = ok ]; then
        linea="aplicadas: $total ($seguridad de seguridad)"
    else
        linea="FALLÓ la aplicación de $total ($seguridad de seguridad); detalle en $DETALLE_ACT"
    fi
    [ -z "$motivos" ] || linea="$linea; falta reiniciar: $motivos"
    echo "$(date '+%d/%m/%Y %H:%M') $linea" >> "$REGISTRO_ACT"

    echo
    if [ "$resultado" != ok ]; then
        echo "RESULTADO: falló apt. Revisar arriba; suele resolverse con: sudo dpkg --configure -a && sudo apt-get -f install"
    else
        echo "RESULTADO: aplicadas."
    fi
    if [ -n "$motivos" ]; then
        echo "HACE FALTA REINICIAR ($motivos). Cuando no moleste: sudo reboot"
        echo "No cortar la corriente durante ese reinicio."
    fi
    echo "Revisar el checklist de docs/09 §13 (pantalla, sync, alerta)."
    [ "$resultado" = ok ]
}

# ─── Estado ─────────────────────────────────────────────────────────────────

# La última anotación de "actualizaciones". Si decía "falta reiniciar" y la Pi
# arrancó después de anotarla, ya se reinició: se dice eso en vez del aviso
# viejo (15/12/2026: tras el reinicio seguía diciendo "falta reiniciar").
estado_actualizaciones() {
    local linea arranque anotada
    if [ ! -f "$REGISTRO_ACT" ]; then echo "nunca revisadas con esta rutina"; return; fi
    linea=$(tail -1 "$REGISTRO_ACT")
    case "$linea" in
        *"falta reiniciar"*)
            # Sin poder leer el arranque, se deja el aviso como estaba.
            local seg
            if read -r seg _ < /proc/uptime 2>/dev/null; then
                arranque=$(( $(date +%s) - ${seg%%.*} ))
                anotada=$(stat -c %Y "$REGISTRO_ACT" 2>/dev/null || echo 0)
                if [ "$arranque" -gt "$anotada" ]; then
                    linea="${linea%%; falta reiniciar*}; reiniciada el $(date -d "@$arranque" '+%d/%m/%Y %H:%M') ✔"
                fi
            fi ;;
    esac
    echo "$linea"
}

estado() {
    requiere_root estado
    local a casa
    a=${SUDO_USER:-root}
    casa=$(getent passwd "$a" | cut -d: -f6)
    titulo "Estado del endurecimiento ($(hostname), $(date '+%d/%m/%Y %H:%M'))"
    printf '%-18s %s\n' "llaves" "$( [ -s "$casa/.ssh/authorized_keys" ] && echo "$(grep -c . "$casa/.ssh/authorized_keys") cargada(s) para $a" || echo "ninguna")"
    local u prendidos=""
    for u in $SERVICIOS_SOBRAN; do systemctl is-enabled --quiet "$u" 2>/dev/null && prendidos="$prendidos $u"; done
    printf '%-18s %s\n' "servicios" "$( [ -z "$prendidos" ] && echo "apagados" || echo "prendidos:$prendidos")"
    printf '%-18s %s\n' "usuario" "el reproductor corre como $(usuario_actual)$( [ "$(usuario_actual)" = "$SERVICIO_USUARIO" ] && echo " ✔ (sin sudo: $(sudo -l -U "$SERVICIO_USUARIO" 2>/dev/null | grep -q 'may run' && echo 'NO, revisar' || echo sí))")"
    printf '%-18s %s\n' "sudo-clave" "$( [ -f "$NOPASSWD" ] && echo "sudo sin contraseña ($NOPASSWD)" || echo "sudo pide contraseña ✔")"
    printf '%-18s %s\n' "cortafuegos" "$(nft list table inet "$FW_TABLA" > /dev/null 2>&1 && echo "activo ✔, servidor: $(nft list set inet "$FW_TABLA" servidor4 2>/dev/null | grep -oE '[0-9.]+(, [0-9.]+)*' | tail -1)" || echo "no")"
    printf '%-18s %s\n' "ssh-llave" "$(sshd -T 2>/dev/null | awk '/^passwordauthentication/{print ($2=="no") ? "sólo llave ✔" : "acepta contraseña"}')"
    printf '%-18s %s\n' "actualizaciones" "$(estado_actualizaciones)"
    local k
    k=$(kernel_nuevo)
    [ -z "$k" ] || printf '%-18s %s\n' "reinicio" "PENDIENTE: corre el kernel $(uname -r) y está instalado $k (sudo reboot)"
    systemctl is-active --quiet spui-actualizar && echo "EN CURSO: una actualización (sudo tail -f $DETALLE_ACT)" || true
    pendiente && echo "PENDIENTE: un paso espera confirmación (sudo bash $0 confirmar)" || true
}

# ─── Entrada ────────────────────────────────────────────────────────────────

case "${1:-}" in
    llaves)                llaves ;;
    servicios)             servicios ;;
    servicios-deshacer)    servicios_deshacer ;;
    usuario)               usuario ;;
    usuario-deshacer)      usuario_deshacer ;;
    sudo-clave)            sudo_clave ;;
    sudo-clave-deshacer)   sudo_clave_deshacer ;;
    cortafuegos)           cortafuegos ;;
    cortafuegos-deshacer)  cortafuegos_deshacer ;;
    cortafuegos-refrescar) cortafuegos_refrescar ;;
    cortafuegos-refrescar-servicio) cortafuegos_refrescar_servicio ;;
    ventana-cerrar)        requiere_root; ventana_cerrar ;;
    ssh-llave)             ssh_llave ;;
    ssh-llave-deshacer)    ssh_llave_deshacer ;;
    actualizaciones)       actualizaciones ;;
    actualizaciones-aplicar) shift; actualizaciones_aplicar "$@" ;;
    estado)                estado ;;
    confirmar)             confirmar ;;
    *) sed -n '2,27p' "$0" | sed 's/^# \{0,1\}//'; exit 1 ;;
esac
