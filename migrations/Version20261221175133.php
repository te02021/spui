<?php

declare(strict_types=1);

namespace Shared\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Notificaciones, etapa 4 (21/12/2026): el registro de avisos que muestra la
 * campana del encabezado (aviso), quién leyó cada uno (aviso_lectura) y la
 * fecha de alta de cada reproductor (para «nunca dio señal», que espera una
 * hora).
 */
final class Version20261221175133 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'aviso y aviso_lectura (la campana); reproductor.creado_en.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE aviso (id INT UNSIGNED AUTO_INCREMENT NOT NULL, tipo VARCHAR(40) NOT NULL, categoria VARCHAR(20) NOT NULL, nivel VARCHAR(12) NOT NULL, clave VARCHAR(120) NOT NULL, entidad_tipo VARCHAR(30) DEFAULT NULL, entidad_id INT DEFAULT NULL, edificio_id INT DEFAULT NULL, titulo LONGTEXT NOT NULL, detalle LONGTEXT DEFAULT NULL, ruta VARCHAR(80) DEFAULT NULL, ruta_parametros JSON DEFAULT NULL, abierto_en DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', cerrado_en DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\', silenciado_en DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\', silenciado_por_id INT DEFAULT NULL, silenciado_motivo LONGTEXT DEFAULT NULL, INDEX idx_aviso_clave_cerrado (clave, cerrado_en), INDEX idx_aviso_abierto (abierto_en), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('CREATE TABLE aviso_lectura (id INT UNSIGNED AUTO_INCREMENT NOT NULL, aviso_id INT UNSIGNED NOT NULL, usuario_id INT NOT NULL, leido_en DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', INDEX IDX_753B3A5B9D17A5A7 (aviso_id), INDEX idx_aviso_lectura_usuario (usuario_id), UNIQUE INDEX uniq_aviso_lectura (aviso_id, usuario_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE aviso_lectura ADD CONSTRAINT FK_753B3A5B9D17A5A7 FOREIGN KEY (aviso_id) REFERENCES aviso (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE reproductor ADD creado_en DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\'');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE aviso_lectura DROP FOREIGN KEY FK_753B3A5B9D17A5A7');
        $this->addSql('DROP TABLE aviso');
        $this->addSql('DROP TABLE aviso_lectura');
        $this->addSql('ALTER TABLE reproductor DROP creado_en');
    }
}
