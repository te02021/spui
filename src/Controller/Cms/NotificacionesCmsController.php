<?php

declare(strict_types=1);

namespace SPUI\Controller\Cms;

use SPUI\Entity\Edificio;
use SPUI\Form\PreferenciaNotificacionType;
use SPUI\Service\AvisosService;
use SPUI\Service\CorreoAvisosService;
use SPUI\Service\PreferenciasService;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Las preferencias de avisos de cada usuario (diciembre 2026, etapa 5): qué
 * categorías le aparecen en la campana y de qué edificios. Página propia, no
 * modal. Lo del correo y los vencimientos se suma en su etapa.
 */
#[Route('/spui/notificaciones')]
final class NotificacionesCmsController extends AbstractController
{
    use CsrfProtegidoTrait;

    public function __construct(
        private readonly PreferenciasService $preferencias,
        private readonly AvisosService $avisos,
        private readonly ManagerRegistry $doctrine,
        private readonly CorreoAvisosService $correo,
    ) {
    }

    #[Route('', name: 'spui_cms_notificaciones', methods: ['GET', 'POST'])]
    public function index(Request $request): Response
    {
        $usuario = $this->getUser();
        $id = $usuario !== null && method_exists($usuario, 'getId') ? $usuario->getId() : null;
        if (!is_int($id)) {
            throw $this->createAccessDeniedException();
        }

        $pref = $this->preferencias->paraUsuario($id);
        $form = $this->createForm(PreferenciaNotificacionType::class, $pref);
        if ($pref->getAmbitoEdificios() !== []) {
            $form->get('edificios')->setData(
                $this->doctrine->getManager('SPUI')->getRepository(Edificio::class)->findBy(['id' => $pref->getAmbitoEdificios()])
            );
        }
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            foreach (PreferenciasService::CATEGORIAS_CON_AVISOS as $cat) {
                $pref->setVerEnCampana($cat, (bool) $form->get('cat_' . $cat)->getData());
                $pref->setVerEnCorreo($cat, (bool) $form->get('correo_' . $cat)->getData());
            }
            $pref->setDiarioDias(array_map('intval', $form->get('diarioDias')->getData() ?? []));
            $pref->setAmbitoEdificios($form->get('ambito')->getData() === 'elegir'
                ? array_map(static fn(Edificio $e) => (int) $e->getId(), [...($form->get('edificios')->getData() ?? [])])
                : []);
            $this->preferencias->guardar($pref);
            $this->avisos->preferenciasCambiaron($id);
            $this->addFlash('success', 'Ajustes de notificaciones guardados.');
            return $this->redirectToRoute('spui_cms_notificaciones');
        }

        return $this->render('@SPUI/notificaciones/index.html.twig', [
            'form' => $form,
            'categorias' => PreferenciasService::CATEGORIAS_CON_AVISOS,
            // Correo (etapa 8): si el servidor lo tiene encendido, y a qué casilla.
            'correo_servidor' => $this->correo->activo(),
            'correo_guardado' => $pref->isCorreoActivo() && $pref->getId() !== null,
            'email' => method_exists($usuario, 'getEmail') ? $usuario->getEmail() : $usuario->getUserIdentifier(),
        ], new Response(null, $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    /**
     * El reporte de hoy, ahora, para ver cómo llega (etapa 8). No cuenta como
     * el diario: el de su hora sale igual.
     */
    #[Route('/reporte-prueba', name: 'spui_cms_notificaciones_reporte_prueba', methods: ['POST'])]
    public function reportePrueba(Request $request): Response
    {
        if ($r = $this->denegarSiCsrfInvalido($request)) { return $r; }
        $usuario = $this->getUser();
        $id = $usuario !== null && method_exists($usuario, 'getId') ? $usuario->getId() : null;
        if (!is_int($id)) {
            throw $this->createAccessDeniedException();
        }
        $error = $this->correo->enviarDiarioAhora($id);
        return $this->json($error === null
            ? ['success' => true, 'message' => 'Listo: te mandamos el reporte de hoy. Puede tardar unos minutos en llegar.']
            : ['success' => false, 'message' => $error]);
    }
}
