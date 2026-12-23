<?php

declare(strict_types=1);

namespace Shared\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Etapa 8 de las notificaciones (23/12/2026): el correo de cada usuario
 * (recibir o no, lo urgente en el momento, qué tipos y el reporte diario) y el
 * registro de cada envío, que evita repetirlos y guarda los errores.
 */
final class Version20261223131546 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Correo de avisos: envio_correo y las opciones de correo en preferencia_notificacion.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE envio_correo (id INT UNSIGNED AUTO_INCREMENT NOT NULL, usuario_id INT NOT NULL, tipo VARCHAR(20) NOT NULL, clave VARCHAR(64) NOT NULL, estado VARCHAR(10) NOT NULL, intentos SMALLINT NOT NULL, error LONGTEXT DEFAULT NULL, enviado_en DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\', actualizado_en DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', INDEX idx_envio_correo_actualizado (actualizado_en), UNIQUE INDEX uniq_envio_correo (usuario_id, tipo, clave), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE preferencia_notificacion ADD correo_activo TINYINT(1) DEFAULT 0 NOT NULL, ADD correo_activo_desde DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\', ADD correo_urgentes TINYINT(1) DEFAULT 1 NOT NULL, ADD categorias_correo JSON DEFAULT NULL, ADD diario_hora VARCHAR(5) DEFAULT \'07:30\' NOT NULL, ADD diario_dias SMALLINT DEFAULT 31 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE envio_correo');
        $this->addSql('ALTER TABLE preferencia_notificacion DROP correo_activo, DROP correo_activo_desde, DROP correo_urgentes, DROP categorias_correo, DROP diario_hora, DROP diario_dias');
    }
}
