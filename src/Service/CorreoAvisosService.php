<?php

declare(strict_types=1);

namespace SPUI\Service;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use Shared\Entity\User;
use SPUI\Entity\Aviso;
use SPUI\Entity\EnvioCorreo;
use SPUI\Entity\PreferenciaNotificacion;
use SPUI\Enum\EstadoConexion;
use SPUI\Repository\ActivacionAlertaRepository;
use SPUI\Repository\AvisoRepository;
use SPUI\Repository\CodigoQrRepository;
use SPUI\Repository\EnvioCorreoRepository;
use SPUI\Repository\PreferenciaNotificacionRepository;
use SPUI\Repository\ReproductorRepository;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * El correo de avisos (diciembre 2026, etapa 8; diseño de Mateo del 23/12):
 *
 *   - **lo urgente, en el momento:** los avisos urgentes que se abren, de los
 *     tipos y edificios que eligió cada uno; los de un mismo ciclo, en un
 *     solo correo;
 *   - **el reporte diario**, a la hora y los días que elige cada uno, aunque
 *     no haya nada («todo en orden»), con el estado de los reproductores.
 *
 * Lo llama spui:mqtt:subscribe después de revisar los avisos. Sólo a quien
 * activó «Recibir correos», y sólo con el interruptor general encendido
 * (SPUI_CORREO_ACTIVO): apagado no sale nada ni se acumula, y al encenderlo
 * no sale lo que se abrió antes. Cada envío queda en EnvioCorreo (no se
 * repite aunque el proceso se reinicie; un error se reintenta hasta 3 veces).
 */
final class CorreoAvisosService
{
    /** Desde cuándo está encendido el interruptor: lo de antes no se manda. */
    private const CACHE_ENCENDIDO = 'spui.correo.encendido_desde';
    private const DIAS = [1 => 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado', 'domingo'];

    public function __construct(
        private readonly ManagerRegistry $doctrine,
        // Un closure y no el mailer: Symfony lo arma con MAILER_DSN, y si esa
        // variable falta o no sirve, el error saltaba al crear este servicio y
        // tumbaba spui:mqtt:subscribe entero (23/12/2026, en la VM). Así el
        // problema queda en el envío: al log, a envio_correo y, a los 3
        // intentos, al aviso «No se pudieron enviar los correos de avisos».
        /** @var \Closure(): MailerInterface */
        #[AutowireServiceClosure(MailerInterface::class)]
        private readonly \Closure $mailer,
        private readonly LoggerInterface $logger,
        private readonly PreferenciasService $preferencias,
        private readonly PreferenciaNotificacionRepository $prefRepo,
        private readonly AvisoRepository $avisos,
        private readonly ReproductorRepository $reproductores,
        private readonly EnvioCorreoRepository $envios,
        private readonly UrlGeneratorInterface $router,
        private readonly CacheInterface $cache,
        private readonly RoleHierarchyInterface $roles,
        private readonly HistorialReproductorService $historial,
        private readonly ActivacionAlertaRepository $activaciones,
        private readonly CodigoQrRepository $codigosQr,
        #[Autowire(service: 'doctrine.orm.Shared_entity_manager')]
        private readonly EntityManagerInterface $shared,
        #[Autowire('%env(bool:default:spui_correo_activo_default:SPUI_CORREO_ACTIVO)%')]
        private readonly bool $activo,
        #[Autowire('%env(default:spui_correo_remitente_default:SPUI_CORREO_REMITENTE)%')]
        private readonly string $remitente,
        #[Autowire('%env(default:spui_correo_desarrollo_default:SPUI_CORREO_DESARROLLO)%')]
        private readonly string $casillaDesarrollo,
        #[Autowire('%kernel.environment%')]
        private readonly string $entorno,
        #[Autowire('%env(int:default:spui_umbral_conexion_default:SPUI_UMBRAL_CONEXION_SEG)%')]
        private readonly int $umbralConexionSeg,
    ) {
    }

    /** Si el interruptor general está encendido en este servidor. */
    public function activo(): bool
    {
        return $this->activo;
    }

    /**
     * Una vuelta: lo urgente nuevo y los reportes diarios que tocan.
     *
     * @return array{urgentes: int, diarios: int, semanales: int, errores: int} cuántos correos salieron y cuántos fallaron
     */
    public function ciclo(?DateTimeImmutable $ahora = null): array
    {
        $ahora ??= new DateTimeImmutable();
        $r = ['urgentes' => 0, 'diarios' => 0, 'semanales' => 0, 'errores' => 0];
        if (!$this->activo) {
            $this->cache->delete(self::CACHE_ENCENDIDO);
            $this->logger->info('SPUI: correo desactivado (SPUI_CORREO_ACTIVO).');
            return $r;
        }
        $encendido = new DateTimeImmutable($this->cache->get(self::CACHE_ENCENDIDO, static fn() => $ahora->format('c')));
        $abiertos = $this->avisos->visibles();
        foreach ($this->prefRepo->findBy(['correoActivo' => true]) as $pref) {
            $destino = $this->destinatario($pref->getUsuarioId());
            if ($destino === null) {
                continue;
            }
            $desde = max($encendido, $pref->getCorreoActivoDesde() ?? $encendido);
            if ($pref->isCorreoUrgentes()) {
                $ok = $this->urgentes($pref, $destino, $desde, $abiertos);
                $r[$ok === true ? 'urgentes' : 'errores'] += $ok === null ? 0 : 1;
            }
            $ok = $this->diarioSiToca($pref, $destino, $desde, $ahora);
            $r[$ok === true ? 'diarios' : 'errores'] += $ok === null ? 0 : 1;
            $ok = $this->semanalSiToca($pref, $destino, $desde, $ahora);
            $r[$ok === true ? 'semanales' : 'errores'] += $ok === null ? 0 : 1;
        }
        return $r;
    }

    /**
     * Lo que lleva el reporte diario de un usuario: lo abierto que requiere
     * atención, lo que vence, lo que pasó en las últimas 24 horas y el estado
     * de los reproductores, todo filtrado por sus tipos y edificios.
     *
     * @return array<string, mixed>
     */
    public function contenidoDiario(PreferenciaNotificacion $pref, DateTimeImmutable $ahora): array
    {
        $paraEl = fn(Aviso $a): bool => $this->preferencias->visiblePara($a, $pref) && $pref->verEnCorreo($a->getCategoria());
        $abiertos = array_values(array_filter($this->avisos->visibles(), $paraEl));
        $vence = array_values(array_filter($abiertos, static fn(Aviso $a) => $a->getVenceEn() !== null));
        usort($vence, static fn(Aviso $x, Aviso $y) => $x->getVenceEn() <=> $y->getVenceEn());
        $sinFecha = array_filter($abiertos, static fn(Aviso $a) => $a->getVenceEn() === null);
        $urgentes = array_values(array_filter($sinFecha, static fn(Aviso $a) => $a->esUrgente()));
        $atencion = array_values(array_filter($sinFecha, static fn(Aviso $a) => $a->getNivel() === 'atencion'));
        $pasado = array_values(array_filter($this->avisos->cerradosDesde($ahora->modify('-24 hours')), $paraEl));

        $conectados = [];
        $desconectados = [];
        foreach ($this->reproductores->findAll() as $rep) {
            $edificio = null;
            foreach ($rep->getPantallas() as $p) {
                $edificio = $p->getUbicacion()->getEdificio()->getId();
                break;
            }
            if ($edificio !== null && !$pref->todosLosEdificios() && !in_array($edificio, $pref->getAmbitoEdificios(), true)) {
                continue;
            }
            $estado = $rep->estadoCalculado($this->umbralConexionSeg);
            if ($estado === EstadoConexion::Conectado) {
                $conectados[] = $rep->getHostname();
            } else {
                $desconectados[] = ['nombre' => $rep->getHostname(),
                    'desde' => $estado === EstadoConexion::SinRegistrar ? null : $rep->getUltimoHeartbeat()];
            }
        }

        return [
            'fecha'          => self::DIAS[(int) $ahora->format('N')] . ' ' . $ahora->format('d/m/Y'),
            'urgentes'       => $this->filas($urgentes),
            'atencion'       => $this->filas($atencion),
            'vence'          => $this->filas($vence),
            'pasado'         => $this->filas($pasado),
            'todo_en_orden'  => $urgentes === [] && $atencion === [] && $vence === [],
            'conectados'     => $conectados,
            'desconectados'  => $desconectados,
            'url_avisos'     => $this->router->generate('spui_cms_avisos_index', [], UrlGeneratorInterface::ABSOLUTE_URL),
            'url_ajustes'    => $this->router->generate('spui_cms_notificaciones', [], UrlGeneratorInterface::ABSOLUTE_URL),
        ];
    }

    /**
     * El reporte semanal (etapa 9): cómo anduvo la red en los últimos 7 días,
     * en los edificios del usuario. Por reproductor, el mismo resumen que el
     * cuadro de su Historial (HistorialReproductorService::resumen(): tiempo
     * conectado, cortes y reinicios); los avisos de la semana, de sus tipos;
     * las alertas que estuvieron activas, quién las activó y cuánto duraron;
     * y los escaneos de cada QR.
     *
     * @return array<string, mixed>
     */
    public function contenidoSemanal(PreferenciaNotificacion $pref, DateTimeImmutable $ahora): array
    {
        $desde = $ahora->modify('-7 days');
        $reproductores = [];
        foreach ($this->reproductores->findAll() as $rep) {
            $edificio = null;
            foreach ($rep->getPantallas() as $p) {
                $edificio = $p->getUbicacion()->getEdificio()->getId();
                break;
            }
            if ($edificio !== null && !$pref->todosLosEdificios() && !in_array($edificio, $pref->getAmbitoEdificios(), true)) {
                continue;
            }
            $conectado = $rep->estadoCalculado($this->umbralConexionSeg) === EstadoConexion::Conectado;
            $reproductores[] = ['nombre' => $rep->getHostname(), 'conectado_ahora' => $conectado]
                + $this->historial->resumen($rep, $desde, $ahora, $conectado);
        }
        usort($reproductores, static fn(array $x, array $y) => [$x['porcentaje'] ?? 101, $x['nombre']] <=> [$y['porcentaje'] ?? 101, $y['nombre']]);

        $paraEl = fn(Aviso $a): bool => $this->preferencias->visiblePara($a, $pref) && $pref->verEnCorreo($a->getCategoria());
        $avisos = array_values(array_filter($this->avisos->abiertosDesde($desde), $paraEl));
        $cerrados = array_values(array_filter($avisos, static fn(Aviso $a) => $a->getCerradoEn() !== null));
        // Lo silenciado sale de los correos (Aviso::silenciar), también de acá: aparecía
        // como abierto (29/12/2026). En los números de la semana cuenta igual, porque pasó.
        $siguen = array_values(array_filter($avisos, static fn(Aviso $a) => $a->getCerradoEn() === null
            && !$a->estaSilenciado() && $a->getNivel() !== 'informativo'));
        $porNivel = ['urgente' => 0, 'atencion' => 0, 'informativo' => 0];
        foreach ($avisos as $a) {
            $porNivel[$a->getNivel()] = ($porNivel[$a->getNivel()] ?? 0) + 1;
        }
        $promedio = $cerrados === [] ? null
            : (int) round(array_sum(array_map(static fn(Aviso $a) => $a->duracionSeg(), $cerrados)) / count($cerrados));

        $alertas = array_map(static fn($act) => [
            'titulo'   => $act->getAlerta()->getTitulo(),
            'desde'    => $act->getActivadaEn(),
            'por'      => $act->getActivadaPor(),
            'hasta'    => $act->getTerminadaEn(),
            'como'     => $act->getComoTermino(),
            'duracion' => HistorialReproductorService::duracion(max(0, ($act->getTerminadaEn() ?? $ahora)->getTimestamp() - $act->getActivadaEn()->getTimestamp())),
        ], $this->activaciones->enElPeriodo($desde, $ahora));

        return [
            'desde'          => $desde,
            'hasta'          => $ahora,
            'reproductores'  => $reproductores,
            'avisos_total'   => count($avisos),
            'avisos_nivel'   => $porNivel,
            'avisos_cerrados' => count($cerrados),
            'avisos_promedio' => $promedio === null ? null : HistorialReproductorService::duracion($promedio),
            'siguen'         => $this->filas($siguen),
            'alertas'        => $alertas,
            'qr'             => $this->codigosQr->escaneosDesde($desde),
            'url_avisos'     => $this->router->generate('spui_cms_avisos_index', ['estado' => 'todos'], UrlGeneratorInterface::ABSOLUTE_URL),
            'url_ajustes'    => $this->router->generate('spui_cms_notificaciones', [], UrlGeneratorInterface::ABSOLUTE_URL),
        ];
    }

    // ────────────────────────────────────────────────────────────────────────

    /**
     * Lo urgente que se abrió desde $desde y todavía no le llegó (o falló y
     * se puede reintentar), en un solo correo.
     *
     * @param list<Aviso> $abiertos
     * @return bool|null true si salió, false si falló, null si no había nada
     */
    private function urgentes(PreferenciaNotificacion $pref, string $destino, DateTimeImmutable $desde, array $abiertos): ?bool
    {
        $uid = $pref->getUsuarioId();
        $lote = [];
        foreach ($abiertos as $a) {
            if (!$a->esUrgente() || $a->getAbiertoEn() < $desde
                || !$this->preferencias->visiblePara($a, $pref) || !$pref->verEnCorreo($a->getCategoria())) {
                continue;
            }
            $envio = $this->envios->de($uid, EnvioCorreo::URGENTE, 'aviso:' . $a->getId());
            if ($envio !== null && !$envio->puedeReintentar()) {
                continue;
            }
            $lote[] = [$a, $envio ?? new EnvioCorreo($uid, EnvioCorreo::URGENTE, 'aviso:' . $a->getId())];
        }
        if ($lote === []) {
            return null;
        }
        $avisos = array_column($lote, 0);
        $asunto = count($avisos) === 1 ? '[SPUI] Urgente: ' . $avisos[0]->getTitulo() : '[SPUI] ' . count($avisos) . ' avisos urgentes';
        $error = $this->enviar($destino, $asunto, 'urgente.html.twig', [
            'avisos'      => $this->filas($avisos),
            'url_avisos'  => $this->router->generate('spui_cms_avisos_index', [], UrlGeneratorInterface::ABSOLUTE_URL),
            'url_ajustes' => $this->router->generate('spui_cms_notificaciones', [], UrlGeneratorInterface::ABSOLUTE_URL),
        ]);
        $this->anotar(array_column($lote, 1), $error);
        return $error === null;
    }

    /** @return bool|null true si salió, false si falló, null si hoy no le toca o ya salió */
    private function diarioSiToca(PreferenciaNotificacion $pref, string $destino, DateTimeImmutable $desde, DateTimeImmutable $ahora): ?bool
    {
        if (!$pref->tocaDiarioEl((int) $ahora->format('N'))) {
            return null;
        }
        [$h, $m] = array_map('intval', explode(':', $pref->getDiarioHora()));
        $programado = $ahora->setTime($h, $m);
        // Antes de su hora, no; y si activó el correo (o se encendió el
        // interruptor) después de su hora, el de hoy no: empieza mañana.
        if ($ahora < $programado || $programado < $desde) {
            return null;
        }
        $uid = $pref->getUsuarioId();
        $envio = $this->envios->de($uid, EnvioCorreo::DIARIO, $ahora->format('Y-m-d'));
        if ($envio !== null && !$envio->puedeReintentar()) {
            return null;
        }
        $datos = $this->contenidoDiario($pref, $ahora);
        $error = $this->enviar($destino, $this->asuntoDiario($datos, $ahora), 'diario.html.twig', $datos);
        $this->anotar([$envio ?? new EnvioCorreo($uid, EnvioCorreo::DIARIO, $ahora->format('Y-m-d'))], $error);
        return $error === null;
    }

    /** @return bool|null true si salió, false si falló, null si esta semana no le toca o ya salió */
    private function semanalSiToca(PreferenciaNotificacion $pref, string $destino, DateTimeImmutable $desde, DateTimeImmutable $ahora): ?bool
    {
        if (!$pref->isSemanalActivo() || (int) $ahora->format('N') !== $pref->getSemanalDia()) {
            return null;
        }
        [$h, $m] = array_map('intval', explode(':', $pref->getSemanalHora()));
        $programado = $ahora->setTime($h, $m);
        if ($ahora < $programado || $programado < $desde) {
            return null;
        }
        $uid = $pref->getUsuarioId();
        $semana = $ahora->format('o-\WW');
        $envio = $this->envios->de($uid, EnvioCorreo::SEMANAL, $semana);
        if ($envio !== null && !$envio->puedeReintentar()) {
            return null;
        }
        $datos = $this->contenidoSemanal($pref, $ahora);
        $asunto = '[SPUI] Resumen semanal: del ' . $datos['desde']->format('d/m') . ' al ' . $ahora->format('d/m');
        $error = $this->enviar($destino, $asunto, 'semanal.html.twig', $datos);
        $this->anotar([$envio ?? new EnvioCorreo($uid, EnvioCorreo::SEMANAL, $semana)], $error);
        return $error === null;
    }

    /** @param array<string, mixed> $datos */
    private function asuntoDiario(array $datos, DateTimeImmutable $ahora): string
    {
        $fecha = $ahora->format('d/m');
        if ($datos['todo_en_orden']) {
            return '[SPUI] Reporte del ' . $fecha . ': todo en orden';
        }
        $partes = [];
        if ($n = count($datos['urgentes'])) { $partes[] = $n . ($n === 1 ? ' urgente' : ' urgentes'); }
        if ($n = count($datos['atencion'])) { $partes[] = $n . ' para revisar'; }
        if ($n = count($datos['vence'])) { $partes[] = $n . ($n === 1 ? ' vencimiento' : ' vencimientos'); }
        return '[SPUI] Reporte del ' . $fecha . ': ' . implode(', ', $partes);
    }

    /**
     * Lo que muestran las plantillas de cada aviso, con su enlace absoluto
     * (SPUI_URL_PUBLICA: el correo sale del proceso, sin pedido web).
     *
     * @param list<Aviso> $avisos
     * @return list<array<string, mixed>>
     */
    private function filas(array $avisos): array
    {
        return array_map(function (Aviso $a): array {
            $url = $this->router->generate('spui_cms_avisos_index', [], UrlGeneratorInterface::ABSOLUTE_URL);
            if ($a->getRuta() !== null) {
                try {
                    $url = $this->router->generate($a->getRuta(), $a->getRutaParametros(), UrlGeneratorInterface::ABSOLUTE_URL);
                } catch (\Throwable) {
                    // Una ruta que ya no existe: queda el enlace a Avisos.
                }
            }
            return [
                'titulo'   => $a->getTitulo(),
                'detalle'  => array_values(array_filter(explode("\n", (string) $a->getDetalle()))),
                'nivel'    => $a->getNivel(),
                'abierto'  => $a->getAbiertoEn(),
                'cerrado'  => $a->getCerradoEn(),
                'duracion' => $a->duracionTexto(),
                'url'      => $url,
            ];
        }, $avisos);
    }

    /**
     * El correo de la intranet de ese usuario, si todavía tiene acceso a SPUI
     * (ROLE_SPUI o ROLE_SUPERADMIN, con la jerarquía de roles: lo mismo que
     * pide security.yaml para /spui). En desarrollo, siempre la casilla de
     * SPUI_CORREO_DESARROLLO, y sin ella no sale nada.
     */
    private function destinatario(int $usuarioId): ?string
    {
        $usuario = $this->shared->find(User::class, $usuarioId);
        $email = $usuario?->getEmail();
        if ($email === null || $email === '') {
            return null;
        }
        $alcanzables = $this->roles->getReachableRoleNames($usuario->getRoles());
        if (!in_array('ROLE_SPUI', $alcanzables, true) && !in_array('ROLE_SUPERADMIN', $alcanzables, true)) {
            return null;
        }
        if ($this->entorno === 'dev') {
            if ($this->casillaDesarrollo === '') {
                $this->logger->info('SPUI: en desarrollo, sin SPUI_CORREO_DESARROLLO no sale correo.');
                return null;
            }
            return $this->casillaDesarrollo;
        }
        return $email;
    }

    /**
     * @param array<string, mixed> $contexto
     * @return string|null null si salió; si no, el error (al log y a EnvioCorreo)
     */
    private function enviar(string $destino, string $asunto, string $plantilla, array $contexto): ?string
    {
        try {
            ($this->mailer)()->send((new TemplatedEmail())
                ->from(new Address($this->remitente, 'SPUI · UNRaf'))
                ->to($destino)
                ->subject($asunto)
                ->htmlTemplate('@SPUI/correo/' . $plantilla)
                ->context($contexto));
            $this->logger->info('SPUI: correo enviado: {asunto}', ['asunto' => $asunto]);
            return null;
        } catch (\Throwable $e) {
            $this->logger->error('SPUI: no se pudo enviar un correo: {msg}', ['msg' => $e->getMessage(), 'asunto' => $asunto]);
            return $e->getMessage();
        }
    }

    /** @param list<EnvioCorreo> $envios */
    private function anotar(array $envios, ?string $error): void
    {
        $em = $this->doctrine->getManager('SPUI');
        foreach ($envios as $envio) {
            $error === null ? $envio->marcarEnviado() : $envio->marcarError($error);
            $em->persist($envio);
        }
        $em->flush();
    }
}
