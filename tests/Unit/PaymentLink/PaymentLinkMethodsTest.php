<?php
declare(strict_types=1);

namespace Mollie\Shopware\Unit\PaymentLink;

use Mollie\Shopware\Component\Mollie\PaymentMethod as MolliePaymentMethod;
use Mollie\Shopware\Component\PaymentLink\PaymentLinkMethods;
use Mollie\Shopware\Unit\Payment\Fake\FakeBankTransferPaymentHandler;
use Mollie\Shopware\Unit\Payment\Fake\FakePaymentLinkAwarePaymentHandler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PaymentLinkMethods::class)]
final class PaymentLinkMethodsTest extends TestCase
{
    public function testALinkForBankTransferAloneIsBankTransferOnly(): void
    {
        $methods = new PaymentLinkMethods(['banktransfer'], new FakeBankTransferPaymentHandler(), false);

        $this->assertTrue($methods->isBankTransferOnly());
    }

    /**
     * As soon as the customer may pick a method at Mollie, bank transfer is no longer the only way
     * to pay - even when it is the only method offered right now.
     */
    public function testALinkWithMethodSelectionIsNotBankTransferOnly(): void
    {
        $methods = new PaymentLinkMethods(['banktransfer'], new FakeBankTransferPaymentHandler(), true);

        $this->assertFalse($methods->isBankTransferOnly());
    }

    public function testALinkForAnotherMethodIsNotBankTransferOnly(): void
    {
        $methods = new PaymentLinkMethods(['paypal'], new FakePaymentLinkAwarePaymentHandler(MolliePaymentMethod::PAYPAL), false);

        $this->assertFalse($methods->isBankTransferOnly());
    }

    public function testALinkWithoutASingleMethodIsNotBankTransferOnly(): void
    {
        $methods = new PaymentLinkMethods([], null, false);

        $this->assertFalse($methods->isBankTransferOnly());
    }
}
