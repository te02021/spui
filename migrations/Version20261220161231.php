<?php

declare(strict_types=1);

namespace Shared\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Reinicio remoto con chip y modal (20/12/2026): el resultado y los mensajes
 * del Historial completos (antes se cortaban a 300 caracteres) y quién marcó
 * como visto un reinicio que terminó con un problema.
 */
final class Version20261220161231 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'comando_reproductor: visto y resultado completo; evento_reproductor: mensaje completo.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE comando_reproductor ADD visto_en DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\', ADD visto_por VARCHAR(180) DEFAULT NULL, CHANGE resultado resultado LONGTEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE evento_reproductor CHANGE mensaje mensaje LONGTEXT NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE comando_reproductor DROP visto_en, DROP visto_por, CHANGE resultado resultado VARCHAR(300) DEFAULT NULL');
        $this->addSql('ALTER TABLE evento_reproductor CHANGE mensaje mensaje VARCHAR(300) NOT NULL');
    }
}
