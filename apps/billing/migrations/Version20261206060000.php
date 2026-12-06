<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261206060000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'USDT payout address of the payment: Tron or EVM';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE payment ADD tron_address VARCHAR(34) DEFAULT NULL');
        $this->addSql('ALTER TABLE payment ADD evm_address VARCHAR(42) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE payment DROP tron_address, DROP evm_address');
    }
}
