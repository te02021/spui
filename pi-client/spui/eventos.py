"""
Historial de la Pi (diciembre 2026): lo que le pasa, para verlo en el CMS
(Reproductores → Más → Historial) y no sólo en el journal de cada equipo.

Se anotan sólo transiciones, no estados repetidos: arrancó, perdió la red,
dejó de sincronizar y volvió, apagó la pantalla, recibió una alerta, apareció
o se resolvió un problema. Cada evento:

  - se guarda en la misma base SQLite que la caché (tabla `evento`), así
    sobrevive a un reinicio y a un corte de red;
  - lo manda el hilo del heartbeat, en lotes, a POST /reproductores/eventos,
    y se borra cuando el CMS confirma que lo recibió;
  - sin red se acumula: el CMS se entera también de lo que pasó durante el
    corte, que es lo más valioso. Tope de 5000; si se llena, se descartan los
    más viejos y se avisa cuántos.

La hora. Cada evento guarda la hora corregida con la del CMS (spui/reloj.py) y
si en ese momento era confiable. Si no lo era (la Pi arrancó sin red y vuelve
a la hora con la que se apagó), guarda también cuánto llevaba encendida
(monotonic) y el id del arranque: al mandarlo, si sigue siendo el mismo
arranque y la hora ya está confirmada, se recalcula la exacta. Si no se puede
(se reinició antes de recuperar la red), viaja marcado `hora_aproximada`.
Decisión de Mateo, 16/12/2026.

Ningún error de acá puede afectar a la reproducción: registrar() nunca lanza.
"""

import json
import logging
import os
import sqlite3
import threading
import time
import uuid
from datetime import datetime, timezone
from typing import Callable, Optional

logger = logging.getLogger(__name__)

TOPE = 5000
LOTE = 200

_SCHEMA = """
CREATE TABLE IF NOT EXISTS evento (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    uid             TEXT NOT NULL,
    tipo            TEXT NOT NULL,
    nivel           TEXT NOT NULL,
    mensaje         TEXT NOT NULL,
    datos           TEXT,
    ts              REAL NOT NULL,
    hora_confiable  INTEGER NOT NULL,
    arranque        TEXT NOT NULL,
    mono            REAL NOT NULL
);
CREATE TABLE IF NOT EXISTS evento_meta (
    clave TEXT PRIMARY KEY,
    valor INTEGER NOT NULL
);
"""

_RUTA_BOOT_ID = '/proc/sys/kernel/random/boot_id'


def leer_boot_id() -> str:
    """Id de este arranque del sistema (cambia en cada reinicio de la Pi); '' si no hay."""
    try:
        with open(_RUTA_BOOT_ID, encoding='ascii') as f:
            return f.read().strip()
    except OSError:
        return ''


class RegistroEventos:
    def __init__(self, db_path: str, reloj=None, tope: int = TOPE,
                 monotonic: Callable[[], float] = time.monotonic,
                 boot_id: Optional[str] = None):
        self._reloj = reloj
        self._tope = tope
        self._mono = monotonic
        self._arranque = leer_boot_id() if boot_id is None else boot_id
        self._lock = threading.Lock()
        # Último mensaje por clave, para registrar(…, clave=…): sólo si cambió.
        self._ultimo: dict[str, str] = {}
        try:
            self._conn: Optional[sqlite3.Connection] = sqlite3.connect(db_path, check_same_thread=False, timeout=5)
            self._conn.executescript(_SCHEMA)
            self._conn.commit()
        except sqlite3.Error as exc:
            # Sin base no hay historial, pero el reproductor sigue: no es motivo para caerse.
            logger.error('Historial de eventos deshabilitado: no se pudo abrir %s (%s).', db_path, exc)
            self._conn = None

    # ── Anotar ────────────────────────────────────────────────────────────

    def registrar(self, tipo: str, nivel: str, mensaje: str,
                  datos: Optional[dict] = None, clave: Optional[str] = None,
                  _recortar: bool = True) -> bool:
        """
        Anota un evento. Con `clave`, sólo si el mensaje es distinto del último
        anotado con esa clave (para lo que se revisa seguido, como la pantalla
        detectada). Devuelve si se anotó. Nunca lanza.
        """
        if self._conn is None:
            return False
        try:
            with self._lock:
                if clave is not None:
                    if self._ultimo.get(clave) == mensaje:
                        return False
                    self._ultimo[clave] = mensaje
                confiable = True if self._reloj is None else bool(self._reloj.confiable())
                ts = self._reloj.marca() if self._reloj is not None else time.time()
                self._conn.execute(
                    'INSERT INTO evento (uid, tipo, nivel, mensaje, datos, ts, hora_confiable, arranque, mono) '
                    'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    (str(uuid.uuid4()), tipo, nivel, mensaje[:300],
                     json.dumps(datos, ensure_ascii=False) if datos else None,
                     ts, 1 if confiable else 0, self._arranque, self._mono()),
                )
                if _recortar:
                    self._recortar()
                self._conn.commit()
            logger.debug('Evento %s/%s: %s', tipo, nivel, mensaje)
            return True
        except Exception as exc:   # noqa: BLE001 — el historial nunca corta nada
            logger.warning('No se pudo anotar el evento «%s»: %s', mensaje, exc)
            return False

    def _recortar(self) -> None:
        """Con más del tope, se van los más viejos y se cuenta cuántos (bajo el lock)."""
        total = self._conn.execute('SELECT COUNT(*) FROM evento').fetchone()[0]
        sobran = total - self._tope
        if sobran <= 0:
            return
        self._conn.execute(
            'DELETE FROM evento WHERE id IN (SELECT id FROM evento ORDER BY id LIMIT ?)', (sobran,))
        self._conn.execute(
            'INSERT INTO evento_meta (clave, valor) VALUES (\'descartados\', ?) '
            'ON CONFLICT(clave) DO UPDATE SET valor = valor + excluded.valor', (sobran,))

    # ── Mandar ────────────────────────────────────────────────────────────

    def pendientes(self, limite: int = LOTE) -> list[dict]:
        """
        Los más viejos sin mandar, listos para el CMS (POST /eventos), con la
        hora ya corregida si se puede. Si se descartaron eventos por el tope,
        primero se anota cuántos (una vez).
        """
        if self._conn is None:
            return []
        try:
            descartados = self._tomar_descartados()
            if descartados:
                self.registrar('diagnostico', 'atencion',
                               f'Se descartaron {descartados} eventos viejos: la Pi juntó más de '
                               f'{self._tope} sin poder mandarlos.', {'descartados': descartados},
                               # Sin recortar: si no, el propio aviso descartaría
                               # otro evento y habría que volver a avisar.
                               _recortar=False)
            with self._lock:
                filas = self._conn.execute(
                    'SELECT uid, tipo, nivel, mensaje, datos, ts, hora_confiable, arranque, mono '
                    'FROM evento ORDER BY id LIMIT ?', (limite,)).fetchall()
        except sqlite3.Error as exc:
            logger.warning('No se pudieron leer los eventos pendientes: %s', exc)
            return []

        ahora_confiable = self._reloj is None or self._reloj.confiable()
        ahora_ts = self._reloj.marca() if self._reloj is not None else time.time()
        ahora_mono = self._mono()
        salida = []
        for uid, tipo, nivel, mensaje, datos, ts, confiable, arranque, mono in filas:
            aproximada = False
            if not confiable:
                if ahora_confiable and arranque == self._arranque and mono <= ahora_mono:
                    # Mismo arranque: el tiempo transcurrido es exacto.
                    ts = ahora_ts - (ahora_mono - mono)
                else:
                    aproximada = True
            try:
                datos_dict = json.loads(datos) if datos else None
            except ValueError:
                datos_dict = None
            salida.append({
                'uid': uid,
                'tipo': tipo,
                'nivel': nivel,
                'mensaje': mensaje,
                'datos': datos_dict,
                'ocurrido_en': datetime.fromtimestamp(ts, timezone.utc).isoformat(timespec='seconds'),
                'hora_aproximada': aproximada,
            })
        return salida

    def _tomar_descartados(self) -> int:
        with self._lock:
            fila = self._conn.execute("SELECT valor FROM evento_meta WHERE clave = 'descartados'").fetchone()
            if not fila or not fila[0]:
                return 0
            self._conn.execute("DELETE FROM evento_meta WHERE clave = 'descartados'")
            self._conn.commit()
            return int(fila[0])

    def confirmar(self, uids: list[str]) -> None:
        """El CMS los recibió: se borran."""
        if self._conn is None or not uids:
            return
        try:
            with self._lock:
                self._conn.executemany('DELETE FROM evento WHERE uid = ?', [(u,) for u in uids])
                self._conn.commit()
        except sqlite3.Error as exc:
            # Quedan y se vuelven a mandar: el CMS descarta los repetidos por uid.
            logger.warning('No se pudieron borrar los eventos ya enviados: %s', exc)

    def cantidad(self) -> int:
        if self._conn is None:
            return 0
        with self._lock:
            return self._conn.execute('SELECT COUNT(*) FROM evento').fetchone()[0]

    def close(self) -> None:
        if self._conn is not None:
            self._conn.close()
            self._conn = None


# ── Registro de todo el proceso ───────────────────────────────────────────
# Lo configura main.py; hasta entonces (y en las pruebas que no lo usan),
# registrar() no hace nada. Así cada módulo anota sin recibir el registro
# por constructor.

_REGISTRO: Optional[RegistroEventos] = None


def configurar(registro: Optional[RegistroEventos]) -> None:
    global _REGISTRO
    _REGISTRO = registro


def registrar(tipo: str, nivel: str, mensaje: str, datos: Optional[dict] = None,
              clave: Optional[str] = None) -> bool:
    if _REGISTRO is None:
        return False
    return _REGISTRO.registrar(tipo, nivel, mensaje, datos, clave)


# ── Por qué arrancó ───────────────────────────────────────────────────────

_CAUSAS = {
    'primero':           ('info', 'Arrancó por primera vez'),
    'detenido':          ('info', 'Arrancó. El programa se había detenido normalmente (una actualización o un reinicio del servicio)'),
    'reinicio_ordenado': ('info', 'Arrancó después de un reinicio del equipo'),
    'fallo':             ('atencion', 'Arrancó de nuevo: el programa anterior se cerró por un fallo'),
    'corte':             ('atencion', 'Arrancó: la Pi se había apagado sin cerrar, por un corte de corriente o un reinicio forzado'),
}


def causa_del_arranque(directorio: str, boot_id: Optional[str] = None) -> str:
    """
    Cómo terminó la ejecución anterior, comparando dos archivos de `directorio`:

      - cierre.json: lo escribe marcar_cierre() al terminar bien (SIGTERM de
        systemd, que es también lo que pasa en un reboot ordenado);
      - arranque.json: el id del arranque del sistema en que corrió.

    'primero' (nunca corrió acá), 'detenido' (cerró bien, mismo arranque),
    'reinicio_ordenado' (cerró bien y la Pi se reinició), 'fallo' (no cerró,
    mismo arranque: systemd lo volvió a levantar) o 'corte' (no cerró y la Pi
    arrancó de nuevo: corte de corriente o reinicio forzado).
    """
    boot_id = leer_boot_id() if boot_id is None else boot_id
    ruta_cierre = os.path.join(directorio, 'cierre.json')
    ruta_arranque = os.path.join(directorio, 'arranque.json')

    anterior = None
    try:
        with open(ruta_arranque, encoding='utf-8') as f:
            anterior = json.load(f).get('boot_id')
    except (OSError, ValueError, AttributeError):
        pass
    cerro_bien = os.path.exists(ruta_cierre)

    try:
        if cerro_bien:
            os.remove(ruta_cierre)
        os.makedirs(directorio, exist_ok=True)
        with open(ruta_arranque, 'w', encoding='utf-8') as f:
            json.dump({'boot_id': boot_id}, f)
    except OSError as exc:
        logger.warning('No se pudo anotar el arranque en %s: %s', directorio, exc)

    if anterior is None:
        return 'primero'
    mismo = anterior == boot_id
    if cerro_bien:
        return 'detenido' if mismo else 'reinicio_ordenado'
    return 'fallo' if mismo else 'corte'


def marcar_cierre(directorio: str) -> None:
    """Al terminar bien: el próximo arranque sabe que no fue un fallo ni un corte."""
    try:
        with open(os.path.join(directorio, 'cierre.json'), 'w', encoding='utf-8') as f:
            json.dump({'ts': time.time()}, f)
    except OSError as exc:
        logger.warning('No se pudo anotar el cierre: %s', exc)


def registrar_arranque(causa: str, version: str, comando: Optional[dict] = None) -> None:
    """
    El primer evento de cada ejecución. Con `comando` (spui/comandos.py,
    comando_pendiente()) es la vuelta de un reinicio pedido desde el CMS: lleva
    su comando_id y el CMS lo usa para dar el resultado.
    """
    datos = {'causa': causa, 'version': version}
    if comando:
        que = 'del equipo' if comando.get('tipo') == 'equipo' else 'del programa'
        datos['comando_id'] = comando.get('comando_id')
        registrar('arranque', 'info', f'Arrancó después del reinicio {que} pedido desde el CMS (versión {version or "desconocida"}).', datos)
        return
    nivel, texto = _CAUSAS.get(causa, _CAUSAS['detenido'])
    registrar('arranque', nivel, f'{texto} (versión {version or "desconocida"}).', datos)


# ── Conexión con el servidor ──────────────────────────────────────────────

def duracion(segundos: float) -> str:
    """"45 s", "12 min", "3 h 5 min", "2 d 4 h" (como el CMS)."""
    s = int(max(0, segundos))
    if s < 60:
        return f'{s} s'
    if s < 3600:
        return f'{s // 60} min'
    if s < 86400:
        m = s % 3600 // 60
        return f'{s // 3600} h' + (f' {m} min' if m else '')
    h = s % 86400 // 3600
    return f'{s // 86400} d' + (f' {h} h' if h else '')


class VigiaServidor:
    """
    Si la Pi puede sincronizar con el CMS. Anota sólo los cambios: cuándo dejó
    de poder (y si muestra lo guardado o la pantalla de espera) y cuándo volvió,
    con cuánto duró el corte. Un 429 (límite de pedidos) no cuenta: el servidor
    está, sólo pidió esperar.

    Lo avisan dos hilos (21/12/2026): el ciclo de sync y el heartbeat. Antes
    sólo el sync, que corre cada 5 minutos: el corte se anotaba recién en el
    próximo sync y su duración salía más corta que la real (el 20/12, «1 min»
    para un corte de unos 3). El heartbeat, cada minuto, lo nota antes.
    Un heartbeat que vuelve a andar sólo cierra un corte que vio un heartbeat:
    si el sync falla y el heartbeat no (el servidor a medias), no se anota
    "dejó" y "volvió" en cada vuelta. Un sync que anda cierra cualquiera.
    """

    def __init__(self, monotonic: Callable[[], float] = time.monotonic):
        self._mono = monotonic
        self._ok: Optional[bool] = None
        self._caido_desde = 0.0
        self._origen = 'sync'
        self._lock = threading.Lock()

    def ok(self, origen: str = 'sync') -> bool:
        """True si cerró un corte (anotó «Volvió»): quien llama lo manda enseguida."""
        with self._lock:
            if self._ok is False:
                if origen == 'heartbeat' and self._origen != 'heartbeat':
                    return False
                sin = self._mono() - self._caido_desde
                registrar('servidor', 'info',
                          f'Volvió a sincronizar con el servidor, después de {duracion(sin)}.',
                          {'sin_sync_seg': int(sin)})
                self._ok = True
                return True
            self._ok = True
            return False

    def falla(self, motivo: str, hay_cache: bool, origen: str = 'sync') -> None:
        with self._lock:
            if self._ok is False:
                # Si el sync confirma un corte que vio el heartbeat, pasa a ser
                # del sync: sólo un sync que anda lo cierra.
                if origen == 'sync':
                    self._origen = 'sync'
                return
            que = ('muestra lo que tenía guardado' if hay_cache
                   else 'no tiene nada guardado: muestra la pantalla de espera')
            cuando = 'Arrancó sin poder sincronizar' if self._ok is None else 'Dejó de sincronizar'
            registrar('servidor', 'atencion', f'{cuando} con el servidor ({motivo}): {que}.',
                      {'motivo': motivo, 'usa_cache': hay_cache})
            self._ok = False
            self._caido_desde = self._mono()
            self._origen = origen
