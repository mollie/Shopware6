<?php
declare(strict_types=1);

namespace Mollie\Shopware\Component\PaymentLink\Route;

use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;

abstract class AbstractPaymentLinkRoute
{
    abstract public function getDecorated(): self;

    abstract public function create(string $orderId, Request $request, SalesChannelContext $salesChannelContext): PaymentLinkResponse;
}
