"""
Una traba de VLC no deja la pantalla congelada ni el programa sin cerrar
(spui/trabas.py, 29/12/2026).

  - el vigía avisa una sola vez cuando la reproducción deja de latir más del
    límite, y no antes del primer latido;
  - una descarga (pausa) no cuenta como traba;
  - cada espera del reproductor late, y la descarga del archivo va en pausa;
  - el cierre con límite sale solo si no terminó a tiempo.

Correr desde la carpeta del cliente:
    python -m unittest discover -s tests -v
"""

import os
import sys
import threading
import time
import unittest
from unittest import mock

sys.path.insert(0, os.path.join(os.path.dirname(__file__), '..'))

from spui import trabas  # noqa: E402
from spui.player import Player  # noqa: E402


class Reloj:
    def __init__(self):
        self.t = 0.0

    def __call__(self):
        return self.t


class VigiaTest(unittest.TestCase):
    def setUp(self):
        self.reloj = Reloj()
        self.avisos = []
        self.vigia = trabas.VigiaReproduccion(self.avisos.append, limite=90, monotonic=self.reloj)

    def test_sin_ningun_latido_no_cuenta(self):
        self.reloj.t = 1000
        self.assertFalse(self.vigia.revisar())
        self.assertEqual(self.avisos, [])

    def test_latiendo_no_avisa(self):
        for t in (0, 60, 120, 180):
            self.reloj.t = t
            self.vigia.latir()
            self.assertFalse(self.vigia.revisar())

    def test_sin_latir_mas_del_limite_avisa_una_sola_vez(self):
        self.vigia.latir()
        self.reloj.t = 90
        self.assertFalse(self.vigia.revisar())   # justo el límite: todavía no
        self.reloj.t = 95
        self.assertTrue(self.vigia.revisar())
        self.assertEqual(self.avisos, [95])
        self.reloj.t = 300
        self.assertFalse(self.vigia.revisar())
        self.assertEqual(self.avisos, [95])

    def test_una_descarga_larga_no_es_una_traba(self):
        self.vigia.latir()
        with self.vigia.pausa():
            self.reloj.t = 600   # diez minutos bajando un video
            self.assertFalse(self.vigia.revisar())
        # Al terminar la descarga, la cuenta vuelve a empezar.
        self.reloj.t = 650
        self.assertFalse(self.vigia.revisar())
        self.reloj.t = 700
        self.assertTrue(self.vigia.revisar())
        self.assertEqual(self.avisos, [100])

    def test_el_proceso_entero_detenido_no_es_una_traba(self):
        # CP08 «colgado»: SIGSTOP al proceso entero unos minutos. Al volver, ni
        # la reproducción ni el vigía corrieron: no se avisa, se cuenta de nuevo.
        self.vigia.latir()
        self.reloj.t = 5
        self.assertFalse(self.vigia.revisar())
        self.reloj.t = 215   # 3,5 min congelado
        self.assertFalse(self.vigia.revisar())
        self.assertEqual(self.avisos, [])
        # Si después la reproducción de verdad no late, se avisa a su tiempo.
        for t in range(220, 311, 5):
            self.reloj.t = t
            self.vigia.revisar()
        self.assertEqual(self.avisos, [95])

    def test_el_hilo_revisa_solo(self):
        avisos = []
        vigia = trabas.VigiaReproduccion(avisos.append, limite=0.2, intervalo=0.05)
        vigia.start()
        try:
            vigia.latir()
            time.sleep(0.6)
        finally:
            vigia.detener()
        self.assertEqual(len(avisos), 1)


def _player(vigia) -> Player:
    """Un Player sin VLC ni pantalla (como en test_volumen.py), con el vigía."""
    p = Player.__new__(Player)
    p._vigia = vigia
    p._stop = mock.Mock(is_set=mock.Mock(return_value=False))
    p._tiene_alerta = mock.Mock(return_value=False)
    p._interrumpido = threading.Event()
    p._ventana = None
    p._media_player = mock.Mock(audio_set_volume=mock.Mock(return_value=0))
    p._audio_player = None
    p._volumen_contenido = 100
    p._volumen_alertas = 100
    p._volumen_aplicado = None
    p._volumen_sonido_aplicado = None
    p._media_dir = '/no/existe'
    return p


class PlayerLateTest(unittest.TestCase):
    def test_cada_espera_late(self):
        vigia = mock.Mock()
        _player(vigia)._esperar(0.5)
        self.assertGreaterEqual(vigia.latir.call_count, 2)

    def test_la_descarga_del_archivo_va_en_pausa(self):
        vigia = trabas.VigiaReproduccion(lambda s: None, limite=90)
        vigia.latir()
        durante = []
        sync = mock.Mock()
        sync.descargar_media.side_effect = lambda url, h: durante.append(vigia.sin_latir()) or '/tmp/v.mp4'
        ruta = _player(vigia)._resolver_local('https://cms/api/spui/media/v.mp4', {'hash_archivo': 'x'}, sync)
        self.assertEqual(ruta, '/tmp/v.mp4')
        self.assertEqual(durante, [None])        # mientras baja, no se cuenta
        self.assertIsNotNone(vigia.sin_latir())  # después, sí

    def test_sin_vigia_no_falla(self):
        p = _player(None)
        p._esperar(0.1)
        sync = mock.Mock()
        sync.descargar_media.return_value = '/tmp/v.mp4'
        self.assertEqual(p._resolver_local('https://cms/x/v.mp4', {}, sync), '/tmp/v.mp4')


class CierreConLimiteTest(unittest.TestCase):
    def test_si_no_termina_a_tiempo_sale_igual(self):
        salidas, antes = [], []
        with mock.patch.object(trabas, '_salir', side_effect=salidas.append), \
             mock.patch.object(trabas, 'volcar_pilas'):
            trabas.cerrar_con_limite('Prueba', lambda: antes.append(1), limite=0.05)
            time.sleep(0.3)
        self.assertEqual(salidas, [0])
        self.assertEqual(antes, [1])

    def test_si_termina_a_tiempo_no_hace_nada(self):
        salidas = []
        with mock.patch.object(trabas, '_salir', side_effect=salidas.append):
            timer = trabas.cerrar_con_limite('Prueba', limite=0.2)
            timer.cancel()
            time.sleep(0.3)
        self.assertEqual(salidas, [])


if __name__ == '__main__':
    unittest.main()
