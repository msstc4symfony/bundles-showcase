<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Order\Create;

use App\Application\Order\Create\Output;
use App\Application\Order\Create\OutputLogBuilder;
use App\Entity\Buyer;
use App\Entity\Order;
use App\Order\OrderView;
use MSSTC4PHP\ValueObject\I18n\CountryCode;
use MSSTC4PHP\ValueObject\Postal\PostalAddress;
use Msstc4Symfony\LogicBundle\Application\Action\OutputInterface;
use PHPUnit\Framework\TestCase;

final class OutputLogBuilderTest extends TestCase
{
    public function testLogsTheCreatedOrder(): void
    {
        $builder = new OutputLogBuilder();
        $output = new Output(new OrderView('0190e0f6-0000-7000-8000-000000000001', 'pending', 150, 'EUR', '380', null, [], null));

        self::assertTrue($builder->supports($output));
        self::assertSame(
            ['order_id' => '0190e0f6-0000-7000-8000-000000000001', 'status' => 'pending', 'amount' => 150],
            $builder->build($output),
        );
    }

    public function testLogsThePostalAddressOnlyMasked(): void
    {
        $order = new Order(150, buyer: new Buyer(country: CountryCode::DE, address: PostalAddress::of(CountryCode::DE, 'Musterstadt', ['Musterstraße 1'], '12345')));

        $context = new OutputLogBuilder()->build(new Output(OrderView::of($order)));

        self::assertSame('***, Musterstadt, 12***, DE', $context['buyer_address'] ?? null);
        $logged = json_encode($context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        self::assertStringNotContainsString('Musterstraße', $logged);
        self::assertStringNotContainsString('12345', $logged);
    }

    public function testIgnoresOtherOutputs(): void
    {
        self::assertFalse(new OutputLogBuilder()->supports(new class implements OutputInterface {}));
    }
}
