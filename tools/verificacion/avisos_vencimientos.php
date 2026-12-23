<?php
/**
 * Los avisos de vencimiento y de alertas de la etapa 6b-2 (diciembre 2026):
 * reglas, QR y cronogramas en uso que vencen pronto o vencieron, la
 * anticipación de cada usuario, y las alertas largas o por terminar.
 *
 * Contra la base real: crea su propia infraestructura marcada «[AVISO6b2]»
 * (un edificio, una pantalla activa sin reproductor, una playlist de respaldo
 * con un QR y un cronograma, un QR fuera de uso, reglas y dos alertas
 * dirigidas sólo a la pantalla de prueba: ninguna Pi real las recibe), corre
 * los revisores, comprueba qué se abre y qué ve cada usuario según su
 * anticipación, y borra todo, también si falla en el medio.
 *
 * Uso: php tools/verificacion/avisos_vencimientos.php   (sale con 1 si algo falla)
 */

declare(strict_types=1);

use SPUI\Entity\AlertaEmergencia;
use SPUI\Entity\Aviso;
use SPUI\Entity\CodigoQr;
use SPUI\Entity\Contenido;
use SPUI\Entity\Edificio;
use SPUI\Entity\Pantalla;
use SPUI\Entity\Playlist;
use SPUI\Entity\PlaylistItem;
use SPUI\Entity\PreferenciaNotificacion;
use SPUI\Entity\Programacion;
use SPUI\Entity\Ubicacion;
use SPUI\Enum\PlantillaPantalla;
use SPUI\Enum\TipoContenido;

require __DIR__ . '/lib/kernel.php';

date_default_timezone_set('America/Argentina/Buenos_Aires');

const MARCA = '[AVISO6b2]';
const USUARIO_CORTO = 990021;   // anticipación 2 días
const USUARIO_LARGO = 990022;   // anticipación 30 días

$kernel = spuiKernel();
$c = $kernel->getContainer();
$em = $c->get('doctrine')->getManager('SPUI');
$con = $em->getConnection();
$avisos = (new ReflectionProperty(SPUI\Controller\Cms\AvisosCmsController::class, 'avisos'))
    ->getValue($c->get(SPUI\Controller\Cms\AvisosCmsController::class));
$preferencias = (new ReflectionProperty(SPUI\Controller\Cms\NotificacionesCmsController::class, 'preferencias'))
    ->getValue($c->get(SPUI\Controller\Cms\NotificacionesCmsController::class));

$fallas = 0;
$ver = function (string $que, bool $ok) use (&$fallas): void {
    echo ($ok ? '  OK    ' : '  FALLA ') . $que . "\n";
    if (!$ok) $fallas++;
};
$fila = fn(string $clave): array|false => $con->fetchAssociative('SELECT * FROM aviso WHERE clave = ? AND cerrado_en IS NULL', [$clave]);
$revisar = function () use ($avisos, $em): void { $em->clear(); $avisos->revisar(); $em->clear(); };
$sql = fn(string $q, array $p = []) => $con->executeStatement($q, $p);
$fecha = fn(string $cuanto, string $formato = 'Y-m-d H:i:s'): string => (new DateTimeImmutable($cuanto))->format($formato);
$veLaCampana = function (int $usuario, string $clave) use ($avisos, $em): bool {
    $em->clear();
    foreach ($avisos->panelPara($usuario) as [$a]) {
        if ($a->getClave() === $clave) { return true; }
    }
    return false;
};

// Por la marca, no por ids: también limpia lo que dejó una corrida cortada a la mitad.
$limpiar = function () use ($sql): void {
    $m = MARCA . '%';
    $sql("DELETE a FROM aviso a JOIN contenido c ON a.entidad_tipo = 'contenido' AND a.entidad_id = c.id WHERE c.titulo LIKE ?", [$m]);
    $sql("DELETE a FROM aviso a JOIN alerta_emergencia x ON a.entidad_tipo = 'alerta' AND a.entidad_id = x.id WHERE x.titulo LIKE ?", [$m]);
    $sql("DELETE a FROM aviso a JOIN programacion r ON a.entidad_tipo = 'programacion' AND a.entidad_id = r.id JOIN playlist pl ON pl.id = r.playlist_id WHERE pl.nombre LIKE ?", [$m]);
    $sql("DELETE a FROM aviso a JOIN pantalla p ON a.entidad_tipo = 'pantalla' AND a.entidad_id = p.id WHERE p.nombre LIKE ?", [$m]);
    $sql("DELETE a FROM aviso a JOIN playlist pl ON a.entidad_tipo = 'playlist' AND a.entidad_id = pl.id WHERE pl.nombre LIKE ?", [$m]);
    $sql('DELETE ap FROM alerta_pantalla ap JOIN alerta_emergencia x ON x.id = ap.alerta_emergencia_id WHERE x.titulo LIKE ?', [$m]);
    $sql('DELETE FROM alerta_emergencia WHERE titulo LIKE ?', [$m]);
    $sql('DELETE r FROM programacion r JOIN playlist pl ON pl.id = r.playlist_id WHERE pl.nombre LIKE ?', [$m]);
    $sql('UPDATE pantalla SET playlist_fallback_id = NULL WHERE nombre LIKE ?', [$m]);
    $sql('DELETE i FROM playlist_item i JOIN playlist pl ON pl.id = i.playlist_id WHERE pl.nombre LIKE ?', [$m]);
    $sql('DELETE FROM pantalla WHERE nombre LIKE ?', [$m]);
    $sql('DELETE FROM playlist WHERE nombre LIKE ?', [$m]);
    $sql('DELETE i FROM playlist_item i JOIN contenido c ON c.id = i.contenido_id WHERE c.titulo LIKE ?', [$m]);
    $sql('UPDATE contenido SET codigo_qr_id = NULL WHERE titulo LIKE ?', [$m]);
    $sql('DELETE FROM contenido WHERE titulo LIKE ?', [$m]);
    $sql('DELETE FROM codigo_qr WHERE etiqueta LIKE ?', [$m]);
    $sql('DELETE u FROM ubicacion u JOIN edificio e ON e.id = u.edificio_id WHERE e.nombre = ?', [MARCA]);
    $sql('DELETE FROM edificio WHERE nombre = ?', [MARCA]);
    $sql('DELETE FROM preferencia_notificacion WHERE usuario_id IN (?, ?)', [USUARIO_CORTO, USUARIO_LARGO]);
    $sql('DELETE FROM aviso_lectura WHERE usuario_id IN (?, ?)', [USUARIO_CORTO, USUARIO_LARGO]);
};

$ids = ['contenidos' => [], 'qrs' => [], 'reglas' => [], 'alertas' => [], 'pantalla' => 0, 'playlist' => 0];
$limpiar();
try {
    // --- Infraestructura de prueba. ---
    $ed = (new Edificio())->setNombre(MARCA)->setDescripcion('Temporal')->setActivo(true);
    $ub = (new Ubicacion())->setEdificio($ed)->setSector(MARCA)->setActivo(true);
    $p = (new Pantalla())->setNombre(MARCA . ' pantalla')->setUbicacion($ub)->setActiva(true);
    $qrVence = (new CodigoQr())->setEtiqueta(MARCA)->setUrlDestino('https://www.unraf.edu.ar/')->setExpiraEn(new DateTimeImmutable('+5 days'));
    $qr = (new Contenido())->setTitulo(MARCA . ' QR')->setTipo(TipoContenido::Qr)->setDuracionSegundos(10)->setCreadoPorId(0)->setCodigoQr($qrVence);
    $crono = (new Contenido())->setTitulo(MARCA . ' cronograma')->setTipo(TipoContenido::Cronograma)->setDuracionSegundos(10)
        ->setCreadoPorId(0)->setVigenciaHasta(new DateTimeImmutable('-2 days'));
    $qrSuelto = (new CodigoQr())->setEtiqueta(MARCA . ' suelto')->setUrlDestino('https://www.unraf.edu.ar/')->setExpiraEn(new DateTimeImmutable('+1 day'));
    $suelto = (new Contenido())->setTitulo(MARCA . ' QR sin usar')->setTipo(TipoContenido::Qr)->setDuracionSegundos(10)->setCreadoPorId(0)->setCodigoQr($qrSuelto);
    $pl = (new Playlist())->setNombre(MARCA)->setCreadoPorId(0);
    $pl->addItem((new PlaylistItem())->setContenido($qr)->setOrden(1));
    $pl->addItem((new PlaylistItem())->setContenido($crono)->setOrden(2));
    $p->setPlaylistFallback($pl);
    $regla = (new Programacion())->setPantalla($p)->setPlaylist($pl)->setFechaInicio(new DateTimeImmutable('today'))
        ->setFechaFin(new DateTimeImmutable('+3 days'))->setHoraInicio(new DateTimeImmutable('00:00'))
        ->setHoraFin(new DateTimeImmutable('23:59'))->setDiasSemana(127)->setActivo(true)->setCreadoPorId(0);
    $reglaOff = (new Programacion())->setPantalla($p)->setPlaylist($pl)->setFechaInicio(new DateTimeImmutable('today'))
        ->setFechaFin(new DateTimeImmutable('+3 days'))->setHoraInicio(new DateTimeImmutable('00:00'))
        ->setHoraFin(new DateTimeImmutable('23:59'))->setDiasSemana(127)->setActivo(false)->setCreadoPorId(0);
    $larga = (new AlertaEmergencia())->setTitulo(MARCA . ' larga')->setMensaje('Prueba')->setCreadoPorId(0)->addPantalla($p)->activar();
    $corta = (new AlertaEmergencia())->setTitulo(MARCA . ' corta')->setMensaje('Prueba')->setCreadoPorId(0)->addPantalla($p)
        ->setExpiraEn(new DateTimeImmutable('+30 minutes'))->activar();
    foreach ([$ed, $ub, $p, $qrVence, $qr, $crono, $qrSuelto, $suelto, $pl, $regla, $reglaOff, $larga, $corta] as $x) { $em->persist($x); }
    $em->flush();
    $ids = ['contenidos' => [$qr->getId(), $crono->getId(), $suelto->getId()], 'qrs' => [$qrVence->getId(), $qrSuelto->getId()],
        'reglas' => [$regla->getId(), $reglaOff->getId()], 'alertas' => [$larga->getId(), $corta->getId()],
        'pantalla' => $p->getId(), 'playlist' => $pl->getId(), 'edificio' => $ed->getId()];
    // Una sola vez: la clave del aviso lleva este instante, y dos «hace 13 horas» pueden caer en segundos distintos.
    $activada = $fecha('-13 hours');
    $sql('UPDATE alerta_emergencia SET activada_en = ? WHERE id = ?', [$activada, $larga->getId()]);
    foreach ([USUARIO_CORTO => 2, USUARIO_LARGO => 30] as $u => $dias) {
        $sql('INSERT INTO preferencia_notificacion (usuario_id, anticipacion_dias, actualizado_en) VALUES (?, ?, NOW())', [$u, $dias]);
    }
    [$R, $ROFF, $Q, $CR, $SU] = [$regla->getId(), $reglaOff->getId(), $qr->getId(), $crono->getId(), $suelto->getId()];
    $ultimoDia = $fecha('+3 days', 'Y-m-d');

    // 1. Se abren con la anticipación más larga (30 días, la del usuario «largo»).
    $ver('la anticipación más larga de todos es 30 días', $preferencias->anticipacionMaxima() === 30);
    $revisar();
    $kR = "regla_vence:$R:$ultimoDia";
    $a = $fila($kR);
    $ver('regla activa que termina en 3 días: «' . ($a['titulo'] ?? '') . '», en «Programación»', $a && $a['categoria'] === 'programacion'
        && str_contains($a['titulo'], 'termina el ') && $a['vence_en'] !== null && (int) $a['edificio_id'] === $ids['edificio']);
    $ver('una regla desactivada no avisa', !$con->fetchOne('SELECT 1 FROM aviso WHERE clave LIKE ? AND cerrado_en IS NULL', ["regla_ve%:$ROFF:%"]));
    $kQ = 'contenido_vence:' . $Q . ':' . $qrVence->getExpiraEn()->format('Y-m-d\TH:i');
    $a = $fila($kQ);
    $ver('QR en uso que vence en 5 días: «' . ($a['titulo'] ?? '') . '», en «Contenidos y QR»', $a && $a['categoria'] === 'contenidos'
        && str_contains($a['detalle'], 'Está en «' . MARCA . '» (el respaldo de «' . MARCA . ' pantalla»'));
    $ver('un QR que no está en ninguna playlist no avisa', !$con->fetchOne('SELECT 1 FROM aviso WHERE entidad_tipo = ? AND entidad_id = ? AND cerrado_en IS NULL', ['contenido', $SU]));
    $kC = 'contenido_vencio:' . $CR . ':' . (new DateTimeImmutable('-1 day'))->format('Y-m-d') . 'T00:00';
    $a = $fila($kC);
    $ver('cronograma cuyo último día fue anteayer: «' . ($a['titulo'] ?? '') . '»', $a && str_contains($a['titulo'], 'terminó el ') && str_contains($a['detalle'], 'Ya no se muestra.'));

    // 2. Cada usuario lo ve dentro de su anticipación.
    $ver('con 30 días, la campana muestra la regla (3 días) y el QR (5 días)', $veLaCampana(USUARIO_LARGO, $kR) && $veLaCampana(USUARIO_LARGO, $kQ));
    $ver('con 2 días, todavía no ve ni la regla ni el QR', !$veLaCampana(USUARIO_CORTO, $kR) && !$veLaCampana(USUARIO_CORTO, $kQ));
    $ver('  y no le cuentan como «ocultos por tus ajustes»', $avisos->ocultosPara(USUARIO_CORTO) === $avisos->ocultosPara(USUARIO_LARGO));
    $ver('lo que ya venció lo ven los dos', $veLaCampana(USUARIO_CORTO, $kC) && $veLaCampana(USUARIO_LARGO, $kC));
    $em->clear();
    $mio = $preferencias->paraUsuario(USUARIO_CORTO);
    $repo = $em->getRepository(Aviso::class);
    $enLaHistoria = fn(PreferenciaNotificacion $pref, string $clave): bool => in_array($clave, array_map(fn(Aviso $x) => $x->getClave(),
        $repo->historia(['mio' => true], MARCA, $pref)->getQuery()->getResult()), true);
    $ver('en Avisos, «Según mis ajustes» respeta la anticipación (2 días: sin la regla, con lo vencido)',
        !$enLaHistoria($mio, $kR) && $enLaHistoria($mio, $kC) && $enLaHistoria($preferencias->paraUsuario(USUARIO_LARGO), $kR));

    // 3. Cambiar la fecha cierra el aviso viejo; al vencer, «pronto» se cierra y se abre «terminó».
    $sql('UPDATE programacion SET fecha_fin = ? WHERE id = ?', [$fecha('-1 day', 'Y-m-d'), $R]);
    $revisar();
    $ver('con la fecha de fin cambiada, el «termina» de la fecha vieja se cierra', !$fila($kR));
    $a = $fila("regla_vencio:$R:" . $fecha('-1 day', 'Y-m-d'));
    $ver('y como ya pasó, se abre «terminó»: «' . ($a['titulo'] ?? '') . '»', $a && str_contains($a['titulo'], 'terminó el '));
    $sql('UPDATE programacion SET fecha_fin = ? WHERE id = ?', [$fecha('-8 days', 'Y-m-d'), $R]);
    $revisar();
    $ver('a los 7 días de terminada, ya no avisa', !$con->fetchOne('SELECT 1 FROM aviso WHERE clave LIKE ? AND cerrado_en IS NULL', ["regla_ve%:$R:%"]));
    $sql('UPDATE codigo_qr SET expira_en = ? WHERE id = ?', [$fecha('+60 days'), $qrVence->getId()]);
    $revisar();
    $ver('un QR que vence en 60 días (más que cualquier anticipación) no avisa', !$fila($kQ));

    // 4. Las alertas.
    $a = $fila('alerta_larga:' . $ids['alertas'][0] . ':' . (new DateTimeImmutable($activada))->getTimestamp());
    $ver('alerta activa hace 13 h sin vencimiento: «' . ($a['titulo'] ?? '') . '», atención, «Alertas»', $a && $a['nivel'] === 'atencion' && $a['categoria'] === 'alertas');
    $a = $con->fetchAssociative("SELECT * FROM aviso WHERE tipo = 'alerta_vence' AND entidad_id = ? AND cerrado_en IS NULL", [$ids['alertas'][1]]);
    $ver('alerta que termina en 30 min: «' . ($a['titulo'] ?? '') . '», informativo', $a && $a['nivel'] === 'informativo');
    $sql('UPDATE alerta_emergencia SET activa = 0 WHERE id IN (?, ?)', $ids['alertas']);
    $revisar();
    $ver('al desactivarlas, los dos avisos se cierran', !$con->fetchOne("SELECT 1 FROM aviso WHERE tipo IN ('alerta_larga', 'alerta_vence') AND entidad_id IN (?, ?) AND cerrado_en IS NULL", $ids['alertas']));

    // 5. Ajustes: «Contenidos y QR» y «Alertas» se ofrecen; la anticipación se guarda entre 1 y 30.
    $ver('Ajustes ofrece las 10 categorías', SPUI\Service\PreferenciasService::CATEGORIAS_CON_AVISOS === array_keys(Aviso::CATEGORIAS));
    $ver('la anticipación queda entre 1 y 30 aunque llegue otra cosa', (new PreferenciaNotificacion(0))->setAnticipacionDias(99)->getAnticipacionDias() === 30
        && (new PreferenciaNotificacion(0))->setAnticipacionDias(0)->getAnticipacionDias() === 1
        && (new PreferenciaNotificacion(0))->setAnticipacionDias(null)->getAnticipacionDias() === 7);
} finally {
    $limpiar();
    $quedan = (int) $con->fetchOne('SELECT COUNT(*) FROM aviso WHERE titulo LIKE ? AND cerrado_en IS NULL', ['%' . MARCA . '%']);
    printf("\nAvisos 6b-2: %d falla(s)%s.\n", $fallas, $quedan ? ", y quedaron $quedan avisos de prueba" : '');
}
exit($fallas ? 1 : 0);
