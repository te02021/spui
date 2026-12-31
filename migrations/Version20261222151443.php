<?php

declare(strict_types=1);

namespace Shared\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Etapa 6a de las notificaciones (22/12/2026): quién silenció un aviso, o le quitó el silencio, y por qué.
 */
final class Version20261222151443 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'aviso_silencio: la historia de los silencios de cada aviso.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE aviso_silencio (id INT UNSIGNED AUTO_INCREMENT NOT NULL, aviso_id INT UNSIGNED NOT NULL, accion VARCHAR(10) NOT NULL, motivo LONGTEXT DEFAULT NULL, por_id INT NOT NULL, por VARCHAR(180) NOT NULL, en DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', INDEX IDX_6F0BF6C79D17A5A7 (aviso_id), INDEX idx_aviso_silencio_aviso (aviso_id, en), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE aviso_silencio ADD CONSTRAINT FK_6F0BF6C79D17A5A7 FOREIGN KEY (aviso_id) REFERENCES aviso (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE aviso_silencio DROP FOREIGN KEY FK_6F0BF6C79D17A5A7');
        $this->addSql('DROP TABLE aviso_silencio');
    }
}
