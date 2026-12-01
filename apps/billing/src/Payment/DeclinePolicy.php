<?php

declare(strict_types=1);

namespace App\Payment;

use MSSTC4PHP\ValueObject\Financial\Banking\Ru\AccountNumber;
use MSSTC4PHP\ValueObject\Financial\Banking\Ru\Bik;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class DeclinePolicy
{
    public function __construct(
        #[Autowire(env: 'int:BILLING_DECLINE_ABOVE')]
        private int $declineAbove,
    ) {
    }

    /**
     * The library only reports the control key; declining a wrong one is this showcase's own business rule. A null
     * key (an account outside the scheme of Order 515, such as a treasury account) is not a reason to decline.
     */
    public function approves(int $amount, ?AccountNumber $ruAccount = null, ?Bik $bik = null): bool
    {
        if ($ruAccount instanceof AccountNumber && $bik instanceof Bik && $ruAccount->hasValidKeyFor($bik) === false) {
            return false;
        }

        return $amount <= $this->declineAbove;
    }
}
