<?php
declare(strict_types=1);

namespace Mollie\Shopware\Unit\Payment\Token\Fake;

use Mollie\Shopware\Component\Payment\Token\FinalizeUrlBuilderInterface;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;

final class FakeFinalizeUrlBuilder implements FinalizeUrlBuilderInterface
{
    /** @var list<array{transactionId: string, salesChannelId: string, finishUrl: string, errorUrl: string}> */
    private array $calls = [];

    public function __construct(private string $finalizeUrl = 'https://shop.test/payment/finalize-transaction?_sw_payment_token=generated-token')
    {
    }

    public function build(OrderTransactionEntity $transaction, string $salesChannelId, string $finishUrl, string $errorUrl): string
    {
        $this->calls[] = [
            'transactionId' => $transaction->getId(),
            'salesChannelId' => $salesChannelId,
            'finishUrl' => $finishUrl,
            'errorUrl' => $errorUrl,
        ];

        return $this->finalizeUrl;
    }

    /**
     * @return array{transactionId: string, salesChannelId: string, finishUrl: string, errorUrl: string}
     */
    public function getLastCall(): array
    {
        $lastCall = end($this->calls);
        if ($lastCall === false) {
            throw new \RuntimeException('No finalize url was built.');
        }

        return $lastCall;
    }
}
