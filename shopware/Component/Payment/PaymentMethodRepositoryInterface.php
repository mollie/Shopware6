<?php
declare(strict_types=1);

namespace Mollie\Shopware\Component\Payment;

use Mollie\Shopware\Component\Mollie\PaymentMethod;
use Mollie\Shopware\Component\Mollie\PaymentMethodCollection as MolliePaymentMethodCollection;
use Shopware\Core\Checkout\Payment\PaymentMethodCollection;
use Shopware\Core\Checkout\Payment\PaymentMethodEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

interface PaymentMethodRepositoryInterface
{
    public function getIdByPaymentHandler(string $handlerIdentifier, string $salesChannelId, Context $context): ?string;

    public function getIdByPaymentMethod(PaymentMethod $paymentMethod, string $salesChannelId, Context $context): ?string;

    /**
     * Returns the given methods that are active in the sales channel.
     */
    public function filterActive(MolliePaymentMethodCollection $paymentMethods, SalesChannelContext $salesChannelContext): MolliePaymentMethodCollection;

    /**
     * @return PaymentMethodCollection<PaymentMethodEntity>
     */
    public function findAllMollieMethods(Context $context): PaymentMethodCollection;
}
