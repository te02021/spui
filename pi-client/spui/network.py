"""
Monitor de conectividad de red para modo offline/fail-safe.

Usa un TCP connect rápido (no HTTP) al host del CMS para determinar si
la red está disponible. Esto es más barato que un HTTP request y detecta
pérdida de red antes de que el timeout de requests expire.

Registra las transiciones online ↔ offline para no spamear el log en
cada ciclo cuando el reproductor lleva tiempo desconectado.
"""

import logging
import subprocess
import socket
import time
from typing import Optional
from urllib.parse import urlparse

logger = logging.getLogger(__name__)


class NetworkMonitor:
    def __init__(self, api_url: str, timeout: float = 3.0):
        parsed = urlparse(api_url)
        self._host = parsed.hostname or 'localhost'
        self._port = parsed.port or (443 if parsed.scheme == 'https' else 80)
        self._timeout = timeout
        self._estado_anterior: bool | None = None  # None = primer check

    def is_online(self) -> bool:
        """
        Retorna True si el host del CMS es alcanzable.
        Loguea la transición sólo cuando el estado cambia.
        """
        try:
            conn = socket.create_connection((self._host, self._port), timeout=self._timeout)
            conn.close()
            online = True
        except OSError:
            online = False

        if self._estado_anterior is None:
            # Primer check — no es una transición, sólo registrar
            logger.info('Estado de red inicial: %s', 'ONLINE' if online else 'OFFLINE')
        elif online != self._estado_anterior:
            if online:
                logger.info('Red RESTAURADA — volviendo al modo online. Re-sincronizando.')
            else:
                logger.warning(
                    'Red PERDIDA — entrando en modo OFFLINE. '
                    'Usando caché SQLite hasta recuperar conexión.'
                )

        self._estado_anterior = online
        return online

    def medir_latencia_ms(self) -> float | None:
        """
        Tiempo de un TCP connect al host del CMS, en milisegundos — es la
        métrica 'latencia_red_ms' de la telemetría (antes siempre None).

        Mismo host/puerto y mismo mecanismo que is_online(), pero medido en
        vez de sólo comprobado: no tiene sentido abrir una segunda conexión
        con otra lógica para esto.

        None si no se pudo conectar. Forzar un número (por ejemplo 9999) para
        el caso caído ensuciaría el promedio de telemetria_hora con un outlier
        que no representa ninguna latencia real — mejor un hueco que un dato
        falso, mismo criterio que temperatura/RAM.
        """
        inicio = time.perf_counter()
        try:
            conn = socket.create_connection((self._host, self._port), timeout=self._timeout)
            conn.close()
        except OSError:
            return None

        return round((time.perf_counter() - inicio) * 1000, 1)


# ── A qué red está conectada la Pi (Historial, diciembre 2026) ────────────────

def _campos_nmcli(linea: str) -> list[str]:
    """Separa una línea de `nmcli -t`: ':' separa campos, '\\:' es un ':' dentro de uno (un SSID)."""
    campos, actual, escapado = [], '', False
    for c in linea:
        if escapado:
            actual += c
            escapado = False
        elif c == '\\':
            escapado = True
        elif c == ':':
            campos.append(actual)
            actual = ''
        else:
            actual += c
    campos.append(actual)
    return campos


def leer_red(ejecutar=None) -> Optional[tuple[Optional[str], Optional[str], Optional[int]]]:
    """
    (tipo, nombre, señal %): ('wifi', 'UNRaf_Reservado', 74), ('cable', 'Wired
    connection 1', None) o (None, None, None) sin red. None si no se puede
    saber (sin NetworkManager, por ejemplo en la PC): ahí no se anota nada.

    Con `nmcli -t`, que un usuario sin privilegios puede leer (el reproductor
    corre como `spui` en una Pi endurecida). `--rescan no`: no se escanea, se
    lee lo que NetworkManager ya sabe, así no molesta a la conexión.
    """
    ejecutar = ejecutar or _ejecutar
    salida = ejecutar(['nmcli', '-t', '-f', 'TYPE,STATE,CONNECTION', 'device'])
    if salida is None:
        return None
    cable = wifi = None
    for linea in salida.splitlines():
        campos = _campos_nmcli(linea)
        if len(campos) < 3 or campos[1] != 'connected':
            continue
        if campos[0] == 'ethernet' and cable is None:
            cable = campos[2]
        elif campos[0] == 'wifi' and wifi is None:
            wifi = campos[2]
    if cable is not None:
        return 'cable', cable, None
    if wifi is None:
        return None, None, None

    ssid, senal = wifi, None
    lista = ejecutar(['nmcli', '-t', '-f', 'IN-USE,SSID,SIGNAL', 'device', 'wifi', 'list', '--rescan', 'no']) or ''
    for linea in lista.splitlines():
        campos = _campos_nmcli(linea)
        if len(campos) >= 3 and campos[0] == '*':
            ssid = campos[1] or wifi
            try:
                senal = int(campos[2])
            except ValueError:
                senal = None
            break
    return 'wifi', ssid, senal


def _ejecutar(argumentos: list[str]) -> Optional[str]:
    try:
        r = subprocess.run(argumentos, capture_output=True, text=True, timeout=5, check=False)
    except (OSError, subprocess.SubprocessError):
        return None
    return r.stdout if r.returncode == 0 else None


class VigiaRed:
    """
    Anota en el Historial cuando la Pi se conecta, pierde la red o cambia de
    red. La revisa el hilo del heartbeat en cada vuelta (cada 60 s); un cambio
    de señal en la misma red no es un evento.
    """

    def __init__(self, leer=leer_red, monotonic=time.monotonic):
        self._leer = leer
        self._mono = monotonic
        self._actual: Optional[tuple] = None      # (tipo, nombre) de la última revisión
        self._sin_red_desde: Optional[float] = None
        self._primera = True

    def revisar(self) -> None:
        from spui import eventos   # aquí: network.py se importa también sin el historial

        leido = self._leer()
        if leido is None:
            return
        tipo, nombre, senal = leido
        actual = (tipo, nombre)
        if not self._primera and actual == self._actual:
            return

        datos = {'tipo': tipo, 'red': nombre, 'senal': senal}
        if tipo is None:
            if self._primera:
                eventos.registrar('red', 'atencion', 'Arrancó sin red.', datos)
            else:
                eventos.registrar('red', 'atencion', f'Perdió la red ({self._actual[1]}).', datos)
            self._sin_red_desde = self._mono()
        else:
            donde = f'a {nombre} ({senal} %)' if tipo == 'wifi' and senal is not None else (
                f'a {nombre}' if tipo == 'wifi' else f'por cable ({nombre})')
            if self._primera or self._actual is None:
                eventos.registrar('red', 'info', f'Conectado {donde}.', datos)
            elif self._actual[0] is None:
                sin = self._mono() - (self._sin_red_desde or self._mono())
                datos['sin_red_seg'] = int(sin)
                eventos.registrar('red', 'info', f'Volvió la red: conectado {donde}, después de {eventos.duracion(sin)} sin red.', datos)
            else:
                eventos.registrar('red', 'info', f'Cambió de red: de {self._actual[1]} {donde}.', datos)
            self._sin_red_desde = None
        self._actual = actual
        self._primera = False
