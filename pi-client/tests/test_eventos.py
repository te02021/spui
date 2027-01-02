"""
Historial de la Pi (spui/eventos.py, diciembre 2026): se anotan las
transiciones, se acumulan sin red, se mandan en lotes antes del heartbeat y
se borran cuando el CMS confirma.

Correr desde la carpeta del cliente:
    python -m unittest discover -s tests -v
"""

import os
import shutil
import sys
import tempfile
import time
import unittest
from datetime import datetime, timezone
from unittest import mock

sys.path.insert(0, os.path.join(os.path.dirname(__file__), '..'))

from spui import eventos  # noqa: E402
from spui.eventos import RegistroEventos, VigiaServidor, causa_del_arranque, marcar_cierre  # noqa: E402
from spui.heartbeat import HeartbeatSender  # noqa: E402
from spui.network import VigiaRed, leer_red  # noqa: E402


class RelojFalso:
    def __init__(self, ts=1_800_000_000.0, confiable=True):
        self.ts = ts
        self._confiable = confiable

    def marca(self):
        return self.ts

    def confiable(self):
        return self._confiable


class Mono:
    """Un monotonic que se mueve a mano."""

    def __init__(self, t=1000.0):
        self.t = t

    def __call__(self):
        return self.t


class ConDirectorio(unittest.TestCase):
    def setUp(self):
        self.dir = tempfile.mkdtemp()
        self.db = os.path.join(self.dir, 'spui.db')
        self.abiertos = []
        self.addCleanup(self._limpiar)

    def _limpiar(self):
        eventos.configurar(None)
        for r in self.abiertos:
            r.close()
        shutil.rmtree(self.dir, ignore_errors=True)

    def registro(self, **kw):
        r = RegistroEventos(self.db, **kw)
        self.abiertos.append(r)
        return r


class RegistroTest(ConDirectorio):
    def test_anota_manda_y_borra_lo_confirmado(self):
        r = self.registro(reloj=RelojFalso(), boot_id='a')
        r.registrar('red', 'info', 'Conectado a UNRaf (74 %).', {'senal': 74})
        r.registrar('servidor', 'atencion', 'Dejó de sincronizar.')
        lote = r.pendientes()
        self.assertEqual([e['mensaje'] for e in lote], ['Conectado a UNRaf (74 %).', 'Dejó de sincronizar.'])
        self.assertEqual(lote[0]['datos'], {'senal': 74})
        self.assertEqual(lote[0]['ocurrido_en'], datetime.fromtimestamp(1_800_000_000, timezone.utc).isoformat())
        self.assertFalse(lote[0]['hora_aproximada'])
        self.assertNotEqual(lote[0]['uid'], lote[1]['uid'])
        r.confirmar([lote[0]['uid']])
        self.assertEqual([e['mensaje'] for e in r.pendientes()], ['Dejó de sincronizar.'])

    def test_sin_red_se_acumulan_y_sobreviven_a_un_reinicio(self):
        r = self.registro(reloj=RelojFalso(), boot_id='a')
        for i in range(3):
            r.registrar('red', 'atencion', f'Perdió la red {i}.')
        r.close()
        otro = self.registro(reloj=RelojFalso(), boot_id='b')
        self.assertEqual(otro.cantidad(), 3)

    def test_con_clave_solo_si_cambia(self):
        r = self.registro(reloj=RelojFalso(), boot_id='a')
        self.assertTrue(r.registrar('pantalla', 'info', 'HDMI-1, CEC responde.', clave='pantalla'))
        self.assertFalse(r.registrar('pantalla', 'info', 'HDMI-1, CEC responde.', clave='pantalla'))
        self.assertTrue(r.registrar('pantalla', 'info', 'HDMI-1, CEC no responde.', clave='pantalla'))
        self.assertEqual(r.cantidad(), 2)

    def test_con_el_tope_lleno_se_van_los_viejos_y_se_avisa_cuantos(self):
        r = self.registro(reloj=RelojFalso(), boot_id='a', tope=5)
        for i in range(8):
            r.registrar('red', 'info', f'Evento {i}.')
        self.assertEqual(r.cantidad(), 5)
        lote = r.pendientes()
        mensajes = [e['mensaje'] for e in lote]
        self.assertEqual(mensajes[:5], ['Evento 3.', 'Evento 4.', 'Evento 5.', 'Evento 6.', 'Evento 7.'])
        self.assertIn('Se descartaron 3 eventos viejos', mensajes[-1])
        self.assertEqual(lote[-1]['datos'], {'descartados': 3})
        # El aviso sale una sola vez.
        r.confirmar([e['uid'] for e in lote])
        self.assertEqual(r.pendientes(), [])

    def test_nunca_lanza_aunque_la_base_no_abra(self):
        r = RegistroEventos(os.path.join(self.dir, 'no', 'existe', 'x.db'), reloj=RelojFalso())
        self.assertFalse(r.registrar('red', 'info', 'x'))
        self.assertEqual(r.pendientes(), [])

    def test_sin_registro_configurado_no_hace_nada(self):
        eventos.configurar(None)
        self.assertFalse(eventos.registrar('red', 'info', 'x'))


class HoraTest(ConDirectorio):
    """La hora de lo anotado antes de confirmar el reloj (decisión de Mateo, 16/12/2026)."""

    def test_mismo_arranque_se_corrige_con_el_tiempo_transcurrido(self):
        reloj, mono = RelojFalso(ts=1_000.0, confiable=False), Mono(50.0)   # la Pi cree que es 1970
        r = self.registro(reloj=reloj, monotonic=mono, boot_id='a')
        r.registrar('arranque', 'info', 'Arrancó.')
        # 90 s después llega la hora del CMS.
        mono.t, reloj.ts, reloj._confiable = 140.0, 1_800_000_000.0, True
        e = r.pendientes()[0]
        self.assertFalse(e['hora_aproximada'])
        self.assertEqual(e['ocurrido_en'], datetime.fromtimestamp(1_800_000_000 - 90, timezone.utc).isoformat())

    def test_otro_arranque_va_como_aproximada(self):
        reloj = RelojFalso(ts=1_000.0, confiable=False)
        r = self.registro(reloj=reloj, monotonic=Mono(50.0), boot_id='a')
        r.registrar('arranque', 'info', 'Arrancó.')
        r.close()
        despues = self.registro(reloj=RelojFalso(), monotonic=Mono(10.0), boot_id='b')
        e = despues.pendientes()[0]
        self.assertTrue(e['hora_aproximada'])
        self.assertEqual(e['ocurrido_en'], datetime.fromtimestamp(1_000, timezone.utc).isoformat())

    def test_si_todavia_no_hay_hora_confirmada_va_como_aproximada(self):
        r = self.registro(reloj=RelojFalso(ts=1_000.0, confiable=False), boot_id='a')
        r.registrar('red', 'atencion', 'Arrancó sin red.')
        self.assertTrue(r.pendientes()[0]['hora_aproximada'])


class ArranqueTest(unittest.TestCase):
    def setUp(self):
        self.dir = tempfile.mkdtemp()
        self.addCleanup(shutil.rmtree, self.dir, True)

    def test_las_cinco_causas(self):
        self.assertEqual(causa_del_arranque(self.dir, 'b1'), 'primero')
        marcar_cierre(self.dir)
        self.assertEqual(causa_del_arranque(self.dir, 'b1'), 'detenido')          # systemctl restart, deploy
        self.assertEqual(causa_del_arranque(self.dir, 'b1'), 'fallo')             # sin cierre, mismo arranque
        marcar_cierre(self.dir)
        self.assertEqual(causa_del_arranque(self.dir, 'b2'), 'reinicio_ordenado') # reboot
        self.assertEqual(causa_del_arranque(self.dir, 'b3'), 'corte')             # sin cierre, otro arranque

    def test_el_evento_de_arranque(self):
        anotados = []
        with mock.patch.object(eventos, 'registrar', lambda *a, **k: anotados.append(a)):
            eventos.registrar_arranque('corte', 'abc1234')
        tipo, nivel, mensaje, datos = anotados[0]
        self.assertEqual((tipo, nivel), ('arranque', 'atencion'))
        self.assertIn('corte de corriente', mensaje)
        self.assertIn('abc1234', mensaje)
        self.assertEqual(datos, {'causa': 'corte', 'version': 'abc1234'})


class Anotador:
    """Reemplaza a eventos.registrar en una prueba y junta lo anotado."""

    def __enter__(self):
        self.anotados = []
        self._p = mock.patch.object(eventos, 'registrar', lambda tipo, nivel, mensaje, datos=None, clave=None: self.anotados.append((tipo, nivel, mensaje, datos)))
        self._p.start()
        return self

    def __exit__(self, *exc):
        self._p.stop()

    @property
    def mensajes(self):
        return [a[2] for a in self.anotados]


class VigiaServidorTest(unittest.TestCase):
    def test_solo_los_cambios_y_cuanto_duro_el_corte(self):
        mono = Mono(0.0)
        v = VigiaServidor(monotonic=mono)
        with Anotador() as a:
            v.ok()                                       # primer sync bien: nada que decir
            v.falla('sin red', hay_cache=True)
            v.falla('sin red', hay_cache=True)           # repetido: nada
            mono.t = 725.0
            v.ok()
            v.ok()
        self.assertEqual(len(a.anotados), 2)
        self.assertEqual(a.mensajes[0], 'Dejó de sincronizar con el servidor (sin red): muestra lo que tenía guardado.')
        self.assertEqual(a.mensajes[1], 'Volvió a sincronizar con el servidor, después de 12 min.')
        self.assertEqual(a.anotados[1][3], {'sin_sync_seg': 725})

    def test_arrancar_sin_servidor_ni_cache(self):
        with Anotador() as a:
            VigiaServidor().falla('el servidor no respondió', hay_cache=False)
        self.assertEqual(a.mensajes, ['Arrancó sin poder sincronizar con el servidor (el servidor no respondió): '
                                      'no tiene nada guardado: muestra la pantalla de espera.'])

    # ── Avisado también por el heartbeat (21/12/2026) ─────────────────────

    def test_el_heartbeat_anota_el_corte_y_su_vuelta(self):
        mono = Mono(0.0)
        v = VigiaServidor(monotonic=mono)
        with Anotador() as a:
            v.ok()                                                  # arrancó bien
            mono.t = 60.0
            v.falla('el servidor no respondió', hay_cache=True, origen='heartbeat')
            mono.t = 240.0
            v.ok(origen='heartbeat')
        self.assertEqual(a.mensajes, ['Dejó de sincronizar con el servidor (el servidor no respondió): muestra lo que tenía guardado.',
                                      'Volvió a sincronizar con el servidor, después de 3 min.'])

    def test_con_el_sync_fallando_el_heartbeat_no_hace_ir_y_volver(self):
        # El servidor a medias: el sync falla y el heartbeat anda.
        v = VigiaServidor(monotonic=Mono(0.0))
        with Anotador() as a:
            v.ok()
            v.falla('el servidor no respondió', hay_cache=True)     # el sync
            v.ok(origen='heartbeat')
            v.ok(origen='heartbeat')
        self.assertEqual(len(a.mensajes), 1)                        # sólo «dejó»
        with Anotador() as a:
            v.ok()                                                  # un sync que anda lo cierra
        self.assertEqual(len(a.mensajes), 1)

    def test_un_corte_del_heartbeat_que_confirma_el_sync_lo_cierra_el_sync(self):
        v = VigiaServidor(monotonic=Mono(0.0))
        with Anotador() as a:
            v.ok()
            v.falla('sin red', hay_cache=True, origen='heartbeat')
            v.falla('sin red', hay_cache=True)                      # el sync también falla
            v.ok(origen='heartbeat')                                # no alcanza
        self.assertEqual(len(a.mensajes), 1)


class RedTest(unittest.TestCase):
    def test_lee_wifi_con_dos_puntos_en_el_nombre(self):
        salidas = {
            'device': 'wifi:connected:Aula\\: 3\nloopback:connected (externally):lo\n',
            'list': ':OtraRed:40\n*:Aula\\: 3:74\n',
        }
        ejecutar = lambda args: salidas['list' if 'list' in args else 'device']  # noqa: E731
        self.assertEqual(leer_red(ejecutar), ('wifi', 'Aula: 3', 74))

    def test_el_cable_gana_y_sin_nada_es_sin_red(self):
        self.assertEqual(leer_red(lambda a: 'ethernet:connected:Wired connection 1\nwifi:connected:X\n'),
                         ('cable', 'Wired connection 1', None))
        self.assertEqual(leer_red(lambda a: 'wifi:disconnected:\n'), (None, None, None))
        self.assertIsNone(leer_red(lambda a: None))   # sin NetworkManager

    def test_transiciones(self):
        lecturas = iter([
            ('wifi', 'UNRaf', 74), ('wifi', 'UNRaf', 60),      # cambia la señal: nada
            (None, None, None), (None, None, None),
            ('wifi', 'UNRaf', 70), ('wifi', 'UNRaf_Invitados', 50),
            None,                                               # nmcli falló: nada
        ])
        mono = Mono(0.0)
        v = VigiaRed(leer=lambda: next(lecturas), monotonic=mono)
        with Anotador() as a:
            for t in (0, 60, 120, 180, 300, 360, 420):
                mono.t = t
                v.revisar()
        self.assertEqual(a.mensajes, [
            'Conectado a UNRaf (74 %).',
            'Perdió la red (UNRaf).',
            'Volvió la red: conectado a UNRaf (70 %), después de 3 min sin red.',
            'Cambió de red: de UNRaf a UNRaf_Invitados (50 %).',
        ])
        self.assertEqual(a.anotados[1][1], 'atencion')


class ClienteFalso:
    def __init__(self, responde=True):
        self.orden = []
        self.lotes = []
        self.responde = responde

    def enviar_eventos(self, lote):
        self.orden.append('eventos')
        self.lotes.append(lote)
        return [e['uid'] for e in lote] if self.responde else None

    def heartbeat(self, diagnostico):
        self.orden.append('heartbeat')
        return True


class HeartbeatEventosTest(ConDirectorio):
    def test_los_eventos_van_antes_del_heartbeat_y_se_borran(self):
        r = self.registro(reloj=RelojFalso(), boot_id='a')
        eventos.configurar(r)
        r.registrar('red', 'atencion', 'Perdió la red.')
        cliente = ClienteFalso()
        HeartbeatSender(cliente, registro_eventos=r)._enviar()
        self.assertEqual(cliente.orden, ['eventos', 'heartbeat'])
        self.assertEqual(r.cantidad(), 0)

    def test_sin_respuesta_quedan_y_el_heartbeat_sale_igual(self):
        r = self.registro(reloj=RelojFalso(), boot_id='a')
        r.registrar('red', 'atencion', 'Perdió la red.')
        cliente = ClienteFalso(responde=False)
        HeartbeatSender(cliente, registro_eventos=r)._enviar()
        self.assertEqual(cliente.orden, ['eventos', 'heartbeat'])
        self.assertEqual(r.cantidad(), 1)

    def test_un_atraso_grande_sale_en_varios_lotes(self):
        r = self.registro(reloj=RelojFalso(), boot_id='a')
        for i in range(450):
            r.registrar('red', 'info', f'E{i}')
        cliente = ClienteFalso()
        HeartbeatSender(cliente, registro_eventos=r)._enviar()
        self.assertEqual([len(l) for l in cliente.lotes], [200, 200, 50])
        self.assertEqual(r.cantidad(), 0)

    def test_dos_envios_a_la_vez_no_mandan_el_mismo_evento(self):
        # 02/01/2027: el hilo del heartbeat y el «Volvió» de un corte mandaron
        # el mismo lote a la vez, y el servidor respondió 500 al segundo.
        import threading
        r = self.registro(reloj=RelojFalso(), boot_id='a')
        for i in range(450):
            r.registrar('red', 'info', f'E{i}')

        class ClienteLento(ClienteFalso):
            def enviar_eventos(self, lote):
                time.sleep(0.05)   # lo que tarda el servidor: el otro hilo llega mientras tanto
                return super().enviar_eventos(lote)

        cliente = ClienteLento()
        hb = HeartbeatSender(cliente, registro_eventos=r)
        hilos = [threading.Thread(target=hb.enviar_eventos_ahora) for _ in range(2)]
        for h in hilos:
            h.start()
        for h in hilos:
            h.join(5)
        uids = [e['uid'] for lote in cliente.lotes for e in lote]
        self.assertEqual(len(uids), 450)
        self.assertEqual(len(set(uids)), 450)
        self.assertEqual(r.cantidad(), 0)

    def test_problemas_nuevos_y_resueltos_sin_contar_el_detalle(self):
        problemas = [['No se pudo sincronizar con el CMS (timeout 1). Se usa el caché.'],
                     ['No se pudo sincronizar con el CMS (timeout 2). Se usa el caché.'],
                     []]
        reloj = [0.0]
        hb = HeartbeatSender(ClienteFalso(), recolectar_diagnostico=lambda: problemas.pop(0), monotonic=lambda: reloj[0])
        with Anotador() as a:
            hb._enviar()
            hb._enviar()
            reloj[0] = 200.0   # pasado el margen del arranque
            hb._enviar()
        self.assertEqual([x[1] for x in a.anotados], ['atencion', 'info'])
        self.assertTrue(a.mensajes[0].startswith('Problema nuevo: No se pudo sincronizar'))
        self.assertTrue(a.mensajes[1].startswith('Se resolvió: No se pudo sincronizar'))

    # ── Lo ya informado sobrevive a un reinicio (21/12/2026) ──────────────

    CEC = 'Horario energético: la pantalla no responde a HDMI-CEC.'
    DDC = 'Brillo: la pantalla no responde a DDC/CI.'

    def _hb(self, archivo, diagnosticos, reloj):
        return HeartbeatSender(ClienteFalso(), recolectar_diagnostico=lambda: diagnosticos.pop(0),
                               archivo_diagnostico=archivo, monotonic=lambda: reloj[0])

    def test_despues_de_reiniciar_no_vuelve_a_anotar_lo_mismo(self):
        archivo = os.path.join(tempfile.mkdtemp(), 'diagnostico-informado.json')
        reloj = [0.0]
        with Anotador() as a:
            self._hb(archivo, [[self.CEC, self.DDC]], reloj)._enviar()
            # Reinicio: otro proceso, el mismo archivo. Primero sin detectar
            # nada todavía (dentro del margen) y después lo de siempre.
            hb = self._hb(archivo, [[], [self.CEC, self.DDC]], reloj)
            hb._enviar()
            reloj[0] = 66.0
            hb._enviar()
        self.assertEqual(a.mensajes, ['Problema nuevo: ' + self.CEC, 'Problema nuevo: ' + self.DDC])

    def test_lo_resuelto_durante_el_reinicio_se_anota_pasado_el_margen(self):
        archivo = os.path.join(tempfile.mkdtemp(), 'diagnostico-informado.json')
        reloj = [0.0]
        with Anotador() as a:
            self._hb(archivo, [[self.CEC, self.DDC]], reloj)._enviar()
            hb = self._hb(archivo, [[self.CEC], [self.CEC]], reloj)
            hb._enviar()
            self.assertEqual(len(a.mensajes), 2)   # todavía en el margen: nada resuelto
            reloj[0] = 181.0
            hb._enviar()
        self.assertEqual(a.mensajes[-1], 'Se resolvió: ' + self.DDC)
        # Y queda guardado: un reinicio más no lo vuelve a anotar.
        with Anotador() as b:
            self._hb(archivo, [[self.CEC]], [500.0])._enviar()
        self.assertEqual(b.mensajes, [])

    def test_un_problema_nuevo_se_anota_aunque_este_en_el_margen(self):
        archivo = os.path.join(tempfile.mkdtemp(), 'diagnostico-informado.json')
        with Anotador() as a:
            self._hb(archivo, [[self.CEC]], [0.0])._enviar()
            self._hb(archivo, [[self.CEC, self.DDC]], [5.0])._enviar()
        self.assertEqual(a.mensajes[-1], 'Problema nuevo: ' + self.DDC)

    def test_sin_cambios_no_escribe_el_archivo(self):
        archivo = os.path.join(tempfile.mkdtemp(), 'diagnostico-informado.json')
        reloj = [0.0]
        hb = self._hb(archivo, [[self.CEC], [self.CEC], [self.CEC]], reloj)
        with Anotador():
            hb._enviar()
            antes = os.stat(archivo).st_mtime_ns
            os.utime(archivo, ns=(10**9, 10**9))
            hb._enviar()
            hb._enviar()
        self.assertEqual(os.stat(archivo).st_mtime_ns, 10**9)
        self.assertNotEqual(antes, 10**9)

    def test_un_archivo_roto_empieza_de_cero(self):
        archivo = os.path.join(tempfile.mkdtemp(), 'diagnostico-informado.json')
        with open(archivo, 'w', encoding='utf-8') as f:
            f.write('{roto')
        with Anotador() as a:
            self._hb(archivo, [[self.CEC]], [0.0])._enviar()
        self.assertEqual(a.mensajes, ['Problema nuevo: ' + self.CEC])

    def test_un_heartbeat_que_falla_avisa_al_vigia_y_uno_que_anda_tambien(self):
        class Cliente(ClienteFalso):
            def __init__(self, respuestas):
                super().__init__()
                self.respuestas = respuestas

            def heartbeat(self, diagnostico):
                llego, self.motivo_fallo = self.respuestas.pop(0)
                return llego

        class Vigia:
            def __init__(self):
                self.llamadas = []

            def ok(self, origen='sync'):
                self.llamadas.append(('ok', origen))

            def falla(self, motivo, hay_cache, origen='sync'):
                self.llamadas.append(('falla', motivo, hay_cache, origen))

        vigia = Vigia()
        hb = HeartbeatSender(Cliente([(False, 'sin red'), (False, '429'), (True, None)]),
                             servidor=vigia, hay_cache=lambda: False)
        hb._enviar(); hb._enviar(); hb._enviar()
        self.assertEqual(vigia.llamadas, [('falla', 'sin red', False, 'heartbeat'), ('ok', 'heartbeat')])

    def test_el_volvio_sale_en_la_misma_vuelta_que_el_heartbeat(self):
        r = self.registro(reloj=RelojFalso(), boot_id='a')
        eventos.configurar(r)
        v = VigiaServidor(monotonic=Mono(0.0))
        v.ok()
        v.falla('sin red', hay_cache=True, origen='heartbeat')
        r.confirmar([e['uid'] for e in r.pendientes()])      # el «Dejó» ya salió
        cliente = ClienteFalso()
        HeartbeatSender(cliente, registro_eventos=r, servidor=v)._enviar()
        self.assertEqual(cliente.orden, ['heartbeat', 'eventos'])   # nada antes; el «Volvió» después
        self.assertEqual([e['mensaje'] for e in cliente.lotes[0]][0].split(',')[0], 'Volvió a sincronizar con el servidor')
        self.assertEqual(r.cantidad(), 0)

    def test_sin_corte_no_manda_de_mas(self):
        r = self.registro(reloj=RelojFalso(), boot_id='a')
        eventos.configurar(r)
        v = VigiaServidor(monotonic=Mono(0.0))
        v.ok()
        cliente = ClienteFalso()
        HeartbeatSender(cliente, registro_eventos=r, servidor=v)._enviar()
        self.assertEqual(cliente.orden, ['heartbeat'])

    def test_ok_dice_si_cerro_un_corte(self):
        v = VigiaServidor(monotonic=Mono(0.0))
        with Anotador():
            self.assertFalse(v.ok())
            v.falla('sin red', hay_cache=True)
            self.assertFalse(v.ok(origen='heartbeat'))        # lo vio el sync: no lo cierra
            self.assertTrue(v.ok())
            self.assertFalse(v.ok())

    def test_una_tarea_que_falla_no_frena_el_heartbeat(self):
        cliente = ClienteFalso()
        HeartbeatSender(cliente, tareas=[lambda: 1 / 0])._enviar()
        self.assertEqual(cliente.orden, ['heartbeat'])


class TemperaturaTest(unittest.TestCase):
    def test_pasa_80_y_vuelve_bajo_75(self):
        from spui.telemetria import TelemetriaPublisher
        t = TelemetriaPublisher.__new__(TelemetriaPublisher)
        with Anotador() as a:
            for c in (70.0, 81.2, 83.0, 78.0, 74.9, 76.0):
                t._vigilar_temperatura(c)
        self.assertEqual(a.mensajes, ['Pasó los 80 °C (81,2 °C).', 'Volvió a lo normal (74,9 °C).'])


class AlertaTest(unittest.TestCase):
    def test_cuanto_tardo_en_llegar(self):
        from spui import reproduccion
        activada = datetime.fromtimestamp(1_800_000_000, timezone.utc).isoformat()
        with Anotador() as a, mock.patch.object(reproduccion, 'RELOJ', RelojFalso(ts=1_800_000_003.4)):
            reproduccion._anotar_alerta({'id': 7, 'titulo': 'Evacuación', 'activada_en': activada})
            reproduccion._anotar_alerta({'id': 8, 'titulo': 'Sin hora'})   # CMS anterior
        self.assertEqual(a.mensajes, ['Recibió la alerta «Evacuación», 3 s después de activarse.',
                                      'Recibió la alerta «Sin hora».'])

    def test_con_la_hora_sin_confirmar_no_dice_la_demora(self):
        from spui import reproduccion
        with Anotador() as a, mock.patch.object(reproduccion, 'RELOJ', RelojFalso(confiable=False)):
            reproduccion._anotar_alerta({'id': 7, 'titulo': 'X', 'activada_en': '2026-12-16T10:00:00-03:00'})
        self.assertEqual(a.mensajes, ['Recibió la alerta «X».'])


if __name__ == '__main__':
    unittest.main()
