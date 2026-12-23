<?php

declare(strict_types=1);

namespace Shared\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Volumen por pantalla (diciembre 2026, etapa 3 del plan de diciembre): el del
 * contenido y el de las alertas, de 0 a 100, relativos al volumen del TV.
 * Las pantallas que ya existen quedan al 100 %, como sonaban hasta ahora.
 */
final class Version20261218215849 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'pantalla: volumen del contenido y de las alertas.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE pantalla ADD volumen_contenido SMALLINT UNSIGNED DEFAULT 100 NOT NULL, ADD volumen_alertas SMALLINT UNSIGNED DEFAULT 100 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE pantalla DROP volumen_contenido, DROP volumen_alertas');
    }
}
