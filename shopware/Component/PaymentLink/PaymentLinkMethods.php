<?php
declare(strict_types=1);

namespace Mollie\Shopware\Component\PaymentLink;

use Mollie\Shopware\Component\Payment\Handler\AbstractMolliePaymentHandler;
use Mollie\Shopware\Component\Payment\Handler\BankTransferAwareInterface;

final class PaymentLinkMethods
{
    /**
     * @param string[] $allowedMethods
     */
    public function __construct(
        private array $allowedMethods,
        private ?AbstractMolliePaymentHandler $paymentHandler,
        private bool $methodSelectionAllowed,
    ) {
    }

    /**
     * @return string[]
     */
    public function getAllowedMethods(): array
    {
        return $this->allowedMethods;
    }

    /**
     * Only set when the link offers exactly one method.
     */
    public function getPaymentHandler(): ?AbstractMolliePaymentHandler
    {
        return $this->paymentHandler;
    }

    public function isBankTransferOnly(): bool
    {
        return ! $this->methodSelectionAllowed && $this->paymentHandler instanceof BankTransferAwareInterface;
    }
}
