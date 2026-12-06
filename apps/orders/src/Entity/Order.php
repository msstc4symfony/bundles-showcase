<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\OrderRepository;
use DateTimeImmutable;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use MSSTC4PHP\ValueObject\Doctrine\Orm\Embeddable\MoneyAmount;
use MSSTC4PHP\ValueObject\EInvoicing\Doctrine\Orm\InvoiceTypeCodeType;
use MSSTC4PHP\ValueObject\EInvoicing\En16931\InvoiceTypeCode;
use MSSTC4PHP\ValueObject\Financial\Doctrine\Orm\CreditorReferenceType;
use MSSTC4PHP\ValueObject\Financial\Reference\CreditorReference;
use MSSTC4PHP\ValueObject\Gs1\Key\Gtin;
use MSSTC4PHP\ValueObject\I18n\CurrencyCode;
use MSSTC4PHP\ValueObject\Identifiers\Publication\Isbn;
use Symfony\Component\Uid\Uuid;
use Webmozart\Assert\Assert;

#[ORM\Entity(repositoryClass: OrderRepository::class)]
#[ORM\Table(name: 'orders')]
#[ORM\Index(name: 'orders_buyer_vat_number', columns: ['buyer_vat_number'])]
final class Order
{
    public const int MAX_ITEMS = 100;

    #[ORM\Id]
    #[ORM\Column(type: Types::GUID)]
    private readonly string $id;

    #[ORM\Column(enumType: OrderStatus::class)]
    private OrderStatus $status = OrderStatus::Pending;

    #[ORM\Column]
    private readonly DateTimeImmutable $createdAt;

    #[ORM\Embedded(class: Buyer::class, columnPrefix: 'buyer_')]
    private readonly Buyer $buyer;

    #[ORM\Embedded(class: PaymentInstrument::class, columnPrefix: 'payment_')]
    private readonly PaymentInstrument $payment;

    /** EN 16931 BT-3; orders created before the column read as a commercial invoice (the column default). */
    #[ORM\Column(type: InvoiceTypeCodeType::NAME, options: ['default' => InvoiceTypeCode::COMMERCIAL_INVOICE])]
    private readonly InvoiceTypeCode $invoiceTypeCode;

    /** Issued by billing for an approved bank-account payment, null until the payment result arrives. */
    #[ORM\Column(type: CreditorReferenceType::NAME, nullable: true)]
    private ?CreditorReference $paymentReference = null;

    /** @var Collection<int, OrderItem> */
    #[ORM\OneToMany(targetEntity: OrderItem::class, mappedBy: 'order', cascade: ['persist'])]
    #[ORM\OrderBy(['id' => 'ASC'])]
    private Collection $items;

    /**
     * @param int $amount minor units of $currency; the column predates the currency and keeps its meaning
     */
    public function __construct(
        #[ORM\Column]
        private readonly int $amount,
        #[ORM\Column(length: 3, enumType: CurrencyCode::class)]
        private readonly CurrencyCode $currency = CurrencyCode::EUR,
        ?Buyer $buyer = null,
        ?PaymentInstrument $payment = null,
        ?InvoiceTypeCode $invoiceTypeCode = null,
    ) {
        Assert::positiveInteger($amount);
        // Refuses a currency without ISO 4217 minor units (a historic code), which has no money scale.
        new MoneyAmount($amount, $currency);
        $this->id = Uuid::v7()->toRfc4122();
        $this->createdAt = new DateTimeImmutable();
        $this->buyer = $buyer ?? new Buyer();
        $this->payment = $payment ?? PaymentInstrument::none();
        $this->invoiceTypeCode = $invoiceTypeCode ?? InvoiceTypeCode::from(InvoiceTypeCode::COMMERCIAL_INVOICE);
        $this->items = new ArrayCollection();
    }

    public function id(): string
    {
        return $this->id;
    }

    public function amount(): int
    {
        return $this->amount;
    }

    public function currency(): CurrencyCode
    {
        return $this->currency;
    }

    public function total(): MoneyAmount
    {
        return new MoneyAmount($this->amount, $this->currency);
    }

    public function status(): OrderStatus
    {
        return $this->status;
    }

    public function createdAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function buyer(): ?Buyer
    {
        return $this->buyer->isEmpty() ? null : $this->buyer;
    }

    public function payment(): ?PaymentInstrument
    {
        return $this->payment->isNone() ? null : $this->payment;
    }

    public function invoiceTypeCode(): InvoiceTypeCode
    {
        return $this->invoiceTypeCode;
    }

    public function paymentReference(): ?CreditorReference
    {
        return $this->paymentReference;
    }

    public function addItem(Gtin|Isbn $product, int $quantity): void
    {
        Assert::lessThan($this->items->count(), self::MAX_ITEMS, 'An order holds at most %2$s items.');
        $this->items->add(new OrderItem($this, $product, $quantity));
    }

    /**
     * @return list<OrderItem>
     */
    public function items(): array
    {
        return array_values($this->items->toArray());
    }

    public function applyPayment(bool $approved, ?CreditorReference $reference = null): void
    {
        // A redelivered result must not flip an order that is already settled.
        if ($this->status !== OrderStatus::Pending) {
            return;
        }

        $this->status = $approved ? OrderStatus::Paid : OrderStatus::Declined;
        $this->paymentReference = $reference;
    }
}
