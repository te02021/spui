<?php

declare(strict_types=1);

namespace Shared\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Etapa 5 de las notificaciones (22/12/2026): preferencias de avisos por usuario.
 */
final class Version20261222134641 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'preferencia_notificacion: qué categorías ve cada usuario en la campana y de qué edificios.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE preferencia_notificacion (id INT UNSIGNED AUTO_INCREMENT NOT NULL, usuario_id INT NOT NULL, categorias_panel JSON DEFAULT NULL, ambito_edificios JSON DEFAULT NULL, actualizado_en DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', UNIQUE INDEX uniq_preferencia_usuario (usuario_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE preferencia_notificacion');
    }
}
