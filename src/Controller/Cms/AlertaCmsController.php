<?php

declare(strict_types=1);

namespace SPUI\Controller\Cms;

use SPUI\Service\FiltroListado;
use SPUI\Service\BusquedaListado;
use SPUI\Service\Paginador;
use Doctrine\Persistence\ManagerRegistry;
use SPUI\Entity\AlertaEmergencia;
use SPUI\Form\AlertaType;
use SPUI\Repository\AlertaEmergenciaRepository;
use SPUI\Service\AlcanceReproductorService;
use SPUI\Service\AlertaPublisherService;
use SPUI\Service\HistorialAlertasService;
use SPUI\Service\MediaStorageService;
use SPUI\Service\UsuarioResolverService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/spui/alertas')]
class AlertaCmsController extends AbstractController
{
    use CsrfProtegidoTrait;
    use LimiteSubidaTrait;

    /**
     * Sólo mp3/wav — evita la ambigüedad de .ogg (audio vs video, ver
     * MediaController::tipoMime) y alcanza para un clip corto de alarma.
     *
     * Validación propia y no MediaStorageService::validar(): ese método sólo
     * admite imagen/video (el sistema no reproduce audio suelto en pantalla),
     * con límites pensados para eso — un video institucional puede pesar
     * mucho más que el clip corto de una alarma.
     */
    private const SONIDO_MIME_PERMITIDOS = ['audio/mpeg', 'audio/mp3', 'audio/wav', 'audio/x-wav', 'audio/wave'];
    private const SONIDO_EXTENSIONES_PERMITIDAS = ['mp3', 'wav'];
    private const SONIDO_TAMANIO_MAXIMO = 5 * 1024 * 1024;   // 5 MB — un clip de alarma es corto

    public function __construct(
        private readonly AlertaEmergenciaRepository $repo,
        private readonly AlertaPublisherService $publisher,
        private readonly AlcanceReproductorService $alcance,
        private readonly ManagerRegistry $doctrine,
        private readonly MediaStorageService $media,
        private readonly UsuarioResolverService $usuarios,
        private readonly HistorialAlertasService $historialAlertas,
    ) {}

    private function em()
    {
        return $this->doctrine->getManager('SPUI');
    }

    /**
     * Activa la alerta y la publica a sus pantallas: lo mismo para el botón
     * Activar del listado y para "Guardar y activar" del alta.
     *
     * Un reproductor desconectado no la frena (31/12/2026, decisión de Mateo):
     * bloquear sólo conseguía que tampoco la recibieran las pantallas que sí
     * están conectadas, y en una emergencia eso es lo peor. El que está caído
     * se pone al día solo al volver, porque su primer sync le dice si hay una
     * alerta activa o ninguna (pi-client/main.py, alerta_segun_sync). El aviso
     * nombra esas pantallas: ver avisoDesconectadas().
     *
     * @return string|null Por qué no se activó, en palabras del operador, o null si se activó.
     */
    private function activarYPublicar(AlertaEmergencia $alerta): ?string
    {
        if ($alerta->haExpirado()) {
            return 'Su fecha de vencimiento ya pasó.';
        }
        $alerta->activar();
        // La historia, para el reporte semanal (etapa 9): quién y desde cuándo.
        $this->historialAlertas->activada($alerta, $this->getUser()?->getUserIdentifier());
        $this->em()->flush();
        $this->publisher->publicarActivacion($alerta);
        return null;
    }

    /** "todas las pantallas" o "3 pantallas", para los avisos. */
    private function destinoTexto(AlertaEmergencia $alerta): string
    {
        if ($alerta->esGlobal()) {
            return 'todas las pantallas';
        }
        $n = $alerta->getPantallas()->count();
        return $n === 1 ? '1 pantalla' : $n . ' pantallas';
    }

    /**
     * Aviso de una alerta recién activada: «ya se muestra en …» si todas sus
     * pantallas están conectadas; si no, en amarillo y con las que la van a
     * mostrar recién cuando vuelvan.
     *
     * @return array{0: string, 1: string} [mensaje, tipo]
     */
    private function avisoActivada(AlertaEmergencia $alerta, string $hecho): array
    {
        $caidas = $this->avisoDesconectadas($alerta, 'la va a mostrar cuando vuelva', 'la van a mostrar cuando vuelvan');
        if ($caidas === null) {
            return ['Alerta «' . $alerta->getTitulo() . '» ' . $hecho . ': ya se muestra en ' . $this->destinoTexto($alerta) . '.', 'success'];
        }
        return ['Alerta «' . $alerta->getTitulo() . '» ' . $hecho . ' para ' . $this->destinoTexto($alerta) . '. ' . $caidas, 'warning'];
    }

    /**
     * Las pantallas del destino con el reproductor desconectado, completas
     * («La pantalla «Hall» tiene…», «Las pantallas «Hall» y «Biblioteca» tienen…»),
     * o null si no hay ninguna.
     */
    private function avisoDesconectadas(AlertaEmergencia $alerta, string $queHaceUna, string $queHacenVarias): ?string
    {
        $offline = $this->alcance->idsOfflineDeUnaVez();
        $nombres = [];
        foreach ($this->alcance->deAlerta($alerta) as $reproductor) {
            if (!isset($offline[$reproductor->getId()])) {
                continue;
            }
            foreach ($reproductor->getPantallas() as $pantalla) {
                if ($alerta->esGlobal() || $alerta->getPantallas()->contains($pantalla)) {
                    $nombres[] = '«' . $pantalla->getNombre() . '»';
                }
            }
        }
        $nombres = array_values(array_unique($nombres));
        if ($nombres === []) {
            return null;
        }
        if (count($nombres) === 1) {
            return 'La pantalla ' . $nombres[0] . ' tiene el reproductor desconectado: ' . $queHaceUna . '.';
        }
        $ultima = array_pop($nombres);
        return 'Las pantallas ' . implode(', ', $nombres) . ' y ' . $ultima
            . ' tienen el reproductor desconectado: ' . $queHacenVarias . '.';
    }

    /**
     * HTML del formulario de alerta (alta si $alerta es null).
     *
     * Le pasa siempre el peso máximo real del sonido, para que
     * validacion-vivo.js avise debajo del campo apenas se elige uno demasiado
     * pesado, sin mandarlo.
     */
    private function vistaFormulario(FormInterface $form, ?AlertaEmergencia $alerta = null, ?string $errorSonido = null): string
    {
        $vars = [
            'form'             => $form,
            'max_bytes_sonido' => $this->limiteArchivoBytes(self::SONIDO_TAMANIO_MAXIMO),
            'error_sonido'     => $errorSonido,
        ];
        if ($alerta !== null) {
            $vars += ['alerta' => $alerta, 'modo' => 'edicion'];
        }

        return $this->renderView('@SPUI/alertas/_form.html.twig', $vars);
    }

    /** Error del archivo de sonido: el form redibujado con el mensaje debajo del campo. */
    private function errorSonido(Request $request, FormInterface $form, string $mensaje, ?AlertaEmergencia $alerta = null): Response
    {
        if (!$request->isXmlHttpRequest()) {
            $this->addFlash('error', $mensaje);
            return $this->redirectToRoute('spui_cms_alertas_index');
        }

        return $this->json(['success' => false, 'html' => $this->vistaFormulario($form, $alerta, $mensaje)]);
    }

    /**
     * Aplica el archivo de sonido subido (si vino) o lo quita (si se marcó
     * "sonido_quitar"). No toca nada si no vino ninguna de las dos cosas —
     * así una edición que no toca el sonido no lo borra por accidente.
     *
     * @return string|null Mensaje de error en español, o null si quedó aplicado.
     */
    private function aplicarSonido(AlertaEmergencia $alerta, Request $request): ?string
    {
        $archivo = $request->files->get('sonido_archivo');

        if ($archivo instanceof UploadedFile) {
            if (!$archivo->isValid()) {
                return 'El archivo de sonido no se subió correctamente. Probá de nuevo.';
            }
            if ($archivo->getSize() > self::SONIDO_TAMANIO_MAXIMO) {
                return 'El archivo de sonido pesa más de 5 MB. Usá un clip más corto.';
            }
            $mime = $archivo->getMimeType();
            if (!in_array($mime, self::SONIDO_MIME_PERMITIDOS, true)) {
                return 'Formato de sonido no admitido. Se aceptan MP3 y WAV.';
            }
            $ext = strtolower($archivo->guessExtension() ?? $archivo->getClientOriginalExtension() ?? '');
            if (!in_array($ext, self::SONIDO_EXTENSIONES_PERMITIDAS, true)) {
                return 'Formato de sonido no admitido. Se aceptan MP3 y WAV.';
            }

            // Se guarda ANTES de borrar el viejo: si el almacenamiento falla
            // (S3 caído, disco lleno), la alerta no se queda sin sonido.
            //
            // sonidoArchivo guarda la ruta relativa completa
            // ('uploads/spui/alertas/<nombre>'), igual formato que
            // Contenido::rutaArchivo — así MediaStorageService::rutaParaUrl()
            // sabe en qué subcarpeta buscarlo sin adivinar nada.
            $anterior = $alerta->getSonidoArchivo();
            $hash     = $this->media->hashArchivoSubido($archivo);
            $ruta     = $this->media->guardar($archivo, 'alertas');

            $alerta->setSonidoArchivo($ruta);
            $alerta->setSonidoHashArchivo($hash);
            $alerta->setSonidoNombreOriginal($archivo->getClientOriginalName());

            $this->borrarSonido($anterior);

            return null;
        }

        if ($request->request->getBoolean('sonido_quitar')) {
            $this->borrarSonido($alerta->getSonidoArchivo());
            $alerta->setSonidoArchivo(null);
            $alerta->setSonidoHashArchivo(null);
            $alerta->setSonidoNombreOriginal(null);
        }

        return null;
    }

    private function borrarSonido(?string $rutaRelativa): void
    {
        $this->media->borrar($rutaRelativa);
    }

    #[Route('', name: 'spui_cms_alertas_index', methods: ['GET'])]
    public function index(Request $request, Paginador $paginador, FiltroListado $filtro, BusquedaListado $busqueda): Response
    {
        // Buscador (?q=, a medida que se escribe: core/busqueda-lista.js), sobre
        // e.titulo, e.mensaje.
        $q      = $busqueda->texto($request);
        $campos = ['e.titulo', 'e.mensaje'];
        $joins  = [];
        $contar = $busqueda->contador($this->repo, $q, $campos, $joins);
        // Chips de filtro (?estado=…) y de orden (?orden=…), que se combinan;
        // paginado en el servidor, de a Paginador::POR_PAGINA (?pagina=N).
        // Con "Todas", las activas siguen arriba de todo.
        $estado = $filtro->grupo($contar, $request, 'estado', 'Estado', [
            ''          => ['Todas', []],
            'activas'   => ['Activas', ['activa' => true]],
            'inactivas' => ['Inactivas', ['activa' => false]],
        ]);
        $orden = $filtro->orden($request, 'orden', 'Orden', [
            ''      => ['Mayor prioridad primero', ['activa' => 'DESC', 'prioridad' => 'DESC', 'creadaEn' => 'DESC']],
            'menor' => ['Menor prioridad primero', ['activa' => 'DESC', 'prioridad' => 'ASC', 'creadaEn' => 'DESC']],
        ]);
        $paginacion = $paginador->paginarConsulta($busqueda->consulta($this->repo, $estado['criterio'], $q, $campos, $joins, $orden['orden']), $request);

        return $this->render('@SPUI/alertas/index.html.twig', [
            'alertas'     => $paginacion['items'],
            'filtros'     => [$estado, $orden],
            'paginacion'  => $paginacion,
            'busqueda'    => $q,
        ]);
    }

    #[Route('/nueva', name: 'spui_cms_alertas_nueva_form', methods: ['GET', 'POST'])]
    public function nueva(Request $request): Response
    {
        $alerta = new AlertaEmergencia();
        $alerta->setPrioridad(10);
        $form = $this->createForm(AlertaType::class, $alerta, [
            'action' => $this->generateUrl('spui_cms_alertas_nueva_form'),
        ]);
        $form->handleRequest($request);

        if ($request->isMethod('POST') && ($errLimite = $this->excedioLimiteSubida($request))) {
            if ($request->isXmlHttpRequest()) {
                return $this->json(['success' => false, 'message' => $errLimite, 'type' => 'error'], 422);
            }
            $this->addFlash('error', $errLimite);
            return $this->redirectToRoute('spui_cms_alertas_index');
        }

        if ($form->isSubmitted() && $form->isValid()) {
            if ($errorSonido = $this->aplicarSonido($alerta, $request)) {
                // Error de campo: se redibuja el form con el mensaje debajo
                // del sonido (sólo 'html', sin 'message': modal.js ignora el
                // message cuando hay html). El archivo no es un campo del
                // FormType, por eso va como variable aparte.
                return $this->errorSonido($request, $form, $errorSonido);
            }

            $alerta->setCreadoPorId((int) $this->getUser()->getId());
            $this->em()->persist($alerta);
            $this->em()->flush();

            // "Guardar y activar" (sólo en el alta): primero se guarda, como
            // "Solo guardar", y después se activa igual que con el botón Activar
            // del listado. Si no se puede activar (la alerta ya vencida), queda
            // guardada e inactiva, y el aviso lo dice. Evaluación heurística H1,
            // 15/12/2026. Un reproductor desconectado ya no la frena (31/12/2026).
            if ($request->request->getString('accion') === 'activar') {
                $noActivada = $this->activarYPublicar($alerta);
                [$msg, $tipo] = $noActivada === null
                    ? $this->avisoActivada($alerta, 'guardada y activada')
                    : ['Alerta «' . $alerta->getTitulo() . '» guardada, pero no se activó. ' . $noActivada, 'warning'];
            } else {
                $msg  = 'Alerta «' . $alerta->getTitulo() . '» guardada. Todavía no se muestra en ninguna pantalla: '
                    . 'activala desde el listado cuando corresponda.';
                $tipo = 'success';
            }
            if ($request->isXmlHttpRequest()) {
                return $this->json(['success' => true, 'message' => $msg, 'type' => $tipo]);
            }
            $this->addFlash($tipo, $msg);
            return $this->redirectToRoute('spui_cms_alertas_index');
        }

        if ($request->isXmlHttpRequest()) {
            return $this->json([
                'title' => 'Nueva alerta',
                'html'  => $this->vistaFormulario($form),
            ]);
        }

        return $this->redirectToRoute('spui_cms_alertas_index');
    }

    /** Detalle completo de la alerta (modal "Ver"). */
    #[Route('/{id}/ver', name: 'spui_cms_alertas_ver', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function ver(int $id, Request $request): Response
    {
        $alerta = $this->repo->find($id);
        if (!$alerta) {
            throw $this->createNotFoundException();
        }

        if ($request->isXmlHttpRequest()) {
            return $this->json([
                'title' => 'Alerta: ' . $alerta->getTitulo(),
                'html'  => $this->renderView('@SPUI/alertas/_view.html.twig', [
                    'alerta'           => $alerta,
                    'creado_por_email' => $this->usuarios->email($alerta->getCreadoPorId()),
                ]),
            ]);
        }

        return $this->redirectToRoute('spui_cms_alertas_index');
    }

    /**
     * Editar una alerta. Sólo si está inactiva: cambiarle el texto mientras se
     * está mostrando en las pantallas dejaría al CMS y a los nodos desincronizados
     * (el push por MQTT ya salió con el contenido viejo).
     */
    #[Route('/{id}/editar', name: 'spui_cms_alertas_editar', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function editar(int $id, Request $request): Response
    {
        $alerta = $this->repo->find($id);
        if (!$alerta) {
            throw $this->createNotFoundException();
        }

        if ($alerta->isActiva()) {
            $msg = 'No se puede editar una alerta activa. Desactivala primero.';
            if ($request->isXmlHttpRequest()) {
                // En POST el JS espera {success:false}; en GET espera {title,html},
                // así que se responde 200 con el motivo dentro del modal.
                if ($request->isMethod('POST')) {
                    return $this->json(['success' => false, 'message' => $msg, 'type' => 'warning'], 422);
                }
                return $this->json([
                    'title' => 'Alerta activa',
                    'html'  => '<div class="alert alert-warning mb-0">' . $msg . '</div>'
                             . '<div class="d-flex justify-content-end pt-3 mt-3 border-top">'
                             . '<button type="button" class="unraf-btn spui-btn-back" data-spui-close>Entendido</button></div>',
                ]);
            }
            $this->addFlash('warning', $msg);
            return $this->redirectToRoute('spui_cms_alertas_index');
        }

        $form = $this->createForm(AlertaType::class, $alerta, [
            'action' => $this->generateUrl('spui_cms_alertas_editar', ['id' => $id]),
        ]);
        $form->handleRequest($request);

        if ($request->isMethod('POST') && ($errLimite = $this->excedioLimiteSubida($request))) {
            if ($request->isXmlHttpRequest()) {
                return $this->json(['success' => false, 'message' => $errLimite, 'type' => 'error'], 422);
            }
            $this->addFlash('error', $errLimite);
            return $this->redirectToRoute('spui_cms_alertas_index');
        }

        if ($form->isSubmitted() && $form->isValid()) {
            if ($errorSonido = $this->aplicarSonido($alerta, $request)) {
                return $this->errorSonido($request, $form, $errorSonido, $alerta);
            }

            $this->em()->flush();
            $msg = 'Alerta «' . $alerta->getTitulo() . '» actualizada.';
            if ($request->isXmlHttpRequest()) {
                return $this->json(['success' => true, 'message' => $msg]);
            }
            $this->addFlash('success', $msg);
            return $this->redirectToRoute('spui_cms_alertas_index');
        }

        if ($request->isXmlHttpRequest()) {
            return $this->json([
                'title' => 'Editar: ' . $alerta->getTitulo(),
                'html'  => $this->vistaFormulario($form, $alerta),
            ]);
        }

        return $this->redirectToRoute('spui_cms_alertas_index');
    }

    #[Route('/{id}/activar', name: 'spui_cms_alertas_activar', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function activar(int $id, Request $request): Response
    {
        $alerta = $this->repo->find($id);
        if (!$alerta) { throw $this->createNotFoundException(); }
        if ($r = $this->denegarSiCsrfInvalido($request)) { return $r; }

        if ($alerta->isActiva()) {
            $msg = 'La alerta ya está activa.';
            if ($request->isXmlHttpRequest()) {
                return $this->json(['success' => false, 'message' => $msg, 'type' => 'warning'], 422);
            }
            $this->addFlash('warning', $msg);
            return $this->redirectToRoute('spui_cms_alertas_index');
        }
        if ($alerta->haExpirado()) {
            $msg = 'La alerta expiró y no puede activarse.';
            if ($request->isXmlHttpRequest()) {
                return $this->json(['success' => false, 'message' => $msg], 422);
            }
            $this->addFlash('error', $msg);
            return $this->redirectToRoute('spui_cms_alertas_index');
        }

        // Sin bloqueo por reproductor desconectado: ver activarYPublicar().
        $this->activarYPublicar($alerta);
        [$msg, $tipo] = $this->avisoActivada($alerta, 'activada');
        if ($request->isXmlHttpRequest()) {
            return $this->json(['success' => true, 'message' => $msg, 'type' => $tipo]);
        }
        $this->addFlash($tipo, $msg);
        return $this->redirectToRoute('spui_cms_alertas_index');
    }

    #[Route('/{id}/desactivar', name: 'spui_cms_alertas_desactivar', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function desactivar(int $id, Request $request): Response
    {
        $alerta = $this->repo->find($id);
        if (!$alerta) { throw $this->createNotFoundException(); }
        if ($r = $this->denegarSiCsrfInvalido($request)) { return $r; }

        if (!$alerta->isActiva()) {
            $msg = 'La alerta ya está inactiva.';
            if ($request->isXmlHttpRequest()) {
                return $this->json(['success' => false, 'message' => $msg, 'type' => 'warning'], 422);
            }
            $this->addFlash('warning', $msg);
            return $this->redirectToRoute('spui_cms_alertas_index');
        }

        // Sin bloqueo por reproductor desconectado (31/12/2026): una alerta en
        // curso tiene que poder apagarse siempre. El que está caído la deja de
        // mostrar al volver, con su primer sync (ver activarYPublicar()).
        $alerta->desactivar();
        $this->historialAlertas->terminada($alerta, \SPUI\Entity\ActivacionAlerta::DESACTIVADA);
        $this->em()->flush();
        $this->publisher->publicarDesactivacion($alerta);
        $msg  = 'Alerta «' . $alerta->getTitulo() . '» desactivada.';
        $tipo = 'success';
        $caidas = $this->avisoDesconectadas($alerta, 'la va a dejar de mostrar cuando vuelva', 'la van a dejar de mostrar cuando vuelvan');
        if ($caidas !== null) {
            $msg .= ' ' . $caidas;
            $tipo = 'warning';
        }
        if ($request->isXmlHttpRequest()) {
            return $this->json(['success' => true, 'message' => $msg, 'type' => $tipo]);
        }
        $this->addFlash($tipo, $msg);
        return $this->redirectToRoute('spui_cms_alertas_index');
    }

    #[Route('/{id}/eliminar', name: 'spui_cms_alertas_eliminar', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function eliminar(int $id, Request $request): Response
    {
        $alerta = $this->repo->find($id);
        if (!$alerta) { throw $this->createNotFoundException(); }
        if ($r = $this->denegarSiCsrfInvalido($request)) { return $r; }

        if ($alerta->isActiva()) {
            $msg = 'No se puede eliminar una alerta activa. Desactivala primero.';
            if ($request->isXmlHttpRequest()) {
                return $this->json(['success' => false, 'message' => $msg], 422);
            }
            $this->addFlash('error', $msg);
            return $this->redirectToRoute('spui_cms_alertas_index');
        }

        $titulo = $alerta->getTitulo();
        $this->borrarSonido($alerta->getSonidoArchivo());
        $this->em()->remove($alerta);
        $this->em()->flush();
        $msg = 'Alerta «' . $titulo . '» eliminada.';
        if ($request->isXmlHttpRequest()) {
            return $this->json(['success' => true, 'message' => $msg]);
        }
        $this->addFlash('success', $msg);
        return $this->redirectToRoute('spui_cms_alertas_index');
    }

    /**
     * Escucha el sonido subido antes de activar la alerta. Ruta aparte de
     * /api/spui/media/{filename}: esa exige X-Api-Key (es para el Pi), el
     * navegador del CMS no la tiene — acá alcanza con la sesión normal del
     * firewall de /spui/... .
     */
    #[Route('/{id}/sonido-preview', name: 'spui_cms_alertas_sonido_preview', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function sonidoPreview(int $id): Response
    {
        $alerta = $this->repo->find($id);
        if (!$alerta || $alerta->getSonidoArchivo() === null) {
            throw $this->createNotFoundException();
        }

        $rutaRelativa = $alerta->getSonidoArchivo();

        // No BinaryFileResponse: eso sólo sirve un archivo del disco local, y
        // con S3 el sonido no vive ahí. media->leer() abstrae los dos casos
        // igual que ya hace MediaController para la Pi — acá el destino es el
        // navegador del CMS, no la Pi, pero el mecanismo es el mismo.
        $contenido = $this->media->leer($rutaRelativa);
        if ($contenido === null) {
            throw $this->createNotFoundException();
        }

        $response = new Response($contenido, Response::HTTP_OK);
        $response->headers->set(
            'Content-Type',
            str_ends_with(strtolower($rutaRelativa), '.wav') ? 'audio/wav' : 'audio/mpeg',
        );
        return $response;
    }
}
