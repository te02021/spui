<?php

declare(strict_types=1);

namespace SPUI\Controller\Cms;

use SPUI\Service\AvisosService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * La campana del encabezado (diciembre 2026, etapa 4 de las notificaciones).
 *
 * El número y el panel son de cada usuario: leído o no. core/campana.js pide
 * el contador sólo cuando llega la señal MQTT de que algo cambió
 * (spui/cms/avisos), o cada 2 minutos mientras el broker no esté; el panel,
 * cuando se abre.
 */
#[Route('/spui/avisos')]
final class AvisosCmsController extends AbstractController
{
    use CsrfProtegidoTrait;

    public function __construct(private readonly AvisosService $avisos)
    {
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
