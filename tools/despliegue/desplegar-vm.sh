#!/usr/bin/env bash
# Lado VM de tools/despliegue/llevar-a-vm.ps1 (diciembre 2026). No se corre a
# mano: el script de la PC lo copia a /tmp junto con el bundle y lo ejecuta con
# «ssh -t», así que lo que pregunta se contesta en la misma ventana.
#
# Hace los pasos de docs/11_mantenimiento.md §1.1 y decide lo que antes se
# decidía a mano:
#   - frena si alguien tocó archivos en la VM o si el merge no es fast-forward;
#   - corre las migraciones (si no hay nuevas, no hace nada) y dice cuáles;
#   - reinicia spui-telemetria sólo si cambió src/, config/ o migrations/;
#   - si asset-map:compile choca con los permisos del 15/12, ofrece el arreglo;
#   - compara las líneas de SPUI del monorepo con las de la PC (eso no viaja
#     con la app) y prueba que la API conteste 401 sin clave.
# Al final, un resumen para pegar en la bitácora.
#
# Argumentos: rama, bundle, raíz del monorepo, commit esperado (sha completo),
# archivo con las líneas de SPUI del monorepo de la PC.

set -u
# Para contar letras y no bytes en el resumen (Ubuntu siempre trae C.UTF-8).
export LC_CTYPE=C.UTF-8
RAMA=$1 BUNDLE=$2 RAIZ=$3 ESPERADO=$4 MONO=$5
APP="$RAIZ/apps/spui"
PASOS=()
FALLAS=0
AVISOS=0
ANTES=''
DESPUES=''

paso()  { printf '\n\033[36m== %s\033[0m\n' "$1"; }
anotar() {
    PASOS+=("$1"$'\t'"$2"$'\t'"$3")
    case $2 in
        FALLA) FALLAS=$((FALLAS + 1)) ;;
        AVISO) AVISOS=$((AVISOS + 1)) ;;
    esac
}
# Lee la respuesta de la terminal (con ssh -t, la entrada es el teclado).
preguntar() {
    local r=''
    printf '%s (s/n) ' "$1"
    read -r r || r=''
    [[ $r =~ ^[sS] ]]
}
# printf cuenta bytes y no letras: con tildes desalinea. ${#s} cuenta letras.
columna() { local s=$1; printf '%s%*s' "$s" $(($2 - ${#s})) ''; }
corto() { git -C "$APP" rev-parse --short "$1"; }

terminar() {
    printf '\n=== Resumen\n\n'
    columna 'Paso' 24; columna 'Resultado' 10; echo 'Detalle'
    columna '----' 24; columna '---------' 10; echo '-------'
    local l a b c
    for l in "${PASOS[@]}"; do
        IFS=$'\t' read -r a b c <<<"$l"
        columna "$a" 24; columna "$b" 10; echo "$c"
    done
    echo
    if [ "$FALLAS" -gt 0 ]; then
        printf '\033[31mHubo %d falla(s): mirá el detalle arriba.\033[0m\n' "$FALLAS"
    elif [ "$AVISOS" -gt 0 ]; then
        printf '\033[33mActualizada, con %d aviso(s) para mirar.\033[0m\n' "$AVISOS"
    else
        printf '\033[32mTodo en verde.\033[0m\n'
    fi
    if [ -n "$DESPUES" ] && [ "$ANTES" != "$DESPUES" ]; then
        echo "Vuelta atrás: cd $APP && git checkout $(corto "$ANTES"), y repetir migraciones, cache y assets (11 §1.1)."
    fi
    # Sólo se borran las copias que dejó la PC en /tmp, nunca otra cosa.
    local f
    for f in "$BUNDLE" "$MONO" "$0"; do
        case $f in /tmp/spui-*) rm -f "$f" ;; esac
    done
    [ "$FALLAS" -eq 0 ]
    exit $?
}

# --- Permiso de administrador: una sola vez, sirve para todos los pasos. ---
paso 'Permiso de administrador (te pide la contraseña de sudo)'
if ! sudo -v; then
    anotar 'sudo' FALLA 'sin permiso de administrador'
    terminar
fi

# --- Dónde está la VM. ---
if ! cd "$APP" 2>/dev/null; then
    anotar 'Carpeta de la app' FALLA "no existe $APP"
    terminar
fi
ANTES=$(git rev-parse HEAD)
RAMA_VM=$(git rev-parse --abbrev-ref HEAD)
echo "La VM está en: $(git log -1 --format='%h %s' HEAD)  (rama $RAMA_VM)"
anotar 'Vuelta atrás' OK "$(corto "$ANTES") (la versión que había)"

SUCIO=$(git status --porcelain)
if [ -n "$SUCIO" ]; then
    echo "$SUCIO"
    anotar 'Archivos de la VM' FALLA 'alguien tocó archivos en apps/spui: mirarlos antes de seguir, no pisarlos'
    terminar
fi

if [ "$RAMA_VM" != "$RAMA" ]; then
    echo "La VM está en la rama $RAMA_VM y llevás $RAMA."
    if ! preguntar "¿Avanzar $RAMA_VM hasta lo de $RAMA?"; then
        anotar 'Rama' FALLA 'cancelado: la VM quedó como estaba'
        terminar
    fi
fi

# --- El código. ---
paso 'Código'
if ! git fetch -q "$BUNDLE" "$RAMA"; then
    anotar 'Código' FALLA "el bundle no trae la rama $RAMA"
    terminar
fi
if ! git merge --ff-only -q FETCH_HEAD; then
    anotar 'Código' FALLA 'merge --ff-only se negó: la VM tiene commits que la PC no tiene (git log --oneline -5 en los dos lados)'
    terminar
fi
DESPUES=$(git rev-parse HEAD)
if [ "$ANTES" = "$DESPUES" ]; then
    anotar 'Código' OK "ya estaba en $(corto "$DESPUES")"
else
    anotar 'Código' OK "$(corto "$ANTES") → $(git log -1 --format='%h %s' HEAD)"
fi
if [ "$DESPUES" != "$ESPERADO" ]; then
    anotar 'Código' AVISO "quedó en $(corto "$DESPUES") y en la PC es ${ESPERADO:0:9}"
fi
CAMBIOS=$(git diff --name-only "$ANTES" "$DESPUES")
NUEVAS=$(git diff --name-only --diff-filter=A "$ANTES" "$DESPUES" -- migrations | sed 's#.*/##; s#\.php$##' | paste -sd ' ' -)

cd "$RAIZ" || exit 1
consola() { sudo -u www-data php bin/console "$@" --id=spui; }

# --- Migraciones: si no hay nuevas, no hace nada. ---
paso 'Migraciones'
if consola doctrine:migrations:migrate -n --allow-no-migration; then
    anotar 'Migraciones' OK "${NUEVAS:-ninguna nueva}"
else
    anotar 'Migraciones' FALLA 'ver el error arriba; la base puede haber quedado a medias'
    terminar
fi

paso 'Caché'
if consola cache:clear; then
    anotar 'Caché' OK ''
else
    anotar 'Caché' FALLA 'ver el error arriba'
    terminar
fi

# --- Assets: el problema de permisos del 15/12 tiene arreglo conocido. ---
paso 'Assets'
SALIDA=$(consola asset-map:compile 2>&1)
RC=$?
echo "$SALIDA" | tail -n 5
if [ $RC -ne 0 ] && grep -q 'Permission denied' <<<"$SALIDA"; then
    echo
    echo 'Es el problema de permisos del 15/12 (11 §1.1): la máscara de la ACL le saca la escritura a www-data.'
    echo "El arreglo vuelve a aplicar las mismas entradas: sudo setfacl -R -m u:www-data:rwX -m u:$(id -un):rwX public/assets"
    if preguntar '¿Lo aplico y compilo de nuevo?'; then
        sudo setfacl -R -m u:www-data:rwX -m "u:$(id -un):rwX" public/assets
        SALIDA=$(consola asset-map:compile 2>&1)
        RC=$?
        echo "$SALIDA" | tail -n 5
    fi
fi
if [ $RC -eq 0 ]; then
    anotar 'Assets' OK ''
else
    anotar 'Assets' FALLA 'asset-map:compile falló: ver el error arriba'
fi

# --- El servicio: sólo si cambió algo que el daemon carga. ---
paso 'Servicio spui-telemetria'
if [ "$ANTES" != "$DESPUES" ] && grep -qE '^(src|config|migrations)/' <<<"$CAMBIOS"; then
    sudo systemctl restart spui-telemetria
    sleep 3
    MOTIVO='reiniciado'
else
    MOTIVO='sin reiniciar: no cambió su código'
fi
ESTADO=$(systemctl is-active spui-telemetria)
if [ "$ESTADO" = 'active' ]; then
    anotar 'spui-telemetria' OK "$MOTIVO, activo"
else
    anotar 'spui-telemetria' FALLA "$MOTIVO, quedó «$ESTADO»: journalctl -u spui-telemetria -n 50"
fi

# --- Lo que no viaja con la app: las líneas de SPUI del monorepo. ---
paso 'Monorepo (no viaja con la app)'
DISTINTOS=''
while IFS= read -r f; do
    ESPERADAS=$(awk -v t="### $f" '$0 == t { on = 1; next } /^### / { on = 0 } on' "$MONO")
    ACTUALES=$(grep -i spui "$RAIZ/$f" 2>/dev/null | sed "s/^[[:space:]]*//; s/[[:space:]]*\$//; s/'/\"/g" | grep -vE '^(#|//|\*)')
    if [ "$ESPERADAS" != "$ACTUALES" ]; then
        DISTINTOS="$DISTINTOS $f"
        echo "$f: las líneas de SPUI no son las de la PC"
        diff <(echo "$ESPERADAS") <(echo "$ACTUALES") | sed -n 's/^< /  PC: /p; s/^> /  VM: /p'
    fi
done < <(sed -n 's/^### //p' "$MONO")
if [ -z "$DISTINTOS" ]; then
    anotar 'Monorepo' OK 'las líneas de SPUI coinciden con la PC'
else
    anotar 'Monorepo' AVISO "distinto de la PC:$DISTINTOS (ver arriba; se corrige a mano, 11 §1)"
fi

# --- La API: sin clave tiene que contestar 401. 302 = falta en security.yaml. ---
paso 'La API responde'
for r in sync eventos; do
    CODIGO=$(curl -sk -o /dev/null -m 10 -w '%{http_code}' -X POST "https://localhost/Intranet/public/api/spui/reproductores/$r")
    if [ "$CODIGO" = '000' ]; then
        CODIGO=$(curl -s -o /dev/null -m 10 -w '%{http_code}' -X POST "http://localhost/Intranet/public/api/spui/reproductores/$r")
    fi
    echo "$r: $CODIGO"
    case $CODIGO in
        401) anotar "API $r" OK '401 sin clave' ;;
        302) anotar "API $r" AVISO "302: falta $r en la regla pública de config/packages/security.yaml del monorepo (11 §1)" ;;
        000) anotar "API $r" AVISO 'no se pudo llamar desde la VM: probala desde el navegador' ;;
        *)   anotar "API $r" AVISO "dio $CODIGO (se espera 401)" ;;
    esac
done

terminar
