<?php

declare(strict_types=1);

namespace Shared\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Reinicio remoto (diciembre 2026, etapa 2 del plan de diciembre): cada pedido
 * de reiniciar el programa o el equipo y su resultado. Ver ComandoReproductor.
 */
final class Version20261218144932 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'comando_reproductor: reinicios pedidos desde el CMS y su resultado.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE comando_reproductor (id INT UNSIGNED AUTO_INCREMENT NOT NULL, reproductor_id INT UNSIGNED NOT NULL, accion VARCHAR(20) NOT NULL, pedido_por VARCHAR(180) DEFAULT NULL, pedido_en DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', estado VARCHAR(15) NOT NULL, problemas_antes JSON NOT NULL, recibido_en DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\', volvio_en DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\', problemas_despues JSON DEFAULT NULL, resultado VARCHAR(300) DEFAULT NULL, nivel_resultado VARCHAR(10) DEFAULT NULL, INDEX IDX_DEBE56A2E7089003 (reproductor_id), INDEX idx_comando_reproductor_pedido (reproductor_id, pedido_en), INDEX idx_comando_estado (estado), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE comando_reproductor ADD CONSTRAINT FK_DEBE56A2E7089003 FOREIGN KEY (reproductor_id) REFERENCES reproductor (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE comando_reproductor DROP FOREIGN KEY FK_DEBE56A2E7089003');
        $this->addSql('DROP TABLE comando_reproductor');
    }
}
