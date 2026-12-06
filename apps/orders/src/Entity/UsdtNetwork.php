<?php

declare(strict_types=1);

namespace App\Entity;

use MSSTC4PHP\ValueObject\Crypto\Network;

/**
 * The token networks the showcase pays USDT out on. The buyer names it: an EVM address is valid on every EVM chain and
 * the library never infers a network from an address.
 */
enum UsdtNetwork: string
{
    case Tron = 'tron';
    case Ethereum = 'ethereum';

    public function addressNetwork(): Network
    {
        return match ($this) {
            self::Tron => Network::Tron,
            self::Ethereum => Network::Evm,
        };
    }
}
