<?php

declare(strict_types=1);

namespace Shared\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Etapa 6b-2 de las notificaciones (23/12/2026): cuándo vence lo que avisa un
 * aviso, y con cuántos días de anticipación lo quiere ver cada usuario.
 */
final class Version20261223113413 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Avisos de vencimiento: aviso.vence_en y preferencia_notificacion.anticipacion_dias (7 por defecto).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE aviso ADD vence_en DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\'');
        $this->addSql('ALTER TABLE preferencia_notificacion ADD anticipacion_dias SMALLINT DEFAULT 7 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE aviso DROP vence_en');
        $this->addSql('ALTER TABLE preferencia_notificacion DROP anticipacion_dias');
    }
}
