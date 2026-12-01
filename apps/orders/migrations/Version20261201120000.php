<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Russian bank details of the payment instrument: account number and BIK';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE orders ADD payment_ru_account VARCHAR(20) DEFAULT NULL');
        $this->addSql('ALTER TABLE orders ADD payment_bik VARCHAR(9) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE orders DROP payment_ru_account, DROP payment_bik');
    }
}
