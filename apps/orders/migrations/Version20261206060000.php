<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261206060000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Buyer postal and electronic address, invoice type code, USDT payout address on Tron or Ethereum';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE orders ADD buyer_address TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE orders ADD buyer_electronic_address VARCHAR(259) DEFAULT NULL');
        $this->addSql('ALTER TABLE orders ADD invoice_type_code VARCHAR(3) DEFAULT \'380\' NOT NULL');
        $this->addSql('ALTER TABLE orders ADD payment_tron_address VARCHAR(34) DEFAULT NULL');
        $this->addSql('ALTER TABLE orders ADD payment_evm_address VARCHAR(42) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE orders DROP buyer_address, DROP buyer_electronic_address, DROP invoice_type_code, DROP payment_tron_address, DROP payment_evm_address');
    }
}
