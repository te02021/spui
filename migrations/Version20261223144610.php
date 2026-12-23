<?php

declare(strict_types=1);

namespace Shared\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Etapa 9 de las notificaciones (23/12/2026): el reporte semanal. Sus
 * opciones en preferencia_notificacion, la historia de activaciones de las
 * alertas (quién y cuánto duró) y cada escaneo de un QR con su hora (para
 * contar los de la semana).
 */
final class Version20261223144610 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Reporte semanal: activacion_alerta, escaneo_qr y las opciones del semanal en preferencia_notificacion.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE activacion_alerta (id INT UNSIGNED AUTO_INCREMENT NOT NULL, alerta_id INT UNSIGNED NOT NULL, activada_en DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', activada_por VARCHAR(180) DEFAULT NULL, terminada_en DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\', como_termino VARCHAR(12) DEFAULT NULL, INDEX IDX_E88BB2BCA3F9317E (alerta_id), INDEX idx_activacion_alerta_en (activada_en), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('CREATE TABLE escaneo_qr (id INT UNSIGNED AUTO_INCREMENT NOT NULL, codigo_qr_id INT UNSIGNED NOT NULL, en DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', INDEX IDX_8169F8339751B5A (codigo_qr_id), INDEX idx_escaneo_qr_en (en), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE activacion_alerta ADD CONSTRAINT FK_E88BB2BCA3F9317E FOREIGN KEY (alerta_id) REFERENCES alerta_emergencia (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE escaneo_qr ADD CONSTRAINT FK_8169F8339751B5A FOREIGN KEY (codigo_qr_id) REFERENCES codigo_qr (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE preferencia_notificacion ADD semanal_activo TINYINT(1) DEFAULT 1 NOT NULL, ADD semanal_dia SMALLINT DEFAULT 1 NOT NULL, ADD semanal_hora VARCHAR(5) DEFAULT \'07:30\' NOT NULL');
        // Una alerta que ya está activa: su activación queda abierta, para que
        // al desactivarla se sepa cuánto duró.
        $this->addSql('INSERT INTO activacion_alerta (alerta_id, activada_en, activada_por) SELECT id, activada_en, NULL FROM alerta_emergencia WHERE activa = 1 AND activada_en IS NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE activacion_alerta DROP FOREIGN KEY FK_E88BB2BCA3F9317E');
        $this->addSql('ALTER TABLE escaneo_qr DROP FOREIGN KEY FK_8169F8339751B5A');
        $this->addSql('DROP TABLE activacion_alerta');
        $this->addSql('DROP TABLE escaneo_qr');
        $this->addSql('ALTER TABLE preferencia_notificacion DROP semanal_activo, DROP semanal_dia, DROP semanal_hora');
    }
}
