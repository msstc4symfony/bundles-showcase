<?php

declare(strict_types=1);

namespace App\Application\Order\Create;

use App\Entity\UsdtNetwork;
use LogicException;
use MSSTC4PHP\ValueObject\Crypto\AddressParser;
use MSSTC4PHP\ValueObject\Crypto\Evm\Address as EvmAddress;
use MSSTC4PHP\ValueObject\Crypto\Tron\Address as TronAddress;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * A USDT payout: the buyer names the network and the address is parsed for that network only, never guessed from its
 * shape (an EVM address is valid on every EVM chain). A valid checksum proves neither ownership nor the token network.
 */
final readonly class UsdtInput
{
    /** Parsed once, for the validator and the Action; null when the network or the address is missing or refused. */
    private TronAddress|EvmAddress|null $parsed;

    public function __construct(
        #[Assert\NotNull]
        public ?UsdtNetwork $network = null,
        #[Assert\NotNull]
        public ?string $address = null,
    ) {
        $parsed = $network instanceof UsdtNetwork && $address !== null ? AddressParser::tryParse($address, $network->addressNetwork()) : null;
        // Tron and EVM parse to their own classes; anything else would be a library change, treated as refused.
        $this->parsed = $parsed instanceof TronAddress || $parsed instanceof EvmAddress ? $parsed : null;
    }

    #[Assert\Callback]
    public function validateAddress(ExecutionContextInterface $context): void
    {
        if ($this->network instanceof UsdtNetwork && $this->address !== null && $this->parsed === null) {
            $context->buildViolation('This value is not a valid address on the given network.')->atPath('address')->addViolation();
        }
    }

    public function walletAddress(): TronAddress|EvmAddress
    {
        return $this->parsed ?? throw new LogicException('A USDT payout without a valid address passed validation.');
    }
}
