#!/bin/bash
# CP07 — Un archivo alterado o una descarga interrumpida no entran al caché.
# Procedimiento y criterios: docs/10_pruebas.md.
#
# Uso, en la Pi:
#     bash /opt/spui/pruebas/cp07.sh alterado [archivo]   # variante A
#     bash /opt/spui/pruebas/cp07.sh descarga [archivo]   # variante B
#
# A: altera un archivo del caché (agrega un byte) y espera a que el cliente lo
#    descarte al ir a reproducirlo y lo vuelva a bajar. Sin [archivo] ofrece la
#    lista. Tiene que ser uno de la playlist que se está mostrando.
# B: espera a que empiece una descarga. Con [archivo], un video de la playlist,
#    la fuerza él mismo alterándolo; sin él, hay que subir un video grande al
#    CMS y agregarlo a la playlist de esta pantalla mientras espera. Corta
#    la red en medio de la descarga y comprueba que el archivo no quedó con su
#    nombre final. Después restaura y espera a que la descarga se complete.

set -u
DIR=$(dirname "$(readlink -f "$0")")
# shellcheck source=red.sh
source "$DIR/red.sh"

VARIANTE=${1:-}
CACHE=$(leer_env SPUI_CACHE_DIR); CACHE=${CACHE:-/var/cache/spui}
MEDIA="$CACHE/media"
[ -d "$MEDIA" ] || { echo "No existe $MEDIA (SPUI_CACHE_DIR en $SPUI_ENV)."; exit 1; }

trap 'restaurar' EXIT
trap 'echo; echo "Cortado a mano: se restaura la red."; exit 130' INT TERM

variante_alterado() {
    local archivo=${1:-} t0 t_detecta t_inicio t_baja h0 h1 limite=900
    if [ -z "$archivo" ]; then
        # Sólo los archivos de la playlist que se está mostrando, en su orden,
        # sacados del último sync guardado. Antes se listaba todo el caché por
        # fecha: el orden cambiaba en cuanto se bajaba un archivo, y en la
        # segunda repetición el mismo número ya era una foto que no se mostraba
        # (25/10/2026), con lo que la prueba esperaba los 15 min para nada.
        mapfile -t lista < <(python3 -I - "$CACHE/spui.db" <<'PY'
import json, sqlite3, sys
try:
    fila = sqlite3.connect(f'file:{sys.argv[1]}?mode=ro', uri=True).execute(
        "SELECT value FROM sync_data WHERE key = 'ultimo_sync'").fetchone()
    pantallas = (json.loads(fila[0]) if fila else {}).get('pantallas') or [{}]
    vistos = []
    for item in ((pantallas[0].get('playlist') or {}).get('items') or []):
        c = item.get('contenido') or {}
        url = c.get('url_descarga')
        if c.get('tipo') in ('imagen', 'video') and url:
            nombre = url.rstrip('/').split('/')[-1]
            if nombre not in vistos:
                vistos.append(nombre)
                print(f"{nombre}\t{c.get('titulo') or ''}")
except Exception:
    pass
PY
)
        [ ${#lista[@]} -gt 0 ] || { echo "La playlist actual no tiene imágenes ni videos (o no hay un sync guardado)."; exit 1; }
        echo "Imágenes y videos de la playlist que se está mostrando:"
        local i; for i in "${!lista[@]}"; do printf '  %2d) %-28s %s\n' $(( i + 1 )) "${lista[$i]#*$'\t'}" "${lista[$i]%%$'\t'*}"; done
        read -r -p "Número: " i
        archivo=${lista[$(( i - 1 ))]:-}
        archivo=${archivo%%$'\t'*}
    fi
    [ -f "$MEDIA/$archivo" ] || { echo "No existe $MEDIA/$archivo"; exit 1; }

    encabezado "CP07 A (archivo alterado)"
    h0=$(sha256sum "$MEDIA/$archivo" | cut -d' ' -f1)
    t0=$(ahora)
    printf 'x' | sudo tee -a "$MEDIA/$archivo" > /dev/null
    echo "Alterado $archivo a las $(hora "$t0"). Esperando a que le toque reproducirse (hasta $limite s)..."

    t_detecta=$(esperar_log "$t0" "hash distinto\).*$archivo" "$limite")
    if [ -z "$t_detecta" ]; then
        echo "❌ En $limite s el cliente no informó el archivo alterado."
        echo "   ¿Es de la playlist actual? Si no se reproduce, nunca se verifica."
        exit 1
    fi
    echo "Descartado a las $(hora "$t_detecta"). Esperando la descarga nueva..."
    # Esa línea del log marca el comienzo de la descarga: un video tarda bastante
    # más que unos segundos, y comparar antes daba un falso ❌ (06/11/2026).
    # Termina cuando el archivo tiene su nombre final: el cliente lo mueve ahí de una
    # sola vez, recién cuando llegó completo y su hash coincide.
    t_inicio=$(esperar_log "$t_detecta" "Descargando media: $archivo" 300)
    t_baja=""
    if [ -n "$t_inicio" ]; then
        local fin=$(( SECONDS + 900 ))
        while [ $SECONDS -lt $fin ]; do
            if [ -f "$MEDIA/$archivo" ]; then t_baja=$(ahora); break; fi
            sleep 2
        done
    fi
    h1=$(sha256sum "$MEDIA/$archivo" 2> /dev/null | cut -d' ' -f1)

    echo
    echo "| Archivo | Alterado | Descartado (log) | Vuelto a bajar | Hash final = original |"
    echo "|---|---|---|---|---|"
    local bajado=no; [ -n "$t_baja" ] && bajado=$(hora "$t_baja")
    echo "| $archivo | $(hora "$t0") | $(hora "$t_detecta") (+$(dif "$t0" "$t_detecta") s) |" \
         "$bajado | $([ "$h1" = "$h0" ] && echo sí || echo NO) |"
    echo
    if [ "$h1" = "$h0" ]; then
        echo "✅ La copia alterada se descartó antes de reproducirse y se reemplazó por la original."
    else
        echo "❌ El archivo del caché no coincide con el original, o no terminó de bajar en 15 min."
    fi
}

# Hash que el último sync guardado espera para ese archivo. Vacío si no lo encuentra.
hash_esperado() {
    python3 -I - "$CACHE/spui.db" "$1" <<'PY'
import json, sqlite3, sys
try:
    fila = sqlite3.connect(f'file:{sys.argv[1]}?mode=ro', uri=True).execute(
        "SELECT value FROM sync_data WHERE key = 'ultimo_sync'").fetchone()
    pantallas = (json.loads(fila[0]) if fila else {}).get('pantallas') or [{}]
    for item in ((pantallas[0].get('playlist') or {}).get('items') or []):
        c = item.get('contenido') or {}
        if (c.get('url_descarga') or '').rstrip('/').split('/')[-1] == sys.argv[2]:
            print(c.get('hash_archivo') or '')
            break
except Exception:
    pass
PY
}

# El temporal lleva el proceso y el hilo en el nombre: <archivo>.<pid>-<hilo>.part
hay_parcial() {
    compgen -G "$MEDIA/$1.*.part" > /dev/null && echo sí || echo no
}

variante_descarga() {
    local archivo=${1:-} t0 t_desc linea limite=1800 t_rest t_ok final_corte=no part_inicio part_fin esperado fin
    if [ -n "$archivo" ] && [ ! -f "$MEDIA/$archivo" ]; then echo "No existe $MEDIA/$archivo"; exit 1; fi
    encabezado "CP07 B (descarga interrumpida)"
    t0=$(ahora)
    echo "Esperando que empiece una descarga (hasta $limite s)."
    if [ -n "$archivo" ]; then
        # Un byte de más alcanza: el cliente lo descarta en el próximo sync y lo vuelve a bajar.
        printf 'x' | sudo tee -a "$MEDIA/$archivo" > /dev/null
        echo "Alterado $archivo para forzar la descarga. No hace falta tocar nada más."
    else
        echo "Ahora: subí un video grande al CMS y agregalo a la playlist de esta pantalla."
    fi
    t_desc=$(esperar_log "$t0" "Descargando media: $archivo" "$limite") || { echo "No empezó ninguna descarga."; exit 1; }
    linea=$(log_desde "$t0" | grep "Descargando media: $archivo" | head -1)
    archivo=${linea##*Descargando media: }
    esperado=$(hash_esperado "$archivo")
    sleep 1
    cortar reject 900 || exit 1
    sleep 5
    part_inicio=$(hay_parcial "$archivo")
    [ -f "$MEDIA/$archivo" ] && final_corte=sí
    echo "A los 5 s del corte: nombre final presente=$final_corte · .part presente=$part_inicio"
    echo "60 s con la red cortada..."
    fin=$(( SECONDS + 60 ))
    while [ $SECONDS -lt $fin ]; do
        [ -f "$MEDIA/$archivo" ] && final_corte=sí
        sleep 2
    done
    part_fin=$(hay_parcial "$archivo")
    echo "Al terminar el corte: nombre final apareció=$final_corte · .part presente=$part_fin"
    local errores; errores=$(log_desde "$t_desc" | grep -cE "Traceback")

    t_rest=$(ahora)
    restaurar
    echo "Red restaurada a las $(hora "$t_rest"). Esperando el archivo completo y con su hash (hasta 600 s)..."
    # Completo es que coincida el hash, no que exista el nombre: un archivo con ese
    # nombre puede venir de otro lado, y dio un falso ✅ el 06/11/2026.
    t_ok=""
    fin=$(( SECONDS + 600 ))
    while [ $SECONDS -lt $fin ]; do
        if [ -f "$MEDIA/$archivo" ] && [ -n "$esperado" ] &&
           [ "$(sudo sha256sum "$MEDIA/$archivo" | cut -d' ' -f1)" = "$esperado" ]; then
            t_ok=$(ahora); break
        fi
        sleep 2
    done

    echo
    echo "| Archivo | Descarga empezó | Corte | Nombre final durante el corte | .part a los 5 s / al final | Excepciones sin manejar | Completo y con su hash tras restaurar |"
    echo "|---|---|---|---|---|---|---|"
    local completo=no; [ -n "$t_ok" ] && completo="$(hora "$t_ok") (+$(dif "$t_rest" "$t_ok") s)"
    echo "| $archivo | $(hora "$t_desc") | $(hora "$t_desc") + 1 s | $final_corte | $part_inicio / $part_fin | $errores | $completo |"
    echo
    if [ -z "$esperado" ]; then
        echo "❌ El último sync no trae el hash de este archivo: no se pudo comprobar."
    elif [ "$final_corte" = no ] && [ -n "$t_ok" ] && [ "$errores" -eq 0 ]; then
        echo "✅ La descarga cortada nunca quedó con el nombre que usa el player, y se completó al volver la red."
    else
        echo "❌ Ver el detalle de la tabla."
    fi
    echo "Si el nombre final apareció durante el corte, o la descarga terminó antes, la prueba no vale: repetirla sin tocar ese archivo."
}

case "$VARIANTE" in
    alterado) variante_alterado "${2:-}" ;;
    descarga) variante_descarga "${2:-}" ;;
    *) echo "Uso: bash $0 alterado [archivo] | descarga [archivo]"; exit 2 ;;
esac
