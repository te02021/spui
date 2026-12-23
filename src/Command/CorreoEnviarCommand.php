<?php

declare(strict_types=1);

namespace SPUI\Command;

use SPUI\Service\CorreoAvisosService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Una vuelta del correo de avisos (diciembre 2026, etapa 8): lo urgente nuevo
 * y los reportes diarios que tocan. En operación normal NO hace falta:
 * spui:mqtt:subscribe lo hace solo, después de revisar los avisos. Sirve para
 * el diagnóstico, o si el daemon no está corriendo.
 *
 *   php bin/console spui:correo:enviar --id=spui
 */
#[AsCommand(
    name: 'spui:correo:enviar',
    description: 'Manda lo urgente nuevo y los reportes diarios y semanales que tocan (lo hace solo spui:mqtt:subscribe).',
)]
class CorreoEnviarCommand extends Command
{
    public function __construct(private readonly CorreoAvisosService $correo)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if (!$this->correo->activo()) {
            $io->note('El correo está desactivado en este servidor (SPUI_CORREO_ACTIVO): no sale nada.');
            return Command::SUCCESS;
        }
        $r = $this->correo->ciclo();
        $io->success(sprintf('Correo: %d urgente(s), %d reporte(s) diario(s), %d semanal(es), %d con error.', $r['urgentes'], $r['diarios'], $r['semanales'], $r['errores']));
        return $r['errores'] > 0 ? Command::FAILURE : Command::SUCCESS;
    }
}
