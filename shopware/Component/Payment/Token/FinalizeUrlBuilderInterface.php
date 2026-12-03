<?php
declare(strict_types=1);

namespace Mollie\Shopware\Component\Payment\Token;

use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;

interface FinalizeUrlBuilderInterface
{
    public function build(OrderTransactionEntity $transaction, string $salesChannelId, string $finishUrl, string $errorUrl): string;
}
