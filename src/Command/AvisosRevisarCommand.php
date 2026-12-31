<?php

declare(strict_types=1);

namespace SPUI\Command;

use SPUI\Service\AvisosService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Revisa los avisos una vez: abre lo nuevo y cierra lo que ya no pasa
 * (diciembre 2026). En operación normal NO hace falta: spui:mqtt:subscribe
 * lo hace solo cada SPUI_INTERVALO_AVISOS_SEG. Sirve para la verificación y
 * el diagnóstico, o si el daemon no está corriendo.
 *
 *   php bin/console spui:avisos:revisar --id=spui
 */
#[AsCommand(
    name: 'spui:avisos:revisar',
    description: 'Abre los avisos nuevos y cierra los que ya no pasan (lo hace solo spui:mqtt:subscribe).',
)]
class AvisosRevisarCommand extends Command
{
    public function __construct(private readonly AvisosService $avisos)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $r = $this->avisos->revisar();
        (new SymfonyStyle($input, $output))->success(sprintf('Avisos: %d abierto(s) y %d cerrado(s).', $r['abiertos'], $r['cerrados']));
        return Command::SUCCESS;
    }
}
