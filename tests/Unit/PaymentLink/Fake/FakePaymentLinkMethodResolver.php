<?php
declare(strict_types=1);

namespace Mollie\Shopware\Unit\PaymentLink\Fake;

use Mollie\Shopware\Component\Mollie\PaymentMethod;
use Mollie\Shopware\Component\PaymentLink\PaymentLinkMethodResolverInterface;
use Mollie\Shopware\Component\PaymentLink\PaymentLinkMethods;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

final class FakePaymentLinkMethodResolver implements PaymentLinkMethodResolverInterface
{
    private ?PaymentMethod $lastOrderPaymentMethod = null;

    private string $lastSalesChannelId = '';

    public function __construct(private PaymentLinkMethods $paymentLinkMethods)
    {
    }

    public function resolve(PaymentMethod $orderPaymentMethod, string $salesChannelId, SalesChannelContext $salesChannelContext): PaymentLinkMethods
    {
        $this->lastOrderPaymentMethod = $orderPaymentMethod;
        $this->lastSalesChannelId = $salesChannelId;

        return $this->paymentLinkMethods;
    }

    public function getLastOrderPaymentMethod(): ?PaymentMethod
    {
        return $this->lastOrderPaymentMethod;
    }

    public function getLastSalesChannelId(): string
    {
        return $this->lastSalesChannelId;
    }
}
