<?php
/**
 * Los avisos de la etapa 6b-1 (diciembre 2026): el estado de pantallas,
 * playlists, reglas y reproductores. Cada revisor abre y cierra lo suyo, y lo
 * guardado en el panel se revisa en el momento (RevisionAvisosAlGuardar).
 *
 * Contra la base real: crea su propia infraestructura marcada «[AVISO6b]»
 * (un edificio, una ubicación, dos pantallas, un reproductor, dos playlists,
 * un contenido, reglas, un reinicio y arranques), corre los revisores,
 * comprueba que abran y cierren, y borra todo, también si falla en el medio.
 * También pasa por el sync real (SyncController), para ver que el cambio a
 * ContenidoPantallaService no cambió qué se manda.
 *
 * Uso: php tools/verificacion/avisos_contenido.php   (sale con 1 si algo falla)
 */

declare(strict_types=1);

use Doctrine\ORM\Events;
use SPUI\Entity\ComandoReproductor;
use SPUI\Entity\Contenido;
use SPUI\Entity\Edificio;
use SPUI\Entity\EventoReproductor;
use SPUI\Entity\Pantalla;
use SPUI\Entity\Playlist;
use SPUI\Entity\PlaylistItem;
use SPUI\Entity\Programacion;
use SPUI\Entity\ProgramacionEnergetica;
use SPUI\Entity\Reproductor;
use SPUI\Entity\Ubicacion;
use SPUI\Enum\EstadoContenido;
use SPUI\Enum\TipoContenido;
use SPUI\EventSubscriber\RevisionAvisosAlGuardar;
use Symfony\Component\HttpFoundation\Request;

require __DIR__ . '/lib/kernel.php';

date_default_timezone_set('America/Argentina/Buenos_Aires');

const MARCA = '[AVISO6b]';

$kernel = spuiKernel();
$c = $kernel->getContainer();
$em = $c->get('doctrine')->getManager('SPUI');
$con = $em->getConnection();
$avisos = (new ReflectionProperty(SPUI\Controller\Cms\AvisosCmsController::class, 'avisos'))
    ->getValue($c->get(SPUI\Controller\Cms\AvisosCmsController::class));
$sync = $c->get(SPUI\Controller\Api\SyncController::class);
$alGuardar = null;
foreach ($em->getEventManager()->getListeners(Events::onFlush) as $l) {
    if ($l instanceof RevisionAvisosAlGuardar) { $alGuardar = $l; }
}

$fallas = 0;
$ver = function (string $que, bool $ok) use (&$fallas): void {
    echo ($ok ? '  OK    ' : '  FALLA ') . $que . "\n";
    if (!$ok) $fallas++;
};
$fila = fn(string $clave): array|false => $con->fetchAssociative('SELECT * FROM aviso WHERE clave = ? AND cerrado_en IS NULL', [$clave]);
$revisar = function () use ($avisos, $em): void { $em->clear(); $avisos->revisar(); $em->clear(); };
$sql = fn(string $q, array $p = []) => $con->executeStatement($q, $p);
$hace = fn(string $cuanto): string => (new DateTimeImmutable($cuanto))->format('Y-m-d H:i:s');

$ids = ['edificio' => null, 'pantallas' => [], 'playlists' => [], 'reglas' => [], 'reproductor' => null, 'contenido' => null];
try {
    $ver('el oyente de los guardados está registrado en el EntityManager de SPUI', $alGuardar !== null);

    // --- Infraestructura de prueba. ---
    $ed = (new Edificio())->setNombre(MARCA)->setDescripcion('Temporal')->setActivo(true);
    $ub = (new Ubicacion())->setEdificio($ed)->setSector(MARCA)->setActivo(true);
    $clave = 'clave-' . bin2hex(random_bytes(8));
    $r = (new Reproductor())->setHostname(MARCA . ' pi')->setVersionFirmware('prueba')
        ->setApiKeyHash(hash('sha256', $clave))->setIntervaloSyncMin(5);
    $r->registrarHeartbeat();
    $p1 = (new Pantalla())->setNombre(MARCA . ' activa')->setUbicacion($ub)->setReproductor($r)->setActiva(true);
    $p2 = (new Pantalla())->setNombre(MARCA . ' inactiva')->setUbicacion($ub)->setActiva(false);
    $cont = (new Contenido())->setTitulo(MARCA)->setTipo(TipoContenido::Texto)->setContenidoTexto('Prueba')
        ->setDuracionSegundos(10)->setCreadoPorId(0);
    $vacia = (new Playlist())->setNombre(MARCA . ' vacía')->setCreadoPorId(0);
    $llena = (new Playlist())->setNombre(MARCA . ' llena')->setCreadoPorId(0);
    $sinUso = (new Playlist())->setNombre(MARCA . ' sin usar')->setCreadoPorId(0);
    $llena->addItem((new PlaylistItem())->setContenido($cont)->setOrden(1));
    foreach ([$ed, $ub, $r, $p1, $p2, $cont, $vacia, $llena, $sinUso] as $x) { $em->persist($x); }
    $em->flush();
    $ids = ['edificio' => $ed->getId(), 'pantallas' => [$p1->getId(), $p2->getId()], 'playlists' => [$vacia->getId(), $llena->getId(), $sinUso->getId()],
        'reglas' => [], 'reproductor' => $r->getId(), 'contenido' => $cont->getId()];
    $sql('UPDATE reproductor SET ultimo_sync = ? WHERE id = ?', [$hace('now'), $r->getId()]);
    [$P1, $P2, $PV, $PL, $R] = [$p1->getId(), $p2->getId(), $vacia->getId(), $llena->getId(), $r->getId()];

    // 1. Pantalla activa, con reproductor, sin respaldo y sin reglas.
    $revisar();
    $a = $fila("pantalla_sin_contenido:$P1");
    $ver('sin nada para mostrar en horario: urgente, «Pantallas sin contenido», con su edificio',
        $a && $a['nivel'] === 'urgente' && $a['categoria'] === 'sin_contenido' && (int) $a['edificio_id'] === $ids['edificio']);
    $ver('  y dice por qué: «' . strtok((string) ($a['detalle'] ?? ''), "\n") . ' / …no tiene playlist de respaldo»',
        $a && str_contains($a['detalle'], 'No hay ninguna regla de Programación en horario, y no tiene playlist de respaldo.'));
    $b = $fila("pantalla_sin_respaldo:$P1");
    $ver('sin playlist de respaldo: atención', $b && $b['nivel'] === 'atencion' && $b['ruta'] === 'spui_cms_pantallas_index');
    $ver('una pantalla inactiva no avisa nada', !$fila("pantalla_sin_respaldo:$P2"));

    // 2. Fuera de su horario de energía (apagada todo el día): sin contenido no avisa.
    $pe = (new ProgramacionEnergetica())->setPantalla($em->find(Pantalla::class, $P1))->setDiaSemana((int) date('N'))
        ->setHoraEncendido(new DateTimeImmutable('10:00'))->setHoraApagado(new DateTimeImmutable('10:00'));
    $em->persist($pe); $em->flush();
    $revisar();
    $ver('apagada por su horario de energía: «sin nada para mostrar» se cierra', !$fila("pantalla_sin_contenido:$P1"));
    $ver('  «sin playlist de respaldo» sigue (no depende del horario)', (bool) $fila("pantalla_sin_respaldo:$P1"));
    $sql('DELETE FROM programacion_energetica WHERE pantalla_id = ?', [$P1]);

    // 3. Con una playlist de respaldo vacía.
    $sql('UPDATE pantalla SET playlist_fallback_id = ? WHERE id = ?', [$PV, $P1]);
    $revisar();
    $ver('con respaldo: «sin playlist de respaldo» se cierra', !$fila("pantalla_sin_respaldo:$P1"));
    $a = $fila("pantalla_sin_contenido:$P1");
    $ver('respaldo vacío: sigue sin nada para mostrar, y lo nombra', $a && str_contains($a['detalle'], 'su playlist de respaldo, «' . MARCA . ' vacía», tampoco tiene contenidos vigentes'));
    $v = $fila("playlist_sin_vigentes:$PV");
    $ver('la playlist vacía en uso avisa: «' . ($v['titulo'] ?? '') . '»', $v && str_contains($v['detalle'], 'No tiene contenidos.')
        && str_contains($v['detalle'], 'el respaldo de «' . MARCA . ' activa»') && (int) $v['edificio_id'] === $ids['edificio']);
    $ver('una playlist vacía pero sin usar no avisa', !$fila('playlist_sin_vigentes:' . $ids['playlists'][2]));

    // 4. El sync real manda lo mismo que antes del cambio.
    $em->clear();
    $pedirSync = function () use ($sync, $clave): array {
        $resp = $sync->sync(Request::create('/api/spui/reproductores/sync', 'POST', server: ['HTTP_X_API_KEY' => $clave, 'REMOTE_ADDR' => '10.9.9.8']));
        return [$resp->getStatusCode(), json_decode((string) $resp->getContent(), true)];
    };
    [$codigo, $datos] = $pedirSync();
    $pan = $datos['pantallas'][0] ?? [];
    $ver('sync: 200, con el respaldo vacío y sin ítems', $codigo === 200 && ($pan['playlist']['id'] ?? null) === $PV && ($pan['playlist']['items'] ?? null) === []);

    // 5. Con un contenido en el respaldo: todo se cierra.
    $sql('INSERT INTO playlist_item (playlist_id, contenido_id, orden) VALUES (?, ?, 1)', [$PV, $ids['contenido']]);
    $revisar();
    $ver('con un contenido vigente: «sin nada para mostrar» se cierra', !$fila("pantalla_sin_contenido:$P1"));
    $ver('  y la playlist deja de avisar', !$fila("playlist_sin_vigentes:$PV"));
    $em->clear();
    [$codigo, $datos] = $pedirSync();
    $ver('sync: el respaldo con su ítem', $codigo === 200 && count($datos['pantallas'][0]['playlist']['items'] ?? []) === 1);

    // 6. El contenido archivado: vuelve a no haber nada.
    $sql('UPDATE contenido SET estado = ? WHERE id = ?', [EstadoContenido::Archivado->value, $ids['contenido']]);
    $revisar();
    $v = $fila("playlist_sin_vigentes:$PV");
    $ver('contenido archivado: la playlist avisa «Su contenido está archivado o vencido.»', $v && str_contains($v['detalle'], 'Su contenido está archivado o vencido.'));
    $ver('  y la pantalla vuelve a no tener nada', (bool) $fila("pantalla_sin_contenido:$P1"));
    $sql('UPDATE contenido SET estado = ? WHERE id = ?', [EstadoContenido::Disponible->value, $ids['contenido']]);

    // 7. Una regla para la pantalla inactiva.
    $regla = (new Programacion())->setPantalla($em->find(Pantalla::class, $P2))->setPlaylist($em->find(Playlist::class, $PL))
        ->setFechaInicio(new DateTimeImmutable('today'))->setHoraInicio(new DateTimeImmutable('00:00'))
        ->setHoraFin(new DateTimeImmutable('23:59'))->setDiasSemana(127)->setActivo(true)->setCreadoPorId(0);
    $em->persist($regla); $em->flush();
    $RG = $regla->getId();
    $ids['reglas'][] = $RG;
    $revisar();
    $g = $fila("regla_sin_pantallas:$RG");
    $ver('regla para una pantalla inactiva: «' . ($g['titulo'] ?? '') . '», en «Programación»', $g && $g['categoria'] === 'programacion'
        && str_contains($g['detalle'], 'Es para la pantalla «' . MARCA . ' inactiva», que está inactiva.') && $g['ruta'] === 'spui_cms_programacion_index');
    $sql('UPDATE pantalla SET estado = ? WHERE id = ?', ['activo', $P2]);
    $revisar();
    $ver('al activar la pantalla, se cierra', !$fila("regla_sin_pantallas:$RG"));
    $sql('UPDATE pantalla SET estado = ? WHERE id = ?', ['inactivo', $P2]);
    $sql('UPDATE programacion SET fecha_fin = ? WHERE id = ?', [(new DateTimeImmutable('yesterday'))->format('Y-m-d'), $RG]);
    $revisar();
    $ver('una regla que ya terminó no avisa', !$fila("regla_sin_pantallas:$RG"));

    // 8. Da señal pero no actualiza su contenido.
    $sql('UPDATE reproductor SET ultimo_sync = ?, ultimo_heartbeat = ? WHERE id = ?', [$hace('-11 minutes'), $hace('now'), $R]);
    $revisar();
    $s = $fila("reproductor_sin_actualizar:$R");
    $ver('con señal y sin sync hace 11 min (intervalo de 5): atención, al Historial', $s && $s['nivel'] === 'atencion'
        && $s['ruta'] === 'spui_cms_reproductores_historial' && str_contains($s['detalle'], 'Muestra lo que tenía guardado'));
    $sql('UPDATE reproductor SET ultimo_sync = ? WHERE id = ?', [$hace('-9 minutes'), $R]);
    $revisar();
    $ver('sin sync hace 9 min: todavía está en tiempo', !$fila("reproductor_sin_actualizar:$R"));
    $sql('UPDATE reproductor SET ultimo_sync = ?, ultimo_heartbeat = ? WHERE id = ?', [$hace('-30 minutes'), $hace('-10 minutes'), $R]);
    $revisar();
    $ver('desconectado: de eso avisa «desconectado», no este', !$fila("reproductor_sin_actualizar:$R"));
    $sql('UPDATE reproductor SET ultimo_sync = ?, ultimo_heartbeat = ? WHERE id = ?', [$hace('now'), $hace('now'), $R]);

    // 9. Un reinicio que no volvió, y «Entendido» (con el oyente de los guardados, como en el panel).
    $cmd = (new ComandoReproductor($em->find(Reproductor::class, $R), ComandoReproductor::PROGRAMA))
        ->setRecibidoEn(new DateTimeImmutable('-6 minutes'));
    $cmd->terminar(ComandoReproductor::SIN_RESPUESTA, 'No volvió en 5 minutos.', 'urgente');
    $em->persist($cmd); $em->flush();
    $CMD = $cmd->getId();
    $revisar();
    $x = $fila("reinicio_resultado:$R:$CMD");
    $ver('reinicio que no volvió: urgente, «Acciones remotas»: «' . ($x['titulo'] ?? '') . '»', $x && $x['nivel'] === 'urgente'
        && $x['categoria'] === 'acciones' && str_contains($x['titulo'], 'no volvió del reinicio') && str_contains($x['detalle'], 'No volvió en 5 minutos.'));
    $em->find(ComandoReproductor::class, $CMD)->marcarVisto('verificacion');
    $em->flush();
    $alGuardar?->onKernelTerminate();
    $ver('«Entendido» lo cierra al terminar el pedido, sin esperar la revisión', !$fila("reinicio_resultado:$R:$CMD"));
    $em->clear();
    $cmd2 = new ComandoReproductor($em->find(Reproductor::class, $R), ComandoReproductor::EQUIPO);
    $cmd2->terminar(ComandoReproductor::SIN_RESPUESTA, 'La Pi no confirmó el pedido en un minuto.', 'atencion');
    $em->persist($cmd2); $em->flush();
    $alGuardar?->onKernelTerminate();
    $x = $fila("reinicio_resultado:$R:" . $cmd2->getId());
    $ver('uno sin confirmar se abre al guardarlo, de nivel atención', $x && $x['nivel'] === 'atencion' && str_contains($x['titulo'], 'no confirmó el reinicio'));

    // 10. Reinicios inesperados.
    $arranque = function (string $cuando, string $causa, ?int $comando = null) use ($em, $R): void {
        $e = (new EventoReproductor())->setReproductor($em->find(Reproductor::class, $R))->setTipo('arranque')->setNivel('atencion')
            ->setMensaje('Arrancó (prueba).')->setDatos(array_filter(['causa' => $causa, 'comando_id' => $comando]))
            ->setOcurridoEn(new DateTimeImmutable($cuando))->setUid(bin2hex(random_bytes(8)));
        $em->persist($e);
    };
    $arranque('-20 hours', 'corte'); $arranque('-5 hours', 'corte'); $arranque('-30 hours', 'corte'); $arranque('-1 hour', 'detenido');
    $em->flush();
    $revisar();
    $ver('2 cortes en 24 h (uno de hace 30 h y una actualización no cuentan): todavía no', !$fila("reinicios_inesperados:$R"));
    $arranque('-2 hours', 'corte');
    $em->flush();
    $revisar();
    $i = $fila("reinicios_inesperados:$R");
    $ver('3 cortes en 24 h: «' . ($i['titulo'] ?? '') . '»', $i && str_contains($i['titulo'], '3 veces en 24 horas') && str_contains($i['detalle'], 'revisá su alimentación'));
    $arranque('-3 hours', 'fallo', 99);
    $em->flush();
    $revisar();
    $i = $fila("reinicios_inesperados:$R");
    $ver('el arranque de un reinicio pedido desde el panel no cuenta', $i && str_contains($i['titulo'], '3 veces'));
    $sql("DELETE FROM evento_reproductor WHERE reproductor_id = ? AND ocurrido_en >= ?", [$R, $hace('-2 hours -5 minutes')]);
    $revisar();
    $ver('con 2 en 24 h, se cierra', !$fila("reinicios_inesperados:$R"));

    // 11. Al guardar en el panel: sacar el respaldo abre su aviso en el momento.
    $em->clear();
    $em->find(Pantalla::class, $P1)->setPlaylistFallback(null);
    $em->flush();
    $ver('sin el oyente, todavía no está (lo abriría la revisión del minuto)', !$fila("pantalla_sin_respaldo:$P1"));
    $alGuardar?->onKernelTerminate();
    $ver('al terminar el pedido que lo guardó, «sin playlist de respaldo» se abre', (bool) $fila("pantalla_sin_respaldo:$P1"));
} finally {
    $pant = implode(',', array_map('intval', $ids['pantallas'] ?: [0]));
    $pls = implode(',', array_map('intval', $ids['playlists'] ?: [0]));
    $regs = implode(',', array_map('intval', $ids['reglas'] ?: [0]));
    $rep = (int) ($ids['reproductor'] ?? 0);
    $sql("DELETE FROM aviso WHERE (entidad_tipo = 'pantalla' AND entidad_id IN ($pant)) OR (entidad_tipo = 'playlist' AND entidad_id IN ($pls))
        OR (entidad_tipo = 'programacion' AND entidad_id IN ($regs)) OR (entidad_tipo = 'reproductor' AND entidad_id = $rep)");
    $sql("DELETE FROM programacion WHERE id IN ($regs)");
    $sql("DELETE FROM programacion_energetica WHERE pantalla_id IN ($pant)");
    $sql("DELETE FROM playlist_item WHERE playlist_id IN ($pls)");
    $sql("UPDATE pantalla SET playlist_fallback_id = NULL WHERE id IN ($pant)");
    $sql("DELETE FROM pantalla WHERE id IN ($pant)");
    $sql("DELETE FROM playlist WHERE id IN ($pls)");
    $sql('DELETE FROM contenido WHERE id = ?', [(int) ($ids['contenido'] ?? 0)]);
    $sql('DELETE FROM comando_reproductor WHERE reproductor_id = ?', [$rep]);
    $sql('DELETE FROM evento_reproductor WHERE reproductor_id = ?', [$rep]);
    $sql('DELETE FROM reproductor WHERE id = ?', [$rep]);
    $sql('DELETE u FROM ubicacion u JOIN edificio e ON e.id = u.edificio_id WHERE e.nombre = ?', [MARCA]);
    $sql('DELETE FROM edificio WHERE nombre = ?', [MARCA]);
    $quedan = (int) $con->fetchOne("SELECT COUNT(*) FROM pantalla WHERE nombre LIKE ?", [MARCA . '%'])
        + (int) $con->fetchOne("SELECT COUNT(*) FROM aviso WHERE titulo LIKE ? AND cerrado_en IS NULL", ['%' . MARCA . '%']);
    printf("\nAvisos 6b-1: %d falla(s)%s.\n", $fallas, $quedan ? ", y quedaron $quedan filas de prueba" : '');
}
exit($fallas ? 1 : 0);
