<?php
declare(strict_types=1);

namespace Mollie\Shopware\Unit\Payment\Token\Fake;

use Shopware\Core\Checkout\Payment\Cart\Token\PaymentTokenLifecycle;

final class FakePaymentTokenLifecycle extends PaymentTokenLifecycle
{
    /** @var list<array{tokenId: string, expires: \DateTimeImmutable}> */
    private array $addedTokens = [];

    /**
     * @param list<string> $consumableTokenIds
     */
    public function __construct(private array $consumableTokenIds = [])
    {
    }

    public function isConsumable(string $tokenId): bool
    {
        return in_array($tokenId, $this->consumableTokenIds, true);
    }

    public function addToken(string $tokenId, \DateTimeImmutable $expires): void
    {
        $this->addedTokens[] = ['tokenId' => $tokenId, 'expires' => $expires];
    }

    /**
     * @return list<array{tokenId: string, expires: \DateTimeImmutable}>
     */
    public function getAddedTokens(): array
    {
        return $this->addedTokens;
    }
}
