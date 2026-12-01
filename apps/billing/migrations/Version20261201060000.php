<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201060000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Value objects: money as minor units plus currency, payment instrument and creditor reference';
    }

    public function up(Schema $schema): void
    {
        // The old amount was minor units of EUR, the only currency before.
        $this->addSql('ALTER TABLE payment ADD amount_minor_units BIGINT DEFAULT NULL');
        $this->addSql("ALTER TABLE payment ADD amount_currency VARCHAR(3) DEFAULT 'EUR' NOT NULL");
        $this->addSql('UPDATE payment SET amount_minor_units = amount');
        $this->addSql('ALTER TABLE payment ALTER amount_minor_units SET NOT NULL');
        $this->addSql('ALTER TABLE payment ALTER amount_currency DROP DEFAULT');
        $this->addSql('ALTER TABLE payment DROP amount');
        $this->addSql('ALTER TABLE payment ADD reference VARCHAR(25) DEFAULT NULL');
        $this->addSql('ALTER TABLE payment ADD iban VARCHAR(34) DEFAULT NULL');
        $this->addSql('ALTER TABLE payment ADD bic VARCHAR(11) DEFAULT NULL');
        $this->addSql('ALTER TABLE payment ADD masked_card VARCHAR(19) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE payment ADD amount INT DEFAULT NULL');
        $this->addSql('UPDATE payment SET amount = amount_minor_units');
        $this->addSql('ALTER TABLE payment ALTER amount SET NOT NULL');
        $this->addSql('ALTER TABLE payment DROP amount_minor_units, DROP amount_currency, DROP reference, DROP iban, DROP bic, DROP masked_card');
    }
}
