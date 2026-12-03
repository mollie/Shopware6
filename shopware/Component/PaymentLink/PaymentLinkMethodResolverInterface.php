<?php
declare(strict_types=1);

namespace Mollie\Shopware\Component\PaymentLink;

use Mollie\Shopware\Component\Mollie\PaymentMethod;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

interface PaymentLinkMethodResolverInterface
{
    public function resolve(PaymentMethod $orderPaymentMethod, string $salesChannelId, SalesChannelContext $salesChannelContext): PaymentLinkMethods;
}
