<?php
/**
 * Qué dirección codifica el PNG de un QR (22/12/2026): nunca una que el
 * celular que escanea entiende como él mismo (127.0.0.1, ::1, localhost) ni un
 * nombre que sólo resuelve este equipo (intranet). En esos casos, la IP de red
 * del equipo, con el puerto del pedido. Una IP de red o un dominio con el que
 * se entra al CMS se respetan.
 *
 * Sin base ni red: sólo QrGeneratorService, con pedidos armados a mano.
 * Uso: php tools/verificacion/qr_direccion.php   (sale con 1 si algún caso falla)
 */

declare(strict_types=1);

require __DIR__ . '/../../../../vendor/autoload.php';

use SPUI\Service\QrGeneratorService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

$rutas = new RouteCollection();
$rutas->add('spui_qr_redirect', new Route('/api/spui/qr/{id}/r'));
$router = new UrlGenerator($rutas, new RequestContext());

$fallas = 0;
$ver = function (string $que, bool $ok) use (&$fallas): void {
    echo ($ok ? '  OK    ' : '  FALLA ') . $que . "\n";
    if (!$ok) $fallas++;
};
$base = function (string $url) use ($router): array {
    $pila = new RequestStack();
    $pila->push(Request::create($url));
    $qr = new QrGeneratorService($router, $pila);
    return [$qr->baseUrl(), $qr->urlRedirectEsAlcanzable()];
};
$host = fn(string $url): string => trim((string) parse_url($url, PHP_URL_HOST), '[]');
$local = fn(string $h): bool => $h === 'localhost' || $h === 'intranet' || str_starts_with($h, '127.') || $h === '::1';

[$red] = $base('http://intranet/spui/contenidos');
$hayRed = filter_var($host($red), FILTER_VALIDATE_IP) !== false;
echo $hayRed ? "  (IP de red de este equipo: {$host($red)})\n" : "  (este equipo no tiene IP de red: se omiten los casos que la necesitan)\n";

foreach (['http://127.0.0.1:8099/spui', 'http://127.0.0.1/spui', 'http://[::1]:8080/spui', 'http://localhost/spui', 'http://intranet/spui'] as $u) {
    [$b, $alcanzable] = $base($u);
    if ($hayRed) {
        $puerto = parse_url($u, PHP_URL_PORT);
        $ver("$u → $b (la IP de red" . ($puerto ? ", con el puerto $puerto" : '') . ')',
            !$local($host($b)) && $host($b) === $host($red) && parse_url($b, PHP_URL_PORT) === $puerto && $alcanzable);
    } else {
        $ver("$u → $b: el panel avisa que no es alcanzable", !$alcanzable);
    }
}
foreach (['http://10.20.30.40/spui' => 'http://10.20.30.40', 'https://intranet.unraf.edu.ar/Intranet/public/spui' => 'https://intranet.unraf.edu.ar'] as $u => $esperada) {
    [$b, $alcanzable] = $base($u);
    $ver("$u → $b (se respeta)", $b === $esperada && $alcanzable);
}

// Un PNG viejo con loopback adentro se rehace: su rango no es mejor que el de la IP de red.
$ver('un PNG con 127.0.0.1 se puede reemplazar por la IP de red (mismo rango)',
    QrGeneratorService::rangoDeBase('http://127.0.0.1:8099/api/spui/qr/1/r') >= QrGeneratorService::rangoDeBase('http://10.20.30.41/api/spui/qr/1/r'));
$ver('y el dominio sigue sin bajar a una IP',
    QrGeneratorService::rangoDeBase('https://intranet.unraf.edu.ar/api/spui/qr/1/r') < QrGeneratorService::rangoDeBase('http://10.20.30.41/api/spui/qr/1/r'));

printf("\nQR, dirección: %d falla(s).\n", $fallas);
exit($fallas ? 1 : 0);
