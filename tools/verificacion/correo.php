<?php
/**
 * El correo de avisos (diciembre 2026, etapa 8): lo urgente en el momento, el
 * reporte diario, que no se repita, los errores y el aviso «No se pudieron
 * enviar los correos».
 *
 * No manda nada de verdad: arranca con MAILER_DSN=null://null y captura cada
 * mensaje al «salir» (SentMessageEvent), con SPUI_CORREO_ACTIVO=1 y todo
 * dirigido a SPUI_CORREO_DESARROLLO (desarrollo). Usa el usuario de la suite
 * (spuiUsuarioVerificacion(), el de sesion.php): guarda su fila de
 * preferencias y la deja como estaba. Crea avisos «[CORREO]» y los borra, junto
 * con los envíos que generó, también si falla en el medio.
 *
 * Uso: php tools/verificacion/correo.php   (sale con 1 si algo falla)
 */

declare(strict_types=1);

use Symfony\Component\Mailer\Event\SentMessageEvent;

// Antes de levantar el kernel: Dotenv no pisa lo que ya está definido.
foreach (['MAILER_DSN' => 'null://null', 'SPUI_CORREO_ACTIVO' => '1', 'SPUI_CORREO_DESARROLLO' => 'prueba@spui.test'] as $k => $v) {
    putenv("$k=$v");
    $_SERVER[$k] = $_ENV[$k] = $v;
}

require __DIR__ . '/lib/kernel.php';

date_default_timezone_set('America/Argentina/Buenos_Aires');

const MARCA = '[CORREO]';

$kernel = spuiKernel();
$c = $kernel->getContainer();
$con = $c->get('doctrine')->getManager('SPUI')->getConnection();
$em = $c->get('doctrine')->getManager('SPUI');
$ctrl = $c->get(SPUI\Controller\Cms\NotificacionesCmsController::class);
$correo = (new ReflectionProperty($ctrl, 'correo'))->getValue($ctrl);
$cache = (new ReflectionProperty($correo, 'cache'))->getValue($correo);
$avisosSvc = (new ReflectionProperty(SPUI\Controller\Cms\AvisosCmsController::class, 'avisos'))
    ->getValue($c->get(SPUI\Controller\Cms\AvisosCmsController::class));

// El usuario con el que corre la suite (lib/kernel.php: el de Mateo, o SPUI_VERIFICACION_EMAIL).
$uid = (int) spuiUsuarioVerificacion($kernel)->getId();

$enviados = [];
$c->get('event_dispatcher')->addListener(SentMessageEvent::class, function (SentMessageEvent $e) use (&$enviados): void {
    $m = $e->getMessage()->getOriginalMessage();
    $enviados[] = ['asunto' => $m->getSubject(), 'para' => array_map(fn($a) => $a->getAddress(), $m->getTo()), 'html' => (string) $m->getHtmlBody()];
});

$fallas = 0;
$ver = function (string $que, bool $ok) use (&$fallas): void {
    echo ($ok ? '  OK    ' : '  FALLA ') . $que . "\n";
    if (!$ok) $fallas++;
};
$sql = fn(string $q, array $p = []) => $con->executeStatement($q, $p);
$hace = fn(string $cuanto): string => (new DateTimeImmutable($cuanto))->format('Y-m-d H:i:s');
// El interruptor «se encendió» hace una hora: lo de antes no se manda. Se pone antes de cada
// vuelta, no una sola vez: si el spui-telemetria de la PC corre con el correo apagado, borra esa
// marca cada minuto, y el semanal creía que su hora había pasado antes de encenderse (29/12/2026).
$encendidoHaceUnaHora = function () use ($cache): void {
    $cache->delete('spui.correo.encendido_desde');
    $cache->get('spui.correo.encendido_desde', fn() => (new DateTimeImmutable('-1 hour'))->format('c'));
};
$ciclo = function () use ($correo, $em, &$enviados, $encendidoHaceUnaHora): array {
    $enviados = []; $encendidoHaceUnaHora(); $em->clear(); $r = $correo->ciclo(); $em->clear(); return $r;
};
$aviso = function (string $titulo, string $nivel, string $abierto, string $categoria = 'conexion') use ($sql, $hace, $con): int {
    $sql("INSERT INTO aviso (tipo, clave, categoria, nivel, titulo, detalle, ruta, ruta_parametros, abierto_en)
          VALUES ('prueba_correo', ?, ?, ?, ?, 'Detalle de prueba.\nSegundo renglón.', 'spui_cms_reproductores_index', ?, ?)",
        [MARCA . bin2hex(random_bytes(4)), $categoria, $nivel, MARCA . ' ' . $titulo, json_encode(['q' => 'prueba']), $hace($abierto)]);
    return (int) $con->lastInsertId();
};

$filaAntes = $con->fetchAssociative('SELECT * FROM preferencia_notificacion WHERE usuario_id = ?', [$uid]);
$ultimoEnvio = (int) $con->fetchOne('SELECT COALESCE(MAX(id), 0) FROM envio_correo');
$fallaAntes = (bool) $con->fetchOne("SELECT 1 FROM aviso WHERE clave = 'correo_falla' AND cerrado_en IS NULL");
try {
    // El usuario con el correo activado hace 10 min, lo urgente sí, el diario hoy a una hora que ya pasó.
    $sql('DELETE FROM preferencia_notificacion WHERE usuario_id = ?', [$uid]);
    $hora = (new DateTimeImmutable('-2 minutes'))->format('H:i');
    // El semanal, apagado hasta su parte: un lunes a la mañana saldría en el primer ciclo.
    $sql("INSERT INTO preferencia_notificacion (usuario_id, anticipacion_dias, correo_activo, correo_activo_desde, correo_urgentes, diario_hora, diario_dias, semanal_activo, actualizado_en)
          VALUES (?, 7, 1, ?, 1, ?, 0, 0, NOW())", [$uid, $hace('-10 minutes'), $hora]);
    $encendidoHaceUnaHora();

    // 1. Lo urgente, en el momento.
    $viejo = $aviso('urgente de antes de activar el correo', 'urgente', '-20 minutes');
    $a1 = $aviso('se desconectó', 'urgente', '-1 minute');
    $at = $aviso('para revisar', 'atencion', '-1 minute');
    $r = $ciclo();
    $m = $enviados[0] ?? null;
    $ver('un urgente nuevo sale en un correo: «' . ($m['asunto'] ?? '') . '»', $r['urgentes'] === 1 && count($enviados) === 1
        && str_contains($m['asunto'], '[SPUI] Urgente: ' . MARCA . ' se desconectó'));
    $ver('  a la casilla de desarrollo, no a la del usuario', ($m['para'] ?? []) === ['prueba@spui.test']);
    $ver('  con el detalle completo y el enlace absoluto al panel', str_contains($m['html'] ?? '', 'Segundo renglón.')
        && str_contains($m['html'] ?? '', 'http://intranet/spui/reproductores?q=prueba'));
    $ver('  sin el de atención ni el que se abrió antes de activar el correo', !str_contains($m['html'] ?? '', 'para revisar')
        && !str_contains($m['html'] ?? '', 'de antes de activar'));
    $r = $ciclo();
    $ver('otra vuelta no lo repite', $r['urgentes'] === 0 && $enviados === []);
    $aviso('primero del lote', 'urgente', 'now');
    $aviso('segundo del lote', 'urgente', 'now');
    $r = $ciclo();
    $ver('dos urgentes del mismo ciclo van juntos: «' . ($enviados[0]['asunto'] ?? '') . '»', count($enviados) === 1 && ($enviados[0]['asunto'] ?? '') === '[SPUI] 2 avisos urgentes');
    $sql("UPDATE preferencia_notificacion SET categorias_correo = ? WHERE usuario_id = ?", [json_encode(['conexion' => false]), $uid]);
    $aviso('de un tipo apagado para el correo', 'urgente', 'now');
    $r = $ciclo();
    $ver('un tipo apagado para el correo no sale', $enviados === []);
    $sql("UPDATE preferencia_notificacion SET categorias_correo = NULL, correo_urgentes = 0 WHERE usuario_id = ?", [$uid]);
    $aviso('con lo urgente apagado', 'urgente', 'now');
    $r = $ciclo();
    $ver('con «Lo urgente, en el momento: No», no sale', $enviados === []);

    // 2. El reporte diario.
    $hoy = (int) date('N');
    $sql('UPDATE preferencia_notificacion SET diario_dias = ? WHERE usuario_id = ?', [127 & ~(1 << ($hoy - 1)), $uid]);
    $r = $ciclo();
    $ver('si hoy no es uno de sus días, el diario no sale', $r['diarios'] === 0);
    $sql('UPDATE preferencia_notificacion SET diario_dias = 127 WHERE usuario_id = ?', [$uid]);
    $r = $ciclo();
    $m = $enviados[0] ?? null;
    $ver('a su hora, sale el diario: «' . ($m['asunto'] ?? '') . '»', $r['diarios'] === 1 && str_starts_with($m['asunto'] ?? '', '[SPUI] Reporte del ' . date('d/m')));
    $ver('  con lo urgente, lo de atención y el estado de los reproductores', str_contains($m['html'] ?? '', MARCA . ' se desconectó')
        && str_contains($m['html'] ?? '', MARCA . ' para revisar') && str_contains($m['html'] ?? '', 'Reproductores'));
    $r = $ciclo();
    $ver('el mismo día no se repite', $r['diarios'] === 0);
    $sql('UPDATE preferencia_notificacion SET diario_hora = ? WHERE usuario_id = ?', [(new DateTimeImmutable('+5 minutes'))->format('H:i'), $uid]);
    $sql("DELETE FROM envio_correo WHERE id > ? AND tipo = 'diario'", [$ultimoEnvio]);
    $r = $ciclo();
    $ver('antes de su hora, no sale', $r['diarios'] === 0);
    $sql("UPDATE aviso SET cerrado_en = NOW() WHERE titulo LIKE ? AND cerrado_en IS NULL", [MARCA . '%']);
    $pref = $c->get('doctrine')->getManager('SPUI')->getRepository(SPUI\Entity\PreferenciaNotificacion::class)->findOneBy(['usuarioId' => $uid]);
    $datos = $correo->contenidoDiario($pref, new DateTimeImmutable());
    $ver('lo cerrado en las últimas 24 horas va en «lo que pasó»', count(array_filter($datos['pasado'], fn($f) => str_starts_with($f['titulo'], MARCA))) >= 5);


    // 3. El reporte semanal (etapa 9): una alerta con su historia y un escaneo de QR de la semana.
    $historialAlertas = (new ReflectionProperty(SPUI\Controller\Cms\AlertaCmsController::class, 'historialAlertas'))
        ->getValue($c->get(SPUI\Controller\Cms\AlertaCmsController::class));
    $alerta = (new SPUI\Entity\AlertaEmergencia())->setTitulo(MARCA . ' alerta de la semana')->setMensaje('Prueba')->setCreadoPorId(0)->activar();
    $em->persist($alerta);
    $historialAlertas->activada($alerta, 'prueba@spui.test');
    $em->flush();
    $alerta->desactivar();
    $historialAlertas->terminada($alerta, SPUI\Entity\ActivacionAlerta::DESACTIVADA);
    $em->flush();
    $idAlerta = $alerta->getId();
    $qrId = (int) $con->fetchOne('SELECT c.codigo_qr_id FROM contenido c WHERE c.codigo_qr_id IS NOT NULL LIMIT 1');
    if ($qrId) { $sql('INSERT INTO escaneo_qr (codigo_qr_id, en) VALUES (?, NOW())', [$qrId]); $escaneo = (int) $con->lastInsertId(); }
    $sql('UPDATE preferencia_notificacion SET semanal_activo = 1, semanal_dia = ?, semanal_hora = ? WHERE usuario_id = ?',
        [$hoy === 7 ? 1 : $hoy + 1, $hora, $uid]);
    $r = $ciclo();
    $ver('el semanal no sale si hoy no es su día', $r['semanales'] === 0);
    $sql('UPDATE preferencia_notificacion SET semanal_dia = ? WHERE usuario_id = ?', [$hoy, $uid]);
    // Uno abierto y uno silenciado: lo silenciado sale de los correos (Aviso::silenciar), también
    // de «Siguen abiertos» del semanal (29/12/2026: aparecía como abierto).
    $aviso('sigue abierto en la semana', 'atencion', '-1 hour');
    $silenciado = $aviso('silenciado en la semana', 'atencion', '-1 hour');
    $sql('UPDATE aviso SET silenciado_en = NOW(), silenciado_por_id = ?, silenciado_motivo = ? WHERE id = ?', [$uid, 'Prueba', $silenciado]);
    $r = $ciclo();
    $m = $enviados[0] ?? null;
    $ver('su día, a su hora, sale el semanal: «' . ($m['asunto'] ?? '') . '»', $r['semanales'] === 1 && str_starts_with($m['asunto'] ?? '', '[SPUI] Resumen semanal: del '));
    $ver('  con los reproductores, los avisos de la semana, las alertas y los QR', str_contains($m['html'] ?? '', 'Reproductores')
        && str_contains($m['html'] ?? '', 'Avisos de la semana') && str_contains($m['html'] ?? '', 'Escaneos de códigos QR'));
    $ver('  la alerta con quién la activó y cuánto duró', str_contains($m['html'] ?? '', MARCA . ' alerta de la semana')
        && str_contains($m['html'] ?? '', 'activada por prueba@spui.test') && str_contains($m['html'] ?? '', 'Se desactivó'));
    $ver('  «Siguen abiertos» trae lo abierto y no lo silenciado', str_contains($m['html'] ?? '', MARCA . ' sigue abierto en la semana')
        && !str_contains($m['html'] ?? '', MARCA . ' silenciado en la semana'));
    $ver('  y el escaneo de la semana', !$qrId || preg_match('/>\s*1\s*<\/td>/', $m['html'] ?? '') === 1);
    // El porcentaje con coma decimal, como el panel (31/12/2026: salía «99.8 %»). Con la
    // plantilla y un reproductor fijo al 99,8 %: el de la base suele dar un número redondo.
    $pref = $em->getRepository(SPUI\Entity\PreferenciaNotificacion::class)->findOneBy(['usuarioId' => $uid]);
    $datos = $correo->contenidoSemanal($pref, new DateTimeImmutable());
    $datos['reproductores'] = [['nombre' => 'prueba', 'conectado_ahora' => true, 'con_datos' => true, 'porcentaje' => 99.8,
        'conectado_texto' => '6 días 23 h', 'cortes' => 0, 'corte_mas_largo_texto' => '', 'reinicios_pedidos' => 0,
        'reinicios_ordenados' => 0, 'reinicios_inesperados' => 0, 'problemas_abiertos' => 0]];
    $twig = (new ReflectionProperty(Symfony\Bundle\FrameworkBundle\Controller\AbstractController::class, 'container'))
        ->getValue($ctrl)->get('twig');
    $ver('  el porcentaje con coma decimal («99,8 %»)',
        str_contains($twig->render('@SPUI/correo/semanal.html.twig', $datos), '99,8 % del tiempo conectado'));
    $r = $ciclo();
    $ver('la misma semana no se repite', $r['semanales'] === 0);
    $sql('UPDATE preferencia_notificacion SET semanal_activo = 0 WHERE usuario_id = ?', [$uid]);

    // 4. Errores: una copia del servicio con una casilla que no es un correo.
    $ref = new ReflectionClass($correo);
    $args = [];
    foreach ($ref->getConstructor()->getParameters() as $p) {
        $args[$p->getName()] = $p->getName() === 'casillaDesarrollo' ? 'esto no es un correo' : $ref->getProperty($p->getName())->getValue($correo);
    }
    $roto = $ref->newInstanceArgs($args);
    $sql('UPDATE preferencia_notificacion SET correo_urgentes = 1 WHERE usuario_id = ?', [$uid]);
    $aviso('que no se puede enviar', 'urgente', 'now');
    for ($i = 0; $i < 3; $i++) { $em->clear(); $r = $roto->ciclo(); }
    $e = $con->fetchAssociative("SELECT estado, intentos FROM envio_correo WHERE id > ? AND tipo = 'urgente' ORDER BY id DESC LIMIT 1", [$ultimoEnvio]);
    $ver('un envío que falla queda con su error y se reintenta hasta 3 veces', ($e['estado'] ?? '') === 'error' && (int) ($e['intentos'] ?? 0) === 3);
    $em->clear();
    $avisosSvc->revisar(null, [SPUI\Service\Avisos\CorreoFallaRevisor::TIPO]);
    $ver('con 3 fallos, se abre «No se pudieron enviar los correos de avisos» (Sistema)',
        (bool) $con->fetchOne("SELECT 1 FROM aviso WHERE clave = 'correo_falla' AND categoria = 'sistema' AND cerrado_en IS NULL"));
    $aviso('que sí sale', 'urgente', 'now');
    $ciclo();
    $em->clear();
    $avisosSvc->revisar(null, [SPUI\Service\Avisos\CorreoFallaRevisor::TIPO]);
    $ver('con el primer envío que sale bien, se cierra', !$con->fetchOne("SELECT 1 FROM aviso WHERE clave = 'correo_falla' AND cerrado_en IS NULL"));

    // 5. El interruptor apagado: el comando no manda nada.
    // El proceso hijo hereda el entorno: se apaga el interruptor sólo para él.
    putenv('SPUI_CORREO_ACTIVO=0');
    $salida = (string) shell_exec('cd ' . escapeshellarg(SPUI_RAIZ_MONOREPO) . ' && php bin/console spui:correo:enviar --id=spui 2>&1');
    putenv('SPUI_CORREO_ACTIVO=1');
    $ver('con SPUI_CORREO_ACTIVO apagado, el comando no manda nada', str_contains($salida, 'desactivado'));
    // 6. Un MAILER_DSN que no sirve no tumba nada (23/12/2026: tumbaba el daemon en la VM).
    putenv('MAILER_DSN=nada://x');
    $daemon = (string) shell_exec('cd ' . escapeshellarg(SPUI_RAIZ_MONOREPO) . ' && php bin/console spui:mqtt:subscribe --help --id=spui 2>&1');
    putenv('SPUI_CORREO_ACTIVO=1');
    $comando = (string) shell_exec('cd ' . escapeshellarg(SPUI_RAIZ_MONOREPO) . ' && php bin/console spui:correo:enviar --id=spui 2>&1');
    putenv('MAILER_DSN=null://null');
    $ver('con un MAILER_DSN que no sirve, el daemon arranca igual', str_contains($daemon, 'Usage') && !str_contains($daemon, 'scheme is not supported'));
    $ver('  y el envío falla sin romper: queda como error', !str_contains($comando, 'scheme is not supported') || str_contains($comando, 'con error'));
} finally {
    $sql("DELETE FROM aviso WHERE titulo LIKE ?", [MARCA . '%']);
    if (!$fallaAntes) {
        $sql("DELETE FROM aviso WHERE clave = 'correo_falla'");
    }
    $sql('DELETE FROM envio_correo WHERE id > ?', [$ultimoEnvio]);
    $sql('DELETE FROM alerta_emergencia WHERE titulo LIKE ?', [MARCA . '%']);
    if (!empty($escaneo)) { $sql('DELETE FROM escaneo_qr WHERE id = ?', [$escaneo]); }
    $sql('DELETE FROM preferencia_notificacion WHERE usuario_id = ?', [$uid]);
    if ($filaAntes !== false) {
        $sql('INSERT INTO preferencia_notificacion (' . implode(', ', array_keys($filaAntes)) . ') VALUES (' . implode(', ', array_fill(0, count($filaAntes), '?')) . ')', array_values($filaAntes));
    }
    $cache->delete('spui.correo.encendido_desde');
    printf("\nCorreo: %d falla(s).\n", $fallas);
}
exit($fallas ? 1 : 0);
