"""
Volumen por pantalla (diciembre 2026, plan §3B.C):

  - el sync manda `audio: {contenido, alertas}`, de 0 a 100, relativo al
    volumen del TV;
  - el del contenido va a los videos; el de alertas, al sonido y al video de
    una alerta;
  - sin el dato (un CMS viejo), el contenido al 100 y la alerta con
    SPUI_ALERTA_SONIDO_VOLUMEN, como antes;
  - un cambio en el CMS se oye en el video que está sonando, sin esperar al
    siguiente.

Correr desde la carpeta del cliente:
    python -m unittest discover -s tests -v
"""

import os
import sys
import threading
import unittest
from unittest import mock

sys.path.insert(0, os.path.join(os.path.dirname(__file__), '..'))

import config  # noqa: E402
from spui.player import Player  # noqa: E402


def _player(alerta: bool = False) -> Player:
    """Un Player sin VLC ni pantalla, con reproductores de VLC simulados."""
    p = Player.__new__(Player)
    p._stop = mock.Mock(is_set=mock.Mock(return_value=False))
    p._tiene_alerta = mock.Mock(return_value=alerta)
    p._interrumpido = threading.Event()
    p._ventana = None
    p._media_player = mock.Mock(audio_set_volume=mock.Mock(return_value=0))
    p._audio_player = None
    p._volumen_contenido = 100
    p._volumen_alertas = config.ALERTA_SONIDO_VOLUMEN
    p._volumen_aplicado = None
    p._volumen_sonido_aplicado = None
    return p


class FijarAudioTest(unittest.TestCase):
    def test_toma_los_dos_valores(self):
        p = _player()
        p.fijar_audio({'contenido': 30, 'alertas': 80})
        self.assertEqual((p._volumen_contenido, p._volumen_alertas), (30, 80))

    def test_cero_es_silencio_y_no_se_confunde_con_falta(self):
        p = _player()
        p.fijar_audio({'contenido': 0, 'alertas': 0})
        self.assertEqual((p._volumen_contenido, p._volumen_alertas), (0, 0))

    def test_sin_dato_vale_lo_de_antes(self):
        p = _player()
        p.fijar_audio(None)
        self.assertEqual((p._volumen_contenido, p._volumen_alertas), (100, config.ALERTA_SONIDO_VOLUMEN))

    def test_valores_raros_no_rompen(self):
        p = _player()
        p.fijar_audio({'contenido': 'mucho', 'alertas': 250})
        self.assertEqual((p._volumen_contenido, p._volumen_alertas), (100, 100))
        p.fijar_audio({'contenido': -5, 'alertas': True})
        self.assertEqual((p._volumen_contenido, p._volumen_alertas), (0, config.ALERTA_SONIDO_VOLUMEN))
        p.fijar_audio('no es un diccionario')
        self.assertEqual((p._volumen_contenido, p._volumen_alertas), (100, config.ALERTA_SONIDO_VOLUMEN))


class JournalTest(unittest.TestCase):
    def test_al_arrancar_y_en_cada_cambio_y_no_repetido(self):
        p = _player()
        with self.assertLogs('spui.player', level='INFO') as log:
            p.fijar_audio({'contenido': 100, 'alertas': 100})   # primera vez: aunque no cambie
            p.fijar_audio({'contenido': 100, 'alertas': 100})   # igual: no se repite
            p.fijar_audio({'contenido': 30, 'alertas': 100})    # cambio
        lineas = [r.getMessage() for r in log.records if 'Volumen de la pantalla' in r.getMessage()]
        self.assertEqual(lineas, ['Volumen de la pantalla: contenido 100 %, alertas 100 %.',
                                  'Volumen de la pantalla: contenido 30 %, alertas 100 %.'])


class AplicarVolumenTest(unittest.TestCase):
    def test_video_con_el_del_contenido(self):
        p = _player()
        p.fijar_audio({'contenido': 30, 'alertas': 90})
        p._aplicar_volumen()
        p._media_player.audio_set_volume.assert_called_once_with(30)

    def test_con_alerta_el_de_alertas(self):
        p = _player(alerta=True)
        p.fijar_audio({'contenido': 30, 'alertas': 90})
        p._aplicar_volumen()
        p._media_player.audio_set_volume.assert_called_once_with(90)

    def test_un_cambio_se_aplica_en_la_espera_y_una_sola_vez(self):
        p = _player()
        p.fijar_audio({'contenido': 100, 'alertas': 100})
        p._atender_ventana()
        p._atender_ventana()
        p.fijar_audio({'contenido': 30, 'alertas': 100})
        p._atender_ventana()
        p._atender_ventana()
        self.assertEqual([c.args[0] for c in p._media_player.audio_set_volume.call_args_list], [100, 30])

    def test_si_vlc_no_tiene_salida_de_audio_reintenta(self):
        p = _player()
        p._media_player.audio_set_volume.side_effect = [-1, 0]
        p.fijar_audio({'contenido': 30, 'alertas': 100})
        p._aplicar_volumen()
        p._aplicar_volumen()
        p._aplicar_volumen()
        self.assertEqual(p._media_player.audio_set_volume.call_count, 2)

    def test_el_sonido_de_la_alerta_sigue_al_de_alertas(self):
        p = _player(alerta=True)
        p._audio_player = mock.Mock(audio_set_volume=mock.Mock(return_value=0))
        p.fijar_audio({'contenido': 30, 'alertas': 60})
        p._aplicar_volumen()
        p._audio_player.audio_set_volume.assert_called_once_with(60)

    def test_sonido_de_alerta_al_reproducir(self):
        p = _player(alerta=True)
        p._simulacion = False
        p._vlc = mock.Mock()
        p._audio_player = mock.Mock(play=mock.Mock(return_value=0))
        p.fijar_audio({'contenido': 30, 'alertas': 45})
        with mock.patch.object(config, 'ALERTA_SONIDO_ACTIVO', True):
            p._reproducir_sonido('/tmp/tono.wav')
        p._audio_player.audio_set_volume.assert_called_with(45)


if __name__ == '__main__':
    unittest.main()
