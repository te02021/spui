<#
  Lleva la rama de trabajo de SPUI a la VM de ensayo (diciembre 2026): arma el
  git bundle, lo copia y actualiza la VM en una sola sesión SSH
  (desplegar-vm.sh). Si cambió el cliente de la Pi, ofrece llevarlo también,
  con pi-client/deploy.ps1. Reemplaza los pasos a mano de
  docs/11_mantenimiento.md §1.1, que quedan de respaldo.

  Uso: doble clic en «Llevar a la VM.cmd», o desde PowerShell:
      .\tools\despliegue\llevar-a-vm.ps1 [-Rama <rama>] [-Configurar] [-Simular]

  -Rama        la rama a llevar, sin preguntarla (por defecto, la que está abierta).
  -Configurar  vuelve a preguntar la VM, la Pi y sus usuarios.
  -Simular     hace los pasos de la PC y muestra los comandos de scp y ssh sin
               correrlos (no toca la VM ni la Pi).

  Contraseñas: la de la VM dos veces (scp y ssh) y la de sudo una, salvo que la
  VM tenga una llave SSH. La VM, la Pi y sus usuarios se guardan en
  %LOCALAPPDATA%\spui\llevar-a-vm.json, fuera del repo.
#>
param(
    [string]$Rama,
    [switch]$Configurar,
    [switch]$Simular
)

# Los comandos nativos (git, scp, ssh) escriben en stderr cosas que no son
# errores: se mira $LASTEXITCODE, no las excepciones.
$ErrorActionPreference = 'Continue'
[Console]::OutputEncoding = [Text.Encoding]::UTF8

$app  = (Resolve-Path (Join-Path $PSScriptRoot '..\..')).Path
$mono = (Resolve-Path (Join-Path $app '..\..')).Path
$cfgArchivo = Join-Path $env:LOCALAPPDATA 'spui\llevar-a-vm.json'
$sinBom = New-Object Text.UTF8Encoding $false

function Write-Titulo([string]$t) { Write-Host ''; Write-Host "== $t" -ForegroundColor Cyan }
function Stop-Llevar([string]$t) { Write-Host ''; Write-Host $t -ForegroundColor Red; exit 1 }
function Read-Dato([string]$texto, [string]$defecto) {
    $r = Read-Host "$texto [$defecto]"
    if ([string]::IsNullOrWhiteSpace($r)) { return $defecto }
    return $r.Trim()
}
function Read-SiNo([string]$texto) { return (Read-Host "$texto (s/n)") -match '^[sS]' }
function Invoke-AppGit { $s = & git -C $app @args; if ($LASTEXITCODE -ne 0) { Stop-Llevar "Falló: git $($args -join ' ')" }; return $s }
function Save-Config { New-Item -ItemType Directory -Force (Split-Path $cfgArchivo) | Out-Null; ($cfg | ConvertTo-Json) | Set-Content -Encoding UTF8 $cfgArchivo }

# --- Datos que no cambian de una vez a otra: se preguntan sólo la primera. ---
$cfg = [ordered]@{
    vm_host = 'spui-vm'; vm_usuario = 'mateo'; vm_raiz = '/var/www/html/Intranet'
    pi_host = 'spui-pi-01'; pi_usuario = 'mateo'; pi_ultimo = ''
}
if (Test-Path $cfgArchivo) {
    foreach ($p in (Get-Content $cfgArchivo -Raw | ConvertFrom-Json).PSObject.Properties) { $cfg[$p.Name] = [string]$p.Value }
}
if ($Configurar -or -not (Test-Path $cfgArchivo)) {
    Write-Titulo 'Datos de la VM y de la Pi (se guardan para la próxima vez; Enter deja lo de [ ])'
    $cfg.vm_host    = Read-Dato 'Nombre o dirección de la VM' $cfg.vm_host
    $cfg.vm_usuario = Read-Dato 'Usuario de la VM' $cfg.vm_usuario
    $cfg.vm_raiz    = Read-Dato 'Carpeta del monorepo en la VM' $cfg.vm_raiz
    $cfg.pi_host    = Read-Dato 'Nombre o dirección de la Pi' $cfg.pi_host
    $cfg.pi_usuario = Read-Dato 'Usuario de la Pi' $cfg.pi_usuario
    Save-Config
}
$destino = "$($cfg.vm_usuario)@$($cfg.vm_host)"

# --- En la PC: qué se lleva. ---
Write-Titulo 'En la PC'
$abierta = Invoke-AppGit rev-parse --abbrev-ref HEAD
if (-not $Rama) { $Rama = Read-Dato 'Rama a llevar' $abierta }
& git -C $app rev-parse --verify --quiet "refs/heads/$Rama" | Out-Null
if ($LASTEXITCODE -ne 0) { Stop-Llevar "No existe la rama $Rama en la PC." }

$sucio = & git -C $app status --porcelain
if ($Rama -eq $abierta -and $sucio) {
    Write-Host 'Hay cambios sin commitear: no viajan, sólo viaja lo commiteado.' -ForegroundColor Yellow
    $sucio | ForEach-Object { Write-Host "  $_" }
    if ($Simular) { Write-Host '(simulación: sigo igual)' }
    elseif (-not (Read-SiNo '¿Seguir igual, sin esos cambios?')) { Stop-Llevar 'Cancelado: no se tocó nada.' }
}
$sha = Invoke-AppGit rev-parse $Rama
Write-Host "Se lleva: $(Invoke-AppGit log -1 --format='%h %s' $Rama)  (rama $Rama)"
Write-Host "A: $destino, en $($cfg.vm_raiz)/apps/spui"

# --- Los tres archivos que viajan: el bundle, el script y las líneas de SPUI del monorepo. ---
$tmp = Join-Path $env:TEMP 'spui-llevar'
New-Item -ItemType Directory -Force $tmp | Out-Null
$bundle = Join-Path $tmp 'spui-app.bundle'
$script = Join-Path $tmp 'spui-desplegar.sh'
$lineas = Join-Path $tmp 'spui-monorepo.txt'
Remove-Item $bundle, $script, $lineas -ErrorAction SilentlyContinue

& git -C $app bundle create --quiet $bundle $Rama
if ($LASTEXITCODE -ne 0) { Stop-Llevar 'No se pudo armar el bundle.' }

# El script viaja con saltos de línea de Linux, aunque git lo haya dejado con los de Windows.
$sh = [IO.File]::ReadAllText((Join-Path $PSScriptRoot 'desplegar-vm.sh')) -replace "`r`n", "`n"
[IO.File]::WriteAllText($script, $sh, $sinBom)

# Lo de SPUI que vive en el monorepo y no viaja con la app (el caso real: la
# ruta de eventos en security.yaml, 16/12/2026). La VM compara con lo suyo.
# doctrine.yaml no: la VM arma la conexión con sus propias variables
# (DATABASE_BASE_URL), y si faltara la de SPUI el panel no andaría, que se ve.
# Las comillas simples y dobles cuentan igual (la VM escribe unas, la PC otras).
$archivos = 'config/packages/security.yaml', 'config/packages/asset_mapper.yaml', 'importmap.php'
$texto = foreach ($f in $archivos) {
    "### $f"
    $ruta = Join-Path $mono $f
    if (Test-Path $ruta) {
        Get-Content $ruta -Encoding UTF8 | ForEach-Object { $_.Trim() -replace "'", '"' } | Where-Object { $_ -match 'spui' -and $_ -notmatch '^(#|//|\*)' }
    }
}
[IO.File]::WriteAllText($lineas, (($texto -join "`n") + "`n"), $sinBom)
Write-Host "Bundle listo ($([math]::Round((Get-Item $bundle).Length / 1MB, 1)) MB)."

$remoto = "bash /tmp/spui-desplegar.sh '$Rama' /tmp/spui-app.bundle '$($cfg.vm_raiz)' $sha /tmp/spui-monorepo.txt"
if ($Simular) {
    Write-Titulo 'Simulación: esto es lo que correría'
    Write-Host "scp `"$bundle`" `"$script`" `"$lineas`" ${destino}:/tmp/"
    Write-Host "ssh -t $destino `"$remoto`""
    Write-Host "(los archivos quedaron en $tmp)"
} else {
    Write-Titulo "Copiando a la VM (te pide la contraseña de $destino)"
    & scp -q $bundle $script $lineas "${destino}:/tmp/"
    if ($LASTEXITCODE -ne 0) { Stop-Llevar 'No se pudo copiar a la VM: ¿está prendida y se llega por SSH?' }

    Write-Titulo "En la VM (otra vez la contraseña de $destino, y después la de sudo)"
    & ssh -t $destino $remoto
    $resultadoVm = $LASTEXITCODE
    Remove-Item $bundle, $script, $lineas -ErrorAction SilentlyContinue
    if ($resultadoVm -ne 0) { Stop-Llevar 'La VM no quedó bien: mirá el Resumen de arriba. La Pi no se tocó.' }
}

# --- La Pi: sólo si cambió su cliente desde la última vez que se llevó. ---
Write-Titulo 'La Pi'
$cambio = $true
$conocida = $false
if ($cfg.pi_ultimo) {
    & git -C $app cat-file -e "$($cfg.pi_ultimo)^{commit}" 2>$null
    if ($LASTEXITCODE -eq 0) {
        $conocida = $true
        & git -C $app diff --quiet $cfg.pi_ultimo $sha -- pi-client
        $cambio = $LASTEXITCODE -ne 0
    }
}
$corta = Invoke-AppGit rev-parse --short $sha
if (-not $cambio) {
    Write-Host "El cliente de la Pi no cambió desde la última vez que se llevó ($($cfg.pi_ultimo.Substring(0, 7))): no hace falta."
    exit 0
}
$piSucio = & git -C $app status --porcelain -- pi-client
if ($Rama -ne $abierta -or $piSucio) {
    # deploy.ps1 copia la carpeta pi-client tal como está en la PC, no la de un commit.
    Write-Host "deploy.ps1 copia la carpeta pi-client abierta en la PC, y no es la de $Rama$(if ($piSucio) { ' (tiene cambios sin commitear)' })." -ForegroundColor Yellow
    Write-Host 'Si hace falta, llevala aparte: 11 §3.'
    exit 0
}
if ($conocida) { Write-Host "El cliente de la Pi cambió desde la última vez que se llevó ($($cfg.pi_ultimo.Substring(0, 7)))." }
else { Write-Host 'No sé qué versión del cliente tiene la Pi (todavía no se llevó con este script).' }

if ($Simular) {
    Write-Host "(simulación: preguntaría si llevarlo a $($cfg.pi_usuario)@$($cfg.pi_host) con pi-client\deploy.ps1)"
    exit 0
}
if (Read-SiNo "¿Llevar el cliente a la Pi $($cfg.pi_host)?") {
    try {
        & (Join-Path $app 'pi-client\deploy.ps1') -PiHost $cfg.pi_host -PiUser $cfg.pi_usuario
        $cfg.pi_ultimo = $sha
        Save-Config
        Write-Host "La Pi quedó con el cliente de $corta." -ForegroundColor Green
    } catch {
        Stop-Llevar "La Pi no quedó bien: $($_.Exception.Message)"
    }
} elseif (-not $conocida -and (Read-SiNo "¿La Pi ya tiene el cliente de $corta? (así no te lo vuelvo a preguntar)")) {
    $cfg.pi_ultimo = $sha
    Save-Config
}
