<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201060000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Value objects: currency, buyer, payment instrument and reference, order items';
    }

    public function up(Schema $schema): void
    {
        // Orders created before the currency existed were EUR; the default only backfills them.
        $this->addSql("ALTER TABLE orders ADD currency VARCHAR(3) DEFAULT 'EUR' NOT NULL");
        $this->addSql('ALTER TABLE orders ALTER currency DROP DEFAULT');
        $this->addSql('ALTER TABLE orders ADD payment_reference VARCHAR(25) DEFAULT NULL');
        $this->addSql('ALTER TABLE orders ADD buyer_email VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE orders ADD buyer_country VARCHAR(2) DEFAULT NULL');
        $this->addSql('ALTER TABLE orders ADD buyer_vat_number VARCHAR(14) DEFAULT NULL');
        $this->addSql('ALTER TABLE orders ADD buyer_contact_name TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE orders ADD payment_iban VARCHAR(34) DEFAULT NULL');
        $this->addSql('ALTER TABLE orders ADD payment_bic VARCHAR(11) DEFAULT NULL');
        $this->addSql('ALTER TABLE orders ADD payment_masked_card VARCHAR(19) DEFAULT NULL');
        $this->addSql('CREATE INDEX orders_buyer_vat_number ON orders (buyer_vat_number)');
        $this->addSql('CREATE TABLE order_items (id UUID NOT NULL, gtin VARCHAR(14) DEFAULT NULL, isbn VARCHAR(13) DEFAULT NULL, quantity INT NOT NULL, order_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_62809DB08D9F6D38 ON order_items (order_id)');
        $this->addSql('ALTER TABLE order_items ADD CONSTRAINT FK_62809DB08D9F6D38 FOREIGN KEY (order_id) REFERENCES orders (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE order_items');
        $this->addSql('DROP INDEX orders_buyer_vat_number');
        $this->addSql('ALTER TABLE orders DROP currency, DROP payment_reference, DROP buyer_email, DROP buyer_country, DROP buyer_vat_number, DROP buyer_contact_name, DROP payment_iban, DROP payment_bic, DROP payment_masked_card');
    }
}
