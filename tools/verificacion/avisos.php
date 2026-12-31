<?php
/**
 * Los avisos de la campana (diciembre 2026, etapa 4): cada revisor abre y
 * cierra lo suyo, y leído es de cada usuario.
 *
 * Contra la base real: crea situaciones de prueba marcadas «[AVISO]» (un
 * reproductor sin señal con su pantalla en horario —desconectado con el mismo
 * criterio que el panel, y en el momento en que cambia su conexión—, uno que
 * nunca dio señal,
 * uno caliente, uno con la CPU alta, uno que informa un problema y un pedido
 * con una clave inválida), corre AvisosService::revisar(), comprueba que se
 * abran, las arregla, comprueba que se cierren, y borra todo, también si
 * falla en el medio. Los intentos con clave inválida que hubiera de antes se
 * guardan y se vuelven a poner.
 *
 * Desde la etapa 5 (22/12/2026), también las preferencias de cada usuario:
 * una categoría apagada, sólo algunos edificios, y que lo que no es de ningún
 * edificio se vea igual. Desde la 6a, silenciar (para todos, con su rastro) y
 * la historia de la página Avisos con sus filtros.
 *
 * Uso: php tools/verificacion/avisos.php   (sale con 1 si algo falla)
 */

declare(strict_types=1);

use SPUI\Entity\Aviso;
use SPUI\Entity\Edificio;
use SPUI\Entity\EventoReproductor;
use SPUI\Entity\Pantalla;
use SPUI\Entity\Reproductor;
use SPUI\Entity\Telemetria;
use SPUI\Entity\Ubicacion;
use Symfony\Component\HttpFoundation\Request;

require __DIR__ . '/lib/kernel.php';

// Las horas, como las guarda el CMS (TimezoneSubscriber): PHP CLI arranca en UTC.
date_default_timezone_set('America/Argentina/Buenos_Aires');

const MARCA = '[AVISO]';

$kernel = spuiKernel();
$c = $kernel->getContainer();
$em = $c->get('doctrine')->getManager('SPUI');
$con = $em->getConnection();
// AvisosService y ReproductorAuthService no son públicos: se toman de los
// controllers, que sí lo son.
$avisos = (new ReflectionProperty(SPUI\Controller\Cms\AvisosCmsController::class, 'avisos'))
    ->getValue($c->get(SPUI\Controller\Cms\AvisosCmsController::class));
$sync = $c->get(SPUI\Controller\Api\SyncController::class);
$auth = null;
foreach ((new ReflectionClass($sync))->getProperties() as $p) {
    if ((string) $p->getType() === SPUI\Service\ReproductorAuthService::class) { $auth = $p->getValue($sync); }
}
$cacheAuth = (new ReflectionProperty($auth, 'cache'))->getValue($auth);
$preferencias = (new ReflectionProperty(SPUI\Controller\Cms\NotificacionesCmsController::class, 'preferencias'))
    ->getValue($c->get(SPUI\Controller\Cms\NotificacionesCmsController::class));
$conexion = null;
foreach ((new ReflectionClass($sync))->getProperties() as $p) {
    if ((string) $p->getType() === SPUI\Service\ConexionPublisherService::class) { $conexion = $p->getValue($sync); }
}

$fallas = 0;
$ver = function (string $que, bool $ok) use (&$fallas): void {
    echo ($ok ? '  OK    ' : '  FALLA ') . $que . "\n";
    if (!$ok) $fallas++;
};
$abierto = fn(string $clave): bool => (bool) $con->fetchOne('SELECT 1 FROM aviso WHERE clave = ? AND cerrado_en IS NULL', [$clave]);
$revisar = function () use ($avisos, $em): void { $em->clear(); $avisos->revisar(); $em->clear(); };

$intentosAntes = null;
$ids = [];
try {
    // Infraestructura de prueba: un edificio, una ubicación y una pantalla
    // por reproductor (sin horario de energía: tendría que estar encendida).
    $ed = (new Edificio())->setNombre(MARCA)->setDescripcion('Temporal')->setActivo(true);
    // Otro edificio, sin nada: para elegir uno que no es el de los avisos.
    $otro = (new Edificio())->setNombre(MARCA . ' otro')->setDescripcion('Temporal')->setActivo(true);
    $em->persist($otro);
    $ub = (new Ubicacion())->setEdificio($ed)->setSector(MARCA)->setActivo(true);
    $em->persist($ed); $em->persist($ub);
    $nuevo = function (string $nombre, ?string $hace) use ($em, $ub, &$ids): Reproductor {
        $r = (new Reproductor())->setHostname(MARCA . ' ' . $nombre)->setVersionFirmware('prueba')
            ->setApiKeyHash(hash('sha256', bin2hex(random_bytes(16))))->setIntervaloSyncMin(5);
        if ($hace !== null) { $r->registrarHeartbeat(); }
        $p = (new Pantalla())->setNombre(MARCA . ' ' . $nombre)->setUbicacion($ub)->setReproductor($r)->setActiva(true);
        $em->persist($r); $em->persist($p);
        $em->flush();
        if ($hace !== null) {
            $em->getConnection()->executeStatement('UPDATE reproductor SET ultimo_heartbeat = ? WHERE id = ?',
                [(new DateTimeImmutable($hace))->format('Y-m-d H:i:s'), $r->getId()]);
        }
        $ids[] = $r->getId();
        return $r;
    };
    $desconectado = $nuevo('desconectado', '-10 minutes');
    $corto        = $nuevo('corte corto', '-1 minute');
    $sinRegistrar = $nuevo('sin registrar', null);
    $recien       = $nuevo('recién dado de alta', null);
    $caliente     = $nuevo('caliente', 'now');
    $cpu          = $nuevo('cpu', 'now');
    $problema     = $nuevo('problema', 'now');
    $con->executeStatement('UPDATE reproductor SET creado_en = ? WHERE id = ?',
        [(new DateTimeImmutable('-2 hours'))->format('Y-m-d H:i:s'), $sinRegistrar->getId()]);

    $lectura = function (Reproductor $r, float $temp, float $cpuPct = 20.0) use ($em): void {
        $em->persist((new Telemetria())->setReproductor($em->getReference(Reproductor::class, $r->getId()))
            ->setTemperaturaSocCelsius($temp)->setUsoRamPorcentaje(30.0)->setUsoCpuPorcentaje($cpuPct)
            ->setEspacioDiscoLibreMb(1000));
        $em->flush();
    };
    $lectura($caliente, 85.0);
    for ($i = 0; $i < 5; $i++) { $lectura($cpu, 50.0, 97.0); }
    $em->getRepository(Reproductor::class)->find($problema->getId())->setDiagnostico(['La pantalla no responde por HDMI-CEC.']);
    $em->flush();

    $item = $cacheAuth->getItem('spui_auth_intentos_fallidos');
    $intentosAntes = $item->isHit() ? $item->get() : [];
    $req = Request::create('/api/spui/reproductores/sync', 'POST', server: ['HTTP_X_API_KEY' => 'clave-que-no-existe-' . bin2hex(random_bytes(4)), 'REMOTE_ADDR' => '10.9.9.9']);
    $auth->autenticar($req);

    // 1. Se abren.
    $revisar();
    $k = fn(string $tipo, Reproductor $r): string => $tipo . ':' . $r->getId();
    $ver('desconectado hace 10 min, en horario: urgente', $abierto($k('reproductor_desconectado', $desconectado)));
    $ver('sin señal hace 1 min (el panel todavía lo muestra conectado): todavía no', !$abierto($k('reproductor_desconectado', $corto)));
    $ver('nunca dio señal, dado de alta hace 2 h', $abierto($k('reproductor_sin_registrar', $sinRegistrar)));
    $ver('recién dado de alta: todavía no', !$abierto($k('reproductor_sin_registrar', $recien)));
    $ver('85 °C: temperatura alta', $abierto($k('temperatura_alta', $caliente)));
    $ver('CPU al 97 % sostenida', $abierto($k('cpu_alta', $cpu)));
    $ver('la Pi informa un problema', $abierto($k('problema_informado', $problema)));
    $ver('un pedido con una clave inválida', $abierto('clave_invalida'));
    $fila = $con->fetchAssociative('SELECT nivel, categoria, titulo, ruta, edificio_id FROM aviso WHERE clave = ? AND cerrado_en IS NULL', [$k('reproductor_desconectado', $desconectado)]);
    $ver('con su texto, su enlace y su edificio: «' . $fila['titulo'] . '»', $fila['nivel'] === 'urgente' && $fila['categoria'] === 'conexion'
        && $fila['ruta'] === 'spui_cms_reproductores_index' && (int) $fila['edificio_id'] === $ed->getId());

    // 2. Una segunda revisión no duplica nada.
    $antes = (int) $con->fetchOne('SELECT COUNT(*) FROM aviso');
    $revisar();
    $ver('una segunda revisión no abre nada repetido', (int) $con->fetchOne('SELECT COUNT(*) FROM aviso') === $antes);

    // 3. Leído es de cada usuario.
    $u1 = 990001; $u2 = 990002;
    // Los 6 de la prueba (3 urgentes), más los reales que haya en la base.
    $c1 = $avisos->contadorPara($u1);
    $ver("contador de un usuario: {$c1['no_leidos']} sin leer, {$c1['urgentes']} urgentes", $c1['no_leidos'] >= 6 && $c1['urgentes'] >= 3);
    $avisos->marcarLeidos($u1);
    $ver('marcar todo como leído deja en 0 a ese usuario', $avisos->contadorPara($u1)['no_leidos'] === 0);
    $ver('y a otro usuario le siguen sin leer', $avisos->contadorPara($u2)['no_leidos'] === $c1['no_leidos']);
    $primero = $avisos->panelPara($u2)[0][0];
    $avisos->marcarLeidos($u2, [$primero->getId()]);
    $ver('marcar uno solo resta uno', $avisos->contadorPara($u2)['no_leidos'] === $c1['no_leidos'] - 1);
    $ver('el panel pone primero lo que no leyó', $avisos->panelPara($u2)[0][1] === false);

    // 3a. Las preferencias de cada usuario (etapa 5): sólo cambian lo que ve él.
    $u3 = 990003;
    $claves = fn(int $u): array => array_map(static fn(array $f) => $f[0]->getClave(), $avisos->panelPara($u));
    $ver('sin preferencias guardadas ve lo mismo que cualquiera', count($claves($u3)) === count($claves($u2)) && $avisos->ocultosPara($u3) === 0);
    $pref = $preferencias->paraUsuario($u3);
    $pref->setVerEnCampana('rendimiento', false);
    $preferencias->guardar($pref);
    $em->clear();
    $vistas = $claves($u3);
    $ver('con «Rendimiento» apagado no ve la temperatura ni la CPU', !in_array($k('temperatura_alta', $caliente), $vistas, true)
        && !in_array($k('cpu_alta', $cpu), $vistas, true) && in_array($k('reproductor_desconectado', $desconectado), $vistas, true));
    $ver('la campana le cuenta cuántos quedaron ocultos (' . $avisos->ocultosPara($u3) . ')', $avisos->ocultosPara($u3) >= 2);
    $ver('y otro usuario los sigue viendo', in_array($k('temperatura_alta', $caliente), $claves($u2), true));
    $pref = $preferencias->paraUsuario($u3);
    $ver('lo guardado vuelve de la base', $pref->getId() !== null && !$pref->verEnCampana('rendimiento') && $pref->verEnCampana('conexion'));
    $pref->setAmbitoEdificios([$otro->getId()]);   // un edificio que no es el de la prueba
    $preferencias->guardar($pref);
    $em->clear();
    $vistas = $claves($u3);
    $ver('con otro edificio elegido no ve los del edificio de la prueba', !in_array($k('reproductor_desconectado', $desconectado), $vistas, true)
        && !in_array($k('problema_informado', $problema), $vistas, true));
    // Un edificio elegido que se borró no limita nada (22/12/2026).
    $pref = $preferencias->paraUsuario($u3);
    $pref->setAmbitoEdificios([$otro->getId(), PHP_INT_MAX]);
    $preferencias->guardar($pref);
    $em->clear();
    $ver('de dos elegidos, uno borrado: vale el que queda', $preferencias->paraUsuario($u3)->getAmbitoEdificios() === [$otro->getId()]
        && !in_array($k('reproductor_desconectado', $desconectado), $claves($u3), true));
    $ver('y el borrado sale de la base en el momento, sin guardar nada más',
        json_decode((string) $con->fetchOne('SELECT ambito_edificios FROM preferencia_notificacion WHERE usuario_id = ?', [$u3]), true) === [$otro->getId()]);
    $pref = $preferencias->paraUsuario($u3);
    $pref->setAmbitoEdificios([PHP_INT_MAX]);
    $preferencias->guardar($pref);
    $em->clear();
    $ver('el único elegido, borrado: vale «Todos los edificios»', $preferencias->paraUsuario($u3)->todosLosEdificios()
        && in_array($k('reproductor_desconectado', $desconectado), $claves($u3), true));
    $ver('y en la base queda «todos» (vacío)',
        $con->fetchOne('SELECT ambito_edificios FROM preferencia_notificacion WHERE usuario_id = ?', [$u3]) === null);
    $pref = $preferencias->paraUsuario($u3);
    $pref->setAmbitoEdificios([$otro->getId()]);
    $preferencias->guardar($pref);
    $em->clear();
    $vistas = $claves($u3);
    $ver('pero el de la clave inválida, que no es de ningún edificio, sí', in_array('clave_invalida', $vistas, true));
    $antesU3 = $avisos->contadorPara($u3)['no_leidos'];
    $avisos->marcarLeidos($u3);
    $pref = $preferencias->paraUsuario($u3);
    $pref->setVerEnCampana('rendimiento', true);
    $pref->setAmbitoEdificios([$ed->getId()]);
    $preferencias->guardar($pref);
    $em->clear();
    // Ahora ve el edificio de la prueba: sus 5 avisos siguen sin leer (estaban
    // ocultos al marcar) y el de la clave inválida, que sí veía, quedó leído.
    $leidoU3 = [];
    foreach ($avisos->panelPara($u3) as [$a, $l]) { $leidoU3[$a->getClave()] = $l; }
    $delEdificio = [$k('reproductor_desconectado', $desconectado), $k('reproductor_sin_registrar', $sinRegistrar),
        $k('temperatura_alta', $caliente), $k('cpu_alta', $cpu), $k('problema_informado', $problema)];
    $ver('«marcar todo como leído» marca sólo lo que veía: lo que estaba oculto sigue sin leer',
        $antesU3 >= 1 && ($leidoU3['clave_invalida'] ?? false) === true
        && array_filter($delEdificio, static fn(string $cl) => ($leidoU3[$cl] ?? true) !== false) === []);

    // 3a'. Silenciar (etapa 6a): para todos, sin reabrir, con su rastro.
    $repoAv = $em->getRepository(Aviso::class);
    $aCal = $repoAv->findOneBy(['clave' => $k('temperatura_alta', $caliente), 'cerradoEn' => null]);
    $vAntes = $avisos->contadorPara($u1)['v'];
    $noLeidosU2 = $avisos->contadorPara($u2)['no_leidos'];
    $ver('silenciar un aviso abierto', $avisos->silenciar($aCal, $u1, 'verificacion@spui', 'Prueba de avisos.php'));
    $em->clear();
    $ver('sale de la campana de todos, también de quien no lo silenció',
        !in_array($k('temperatura_alta', $caliente), $claves($u2), true) && $avisos->contadorPara($u2)['no_leidos'] === $noLeidosU2 - 1);
    $ver('la versión sube (la campana se entera)', $avisos->contadorPara($u1)['v'] > $vAntes);
    $revisar();
    $ver('una revisión no lo reabre ni abre otro igual',
        (int) $con->fetchOne('SELECT COUNT(*) FROM aviso WHERE clave = ? AND cerrado_en IS NULL', [$k('temperatura_alta', $caliente)]) === 1
        && $con->fetchOne('SELECT silenciado_en FROM aviso WHERE clave = ? AND cerrado_en IS NULL', [$k('temperatura_alta', $caliente)]) !== null);
    $ver('queda el rastro: quién, cuándo y por qué', (int) $con->fetchOne(
        "SELECT COUNT(*) FROM aviso_silencio WHERE aviso_id = ? AND accion = 'silenciar' AND motivo = 'Prueba de avisos.php' AND por = 'verificacion@spui'", [$aCal->getId()]) === 1);
    $aCal = $repoAv->find($aCal->getId());
    $ver('silenciar dos veces no hace nada', !$avisos->silenciar($aCal, $u2, 'otro@spui', 'Otra vez'));
    $hist = fn(array $c, ?SPUI\Entity\PreferenciaNotificacion $mio = null): array =>
        array_map(static fn(Aviso $a) => $a->getClave(), $repoAv->historia($c, '', $mio)->getQuery()->getResult());
    $ver('historia: en «Abiertos» no está, en «Silenciados» sí',
        !in_array($aCal->getClave(), $hist(['estado' => 'abiertos']), true) && in_array($aCal->getClave(), $hist(['estado' => 'silenciados']), true));
    $ver('historia: el filtro de edificio y de categoría', in_array($k('reproductor_desconectado', $desconectado), $hist(['estado' => 'abiertos', 'edificio' => (string) $ed->getId(), 'categoria' => 'conexion']), true)
        && !in_array($k('reproductor_desconectado', $desconectado), $hist(['estado' => 'abiertos', 'edificio' => (string) $otro->getId()]), true)
        && in_array('clave_invalida', $hist(['estado' => 'abiertos', 'edificio' => 'sin']), true));
    $contarHist = $repoAv->contadorHistoria('', null);
    $ver('historia: las cantidades de los filtros coinciden con la lista', $contarHist(['estado' => 'silenciados']) === count($hist(['estado' => 'silenciados']))
        && $contarHist(['estado' => 'todos', 'nivel' => 'urgente']) === count($hist(['estado' => 'todos', 'nivel' => 'urgente'])));
    $ver('quitar el silencio lo vuelve a la campana', $avisos->quitarSilencio($aCal, $u2, 'otro@spui'));
    $em->clear();
    $ver('y queda también en el rastro', in_array($k('temperatura_alta', $caliente), $claves($u2), true)
        && (int) $con->fetchOne("SELECT COUNT(*) FROM aviso_silencio WHERE aviso_id = ? AND accion = 'quitar'", [$aCal->getId()]) === 1);

    // 3b. En el momento en que cambia la conexión, sin esperar la revisión.
    $con->executeStatement('UPDATE reproductor SET ultimo_heartbeat = ? WHERE id = ?',
        [(new DateTimeImmutable('-4 minutes'))->format('Y-m-d H:i:s'), $corto->getId()]);
    $em->clear();
    $conexion->avisar([$corto->getId()], SPUI\Service\ConexionPublisherService::DESCONECTADO);
    $ver('al marcarse desconectado, el aviso se abre en el momento', $abierto($k('reproductor_desconectado', $corto)));
    $con->executeStatement('UPDATE reproductor SET ultimo_heartbeat = NOW() WHERE id = ?', [$corto->getId()]);
    $em->clear();
    $conexion->avisar([$corto->getId()], SPUI\Service\ConexionPublisherService::CONECTADO);
    $ver('y al volver, se cierra en el momento', !$abierto($k('reproductor_desconectado', $corto)));

    // 3c. Recién arrancado, el diagnóstico vacío no cierra el problema.
    $em->persist((new EventoReproductor())->setReproductor($em->getReference(Reproductor::class, $problema->getId()))
        ->setUid(bin2hex(random_bytes(8)))->setTipo('arranque')->setNivel('info')->setMensaje('Arrancó (prueba).')
        ->setOrigen(EventoReproductor::ORIGEN_PI));
    $em->flush();
    $con->executeStatement("UPDATE reproductor SET diagnostico = NULL WHERE id = ?", [$problema->getId()]);
    $revisar();
    $ver('arrancó hace instantes y todavía no informa nada: el problema sigue abierto', $abierto($k('problema_informado', $problema)));
    $con->executeStatement("UPDATE evento_reproductor SET recibido_en = ? WHERE reproductor_id = ? AND tipo = 'arranque'",
        [(new DateTimeImmutable('-4 minutes'))->format('Y-m-d H:i:s'), $problema->getId()]);

    // 4. Se cierran.
    $v = $avisos->contadorPara($u1)['v'];
    $con->executeStatement('UPDATE reproductor SET ultimo_heartbeat = NOW() WHERE id IN (?, ?)', [$desconectado->getId(), $sinRegistrar->getId()]);
    $lectura($caliente, 78.0);
    $revisar();
    $ver('a 78 °C sigue abierto (se cierra bajo 75 °C)', $abierto($k('temperatura_alta', $caliente)));
    $lectura($caliente, 74.0);
    $con->executeStatement('DELETE FROM telemetria WHERE reproductor_id = ?', [$cpu->getId()]);
    $cacheAuth->deleteItem('spui_auth_intentos_fallidos');
    $revisar();
    $ver('volvió la señal: se cierra', !$abierto($k('reproductor_desconectado', $desconectado)));
    $ver('dio su primera señal: se cierra', !$abierto($k('reproductor_sin_registrar', $sinRegistrar)));
    $ver('a 74 °C: se cierra', !$abierto($k('temperatura_alta', $caliente)));
    $ver('sin CPU alta: se cierra', !$abierto($k('cpu_alta', $cpu)));
    $ver('pasados los 3 min del arranque, sin problemas informados: se cierra', !$abierto($k('problema_informado', $problema)));
    $ver('sin intentos inválidos: se cierra', !$abierto('clave_invalida'));
    $ver('la versión subió (la campana se entera)', $avisos->contadorPara($u1)['v'] > $v);
    $cerrado = $con->fetchOne('SELECT cerrado_en FROM aviso WHERE clave = ?', [$k('reproductor_desconectado', $desconectado)]);
    $ver('el cerrado queda guardado, con su hora: ' . $cerrado, $cerrado !== false && $cerrado !== null);
} finally {
    if ($ids !== []) {
        $lista = implode(',', array_map('intval', $ids));
        $con->executeStatement("DELETE FROM aviso WHERE entidad_tipo = 'reproductor' AND entidad_id IN ($lista)");
        // Los de sus pantallas (sin respaldo, sin nada para mostrar: etapa 6b-1).
        $con->executeStatement("DELETE a FROM aviso a JOIN pantalla p ON a.entidad_tipo = 'pantalla' AND a.entidad_id = p.id WHERE p.nombre LIKE ?", [MARCA . '%']);
        $con->executeStatement("DELETE FROM evento_reproductor WHERE reproductor_id IN ($lista)");
        $con->executeStatement("DELETE FROM telemetria WHERE reproductor_id IN ($lista)");
        $con->executeStatement('DELETE FROM pantalla WHERE nombre LIKE ?', [MARCA . '%']);
        $con->executeStatement("DELETE FROM reproductor WHERE id IN ($lista)");
    }
    $con->executeStatement('DELETE u FROM ubicacion u JOIN edificio e ON e.id = u.edificio_id WHERE e.nombre = ?', [MARCA]);
    $con->executeStatement('DELETE FROM edificio WHERE nombre IN (?, ?)', [MARCA, MARCA . ' otro']);
    // Los intentos con clave inválida de antes de la prueba, como estaban; y
    // el aviso de la prueba, si no había ninguno real.
    if ($intentosAntes !== null) {
        $item = $cacheAuth->getItem('spui_auth_intentos_fallidos');
        if ($intentosAntes === []) {
            $cacheAuth->deleteItem('spui_auth_intentos_fallidos');
            $con->executeStatement("DELETE FROM aviso WHERE clave = 'clave_invalida' AND detalle LIKE '%10.9.9.9%'");
        } else {
            $cacheAuth->save($item->set($intentosAntes)->expiresAfter(3600));
        }
    }
    $con->executeStatement('DELETE FROM aviso_lectura WHERE usuario_id IN (990001, 990002, 990003)');
    $con->executeStatement('DELETE FROM preferencia_notificacion WHERE usuario_id = 990003');
    printf("\nAvisos: %d falla(s).\n", $fallas);
}
exit($fallas ? 1 : 0);
