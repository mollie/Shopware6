<?php
declare(strict_types=1);

namespace Mollie\Shopware\Unit\Subscription\Fake;

use Mollie\Shopware\Component\Subscription\RenewalAddresses;
use Mollie\Shopware\Component\Subscription\SubscriptionGroupCart;
use Mollie\Shopware\Component\Subscription\SubscriptionGroupCartBuilderInterface;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;

final class FakeSubscriptionGroupCartBuilder implements SubscriptionGroupCartBuilderInterface
{
    /** @var list<array{intervalKey:string,addresses:?RenewalAddresses,validateStock:bool}> */
    private array $calls = [];

    private ?SubscriptionGroupCart $stockResponse = null;

    public function __construct(private ?SubscriptionGroupCart $response = null)
    {
    }

    /**
     * The cart Shopware's stock check leaves over; without it the stock-validated call gets the normal response.
     */
    public function setStockResponse(SubscriptionGroupCart $stockResponse): void
    {
        $this->stockResponse = $stockResponse;
    }

    public function setResponse(?SubscriptionGroupCart $response): void
    {
        $this->response = $response;
    }

    public function getCallCount(): int
    {
        return count($this->calls);
    }

    /**
     * @return list<array{intervalKey:string,addresses:?RenewalAddresses,validateStock:bool}>
     */
    public function getCalls(): array
    {
        return $this->calls;
    }

    public function buildGroupCart(
        OrderEntity $order,
        string $intervalKey,
        Context $context,
        ?RenewalAddresses $addresses = null,
        bool $validateStock = false
    ): ?SubscriptionGroupCart {
        $this->calls[] = [
            'intervalKey' => $intervalKey,
            'addresses' => $addresses,
            'validateStock' => $validateStock,
        ];

        if ($validateStock && $this->stockResponse !== null) {
            return $this->stockResponse;
        }

        return $this->response;
    }
}
