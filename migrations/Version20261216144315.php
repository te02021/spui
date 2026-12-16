<?php

declare(strict_types=1);

namespace Shared\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Historial de cada reproductor (diciembre 2026, etapa 1 del plan de diciembre):
 * los eventos que manda la Pi y los que anota el CMS. Ver EventoReproductor.
 */
final class Version20261216144315 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'evento_reproductor: Historial de cada reproductor.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE evento_reproductor (id BIGINT UNSIGNED AUTO_INCREMENT NOT NULL, reproductor_id INT UNSIGNED NOT NULL, uid VARCHAR(36) DEFAULT NULL, tipo VARCHAR(20) NOT NULL, nivel VARCHAR(10) NOT NULL, mensaje VARCHAR(300) NOT NULL, datos JSON DEFAULT NULL, ocurrido_en DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', recibido_en DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', hora_aproximada TINYINT(1) DEFAULT 0 NOT NULL, origen VARCHAR(3) NOT NULL, INDEX IDX_A9AA7416E7089003 (reproductor_id), INDEX idx_evento_reproductor_ocurrido (reproductor_id, ocurrido_en), INDEX idx_evento_ocurrido (ocurrido_en), UNIQUE INDEX uq_evento_reproductor_uid (reproductor_id, uid), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE evento_reproductor ADD CONSTRAINT FK_A9AA7416E7089003 FOREIGN KEY (reproductor_id) REFERENCES reproductor (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE evento_reproductor DROP FOREIGN KEY FK_A9AA7416E7089003');
        $this->addSql('DROP TABLE evento_reproductor');
    }
}
