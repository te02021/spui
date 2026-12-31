<?php

declare(strict_types=1);

namespace SPUI\Controller\Cms;

use SPUI\Service\BusquedaListado;
use SPUI\Service\Paginador;
use DateTimeImmutable;
use Dompdf\Dompdf;
use Dompdf\Options;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use Doctrine\ORM\QueryBuilder;
use SPUI\Entity\ComandoReproductor;
use SPUI\Entity\EventoReproductor;
use SPUI\Entity\Pantalla;
use SPUI\Entity\Reproductor;
use SPUI\Form\ReproductorType;
use SPUI\Repository\ComandoReproductorRepository;
use SPUI\Repository\EventoReproductorRepository;
use SPUI\Repository\ReproductorRepository;
use SPUI\Repository\TelemetriaHoraRepository;
use SPUI\Repository\TelemetriaRepository;
use SPUI\Service\AlcanceReproductorService;
use SPUI\Service\ComandoPublisherService;
use SPUI\Service\HistorialReproductorService;
use SPUI\Service\ReinicioRemotoService;
use SPUI\Service\MantenimientoService;
use SPUI\Service\MqttSecurityService;
use SPUI\Service\XlsxSimpleService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/spui/reproductores')]
class ReproductorCmsController extends AbstractController
{
    use BloqueoOfflineTrait;
    use CsrfProtegidoTrait;

    /** Rangos ofrecidos en el detalle de telemetría: etiqueta => horas hacia atrás. */
    private const RANGOS = ['24h' => 24, '7d' => 168, '30d' => 720];

    /** Cuánto dura cada pedido de telemetría en vivo; la página lo renueva a la mitad. */
    private const VIVO_SEG = 120;

    /** Períodos del Historial: valor => [etiqueta, horas hacia atrás o null = todo]. */
    private const PERIODOS_HISTORIAL = [
        '24h'  => ['Últimas 24 h', 24],
        '7d'   => ['Últimos 7 días', 168],
        '30d'  => ['Últimos 30 días', 720],
        'todo' => ['Todo', null],
    ];

    /** Eventos por página en el Historial. */
    private const HISTORIAL_POR_PAGINA = 50;

    /** Formatos del modal de exportación: extensión => etiqueta. */
    private const FORMATOS_EXPORTACION = ['xlsx' => 'Excel', 'csv' => 'CSV', 'pdf' => 'PDF'];

    public function __construct(
        private readonly ReproductorRepository $repo,
        private readonly TelemetriaRepository $telemetriaRepo,
        private readonly TelemetriaHoraRepository $rollupRepo,
        private readonly AlcanceReproductorService $alcance,
        private readonly MqttSecurityService $mqttSecurity,
        private readonly ComandoPublisherService $comandos,
        private readonly ManagerRegistry $doctrine,
        private readonly LoggerInterface $logger,
        private readonly HistorialReproductorService $historial,
        private readonly EventoReproductorRepository $eventoRepo,
        private readonly ComandoReproductorRepository $comandoRepo,
        private readonly ReinicioRemotoService $reinicio,
        #[Autowire('%env(float:default:spui_temp_alerta_default:SPUI_TEMP_ALERTA_CELSIUS)%')]
        private readonly float $tempAlertaCelsius = 80.0,
    ) {}

    private function em()
    {
        return $this->doctrine->getManager('SPUI');
    }

    #[Route('', name: 'spui_cms_reproductores_index', methods: ['GET'])]
    public function index(
        Request $request,
        Paginador $paginador,
        BusquedaListado $busqueda,
        #[Autowire('%env(int:default:spui_umbral_conexion_default:SPUI_UMBRAL_CONEXION_SEG)%')]
        int $umbralConexionSeg,
    ): Response {
        // Chips de filtro (?estado=…) por el estado CALCULADO, el mismo de
        // Reproductor::estadoCalculado(): sin heartbeat = sin registrar; con
        // uno más nuevo que el umbral = conectado; si no, desconectado. No se
        // usa la columna estado_conexion, que depende del mantenimiento.
        $limite = new \DateTimeImmutable(sprintf('-%d seconds', $umbralConexionSeg));
        $condiciones = [
            ''              => ['Todos', null],
            'conectados'    => ['Conectados', 'r.ultimoHeartbeat > :limite'],
            'desconectados' => ['Desconectados', 'r.ultimoHeartbeat <= :limite'],
            'sin-registrar' => ['Sin registrar', 'r.ultimoHeartbeat IS NULL'],
        ];
        // Buscador (?q=, a medida que se escribe: core/busqueda-lista.js): por
        // nombre o por el de alguna de sus pantallas (EXISTS: un join a
        // muchos repetiría filas).
        $q = $busqueda->texto($request);
        $consulta = function (?string $cond) use ($limite, $q) {
            $qb = $this->repo->createQueryBuilder('r');
            if ($q !== '') {
                $qb->andWhere('r.hostname LIKE :q OR EXISTS (SELECT 1 FROM ' . Pantalla::class . ' p WHERE p.reproductor = r AND p.nombre LIKE :q)')
                   ->setParameter('q', '%' . addcslashes($q, '%_\\') . '%');
            }
            if ($cond !== null) {
                $qb->andWhere($cond);
                if (str_contains($cond, ':limite')) {
                    $qb->setParameter('limite', $limite);
                }
            }
            return $qb;
        };
        $actual = $request->query->getString('estado');
        if (!isset($condiciones[$actual])) {
            $actual = '';
        }
        $estado = ['param' => 'estado', 'etiqueta' => 'Estado', 'actual' => $actual, 'opciones' => []];
        foreach ($condiciones as $valor => [$texto, $cond]) {
            $estado['opciones'][] = [
                'valor'    => $valor,
                'etiqueta' => $texto,
                'cuenta'   => (int) $consulta($cond)->select('COUNT(r.id)')->getQuery()->getSingleScalarResult(),
            ];
        }
        // Paginado en el servidor, de a Paginador::POR_PAGINA (?pagina=N).
        $paginacion = $paginador->paginarConsulta($consulta($condiciones[$actual][1])->orderBy('r.hostname', 'ASC'), $request);

        return $this->render('@SPUI/reproductores/index.html.twig', [
            'reproductores' => $paginacion['items'],
            'filtros'       => [$estado],
            'paginacion'     => $paginacion,
            'busqueda'       => $q,
            // Se resuelve una sola vez por request: consultarlo por fila
            // dispararía la cadena completa de relaciones por cada reproductor.
            'ids_offline'   => $this->alcance->idsOfflineDeUnaVez(),
            // El último reinicio pedido de cada uno, para su chip (en curso, o
            // con un problema que nadie marcó como visto) y para trabar los botones.
            // (Los intentos fallidos seguidos se cuentan en el modal, no acá.)
            'reinicios'     => $this->comandoRepo->ultimosDe(
                array_map(static fn(Reproductor $r) => (int) $r->getId(), $paginacion['items']),
            ),
        ]);
    }

    /**
     * Histórico de telemetría de un nodo.
     *
     * Es pantalla propia y no modal porque son gráficos que uno se queda
     * mirando un rato, a diferencia del resto del ABM.
     */
    #[Route('/{id}/telemetria', name: 'spui_cms_reproductores_telemetria', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function telemetria(int $id, Request $request): Response
    {
        $reproductor = $this->repo->find($id);
        if (!$reproductor) { throw $this->createNotFoundException(); }

        $rango = $request->query->getString('rango', '24h');
        if (!isset(self::RANGOS[$rango])) {
            $rango = '24h';
        }

        return $this->render('@SPUI/reproductores/telemetria.html.twig', [
            'reproductor'   => $reproductor,
            'datos'         => $this->datosTelemetria($reproductor, $rango),
            'rango'         => $rango,
            'rangos'        => array_keys(self::RANGOS),
            'temp_umbral'   => $this->tempAlertaCelsius,
            'topic_vivo'    => MqttSecurityService::TOPIC_TELEMETRIA_VIVO . $reproductor->getId(),
            'vivo_seg'      => self::VIVO_SEG,
            'export_dias'   => MantenimientoService::RETENCION_HORA_DIAS,
        ]);
    }

    /**
     * Los mismos datos que la página, para cambiar de rango sin recargarla
     * (los gráficos se redibujan con animación) y para el botón Actualizar.
     */
    #[Route('/{id}/telemetria/datos', name: 'spui_cms_reproductores_telemetria_datos', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function telemetriaDatos(int $id, Request $request): JsonResponse
    {
        $reproductor = $this->repo->find($id);
        if (!$reproductor) { throw $this->createNotFoundException(); }

        $rango = $request->query->getString('rango', '24h');
        if (!isset(self::RANGOS[$rango])) {
            $rango = '24h';
        }

        return $this->json($this->datosTelemetria($reproductor, $rango));
    }

    /**
     * Pide (o renueva) el modo en vivo: la Pi publica temperatura y RAM cada
     * 1 s durante VIVO_SEG. La página lo renueva cada VIVO_SEG/2 mientras está
     * abierta, así que al cerrarla la Pi vuelve sola a publicar cada minuto.
     */
    #[Route('/{id}/telemetria/vivo', name: 'spui_cms_reproductores_telemetria_vivo', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function telemetriaVivo(int $id, Request $request): Response
    {
        $reproductor = $this->repo->find($id);
        if (!$reproductor) { throw $this->createNotFoundException(); }
        if ($r = $this->denegarSiCsrfInvalido($request)) { return $r; }

        $ok = $this->comandos->pedirTelemetriaVivo($reproductor, self::VIVO_SEG);

        return $this->json(['success' => $ok]);
    }

    /** El modal de exportación (formato y rango), abierto desde el botón Exportar. */
    #[Route('/{id}/telemetria/exportar/form', name: 'spui_cms_reproductores_telemetria_exportar_form', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function telemetriaExportarForm(int $id): Response
    {
        $reproductor = $this->repo->find($id);
        if (!$reproductor) { throw $this->createNotFoundException(); }

        $ahora = new DateTimeImmutable();
        $hasta = $ahora->setTime((int) $ahora->format('H'), 0);
        $minimo = $ahora->modify(sprintf('-%d days', MantenimientoService::RETENCION_HORA_DIAS));

        // modal.js espera {html}, como el resto de los modales.
        return $this->json(['html' => $this->renderView('@SPUI/reproductores/_telemetria_exportar.html.twig', [
            'reproductor' => $reproductor,
            'desde'       => $hasta->modify('-24 hours')->format('Y-m-d\TH:i'),
            'hasta'       => $hasta->format('Y-m-d\TH:i'),
            'minimo'      => $minimo->setTime((int) $minimo->format('H'), 0)->format('Y-m-d\TH:i'),
            'dias'        => MantenimientoService::RETENCION_HORA_DIAS,
            'formatos'    => self::FORMATOS_EXPORTACION,
        ])]);
    }

    /**
     * Detalle por hora en Excel, CSV o PDF, entre dos fechas y horas (hasta
     * RETENCION_HORA_DIAS atrás). Los errores de las fechas vuelven como JSON
     * por campo, para mostrarlos debajo de cada uno.
     */
    #[Route('/{id}/telemetria/exportar', name: 'spui_cms_reproductores_telemetria_exportar', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function telemetriaExportar(int $id, Request $request, XlsxSimpleService $xlsx): Response
    {
        $reproductor = $this->repo->find($id);
        if (!$reproductor) { throw $this->createNotFoundException(); }

        $formato = $request->query->getString('formato', 'xlsx');
        if (!isset(self::FORMATOS_EXPORTACION[$formato])) {
            return $this->json(['success' => false, 'errores' => ['formato' => 'Elegí un formato.']], 422);
        }

        $leer = static function (string $valor): ?DateTimeImmutable {
            $f = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $valor);
            return $f !== false ? $f : null;
        };
        $desde = $leer($request->query->getString('desde'));
        $hasta = $leer($request->query->getString('hasta'));
        $limite = new DateTimeImmutable(sprintf('-%d days', MantenimientoService::RETENCION_HORA_DIAS));

        $errores = [];
        if ($desde === null) {
            $errores['desde'] = 'Elegí la fecha y la hora de inicio.';
        } elseif ($desde < $limite->setTime((int) $limite->format('H'), 0)) {
            $errores['desde'] = sprintf('Se conservan los últimos %d días: elegí una fecha desde el %s.', MantenimientoService::RETENCION_HORA_DIAS, $limite->format('d/m/Y'));
        }
        if ($hasta === null) {
            $errores['hasta'] = 'Elegí la fecha y la hora de fin.';
        } elseif ($desde !== null && $hasta <= $desde) {
            $errores['hasta'] = 'Tiene que ser posterior al inicio.';
        }
        if ($errores) {
            return $this->json(['success' => false, 'errores' => $errores], 422);
        }

        $horas = $this->rollupRepo->findEntre($reproductor, $desde, $hasta);
        if ($horas === []) {
            return $this->json(['success' => false, 'mensaje' => 'No hay datos de este reproductor en ese período. Probá con otras fechas.'], 422);
        }

        // El disco se informa EN USO contra la capacidad (lo que importa es
        // cuánto falta para llenarlo). Por hora, el máximo en uso es la
        // capacidad menos el mínimo libre. Sin capacidad conocida (cliente de
        // la Pi anterior al 29/10/2026) se informa lo libre, aclarado.
        $totalMb = $reproductor->getDiscoTotalMb();
        $columnas = [
            ['titulo' => 'Hora',                'tipo' => 'fecha',   'ancho' => 18],
            ['titulo' => 'Temp. promedio (°C)', 'tipo' => 'decimal', 'ancho' => 20],
            ['titulo' => 'Temp. máxima (°C)',   'tipo' => 'decimal', 'ancho' => 19],
            ['titulo' => 'RAM promedio (%)',    'tipo' => 'decimal', 'ancho' => 18],
            ['titulo' => 'RAM máxima (%)',      'tipo' => 'decimal', 'ancho' => 16],
            ['titulo' => 'CPU promedio (%)',    'tipo' => 'decimal', 'ancho' => 18],
            ['titulo' => 'CPU máxima (%)',      'tipo' => 'decimal', 'ancho' => 16],
        ];
        $columnas = array_merge($columnas, $totalMb !== null ? [
            ['titulo' => 'Disco en uso máx. (GB)', 'tipo' => 'decimal', 'ancho' => 22],
            ['titulo' => 'Disco en uso máx. (%)',  'tipo' => 'decimal', 'ancho' => 21],
            ['titulo' => 'Capacidad (GB)',         'tipo' => 'decimal', 'ancho' => 15],
        ] : [
            ['titulo' => 'Disco libre mín. (GB)', 'tipo' => 'decimal', 'ancho' => 21],
        ], [
            ['titulo' => 'Lecturas', 'tipo' => 'entero', 'ancho' => 10],
        ]);
        $filas = array_map(static function (array $f) use ($totalMb) {
            $disco = $totalMb !== null
                ? [round(max(0, $totalMb - $f['disco_min']) / 1024, 1), round(max(0, $totalMb - $f['disco_min']) / $totalMb * 100, 1), round($totalMb / 1024, 1)]
                : [round($f['disco_min'] / 1024, 1)];
            return array_merge([$f['hora'], $f['temp_prom'], $f['temp_max'], $f['ram_prom'], $f['ram_max'], $f['cpu_prom'], $f['cpu_max']], $disco, [$f['lecturas']]);
        }, $horas);

        [$binario, $tipoMime] = match ($formato) {
            'xlsx' => [$xlsx->generar('Telemetría', $columnas, $filas), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
            'csv'  => [$this->csv($columnas, $filas), 'text/csv; charset=UTF-8'],
            'pdf'  => [$this->pdf($reproductor, $desde, $hasta, $horas), 'application/pdf'],
        };

        // Sólo ASCII: así el mismo nombre sirve de filename y no hace falta un
        // respaldo genérico (que es el que terminaba usando el navegador).
        $host = preg_replace('/[^A-Za-z0-9._-]+/', '-', $reproductor->getHostname());
        $nombre = sprintf('telemetria-%s-%s-a-%s.%s', $host, $desde->format('Ymd-Hi'), $hasta->format('Ymd-Hi'), $formato);
        $respuesta = new Response($binario);
        $respuesta->headers->set('Content-Type', $tipoMime);
        $respuesta->headers->set('Content-Disposition', HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $nombre));

        return $respuesta;
    }

    /**
     * CSV pensado para abrirse con doble clic en un Excel en castellano: punto
     * y coma como separador, coma decimal y BOM para que reconozca el UTF-8
     * (sin BOM, "°C" y las tildes salen rotas).
     */
    private function csv(array $columnas, array $filas): string
    {
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, array_column($columnas, 'titulo'), ';', '"', '');
        foreach ($filas as $fila) {
            fputcsv($out, array_map(static function ($v, array $c) {
                return match ($c['tipo']) {
                    'fecha'   => $v->format('d/m/Y H:i'),
                    'decimal' => $v === null ? '' : str_replace('.', ',', (string) $v),
                    default   => (string) $v,
                };
            }, $fila, $columnas), ';', '"', '');
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);
        return $csv;
    }

    /** Un informe para imprimir o adjuntar: datos del equipo, resumen del período y el detalle por hora. */
    private function pdf(Reproductor $reproductor, DateTimeImmutable $desde, DateTimeImmutable $hasta, array $horas): string
    {
        $html = $this->renderView('@SPUI/reproductores/telemetria_pdf.html.twig', [
            'reproductor' => $reproductor,
            'desde'       => $desde,
            'hasta'       => $hasta,
            'horas'       => $horas,
            'resumen'     => $this->rollupRepo->resumen($reproductor, $desde, $hasta),
            'total_mb'    => $reproductor->getDiscoTotalMb(),
            'temp_umbral' => $this->tempAlertaCelsius,
            'generado'    => new DateTimeImmutable(),
        ]);

        $opciones = new Options();
        $opciones->set('defaultFont', 'DejaVu Sans');    // trae °, ñ y tildes
        $opciones->set('isRemoteEnabled', false);
        $dompdf = new Dompdf($opciones);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        return (string) $dompdf->output();
    }

    /**
     * Todo lo que usan los gráficos: la serie por hora de los últimos
     * RETENCION_HORA_DIAS días, el resumen de cada rango y la última lectura.
     *
     * La serie es siempre la de 60 días y los botones 24 h / 7 d / 30 d sólo
     * eligen qué ventana se ve: así se puede arrastrar el gráfico hacia atrás
     * y ver las horas anteriores sin pedir nada más (29/10/2026).
     *
     * @return array{rango:string, serie: list<array<string,mixed>>, resumenes: array<string,?array<string,mixed>>, ultima: ?array<string,mixed>}
     */
    private function datosTelemetria(Reproductor $reproductor, string $rango): array
    {
        // Las horas cerradas salen del rollup; las que el rollup todavía no
        // agregó (la en curso y, como mucho, la anterior) se calculan de la
        // telemetría cruda, que tiene el mismo shape. Si no hay rollup todavía
        // (un reproductor nuevo), todo sale del crudo, que se guarda 7 días.
        $serie = $this->rollupRepo->findSerie($reproductor, new DateTimeImmutable(sprintf('-%d days', MantenimientoService::RETENCION_HORA_DIAS)));
        $ultimoPeriodo = $serie === [] ? null : end($serie)['periodo'];
        $desdeCrudo = $ultimoPeriodo !== null
            ? (new DateTimeImmutable($ultimoPeriodo))->modify('+1 hour')
            : new DateTimeImmutable(sprintf('-%d days', MantenimientoService::RETENCION_DIAS_DEFAULT));
        foreach ($this->telemetriaRepo->findSeriePorHora($reproductor, $desdeCrudo) as $p) {
            if ($ultimoPeriodo === null || $p['periodo'] > $ultimoPeriodo) {
                $serie[] = $p;
            }
        }

        // El resumen de las últimas 24 h sale del crudo (incluye la hora en
        // curso); los de 7 y 30 días, del rollup ponderado por lecturas.
        $resumenes = [];
        foreach (self::RANGOS as $clave => $horas) {
            $desde = new DateTimeImmutable(sprintf('-%d hours', $horas));
            $resumenes[$clave] = $horas > self::RANGOS['24h']
                ? $this->rollupRepo->resumen($reproductor, $desde)
                : $this->telemetriaRepo->resumen($reproductor, $desde);
        }

        $ultima = $this->telemetriaRepo->findUltimos($reproductor, 1)[0] ?? null;

        return [
            'rango'     => $rango,
            'serie'     => $serie,
            'resumenes' => $resumenes,
            'ultima'    => $ultima === null ? null : [
                'temp'           => round($ultima->getTemperaturaSocCelsius(), 1),
                'cpu'            => $ultima->getUsoCpuPorcentaje() !== null ? round($ultima->getUsoCpuPorcentaje(), 1) : null,
                'ram'            => round($ultima->getUsoRamPorcentaje(), 1),
                'disco_gb'       => round($ultima->getEspacioDiscoLibreMb() / 1024, 1),
                'disco_total_gb' => $reproductor->getDiscoTotalMb() !== null ? round($reproductor->getDiscoTotalMb() / 1024, 1) : null,
                'cuando'         => $ultima->getRegistradoEn()->format('d/m/Y H:i:s'),
            ],
        ];
    }

    /**
     * Historial de un reproductor (diciembre 2026): lo que le pasó, en una
     * línea de tiempo por día, con un resumen de las últimas 24 h y 7 días
     * arriba. Página propia, como Telemetría: se mira un rato y se filtra.
     *
     * Filtros (por query, como los listados): periodo, tipo, nivel y q (texto
     * del mensaje). La zona se actualiza sola con los avisos MQTT de conexión
     * y de historial de este reproductor (HistorialPublisherService).
     */
    #[Route('/{id}/historial', name: 'spui_cms_reproductores_historial', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function historial(int $id, Request $request, Paginador $paginador, BusquedaListado $busqueda,
        #[Autowire('%env(int:default:spui_umbral_conexion_default:SPUI_UMBRAL_CONEXION_SEG)%')]
        int $umbralConexionSeg,
        #[Autowire('%env(int:default:spui_historial_dias_default:SPUI_HISTORIAL_DIAS)%')]
        int $historialDias,
    ): Response {
        $reproductor = $this->repo->find($id);
        if (!$reproductor) { throw $this->createNotFoundException(); }

        [$filtro, $consulta] = $this->filtroHistorial($reproductor, $request, $busqueda);
        $paginacion = $paginador->paginarConsulta($consulta($filtro['periodo'], $filtro['tipo'], $filtro['nivel']), $request, self::HISTORIAL_POR_PAGINA);

        $ahora = new DateTimeImmutable();
        $conectado = $reproductor->estadoCalculado($umbralConexionSeg)->value === 'conectado';

        return $this->render('@SPUI/reproductores/historial.html.twig', [
            'reproductor' => $reproductor,
            'dias'        => $this->agruparPorDia($paginacion['items'], $ahora),
            'paginacion'  => $paginacion,
            'filtros'     => $this->gruposFiltroHistorial($filtro, $consulta),
            'busqueda'    => $filtro['q'],
            'hay_filtros' => $filtro['tipo'] !== null || $filtro['nivel'] !== null || $filtro['q'] !== '' || $filtro['periodo'] !== '7d',
            'resumenes'   => [
                '24 h'   => $this->historial->resumen($reproductor, $ahora->modify('-24 hours'), $ahora, $conectado),
                '7 días' => $this->historial->resumen($reproductor, $ahora->modify('-7 days'), $ahora, $conectado),
            ],
            'dias_guardados' => $historialDias,
            'iconos'      => self::ICONOS_HISTORIAL,
        ]);
    }

    /**
     * Lo mismo que se ve en el Historial (con sus filtros, sin paginar) en un
     * CSV para Excel: punto y coma, coma decimal y BOM, como la telemetría.
     */
    #[Route('/{id}/historial/exportar', name: 'spui_cms_reproductores_historial_exportar', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function historialExportar(int $id, Request $request, BusquedaListado $busqueda): Response
    {
        $reproductor = $this->repo->find($id);
        if (!$reproductor) { throw $this->createNotFoundException(); }

        [$filtro, $consulta] = $this->filtroHistorial($reproductor, $request, $busqueda);
        /** @var list<EventoReproductor> $eventos */
        $eventos = $consulta($filtro['periodo'], $filtro['tipo'], $filtro['nivel'])->setMaxResults(20000)->getQuery()->getResult();

        // Fecha y hora en columnas separadas, y la hora aproximada con «≈»
        // como en el Historial (20/12/2026: una columna «Hora» que decía
        // «Exacta» o «Aproximada» confundía).
        $columnas = [
            ['titulo' => 'Fecha',    'tipo' => 'texto'],
            ['titulo' => 'Hora',     'tipo' => 'texto'],
            ['titulo' => 'Tipo',     'tipo' => 'texto'],
            ['titulo' => 'Nivel',    'tipo' => 'texto'],
            ['titulo' => 'Qué pasó', 'tipo' => 'texto'],
            ['titulo' => 'Lo anotó', 'tipo' => 'texto'],
        ];
        $filas = array_map(static fn(EventoReproductor $e) => [
            $e->getOcurridoEn()->format('d/m/Y'),
            ($e->isHoraAproximada() ? '≈ ' : '') . $e->getOcurridoEn()->format('H:i:s'),
            $e->etiquetaTipo(),
            $e->etiquetaNivel(),
            $e->getMensaje(),
            $e->getOrigen() === EventoReproductor::ORIGEN_CMS ? 'CMS' : 'Reproductor',
        ], $eventos);

        $host = preg_replace('/[^A-Za-z0-9._-]+/', '-', $reproductor->getHostname());
        $respuesta = new Response($this->csv($columnas, $filas));
        $respuesta->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $respuesta->headers->set('Content-Disposition', HeaderUtils::makeDisposition(
            HeaderUtils::DISPOSITION_ATTACHMENT,
            sprintf('historial-%s-%s.csv', $host, (new DateTimeImmutable())->format('Ymd-Hi')),
        ));

        return $respuesta;
    }

    /** Ícono de cada tipo de evento en la línea de tiempo (unraf-ui/icons). */
    private const ICONOS_HISTORIAL = [
        'arranque' => 'rocket-launch', 'conexion' => 'plugs-connected', 'red' => 'wifi-high',
        'servidor' => 'cloud', 'energia' => 'power', 'pantalla' => 'television',
        'reproduccion' => 'play-circle', 'temperatura' => 'thermometer-hot', 'alerta' => 'siren',
        'comando' => 'terminal-window', 'diagnostico' => 'stethoscope', 'clave' => 'key',
    ];

    /**
     * Los filtros elegidos (validados) y una función que arma la consulta
     * con unos valores dados: la usan la lista, las cuentas de los chips y
     * el CSV, para que todos digan lo mismo.
     *
     * @return array{0: array{periodo: string, tipo: ?string, nivel: ?string, q: string}, 1: \Closure(string, ?string, ?string): QueryBuilder}
     */
    private function filtroHistorial(Reproductor $reproductor, Request $request, BusquedaListado $busqueda): array
    {
        $periodo = $request->query->getString('periodo', '7d');
        $tipo    = $request->query->getString('tipo');
        $nivel   = $request->query->getString('nivel');
        $filtro  = [
            'periodo' => isset(self::PERIODOS_HISTORIAL[$periodo]) ? $periodo : '7d',
            'tipo'    => isset(EventoReproductor::TIPOS[$tipo]) ? $tipo : null,
            'nivel'   => isset(EventoReproductor::NIVELES[$nivel]) ? $nivel : null,
            'q'       => $busqueda->texto($request),
        ];
        $consulta = function (string $periodo, ?string $tipo, ?string $nivel) use ($reproductor, $filtro): QueryBuilder {
            $horas = self::PERIODOS_HISTORIAL[$periodo][1];
            $desde = $horas !== null ? new DateTimeImmutable(sprintf('-%d hours', $horas)) : null;
            return $this->eventoRepo->consulta($reproductor, $desde, $tipo, $nivel, $filtro['q']);
        };

        return [$filtro, $consulta];
    }

    /**
     * Los chips de la barra (_partials/filtros.html.twig), cada uno con sus
     * cantidades respetando los otros filtros. Un tipo o nivel sin eventos no
     * se ofrece, salvo que sea el elegido.
     *
     * @param array{periodo: string, tipo: ?string, nivel: ?string, q: string} $filtro
     * @return list<array<string, mixed>>
     */
    private function gruposFiltroHistorial(array $filtro, \Closure $consulta): array
    {
        $periodo = ['param' => 'periodo', 'etiqueta' => 'Período', 'actual' => $filtro['periodo'] === '7d' ? '' : $filtro['periodo'], 'opciones' => []];
        foreach (self::PERIODOS_HISTORIAL as $valor => [$etiqueta]) {
            $periodo['opciones'][] = [
                'valor'    => $valor === '7d' ? '' : $valor,
                'etiqueta' => $etiqueta,
                'cuenta'   => (int) $consulta($valor, $filtro['tipo'], $filtro['nivel'])->select('COUNT(e.id)')->resetDQLPart('orderBy')->getQuery()->getSingleScalarResult(),
            ];
        }

        $grupos = [$periodo];
        foreach (['tipo' => [EventoReproductor::TIPOS, 'Tipo', 'Todos'], 'nivel' => [EventoReproductor::NIVELES, 'Nivel', 'Todos']] as $campo => [$valores, $etiqueta, $todos]) {
            $cuentas = $this->eventoRepo->cuentas($consulta($filtro['periodo'], $campo === 'tipo' ? null : $filtro['tipo'], $campo === 'nivel' ? null : $filtro['nivel']), $campo);
            $grupo = ['param' => $campo, 'etiqueta' => $etiqueta, 'actual' => $filtro[$campo] ?? '', 'opciones' => [
                ['valor' => '', 'etiqueta' => $todos, 'cuenta' => array_sum($cuentas)],
            ]];
            foreach ($valores as $valor => $texto) {
                if (($cuentas[$valor] ?? 0) > 0 || $filtro[$campo] === $valor) {
                    $grupo['opciones'][] = ['valor' => $valor, 'etiqueta' => $texto, 'cuenta' => $cuentas[$valor] ?? 0];
                }
            }
            $grupos[] = $grupo;
        }

        return $grupos;
    }

    /**
     * Los eventos de la página agrupados por día, para la línea de tiempo:
     * "Hoy", "Ayer" o "lunes 14/12".
     *
     * @param list<EventoReproductor> $eventos (ya ordenados del más nuevo al más viejo)
     * @return list<array{etiqueta: string, eventos: list<EventoReproductor>}>
     */
    private function agruparPorDia(array $eventos, DateTimeImmutable $ahora): array
    {
        static $dias = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];
        $hoy = $ahora->format('Y-m-d');
        $ayer = $ahora->modify('-1 day')->format('Y-m-d');
        $grupos = [];
        foreach ($eventos as $e) {
            $t = $e->getOcurridoEn();
            $clave = $t->format('Y-m-d');
            if (!isset($grupos[$clave])) {
                $fecha = $dias[(int) $t->format('w')] . ' ' . $t->format('d/m') . ($t->format('Y') !== $ahora->format('Y') ? '/' . $t->format('Y') : '');
                $grupos[$clave] = [
                    'etiqueta' => match ($clave) { $hoy => 'Hoy · ' . $fecha, $ayer => 'Ayer · ' . $fecha, default => ucfirst($fecha) },
                    'eventos'  => [],
                ];
            }
            $grupos[$clave]['eventos'][] = $e;
        }

        return array_values($grupos);
    }

    #[Route('/{id}/ver', name: 'spui_cms_reproductores_ver', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function ver(int $id, Request $request): Response
    {
        $reproductor = $this->repo->find($id);
        if (!$reproductor) { throw $this->createNotFoundException(); }

        if ($request->isXmlHttpRequest()) {
            return $this->json([
                'title' => $reproductor->getHostname(),
                'html'  => $this->renderView('@SPUI/reproductores/_view.html.twig', [
                    'reproductor' => $reproductor,
                    'reinicio'    => $this->comandoRepo->ultimo($reproductor),
                    'fallos_seguidos' => $this->comandoRepo->fallosSeguidos($reproductor),
                ]),
            ]);
        }

        return $this->redirectToRoute('spui_cms_reproductores_index');
    }

    #[Route('/nuevo', name: 'spui_cms_reproductores_nuevo', methods: ['GET', 'POST'])]
    public function nuevo(Request $request): Response
    {
        $reproductor = new Reproductor();
        $form = $this->createForm(ReproductorType::class, $reproductor, [
            'action' => $this->generateUrl('spui_cms_reproductores_nuevo'),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $rawKey = bin2hex(random_bytes(32));
            $reproductor->setApiKeyHash(hash('sha256', $rawKey));
            $this->em()->persist($reproductor);
            $this->em()->flush();

            // El flush va antes: si el broker no responde, el reproductor ya
            // quedó registrado y funcionando por HTTP. Lo único que falta es su
            // credencial MQTT, que se recrea volviendo a regenerar la clave.
            $mqttOk = $this->mqttSecurity->sincronizar($reproductor, $rawKey);

            // La clave se muestra una única vez, en el modal (showApiKeyModal).
            return $this->json([
                'success'  => true,
                'apiKey'   => $rawKey,
                'hostname' => $reproductor->getHostname(),
                'mqttOk'   => $mqttOk,
                // Sin jerga (evaluación heurística H5, 15/12/2026): el detalle técnico
                // ya lo registra MqttSecurityService en el log.
                'message'  => 'Reproductor «' . $reproductor->getHostname() . '» registrado.'
                    . ($mqttOk ? '' : ' Atención: no se pudo habilitar su acceso a los avisos instantáneos.'
                        . ' Va a mostrar contenido igual, pero las alertas le van a llegar con demora'
                        . ' hasta que regeneres su clave más tarde.'),
            ]);
        }

        if ($request->isXmlHttpRequest()) {
            return $this->json([
                'title' => 'Nuevo reproductor',
                'html'  => $this->renderView('@SPUI/reproductores/_form.html.twig', ['form' => $form]),
            ]);
        }

        return $this->redirectToRoute('spui_cms_reproductores_index');
    }

    #[Route('/{id}/editar', name: 'spui_cms_reproductores_editar', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function editar(int $id, Request $request): Response
    {
        $reproductor = $this->repo->find($id);
        if (!$reproductor) {
            throw $this->createNotFoundException();
        }

        $intervaloAntes = $reproductor->getIntervaloSyncMin();
        $form = $this->createForm(ReproductorType::class, $reproductor, [
            'action' => $this->generateUrl('spui_cms_reproductores_editar', ['id' => $id]),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            if ($r = $this->bloquearSiOffline([$reproductor], $request, 'spui_cms_reproductores_index')) {
                return $r;
            }

            $this->em()->flush();
            // Si cambió el intervalo, la Pi lo toma en su próximo sync: se le
            // pide ya, porque con el intervalo viejo (que pudo ser de horas)
            // seguiría esperando sin enterarse.
            if ($reproductor->getIntervaloSyncMin() !== $intervaloAntes) {
                $this->comandos->pedirSyncAhora([$reproductor], 'intervalo_sync');
            }
            $msg = 'Reproductor «' . $reproductor->getHostname() . '» actualizado.';
            if ($request->isXmlHttpRequest()) {
                return $this->json(['success' => true, 'message' => $msg]);
            }
            $this->addFlash('success', $msg);
            return $this->redirectToRoute('spui_cms_reproductores_index');
        }

        if ($request->isXmlHttpRequest()) {
            return $this->json([
                'title' => 'Editar: ' . $reproductor->getHostname(),
                'html'  => $this->renderView('@SPUI/reproductores/_form.html.twig', ['form' => $form, 'reproductor' => $reproductor]),
            ]);
        }

        return $this->redirectToRoute('spui_cms_reproductores_index');
    }

    /**
     * "Sincronizar ahora": le pide al reproductor que consulte al CMS ya mismo,
     * sin esperar su intervalo. Es el mismo aviso sync_ahora por MQTT que se
     * manda solo al guardar cualquier cambio que afecte a sus pantallas.
     */
    #[Route('/{id}/sincronizar', name: 'spui_cms_reproductores_sincronizar', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function sincronizar(int $id, Request $request): Response
    {
        $reproductor = $this->repo->find($id);
        if (!$reproductor) {
            throw $this->createNotFoundException();
        }
        if ($r = $this->denegarSiCsrfInvalido($request)) { return $r; }
        // Apagado o sin red no puede recibir el aviso: igual que cualquier
        // otra acción sobre un equipo desconectado.
        if ($r = $this->bloquearSiOffline([$reproductor], $request, 'spui_cms_reproductores_index')) {
            return $r;
        }

        $host = $reproductor->getHostname();

        // El CMS acepta hasta 4 syncs por minuto por reproductor: si acaba de
        // sincronizar, el pedido terminaría rechazado del lado de la Pi.
        $hace = $reproductor->getUltimoSync() !== null ? time() - $reproductor->getUltimoSync()->getTimestamp() : null;
        if ($hace !== null && $hace < self::SYNC_MANUAL_ESPERA_SEG) {
            return $this->respuestaAccion($request, false,
                '«' . $host . '» se sincronizó hace ' . max(1, $hace) . ' s. Esperá '
                . (self::SYNC_MANUAL_ESPERA_SEG - $hace) . ' s para volver a pedirlo.', 'warning');
        }

        if ($this->comandos->pedirSyncAhora([$reproductor], 'manual') === 0) {
            $proximo = $reproductor->proximoSyncEstimado();
            return $this->respuestaAccion($request, false,
                'No se pudo avisar a «' . $host . '» en este momento. '
                . ($proximo !== null ? 'Igual va a tomar los cambios solo cerca de las ' . $proximo->format('H:i') . '.' : 'Igual va a tomar los cambios solo en su próxima sincronización.'),
                'warning');
        }

        return $this->respuestaAccion($request, true,
            'Pedido enviado. «' . $host . '» toma los cambios en unos segundos; la última sincronización se actualiza sola en el listado.');
    }

    /**
     * Reiniciar el programa o el equipo de la Pi (diciembre 2026, etapa 2).
     * Como el resto de las acciones: CSRF, sólo con el reproductor conectado,
     * y uno por vez (ReinicioRemotoService::pedir). El resultado lo completa
     * la Pi al volver y se ve en la tarjeta y en el Historial.
     */
    #[Route('/{id}/reiniciar/{tipo}', name: 'spui_cms_reproductores_reiniciar', methods: ['POST'], requirements: ['id' => '\d+', 'tipo' => 'programa|equipo'])]
    public function reiniciar(int $id, string $tipo, Request $request): Response
    {
        $reproductor = $this->repo->find($id);
        if (!$reproductor) {
            throw $this->createNotFoundException();
        }
        if ($r = $this->denegarSiCsrfInvalido($request)) { return $r; }
        if ($r = $this->bloquearSiOffline([$reproductor], $request, 'spui_cms_reproductores_index')) {
            return $r;
        }

        $r = $this->reinicio->pedir(
            $reproductor,
            $tipo === 'equipo' ? ComandoReproductor::EQUIPO : ComandoReproductor::PROGRAMA,
            $this->getUser()?->getUserIdentifier(),
        );

        return $this->respuestaAccion($request, $r['ok'], $r['mensaje'], $r['tipo']);
    }

    /**
     * El modal del último reinicio pedido (20/12/2026): qué, cuándo, quién, los
     * pasos y el resultado completo con los problemas nuevos, los que siguen y
     * los que se resolvieron. Lo abre el chip de la tarjeta.
     *
     * Con ?parcial=1 devuelve sólo el contenido: conexion-vivo.js lo vuelve a
     * pedir con cada aviso del Historial, así el modal avanza solo.
     */
    #[Route('/{id}/reinicio', name: 'spui_cms_reproductores_reinicio', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function reinicio(int $id, Request $request): Response
    {
        $reproductor = $this->repo->find($id);
        if (!$reproductor) { throw $this->createNotFoundException(); }
        if (!$request->isXmlHttpRequest()) {
            return $this->redirectToRoute('spui_cms_reproductores_index');
        }

        $datos = [
            'reproductor'     => $reproductor,
            'reinicio'        => $this->comandoRepo->ultimo($reproductor),
            'fallos_seguidos' => $this->comandoRepo->fallosSeguidos($reproductor),
        ];
        if ($request->query->getBoolean('parcial')) {
            return $this->render('@SPUI/reproductores/_reinicio_detalle.html.twig', $datos);
        }

        return $this->json([
            'title' => 'Reinicio de ' . $reproductor->getHostname(),
            'html'  => $this->renderView('@SPUI/reproductores/_reinicio_modal.html.twig', $datos),
        ]);
    }

    /**
     * "Entendido" en un reinicio que terminó con un problema: desde ahí el
     * chip deja de mostrarse en la tarjeta. Queda en el Historial quién lo vio.
     */
    #[Route('/{id}/reinicio/{comando}/visto', name: 'spui_cms_reproductores_reinicio_visto', methods: ['POST'], requirements: ['id' => '\d+', 'comando' => '\d+'])]
    public function reinicioVisto(int $id, int $comando, Request $request): Response
    {
        $reproductor = $this->repo->find($id);
        $c = $this->comandoRepo->find($comando);
        if (!$reproductor || !$c || $c->getReproductor()->getId() !== $reproductor->getId()) {
            throw $this->createNotFoundException();
        }
        if ($r = $this->denegarSiCsrfInvalido($request)) { return $r; }

        if ($c->puedeMarcarVisto()) {
            $quien = $this->getUser()?->getUserIdentifier();
            $c->marcarVisto($quien);
            $this->historial->registrar($reproductor, 'comando', 'info',
                'Se marcó como visto el resultado del reinicio ' . ($c->esEquipo() ? 'del equipo' : 'del programa')
                . ' pedido el ' . $c->getPedidoEn()->format('d/m') . ' a las ' . $c->getPedidoEn()->format('H:i')
                . ($quien ? ' (' . $quien . ').' : '.'),
                ['comando_id' => $c->getId(), 'estado' => 'visto']);
            $this->doctrine->getManager('SPUI')->flush();
            $this->historial->avisar([(int) $reproductor->getId()]);
        }

        return $this->respuestaAccion($request, true, '');
    }

    /** Un sync manual, como mucho cada 30 s: deja lugar en el límite de 4 por minuto para el periódico y los avisos. */
    private const SYNC_MANUAL_ESPERA_SEG = 30;

    private function respuestaAccion(Request $request, bool $ok, string $mensaje, ?string $tipo = null): Response
    {
        if ($request->isXmlHttpRequest()) {
            // success:true + type:warning: no es un error del operador, es un aviso.
            $datos = ['success' => $ok || $tipo === 'warning', 'message' => $mensaje];
            if ($tipo !== null) {
                $datos['type'] = $tipo;
            }
            return $this->json($datos);
        }
        $this->addFlash($tipo ?? ($ok ? 'success' : 'error'), $mensaje);
        return $this->redirectToRoute('spui_cms_reproductores_index');
    }

    #[Route('/{id}/regenerar-clave', name: 'spui_cms_reproductores_regenerar_clave', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function regenerarClave(int $id, Request $request): Response
    {
        $reproductor = $this->repo->find($id);
        if (!$reproductor) {
            throw $this->createNotFoundException();
        }
        if ($r = $this->denegarSiCsrfInvalido($request)) { return $r; }

        // De todas las acciones del CMS, ésta es la que peor tolera que el
        // equipo esté offline: la clave nueva hay que copiarla a mano al
        // spui.env de la Raspberry, y hasta que alguien lo haga físicamente el
        // reproductor queda sin poder autenticarse.
        if ($r = $this->bloquearSiOffline([$reproductor], $request, 'spui_cms_reproductores_index')) {
            return $r;
        }

        // Al Historial del equipo: quién la regeneró. Va en el mismo flush.
        $this->historial->registrar($reproductor, 'clave', 'info', 'Se regeneró la clave'
            . ($this->getUser() ? ' (' . $this->getUser()->getUserIdentifier() . ')' : '')
            . '. Hasta que se cargue la nueva en la Pi, no puede sincronizar.');

        // Se guarda ANTES de pisarla: tarea 1.4, para poder distinguir en el
        // dashboard un intento con esta clave vieja (la Pi real, con el .env
        // sin actualizar) de un intento genuinamente desconocido.
        $reproductor->marcarHashAnterior($reproductor->getApiKeyHash());

        $rawKey = bin2hex(random_bytes(32));
        $reproductor->setApiKeyHash(hash('sha256', $rawKey));
        $this->em()->flush();

        // Obligatorio acá: la contraseña MQTT se deriva de la API key, así que
        // regenerarla sin sincronizar el broker dejaría al equipo autenticando
        // bien por HTTP pero rechazado en MQTT — se quedaría sin alertas sin
        // ningún error visible en el CMS.
        $mqttOk = $this->mqttSecurity->sincronizar($reproductor, $rawKey);
        $this->historial->avisar([(int) $reproductor->getId()]);

        // La clave nueva se muestra una única vez, en el modal (showApiKeyModal).
        return $this->json([
            'success'  => true,
            'apiKey'   => $rawKey,
            'hostname' => $reproductor->getHostname(),
            'mqttOk'   => $mqttOk,
            'message'  => 'Clave nueva generada para «' . $reproductor->getHostname() . '».'
                . ' Cargala en la Raspberry Pi en lugar de la anterior: hasta entonces no va a recibir cambios.'
                . ($mqttOk ? '' : ' Atención: no se pudo habilitar su acceso a los avisos instantáneos;'
                    . ' volvé a regenerar la clave más tarde.'),
        ]);
    }

    #[Route('/{id}/eliminar', name: 'spui_cms_reproductores_eliminar', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function eliminar(int $id, Request $request): Response
    {
        $reproductor = $this->repo->find($id);
        if (!$reproductor) {
            throw $this->createNotFoundException();
        }
        if ($r = $this->denegarSiCsrfInvalido($request)) { return $r; }

        if (!$reproductor->getPantallas()->isEmpty()) {
            $msg = 'No se puede eliminar: tiene ' . $reproductor->getPantallas()->count() . ' pantalla(s) asignada(s). Desasignálas primero desde cada pantalla.';
            if ($request->isXmlHttpRequest()) {
                return $this->json(['success' => false, 'message' => $msg], 422);
            }
            $this->addFlash('error', $msg);
            return $this->redirectToRoute('spui_cms_reproductores_index');
        }

        // Excepción deliberada a la regla de bloquear todo lo que toque un
        // reproductor desconectado: dar de baja un equipo es justamente lo que
        // se hace CUANDO se rompió y no va a volver. Bloquearlo por estar
        // offline dejaba el hardware muerto imposible de sacar del sistema sin
        // tocar la base a mano. No hay riesgo de descoordinación: no cambia
        // nada de lo que una pantalla activa esté mostrando — la fila se va del
        // CMS y la credencial MQTT se revoca acá abajo.
        //
        // Revocar antes de borrar la fila: después ya no se puede derivar el
        // usuario MQTT, y la credencial quedaría válida en el broker para
        // siempre — un equipo dado de baja podría seguir conectándose.
        //
        // El resultado NO se descarta: si el broker está caído, la revocación
        // falla y la credencial queda huérfana sin posibilidad de limpiarla
        // después (el usuario se deriva del id, que está por desaparecer). Hay
        // que avisarlo, igual que hacen crear y regenerar-clave.
        $usuarioMqtt = $reproductor->mqttUsuario();
        $mqttOk      = $this->mqttSecurity->revocar($reproductor);

        $hostname = $reproductor->getHostname();
        $this->em()->remove($reproductor);
        $this->em()->flush();

        $msg = 'Reproductor «' . $hostname . '» eliminado.';
        if (!$mqttOk) {
            // El comando para limpiarlo a mano va al log, no a la pantalla (H5, 15/12/2026).
            $this->logger->warning('Reproductor {host} eliminado, pero su usuario {usuario} sigue habilitado en el broker. '
                . 'Borrarlo a mano: mosquitto_ctrl -u spui-admin -h 127.0.0.1 dynsec deleteClient {usuario}',
                ['host' => $hostname, 'usuario' => $usuarioMqtt]);
            $msg .= ' Atención: no se le pudo quitar el acceso a los avisos instantáneos.'
                . ' Avisale a quien administra el servidor (quedó anotado en el registro del sistema).';
        }

        if ($request->isXmlHttpRequest()) {
            return $this->json([
                'success' => true,
                'mqttOk'  => $mqttOk,
                'type'    => $mqttOk ? 'success' : 'warning',
                'message' => $msg,
            ]);
        }
        $this->addFlash($mqttOk ? 'success' : 'warning', $msg);
        return $this->redirectToRoute('spui_cms_reproductores_index');
    }
}
