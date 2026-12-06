<?php

declare(strict_types=1);

namespace App\Application\Order\Create;

use App\Entity\UsdtNetwork;
use LogicException;
use MSSTC4PHP\ValueObject\Crypto\Address;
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
    public function __construct(
        #[Assert\NotNull]
        public ?UsdtNetwork $network = null,
        #[Assert\NotNull]
        public ?string $address = null,
    ) {
    }

    #[Assert\Callback]
    public function validateAddress(ExecutionContextInterface $context): void
    {
        if ($this->network instanceof UsdtNetwork && $this->address !== null
            && !AddressParser::tryParse($this->address, $this->network->addressNetwork()) instanceof Address) {
            $context->buildViolation('This value is not a valid address on the given network.')->atPath('address')->addViolation();
        }
    }

    public function walletAddress(): TronAddress|EvmAddress
    {
        if (!$this->network instanceof UsdtNetwork || $this->address === null) {
            throw new LogicException('A USDT payout without a network or an address passed validation.');
        }

        $address = AddressParser::parse($this->address, $this->network->addressNetwork());
        if (!$address instanceof TronAddress && !$address instanceof EvmAddress) {
            throw new LogicException('The Tron and EVM networks parse to their own address classes.');
        }

        return $address;
    }
}
