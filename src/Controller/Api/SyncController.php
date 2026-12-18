<?php

declare(strict_types=1);

namespace SPUI\Controller\Api;

use DateTimeImmutable;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use SPUI\Entity\AlertaEmergencia;
use SPUI\Entity\CronogramaItem;
use SPUI\Entity\Pantalla;
use SPUI\Entity\PlaylistItem;
use SPUI\Entity\Playlist;
use SPUI\Entity\Programacion;
use SPUI\Entity\ProgramacionEnergetica;
use SPUI\Enum\EstadoConexion;
use SPUI\Enum\PlantillaPantalla;
use SPUI\Enum\TipoContenido;
use SPUI\Repository\AlertaEmergenciaRepository;
use SPUI\Repository\CronogramaItemRepository;
use SPUI\Repository\ProgramacionEnergeticaRepository;
use SPUI\Repository\ProgramacionRepository;
use SPUI\Service\ConexionPublisherService;
use SPUI\Service\HistorialReproductorService;
use SPUI\Service\HorarioProgramacionService;
use SPUI\Service\ReinicioRemotoService;
use SPUI\Service\MediaStorageService;
use SPUI\Service\PantallaTvService;
use SPUI\Service\MqttSecurityService;
use SPUI\Service\ReproductorAuthService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Endpoints consumidos exclusivamente por los reproductores Raspberry Pi.
 * Auth: header X-Api-Key con la raw API key generada al registrar el reproductor.
 */
#[Route('/api/spui/reproductores')]
class SyncController extends AbstractController
{
    public function __construct(
        private readonly ReproductorAuthService $authService,
        private readonly ProgramacionRepository $progRepo,
        private readonly AlertaEmergenciaRepository $alertaRepo,
        private readonly CronogramaItemRepository $cronogramaItemRepo,
        private readonly ProgramacionEnergeticaRepository $energiaRepo,
        private readonly ManagerRegistry $doctrine,
        private readonly MediaStorageService $media,
        private readonly RateLimiterFactory $spuiReproductorSyncLimiter,
        private readonly RateLimiterFactory $spuiReproductorHeartbeatLimiter,
        private readonly LoggerInterface $logger,
        private readonly ConexionPublisherService $conexionPublisher,
        private readonly MqttSecurityService $mqttSeguridad,
        private readonly PantallaTvService $tv,
        private readonly HorarioProgramacionService $horario,
        private readonly HistorialReproductorService $historial,
        private readonly RateLimiterFactory $spuiReproductorEventosLimiter,
        private readonly ReinicioRemotoService $reinicio,
        #[Autowire('%env(int:default:spui_umbral_conexion_default:SPUI_UMBRAL_CONEXION_SEG)%')]
        private readonly int $umbralConexionSeg,
    ) {}

    /**
     * El Pi llama a este endpoint al arrancar y cada N minutos.
     * Recibe: programación vigente por pantalla + playlist fallback + alerta activa.
     */
    #[Route('/sync', name: 'spui_reproductores_sync', methods: ['POST'])]
    public function sync(Request $request): JsonResponse
    {
        $reproductor = $this->authService->autenticar($request);
        if ($reproductor === null) {
            return $this->json(['error' => 'Autenticación requerida. Enviá X-Api-Key en el header.'], Response::HTTP_UNAUTHORIZED);
        }

        $limiter = $this->spuiReproductorSyncLimiter->create('reproductor_sync_' . $reproductor->getId());
        $limit   = $limiter->consume();
        if (!$limit->isAccepted()) {
            return $this->json(
                ['error' => 'Demasiadas solicitudes de sync. Esperá antes de volver a sincronizar.'],
                Response::HTTP_TOO_MANY_REQUESTS,
                ['Retry-After' => $limit->getRetryAfter()->getTimestamp() - time()],
            );
        }

        // Permisos MQTT por equipo: los reproductores que ya existían pasan
        // solos a su rol propio en el próximo sync (cacheado una hora; no
        // frena el sync aunque el broker esté caído).
        $this->mqttSeguridad->asegurarPermisos($reproductor);

        $ahora = new DateTimeImmutable();

        // La expiración ya se filtra en la consulta; este chequeo queda como
        // red de seguridad por si la alerta venció entre la consulta y acá.
        $alerta = $this->alertaRepo->findActivaConMayorPrioridad();
        if ($alerta !== null && $alerta->haExpirado()) {
            $alerta = null;
        }

        // Una alerta dirigida sólo se le entrega al reproductor si alguna de
        // sus pantallas está entre las destinatarias. Las globales van a todos.
        if ($alerta !== null && !$alerta->esGlobal()) {
            $esDestinatario = false;
            foreach ($reproductor->getPantallas() as $pantalla) {
                if ($alerta->getPantallas()->contains($pantalla)) {
                    $esDestinatario = true;
                    break;
                }
            }
            if (!$esDestinatario) {
                $alerta = null;
            }
        }

        // Para cada pantalla del reproductor, resolver programación + fallback
        $pantallasData = [];
        $proximoCambio = null;
        foreach ($reproductor->getPantallas() as $pantalla) {
            $vigentes     = $this->progRepo->findVigentesParaPantalla($pantalla);
            $progActiva   = $this->resolverProgramacionActiva($vigentes, $ahora);

            // Si la playlist de la regla no tiene nada que mostrar (todos sus
            // contenidos archivados o vencidos), la pantalla cae a su playlist
            // de respaldo, como si no hubiera regla, y no a la pantalla de espera.
            $playlist = $progActiva?->getPlaylist();
            if (($playlist === null || $playlist->getItemsVigentes($ahora) === []) && $pantalla->getPlaylistFallback() !== null) {
                $playlist = $pantalla->getPlaylistFallback();
            }
            $playlistData = $playlist !== null ? $this->serializePlaylist($playlist, $request, $ahora) : null;

            // El próximo cambio también es el vencimiento de un ítem de lo que
            // se va a mostrar (un QR con "Vence el"): la Pi vuelve a preguntar
            // a esa hora y el ítem deja de viajar (diciembre 2026).
            $cambio        = $this->horario->proximoCambio($vigentes, $ahora, $playlist?->getItemsVigentes($ahora) ?? []);
            $proximoCambio = $proximoCambio === null || $cambio < $proximoCambio ? $cambio : $proximoCambio;

            $pantallasData[] = [
                'id'                  => $pantalla->getId(),
                'nombre'              => $pantalla->getNombre(),
                // El pie de la plantilla institucional: dónde está la pantalla.
                'lugar'               => $this->lugar($pantalla),
                'programacion_activa' => $progActiva !== null ? $this->serializeProgMeta($progActiva) : null,
                'playlist'            => $playlistData,
                // CU-11: horario energético semanal. Lista vacía = sin gestión de
                // energía; el nodo deja la pantalla siempre encendida.
                'energia'             => $this->serializeEnergia($pantalla),
                // Volumen por pantalla, de 0 a 100, relativo al del TV
                // (diciembre 2026): la Pi lo aplica a los videos y, el de
                // alertas, al sonido y al video de una alerta.
                'audio'               => [
                    'contenido' => $pantalla->getVolumenContenido(),
                    'alertas'   => $pantalla->getVolumenAlertas(),
                ],
            ];
        }

        // Se registra para mostrarlo en el CMS (último y próximo sync).
        $reproductor->registrarSync($ahora);
        $this->doctrine->getManager('SPUI')->flush();

        return $this->json([
            'reproductor_id'    => $reproductor->getId(),
            'pantallas'         => $pantallasData,
            'alerta_emergencia' => $alerta !== null ? $this->serializeAlerta($alerta, $request) : null,
            'servidor_ts'       => $ahora->format('c'),
            // Desde qué hora el tema "Automático" es claro y desde cuál oscuro.
            'tema_horario'      => $this->tv->horarioTema(),
            // Cada cuánto tiene que volver a sincronizar por su cuenta: lo
            // configura el operador por reproductor (en minutos) y la Pi lo usa
            // en vez del SPUI_SYNC_INTERVAL de su spui.env.
            'proxima_sync_seg'  => $reproductor->getIntervaloSyncMin() * 60,
            // Cuántos segundos faltan para que empiece o termine una regla de
            // Programación de esta pantalla (o para la medianoche): si es antes
            // del intervalo, la Pi vuelve a sincronizar justo ahí, así el cambio
            // entra a horario y no con el atraso del intervalo (15/12/2026). Un
            // segundo de margen: a esa hora el CMS ya resuelve la regla nueva.
            'proximo_cambio_seg' => $proximoCambio !== null ? $this->horario->segundosHasta($proximoCambio, $ahora) + 1 : null,
        ]);
    }

    /**
     * El Pi llama cada 60s para confirmar que sigue vivo.
     */
    #[Route('/heartbeat', name: 'spui_reproductores_heartbeat', methods: ['POST'])]
    public function heartbeat(Request $request): JsonResponse
    {
        $reproductor = $this->authService->autenticar($request);
        if ($reproductor === null) {
            return $this->json(['error' => 'Autenticación requerida. Enviá X-Api-Key en el header.'], Response::HTTP_UNAUTHORIZED);
        }

        $limiter = $this->spuiReproductorHeartbeatLimiter->create('reproductor_hb_' . $reproductor->getId());
        $limit   = $limiter->consume();
        if (!$limit->isAccepted()) {
            return $this->json(
                ['error' => 'Demasiados heartbeats. El reproductor ya está registrado como activo.'],
                Response::HTTP_TOO_MANY_REQUESTS,
                ['Retry-After' => $limit->getRetryAfter()->getTimestamp() - time()],
            );
        }

        // Si venía desconectado (o nunca se había reportado), este heartbeat
        // es la vuelta: hay que avisarle al panel. Se mira ANTES de registrar,
        // con el mismo cálculo que usa el bloqueo de acciones.
        $volvio = $reproductor->estadoCalculado($this->umbralConexionSeg) !== EstadoConexion::Conectado;
        if ($volvio) {
            // Al Historial, con cuánto estuvo sin señal (se mira antes de pisarla).
            $this->historial->conexion($reproductor, true, $reproductor->getUltimoHeartbeat());
        }

        $reproductor->registrarHeartbeat();

        // El reproductor informa acá los problemas que detecta por su cuenta
        // (por ejemplo, que no encuentra el entorno gráfico y no puede mostrar
        // nada en pantalla). Se guardan para que el operador los vea en el
        // panel: un equipo puede estar conectado y sincronizando y aun así no
        // estar mostrando nada, y eso no puede pasar inadvertido.
        $body = json_decode($request->getContent() ?: '[]', true);
        if (is_array($body) && array_key_exists('diagnostico', $body)) {
            $problemas = is_array($body['diagnostico']) ? $body['diagnostico'] : [];
            // Se acotan longitud y cantidad: el texto viene de un cliente y
            // termina renderizado en el panel.
            $problemas = array_slice(
                array_map(fn($p) => mb_substr((string) $p, 0, 300), $problemas),
                0,
                10,
            );
            $reproductor->setDiagnostico($problemas);

            if ($problemas !== []) {
                $this->logger->warning(
                    'SPUI: el reproductor {hostname} reporta {n} problema(s): {detalle}',
                    [
                        'hostname' => $reproductor->getHostname(),
                        'n'        => count($problemas),
                        'detalle'  => implode(' | ', $problemas),
                    ],
                );
            }
        }

        // Un reinicio que volvió hace un minuto: con este diagnóstico se
        // compara antes y después (ReinicioRemotoService).
        $reinicioCerrado = $this->reinicio->alHeartbeat($reproductor);

        $this->doctrine->getManager('SPUI')->flush();

        if ($reinicioCerrado) {
            $this->historial->avisar([$reproductor->getId()]);
        }

        // Después del flush, no antes: el aviso hace que el navegador vuelva a
        // pedir la tabla, y tiene que encontrar el heartbeat ya grabado.
        if ($volvio) {
            $this->conexionPublisher->avisar([$reproductor->getId()], ConexionPublisherService::CONECTADO);
            $this->historial->avisar([$reproductor->getId()]);
        }

        return $this->json([
            'ok'          => true,
            'servidor_ts' => (new DateTimeImmutable())->format('c'),
        ]);
    }

    /**
     * Lo que le pasó a la Pi, para su Historial (diciembre 2026): un lote de
     * eventos que anotó por su cuenta (spui/eventos.py) y que manda con el
     * hilo del heartbeat, también los que juntó mientras no tenía red. Va acá,
     * junto a sync y heartbeat, para no sumar otro controller de API.
     *
     * Recibe {"eventos": [{uid, tipo, nivel, mensaje, datos, ocurrido_en,
     * hora_aproximada}, ...]} y responde {"recibidos": [uid, ...]}: los que
     * la Pi puede borrar (HistorialReproductorService::recibir()).
     */
    #[Route('/eventos', name: 'spui_reproductores_eventos', methods: ['POST'])]
    public function eventos(Request $request): JsonResponse
    {
        $reproductor = $this->authService->autenticar($request);
        if ($reproductor === null) {
            return $this->json(['error' => 'Autenticación requerida. Enviá X-Api-Key en el header.'], Response::HTTP_UNAUTHORIZED);
        }

        $limit = $this->spuiReproductorEventosLimiter->create('reproductor_eventos_' . $reproductor->getId())->consume();
        if (!$limit->isAccepted()) {
            return $this->json(
                ['error' => 'Demasiados envíos de eventos. Esperá antes de volver a mandar.'],
                Response::HTTP_TOO_MANY_REQUESTS,
                ['Retry-After' => $limit->getRetryAfter()->getTimestamp() - time()],
            );
        }

        $body = json_decode($request->getContent() ?: '[]', true);
        if (!is_array($body) || !isset($body['eventos']) || !is_array($body['eventos'])) {
            return $this->json(['error' => 'Se esperaba {"eventos": [...]}.'], Response::HTTP_BAD_REQUEST);
        }

        $resultado = $this->historial->recibir($reproductor, $body['eventos']);
        // Un reinicio pedido desde el CMS: "recibido", "fallo" o el arranque que lo cierra.
        if ($this->reinicio->alRecibirEventos($reproductor, $resultado['eventos'])) {
            $this->doctrine->getManager('SPUI')->flush();
            // Otra vez, ya con el reinicio grabado: el aviso de recibir() salió
            // antes, y la tarjeta de Reproductores podía pedirse con el estado viejo.
            $this->historial->avisar([$reproductor->getId()]);
        }

        return $this->json(['ok' => true, 'recibidos' => $resultado['recibidos'], 'nuevos' => $resultado['nuevos']]);
    }

    // -------------------------------------------------------------------------

    /** @param Programacion[] $vigentes las de findVigentesParaPantalla(), ya ordenadas por prioridad */
    private function resolverProgramacionActiva(array $vigentes, DateTimeImmutable $ahora): ?Programacion
    {
        // Gana la primera que está en horario.
        foreach ($vigentes as $prog) {
            if ($this->horario->dentroDelHorario($prog, $ahora)) {
                return $prog;
            }
        }

        return null;
    }

    /**
     * Horario energético de la pantalla, un elemento por día configurado.
     *
     * dia_semana va en ISO (1=Lunes … 7=Domingo), igual que date('N') en PHP y
     * que isoweekday() en Python, para que el nodo no tenga que convertir nada.
     * Ojo: es una convención distinta a la bitmask (bit0=Lunes) que usan
     * Programacion y CronogramaItem.
     */
    private function serializeEnergia(Pantalla $pantalla): array
    {
        $reglas = $this->energiaRepo->findByPantallaOrdenado($pantalla);

        // Las horas son nullable en la entidad (los setters aceptan null para
        // que el formulario pueda mapear antes de validar). Una fila incompleta
        // haría reventar ->format() y el sync entero devolvería un 500: ese
        // reproductor se quedaría con su caché para siempre, sin poder
        // actualizarse nunca más. Se descarta la regla y se sigue.
        $completas = array_filter(
            $reglas,
            static function (ProgramacionEnergetica $pe): bool {
                return $pe->getHoraEncendido() !== null && $pe->getHoraApagado() !== null;
            },
        );

        $descartadas = count($reglas) - count($completas);
        if ($descartadas > 0) {
            $this->logger->warning(
                'SPUI: {n} regla(s) de energía sin horario completo en la pantalla {pantalla} — se omiten del sync.',
                ['n' => $descartadas, 'pantalla' => $pantalla->getId()],
            );
        }

        return array_values(array_map(
            fn(ProgramacionEnergetica $pe) => [
                'dia_semana'     => $pe->getDiaSemana(),
                'hora_encendido' => $pe->getHoraEncendido()->format('H:i'),
                'hora_apagado'   => $pe->getHoraApagado()->format('H:i'),
                'nivel_brillo'   => $pe->getNivelBrillo(),
            ],
            $completas,
        ));
    }

    private function serializeProgMeta(Programacion $prog): array
    {
        return [
            'id'          => $prog->getId(),
            'prioridad'   => $prog->getPrioridad(),
            'hora_inicio' => $prog->getHoraInicio()->format('H:i'),
            'hora_fin'    => $prog->getHoraFin()->format('H:i'),
        ];
    }

    /** "Campus E4 · Hall de entrada": el edificio y, si tiene, el sector. */
    private function lugar(Pantalla $pantalla): string
    {
        $ubicacion = $pantalla->getUbicacion();
        return implode(' · ', array_filter([$ubicacion->getEdificio()->getNombre(), $ubicacion->getSector()]));
    }

    private function serializePlaylist(Playlist $playlist, Request $request, DateTimeImmutable $ahora): array
    {
        return [
            'id'     => $playlist->getId(),
            'nombre' => $playlist->getNombre(),
            // Sin los archivados ni los vencidos: los dos salen de las pantallas.
            'items'  => array_map(
                fn(PlaylistItem $item) => $this->serializeItem($item, $request, $ahora),
                $playlist->getItemsVigentes($ahora),
            ),
        ];
    }

    private function serializeItem(PlaylistItem $item, Request $request, DateTimeImmutable $ahora): array
    {
        $c = $item->getContenido();

        $cronogramaItems = null;
        $cronograma      = null;
        if ($c->getTipo() === TipoContenido::Cronograma) {
            // La semana entera: la Pi elige el día y la hora.
            $cronograma = $this->tv->cronogramaParaReproductor($c, $ahora);
            // Formato anterior (sólo lo de hoy), para una Pi sin actualizar.
            // Los del día: clases por día de la semana, eventos por su fecha.
            $cronogramaItems = array_values(array_map(
                fn(CronogramaItem $ci) => [
                    'nombre'      => $ci->getNombre(),
                    'aula'        => $ci->getAula(),
                    'hora_inicio' => $ci->getHoraInicio()->format('H:i'),
                    // Un evento puede no tener hora de fin: va vacía.
                    'hora_fin'    => $ci->getHoraFin()?->format('H:i') ?? '',
                ],
                array_filter(
                    $this->cronogramaItemRepo->findByContenidoOrdenado($c),
                    fn(CronogramaItem $ci) => $ci->aplicaHoy(),
                ),
            ));
        }

        return [
            'orden'                 => $item->getOrden(),
            'duracion_efectiva_seg' => $item->getDuracionEfectiva($ahora),
            // Hasta cuándo se muestra (un QR que vence, un cronograma con
            // "Hasta"), o null. La Pi lo saltea pasada esa hora aunque esté
            // sin red y no pueda volver a preguntar (diciembre 2026).
            'visible_hasta'         => $c->visibleHasta()?->format('c'),
            'contenido'             => [
                'id'               => $c->getId(),
                'titulo'           => $c->getTitulo(),
                'tipo'             => $c->getTipo()->value,
                'contenido_texto'  => $c->getContenidoTexto(),
                'hash_archivo'     => $c->getHashArchivo(),
                'url_descarga'     => $this->media->urlDescarga($c->getRutaArchivo()),
                'cronograma_items' => $cronogramaItems,
                // Cómo se dibuja en el TV (noviembre 2026). Un video va
                // siempre sin plantilla, como en la vista previa del CMS.
                'presentacion'     => [
                    'plantilla'  => $c->getTipo() === TipoContenido::Video ? PlantillaPantalla::Ninguna->value : $c->getPlantilla()->value,
                    'tema'       => $c->getTema()->value,
                ],
                'cronograma'       => $cronograma,
            ],
        ];
    }

    private function serializeAlerta(AlertaEmergencia $alerta, Request $request): array
    {
        $c = $alerta->getContenido();
        return [
            'id'        => $alerta->getId(),
            'titulo'    => $alerta->getTitulo(),
            'mensaje'   => $alerta->getMensaje(),
            'prioridad' => $alerta->getPrioridad(),
            'expira_en' => $alerta->getExpiraEn()?->format('c'),
            // Para el Historial de la Pi: cuánto tardó en llegarle (diciembre 2026).
            'activada_en' => $alerta->getActivadaEn()?->format('c'),
            'sonido_url'  => $this->media->urlDescarga($alerta->getSonidoArchivo()),
            'sonido_hash' => $alerta->getSonidoHashArchivo(),
            // Mismas claves planas que publica AlertaPublisherService por MQTT
            // (ver el docblock ahí) — Player.mostrar_alerta() del pi-client usa
            // sólo estas tres, sea cual sea el canal por el que llegó la alerta.
            // 'contenido' (el objeto anidado de abajo) queda además por si algo
            // más necesita la forma completa (contenido_texto, id, etc.).
            'contenido_tipo' => $c?->getTipo()->value,
            'contenido_url'  => $this->media->urlDescarga($c?->getRutaArchivo()),
            'contenido_hash' => $c?->getHashArchivo(),
            'contenido' => $c !== null ? [
                'id'              => $c->getId(),
                'tipo'            => $c->getTipo()->value,
                'contenido_texto' => $c->getContenidoTexto(),
                'url_descarga'    => $this->media->urlDescarga($c->getRutaArchivo()),
            ] : null,
        ];
    }
}
