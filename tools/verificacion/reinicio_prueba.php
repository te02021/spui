<?php
/**
 * Datos temporales para que capturas.mjs revise el modal del reinicio
 * (20/12/2026). Ese modal sólo se abre desde el chip de una tarjeta, y el chip
 * sólo aparece con un reinicio en curso o con problemas sin marcar como
 * visto: en una base de desarrollo sin reinicios, la suite nunca lo veía.
 *
 *   php reinicio_prueba.php crear    un reproductor «0-verificacion-reinicio»
 *                                    (primero del listado) con un reinicio que
 *                                    terminó con un problema nuevo y otro que
 *                                    ya estaba
 *   php reinicio_prueba.php borrar   lo saca (con su reinicio y su Historial)
 *
 * "crear" borra antes uno que haya quedado de una corrida cortada.
 *
 * También deja dos avisos de prueba (uno urgente y uno de atención, tipo
 * «verificacion»), para que capturas.mjs revise la campana abierta con algo
 * adentro. Ningún revisor los cierra (no son de ningún tipo suyo): los borra
 * «borrar».
 */

declare(strict_types=1);

use SPUI\Entity\Aviso;
use SPUI\Entity\ComandoReproductor;
use SPUI\Entity\Reproductor;

require __DIR__ . '/lib/kernel.php';

// Las horas, como las guarda el CMS (TimezoneSubscriber): PHP CLI arranca en UTC.
date_default_timezone_set('America/Argentina/Buenos_Aires');

const HOSTNAME = '0-verificacion-reinicio';

$kernel = spuiKernel();
$em = $kernel->getContainer()->get('doctrine')->getManager('SPUI');
$em->getConnection()->executeStatement('DELETE FROM reproductor WHERE hostname = ?', [HOSTNAME]);
$em->getConnection()->executeStatement("DELETE FROM aviso WHERE tipo = 'verificacion'");

if (($argv[1] ?? '') === 'crear') {
    $antes = 'Horario energético: la pantalla no responde a HDMI-CEC. Para apagarla se corta la señal HDMI: un monitor entra en reposo, pero un TV sin CEC queda encendido mostrando «sin señal».';
    $nuevo = 'Temperatura alta: la Pi llegó a 82 °C y el sistema bajó la velocidad del procesador para protegerse. Revisar la ventilación del gabinete.';

    $rep = (new Reproductor())
        ->setHostname(HOSTNAME)
        ->setVersionFirmware('verificación')
        ->setApiKeyHash(hash('sha256', bin2hex(random_bytes(16))))
        ->setIntervaloSyncMin(5);
    $rep->setDiagnostico([$antes, $nuevo]);
    $em->persist($rep);

    $comando = (new ComandoReproductor($rep, ComandoReproductor::PROGRAMA))
        ->setPedidoPor('verificacion@unraf.edu.ar')
        ->setProblemasAntes([$antes])
        ->setRecibidoEn(new DateTimeImmutable('-75 seconds'))
        ->setVolvioEn(new DateTimeImmutable('-62 seconds'))
        ->setProblemasDespues([$antes, $nuevo]);
    $comando->terminar(ComandoReproductor::COMPLETADO,
        'Volvió en 28 s, con un problema nuevo: ' . lcfirst(rtrim($nuevo, '.')) . '.', 'atencion');
    $em->persist($comando);
    $em->flush();
    // Pedido hace 90 s (el constructor pone "ahora"): que «Volvió en …» tenga sentido.
    $em->getConnection()->executeStatement('UPDATE comando_reproductor SET pedido_en = ? WHERE id = ?',
        [(new DateTimeImmutable('-90 seconds'))->format('Y-m-d H:i:s'), $comando->getId()]);
    foreach ([
        ['urgente', 'conexion', '«' . HOSTNAME . '» está desconectado', 'Sin señal desde las 08:12 del 21/12 · Pantalla de prueba con un nombre largo para ver cómo baja de renglón' . "\n" . 'Revisá que esté encendido y con red: mientras tanto no recibe cambios.'],
        ['atencion', 'problemas_pi', '«' . HOSTNAME . '» informa un problema', 'Horario energético: la pantalla no responde a HDMI-CEC. Para apagarla se corta la señal HDMI: un monitor entra en reposo, pero un TV sin CEC queda encendido mostrando «sin señal».'],
    ] as [$nivel, $categoria, $titulo, $detalle]) {
        $em->persist((new Aviso('verificacion', 'verificacion:' . $nivel, new DateTimeImmutable('-7 minutes')))
            ->setNivel($nivel)->setCategoria($categoria)->setTitulo($titulo)->setDetalle($detalle)
            ->setEnlace('spui_cms_reproductores_index', ['q' => HOSTNAME]));
    }
    $em->flush();
    echo "creado\n";
} elseif (($argv[1] ?? '') === 'borrar') {
    echo "borrado\n";
} else {
    fwrite(STDERR, "Uso: php reinicio_prueba.php crear|borrar\n");
    exit(1);
}
