<?php

declare(strict_types=1);

namespace SPUI\Controller\Cms;

use SPUI\Entity\Aviso;
use SPUI\Entity\Edificio;
use SPUI\Repository\AvisoRepository;
use SPUI\Repository\AvisoSilencioRepository;
use SPUI\Service\AvisosService;
use SPUI\Service\BusquedaListado;
use SPUI\Service\FiltroListado;
use SPUI\Service\Paginador;
use SPUI\Service\PreferenciasService;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * La campana del encabezado (diciembre 2026, etapa 4 de las notificaciones) y
 * la página Avisos (etapa 6a).
 *
 * El número y el panel son de cada usuario: leído o no. core/campana.js pide
 * el contador sólo cuando llega la señal MQTT de que algo cambió
 * (spui/cms/avisos), o cada 2 minutos mientras el broker no esté; el panel,
 * cuando se abre.
 *
 * La página Avisos es la historia: abiertos, silenciados y cerrados, con sus
 * filtros. Silenciar es para todos, con un motivo obligatorio, y queda en la
 * historia (decisión de Mateo, 15/12/2026).
 */
#[Route('/spui/avisos')]
final class AvisosCmsController extends AbstractController
{
    use CsrfProtegidoTrait;

    /** Lo más largo que se acepta como motivo: un renglón largo o dos, no un informe. */
    private const MOTIVO_MAXIMO = 500;

    public function __construct(
        private readonly AvisosService $avisos,
        private readonly AvisoRepository $repo,
        private readonly AvisoSilencioRepository $silencios,
        private readonly PreferenciasService $preferencias,
        private readonly ManagerRegistry $doctrine,
    ) {
    }

    #[Route('', name: 'spui_cms_avisos_index', methods: ['GET'])]
    public function index(Request $request, Paginador $paginador, FiltroListado $filtro, BusquedaListado $busqueda): Response
    {
        $this->avisos->revisarSistema();
        $q      = $busqueda->texto($request);
        $mio    = $this->preferencias->paraUsuario($this->usuarioId());
        $contar = $this->repo->contadorHistoria($q, $mio);

        // Cada grupo cuenta con lo que eligieron los otros (FiltroListado).
        $elegido = static fn(string $param, array $validos): array =>
            in_array($request->query->getString($param), $validos, true) ? [$param => $request->query->getString($param)] : [];
        $categorias = PreferenciasService::CATEGORIAS_CON_AVISOS;
        $edificios  = $this->doctrine->getManager('SPUI')->getRepository(Edificio::class)->findBy([], ['nombre' => 'ASC']);
        $idsEdif    = array_map(static fn(Edificio $e) => (string) $e->getId(), $edificios);
        $otros = static fn(string $sin): array =>
            ($sin === 'estado' ? [] : ['estado' => in_array($request->query->getString('estado'), ['cerrados', 'silenciados', 'todos'], true) ? $request->query->getString('estado') : 'abiertos'])
            + ($sin === 'nivel' ? [] : $elegido('nivel', array_keys(Aviso::NIVELES)))
            + ($sin === 'categoria' ? [] : $elegido('categoria', $categorias))
            + ($sin === 'edificio' ? [] : $elegido('edificio', [...$idsEdif, 'sin']))
            + ($sin === 'mio' ? [] : $elegido('mio', ['si']));

        $grupos = [
            $filtro->grupo($contar, $request, 'estado', 'Estado', [
                ''            => ['Abiertos', ['estado' => 'abiertos']],
                'silenciados' => ['Silenciados', ['estado' => 'silenciados']],
                'cerrados'    => ['Cerrados', ['estado' => 'cerrados']],
                'todos'       => ['Todos', ['estado' => 'todos']],
            ], $otros('estado')),
            $filtro->grupo($contar, $request, 'nivel', 'Nivel', ['' => ['Todos', []]]
                + array_map(static fn(string $n) => [$n, ['nivel' => array_search($n, Aviso::NIVELES, true)]], Aviso::NIVELES), $otros('nivel')),
            $filtro->grupo($contar, $request, 'categoria', 'Categoría', ['' => ['Todas', []]]
                + array_combine($categorias, array_map(static fn(string $c) => [Aviso::CATEGORIAS[$c], ['categoria' => $c]], $categorias)), $otros('categoria')),
            $filtro->grupo($contar, $request, 'edificio', 'Edificio', ['' => ['Todos', []]]
                + array_combine($idsEdif, array_map(static fn(Edificio $e) => [$e->getNombre(), ['edificio' => (string) $e->getId()]], $edificios))
                + ['sin' => ['Sin edificio', ['edificio' => 'sin']]], $otros('edificio')),
            $filtro->grupo($contar, $request, 'mio', 'Mostrar', [
                ''   => ['Todos los avisos', []],
                'si' => ['Según mis ajustes', ['mio' => true]],
            ], $otros('mio')),
        ];
        $criterio = array_merge(...array_map(static fn(array $g) => $g['criterio'], $grupos));
        $paginacion = $paginador->paginarConsulta($this->repo->historia($criterio, $q, $mio), $request);

        return $this->render('@SPUI/avisos/index.html.twig', [
            'avisos'     => $paginacion['items'],
            'silencios'  => $this->silencios->dePorAviso($paginacion['items']),
            'filtros'    => $grupos,
            'paginacion' => $paginacion,
            'busqueda'   => $q,
            'edificios'  => array_combine(array_map(static fn(Edificio $e) => (int) $e->getId(), $edificios), $edificios),
        ]);
    }

    /**
     * Silenciar, con su motivo: el modal (GET) y lo que guarda (POST). El
     * error del motivo va debajo del campo, en el mismo modal.
     */
    #[Route('/{id}/silenciar', name: 'spui_cms_avisos_silenciar', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function silenciar(int $id, Request $request): Response
    {
        $aviso = $this->repo->find($id);
        if (!$aviso) {
            throw $this->createNotFoundException();
        }
        if (!$request->isXmlHttpRequest()) {
            return $this->redirectToRoute('spui_cms_avisos_index');
        }
        if (!$aviso->estaAbierto() || $aviso->estaSilenciado()) {
            return $this->json(['success' => false, 'type' => 'warning',
                'message' => $aviso->estaAbierto() ? 'Este aviso ya estaba silenciado.' : 'Este aviso ya se cerró: no hace falta silenciarlo.'], 409);
        }

        $motivo = '';
        $error  = null;
        if ($request->isMethod('POST')) {
            if ($r = $this->denegarSiCsrfInvalido($request)) { return $r; }
            $motivo = trim((string) $request->request->get('motivo', ''));
            if ($motivo === '') {
                $error = 'Escribí por qué lo silenciás: lo van a leer los demás.';
            } elseif (mb_strlen($motivo) > self::MOTIVO_MAXIMO) {
                $error = sprintf('Usá hasta %d caracteres (escribiste %d).', self::MOTIVO_MAXIMO, mb_strlen($motivo));
            } else {
                $this->avisos->silenciar($aviso, $this->usuarioId(), $this->getUser()?->getUserIdentifier() ?? '', $motivo);
                return $this->json(['success' => true, 'message' => 'Aviso silenciado para todos.']);
            }
        }

        $html = $this->renderView('@SPUI/avisos/_silenciar.html.twig', [
            'aviso' => $aviso, 'motivo' => $motivo, 'error' => $error, 'maximo' => self::MOTIVO_MAXIMO,
        ]);
        return $error !== null
            ? $this->json(['success' => false, 'html' => $html], 422)
            : $this->json(['title' => 'Silenciar aviso', 'html' => $html]);
    }

    #[Route('/{id}/quitar-silencio', name: 'spui_cms_avisos_quitar_silencio', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function quitarSilencio(int $id, Request $request): Response
    {
        if ($r = $this->denegarSiCsrfInvalido($request)) { return $r; }
        $aviso = $this->repo->find($id);
        if (!$aviso) {
            throw $this->createNotFoundException();
        }
        if (!$this->avisos->quitarSilencio($aviso, $this->usuarioId(), $this->getUser()?->getUserIdentifier() ?? '')) {
            return $this->json(['success' => false, 'type' => 'warning',
                'message' => $aviso->estaAbierto() ? 'Este aviso ya no estaba silenciado.' : 'Este aviso ya se cerró.'], 409);
        }
        return $this->json(['success' => true, 'message' => 'El aviso vuelve a la campana de todos.']);
    }

    /** {"no_leidos": 3, "urgentes": 1, "v": 42}: unos 50 bytes. */
    #[Route('/contador', name: 'spui_cms_avisos_contador', methods: ['GET'])]
    public function contador(): JsonResponse
    {
        $this->avisos->revisarSistema();
        return $this->json($this->avisos->contadorPara($this->usuarioId()));
    }

    /** El contenido del panel, un fragmento de HTML. */
    #[Route('/panel', name: 'spui_cms_avisos_panel', methods: ['GET'])]
    public function panel(): Response
    {
        return $this->render('@SPUI/avisos/_campana_panel.html.twig', [
            'filas'   => $this->avisos->panelPara($this->usuarioId()),
            // Los que no ve por sus preferencias: se lo dice, para que no crea
            // que no pasa nada (etapa 5, 22/12/2026).
            'ocultos' => $this->avisos->ocultosPara($this->usuarioId()),
        ]);
    }

    /** Al tocar un aviso: queda leído para este usuario y el navegador sigue al enlace. */
    #[Route('/{id}/leido', name: 'spui_cms_avisos_leido', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function leido(int $id, Request $request): Response
    {
        if ($r = $this->denegarSiCsrfInvalido($request)) { return $r; }
        $this->avisos->marcarLeidos($this->usuarioId(), [$id], $this->pestana($request));
        return $this->json($this->avisos->contadorPara($this->usuarioId()));
    }

    #[Route('/leidos', name: 'spui_cms_avisos_leidos', methods: ['POST'])]
    public function leidos(Request $request): Response
    {
        if ($r = $this->denegarSiCsrfInvalido($request)) { return $r; }
        $this->avisos->marcarLeidos($this->usuarioId(), null, $this->pestana($request));
        return $this->json($this->avisos->contadorPara($this->usuarioId()));
    }

    /** La pestaña que marcó (core/campana.js): la señal la ignora. Sólo letras y números. */
    private function pestana(Request $request): ?string
    {
        $p = (string) $request->request->get('_pestana', '');
        return preg_match('/^[a-z0-9]{4,16}$/', $p) ? $p : null;
    }

    private function usuarioId(): int
    {
        $usuario = $this->getUser();
        $id = $usuario !== null && method_exists($usuario, 'getId') ? $usuario->getId() : null;
        if (!is_int($id)) {
            throw $this->createAccessDeniedException();
        }
        return $id;
    }
}
