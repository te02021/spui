<?php
/**
 * VideoInspectorService: qué videos acepta el CMS y cuánto dicen que duran.
 *
 * Arma MP4 sintéticos con las mismas cajas que un archivo real (moov al final,
 * cajas de 64 bits, versión 1 de mvhd/mdhd, otros códecs, 60 fps, vertical,
 * sólo audio, basura) y compara lo que dice el lector con lo esperado. Sin
 * esto, un cambio en el lector podría dejar entrar un 4K otra vez (la pantalla
 * trabada del 24/10/2026) o rechazar videos que la Pi reproduce bien.
 *
 * Uso: php tools/verificacion/video.php   (sale con 1 si algún caso falla)
 */

declare(strict_types=1);

require __DIR__ . '/../../../../vendor/autoload.php';

use SPUI\Service\VideoInspectorService;

function caja(string $tipo, string $cuerpo): string
{
    return pack('N', 8 + strlen($cuerpo)) . $tipo . $cuerpo;
}

/** mvhd/mdhd: versión 0 (campos de 32 bits) o 1 (fechas y duración de 64 bits). */
function cabeceraTiempo(string $tipo, int $version, int $escala, int $duracion): string
{
    $cuerpo = $version === 1
        ? chr(1) . "\0\0\0" . str_repeat("\0", 16) . pack('N', $escala) . pack('J', $duracion)
        : "\0\0\0\0" . str_repeat("\0", 8) . pack('N', $escala) . pack('N', $duracion);
    return caja($tipo, $cuerpo . str_repeat("\0", 80));
}

function pista(string $manejador, string $codec, int $ancho, int $alto, int $escala, int $duracion, int $cuadros, int $version): string
{
    $hdlr = caja('hdlr', "\0\0\0\0" . "\0\0\0\0" . $manejador . str_repeat("\0", 13));
    $entrada = $codec . str_repeat("\0", 6) . pack('n', 1) . str_repeat("\0", 16) . pack('n', $ancho) . pack('n', $alto) . str_repeat("\0", 50);
    $stsd = caja('stsd', "\0\0\0\0" . pack('N', 1) . pack('N', 4 + strlen($entrada)) . $entrada);
    $stts = caja('stts', "\0\0\0\0" . pack('N', 1) . pack('N', $cuadros) . pack('N', intdiv($duracion, max(1, $cuadros))));
    $stbl = caja('stbl', $stsd . $stts);
    return caja('trak', caja('mdia', cabeceraTiempo('mdhd', $version, $escala, $duracion) . $hdlr . caja('minf', $stbl)));
}

/**
 * @param array{codec?:string,ancho?:int,alto?:int,seg?:float,fps?:int,version?:int,manejador?:string,mdatGrande?:bool} $o
 */
function mp4(array $o): string
{
    $escala = 12800;
    $seg    = $o['seg'] ?? 22.3;
    $fps    = $o['fps'] ?? 24;
    $dur    = (int) round($seg * $escala);
    $v      = $o['version'] ?? 0;
    $moov = caja('moov',
        cabeceraTiempo('mvhd', $v, 1000, (int) round($seg * 1000))
        . pista($o['manejador'] ?? 'vide', $o['codec'] ?? 'avc1', $o['ancho'] ?? 1920, $o['alto'] ?? 1080, $escala, $dur, (int) round($seg * $fps), $v)
    );
    $datos = str_repeat("\x55", 4096);
    $mdat = ($o['mdatGrande'] ?? false)
        ? pack('N', 1) . 'mdat' . pack('J', 16 + strlen($datos)) . $datos   // caja de 64 bits
        : caja('mdat', $datos);
    // moov AL FINAL, como lo deja la mayoría de los editores: hay que saltar mdat.
    return caja('ftyp', 'isom' . pack('N', 512) . 'isomavc1') . $mdat . $moov;
}

/**
 * MP4 fragmentado, como el de los sitios que bajan videos de YouTube
 * (29/12/2026): mvhd y mdhd en cero y la imagen en partes moof + mdat. Una
 * pista de video (id 1) y una de audio (id 2), en partes intercaladas.
 *
 * @param array{seg?:float,fps?:int,partes?:int,donde?:string,ancho?:int,alto?:int} $o
 *        donde: dónde va la duración de cada cuadro — 'tfhd' (por defecto de la
 *        parte, el caso de YouTube), 'trun' (una por cuadro), 'trex' (por
 *        defecto de la pista, en moov) o 'mehd' (sólo la duración total).
 */
function mp4Fragmentado(array $o): string
{
    $escala = 15360;
    $seg    = $o['seg'] ?? 80.0;
    $fps    = $o['fps'] ?? 30;
    $partes = $o['partes'] ?? 17;
    $donde  = $o['donde'] ?? 'tfhd';
    $paso   = intdiv($escala, $fps);
    $total  = (int) round($seg * $fps);

    $tkhd = fn(int $id) => caja('tkhd', "\0\0\0\3" . str_repeat("\0", 8) . pack('N', $id) . str_repeat("\0", 68));
    $video = substr(pista('vide', 'avc1', $o['ancho'] ?? 1280, $o['alto'] ?? 720, $escala, 0, 0, 0), 8);
    $audio = substr(pista('soun', 'mp4a', 0, 0, 44100, 0, 0, 0), 8);
    $trex = fn(int $id, int $dur) => caja('trex', "\0\0\0\0" . pack('N', $id) . pack('N', 1) . pack('N', $dur) . pack('N', 0) . pack('N', 0));
    $mehd = $donde === 'mehd' ? caja('mehd', "\0\0\0\0" . pack('N', (int) round($seg * 1000))) : '';
    $moov = caja('moov',
        cabeceraTiempo('mvhd', 0, 1000, 0)
        . caja('trak', $tkhd(1) . $video) . caja('trak', $tkhd(2) . $audio)
        . caja('mvex', $mehd . $trex(1, $donde === 'trex' ? $paso : 0) . $trex(2, 1024))
    );

    $archivo = caja('ftyp', 'iso5' . pack('N', 512) . 'iso5iso6mp41') . $moov;
    if ($donde === 'mehd') {
        return $archivo . caja('mdat', str_repeat("\x55", 1024));   // sin partes que sumar
    }
    $quedan = $total;
    for ($i = 0; $i < $partes && $quedan > 0; $i++) {
        $n = $i === $partes - 1 ? $quedan : min($quedan, intdiv($total, $partes));
        $quedan -= $n;
        // tfhd de video: 0x01 base_data_offset, 0x08 duración por defecto, 0x10 tamaño por defecto.
        $tfhd = $donde === 'tfhd'
            ? caja('tfhd', "\0\0\0\x19" . pack('N', 1) . pack('J', 0) . pack('N', $paso) . pack('N', 512))
            : caja('tfhd', "\0\0\0\x00" . pack('N', 1));
        // trun: 0x001 data_offset, 0x200 tamaño por cuadro y, con 'trun', 0x100 duración por cuadro.
        $porCuadro = $donde === 'trun';
        $flags = 0x201 | ($porCuadro ? 0x100 : 0);
        $cuadros = '';
        for ($k = 0; $k < $n; $k++) {
            $cuadros .= ($porCuadro ? pack('N', $paso) : '') . pack('N', 512);
        }
        $trun = caja('trun', "\0" . substr(pack('N', $flags), 1) . pack('N', $n) . pack('N', 0) . $cuadros);
        // El audio, con otra escala: no tiene que sumarse a la duración del video.
        $trafAudio = caja('traf', caja('tfhd', "\0\0\0\x08" . pack('N', 2) . pack('N', 1024))
            . caja('trun', "\0\0\0\x01" . pack('N', 200) . pack('N', 0)));
        $archivo .= caja('moof', caja('mfhd', "\0\0\0\0" . pack('N', $i + 1)) . caja('traf', $tfhd . $trun) . $trafAudio)
            . caja('mdat', str_repeat("\x55", 256));
    }
    return $archivo;
}

$insp = new VideoInspectorService();
$dir  = sys_get_temp_dir() . '/spui-video-' . getmypid();
@mkdir($dir);

// [nombre, bytes del archivo, ¿se acepta?, segundos esperados o texto que tiene que tener el rechazo]
$casos = [
    ['1080p H.264 24 fps (moov al final)', mp4([]),                                      true,  23],
    ['720p H.264 30 fps',                  mp4(['ancho' => 1280, 'alto' => 720, 'fps' => 30, 'seg' => 8]), true, 8],
    ['vertical 1080×1920',                 mp4(['ancho' => 1080, 'alto' => 1920]),       true,  23],
    ['mvhd/mdhd versión 1',                mp4(['version' => 1, 'seg' => 125.5]),       true,  126],
    ['mdat con tamaño de 64 bits',         mp4(['mdatGrande' => true, 'seg' => 3]),      true,  3],
    ['fragmentado, como el de YouTube',    mp4Fragmentado([]),                           true,  80],
    ['fragmentado, duración por cuadro',   mp4Fragmentado(['donde' => 'trun', 'seg' => 12.5]), true, 13],
    ['fragmentado, duración en trex',      mp4Fragmentado(['donde' => 'trex', 'seg' => 30]), true, 30],
    ['fragmentado, sólo mehd',             mp4Fragmentado(['donde' => 'mehd', 'seg' => 45.2]), true, 46],
    ['fragmentado a 60 fps',               mp4Fragmentado(['fps' => 60, 'seg' => 10]),   false, '60 cuadros'],
    ['fragmentado 4K',                     mp4Fragmentado(['ancho' => 3840, 'alto' => 2160]), false, '3840×2160'],
    ['4K 3840×2160',                       mp4(['ancho' => 3840, 'alto' => 2160]),       false, '3840×2160'],
    ['2560×1440',                          mp4(['ancho' => 2560, 'alto' => 1440]),       false, '2560×1440'],
    ['H.265 (HEVC)',                       mp4(['codec' => 'hvc1']),                     false, 'H.265'],
    ['VP9 en MP4',                         mp4(['codec' => 'vp09']),                     false, 'VP9'],
    ['60 cuadros por segundo',             mp4(['fps' => 60]),                           false, '60 cuadros'],
    ['sólo audio, sin pista de video',     mp4(['manejador' => 'soun']),                 false, 'No se pudo leer'],
    ['archivo que no es un video',         str_repeat('no soy un video ', 200),          false, 'No se pudo leer'],
    ['archivo vacío',                      '',                                           false, 'No se pudo leer'],
];

$fallas = 0;
foreach ($casos as $i => [$nombre, $bytes, $acepta, $esperado]) {
    $ruta = "$dir/caso$i.mp4";
    file_put_contents($ruta, $bytes);
    $info   = $insp->inspeccionar($ruta);
    $motivo = $insp->motivoRechazo($info);

    if ($acepta) {
        $seg = $motivo === null ? VideoInspectorService::segundos($info) : null;
        $ok  = $motivo === null && $seg === $esperado;
        $det = $motivo === null ? "acepta, $seg s" : "rechaza: $motivo";
    } else {
        $ok  = $motivo !== null && str_contains($motivo, $esperado);
        $det = $motivo === null ? 'ACEPTA' : "rechaza: $motivo";
    }
    $fallas += $ok ? 0 : 1;
    printf("  %-5s %-36s %s\n", $ok ? 'OK' : 'FALLA', $nombre, $det);
    @unlink($ruta);
}
@rmdir($dir);

echo $fallas === 0 ? "Video: los " . count($casos) . " casos dan lo esperado.\n" : "Video: $fallas caso(s) fallaron.\n";
exit($fallas === 0 ? 0 : 1);
