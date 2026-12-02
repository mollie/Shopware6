<?php
declare(strict_types=1);

namespace Mollie\Shopware\Unit\Subscriber;

use horstoeko\zugferd\ZugferdDocumentBuilder;
use horstoeko\zugferd\ZugferdProfiles;
use Mollie\Shopware\Component\Mollie\Payment;
use Mollie\Shopware\Component\Mollie\PaymentMethod;
use Mollie\Shopware\Mollie;
use Mollie\Shopware\Subscriber\ZugferdInvoiceGeneratedSubscriber;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Document\DocumentConfiguration;
use Shopware\Core\Checkout\Document\Zugferd\ZugferdDocument;
use Shopware\Core\Checkout\Document\Zugferd\ZugferdInvoiceGeneratedEvent;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Payment\PaymentMethodEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Uuid\Uuid;

#[CoversClass(ZugferdInvoiceGeneratedSubscriber::class)]
final class ZugferdInvoiceGeneratedSubscriberTest extends TestCase
{
    public function testCreditCardWithoutCardNumberFallsBackToOnlinePaymentServiceCode(): void
    {
        $builder = ZugferdDocumentBuilder::createNew(ZugferdProfiles::PROFILE_XRECHNUNG_3);
        $document = new ZugferdDocument($builder);
        $order = $this->buildOrder(PaymentMethod::CREDIT_CARD);

        $subscriber = new ZugferdInvoiceGeneratedSubscriber();
        $subscriber->onInvoiceGenerated($this->buildEvent($document, $order));

        $xml = $builder->getContent();
        $this->assertStringContainsString('SpecifiedTradeSettlementPaymentMeans', $xml);
        $this->assertStringContainsString('<ram:TypeCode>68</ram:TypeCode>', $xml);
        $this->assertStringNotContainsString('ApplicableTradeSettlementFinancialCard', $xml);
    }

    public function testBankTransferAddsPayeeAccount(): void
    {
        $builder = ZugferdDocumentBuilder::createNew(ZugferdProfiles::PROFILE_XRECHNUNG_3);
        $document = new ZugferdDocument($builder);
        $order = $this->buildOrder(PaymentMethod::BANK_TRANSFER);
        $payment = $order->getTransactions()?->last()?->getExtension(Mollie::EXTENSION);
        $this->assertInstanceOf(Payment::class, $payment);
        $payment->setBankName('Stichting Mollie Payments');
        $payment->setBankAccount('NL53ABNA0627535577');
        $payment->setBankBic('ABNANL2A');

        $subscriber = new ZugferdInvoiceGeneratedSubscriber();
        $subscriber->onInvoiceGenerated($this->buildEvent($document, $order));

        $xml = $builder->getContent();
        $this->assertStringContainsString('<ram:TypeCode>58</ram:TypeCode>', $xml);
        $this->assertStringContainsString('<ram:IBANID>NL53ABNA0627535577</ram:IBANID>', $xml);
        $this->assertStringContainsString('<ram:BICID>ABNANL2A</ram:BICID>', $xml);
    }

    public function testBankTransferWithoutPayeeAccountFallsBackToOnlinePaymentServiceCode(): void
    {
        $builder = ZugferdDocumentBuilder::createNew(ZugferdProfiles::PROFILE_XRECHNUNG_3);
        $document = new ZugferdDocument($builder);
        $order = $this->buildOrder(PaymentMethod::BANK_TRANSFER);

        $subscriber = new ZugferdInvoiceGeneratedSubscriber();
        $subscriber->onInvoiceGenerated($this->buildEvent($document, $order));

        $xml = $builder->getContent();
        $this->assertStringContainsString('<ram:TypeCode>68</ram:TypeCode>', $xml);
        $this->assertStringNotContainsString('PayeePartyCreditorFinancialAccount', $xml);
    }

    public function testDirectDebitUsesOnlinePaymentServiceCode(): void
    {
        $builder = ZugferdDocumentBuilder::createNew(ZugferdProfiles::PROFILE_XRECHNUNG_3);
        $document = new ZugferdDocument($builder);
        $order = $this->buildOrder(PaymentMethod::DIRECT_DEBIT);

        $subscriber = new ZugferdInvoiceGeneratedSubscriber();
        $subscriber->onInvoiceGenerated($this->buildEvent($document, $order));

        $xml = $builder->getContent();
        $this->assertStringContainsString('<ram:TypeCode>68</ram:TypeCode>', $xml);
    }

    public function testCreditCardPaymentAddsFinancialCard(): void
    {
        $builder = ZugferdDocumentBuilder::createNew(ZugferdProfiles::PROFILE_XRECHNUNG_3);
        $document = new ZugferdDocument($builder);
        $order = $this->buildOrder(PaymentMethod::CREDIT_CARD);
        $payment = $order->getTransactions()?->last()?->getExtension(Mollie::EXTENSION);
        $this->assertInstanceOf(Payment::class, $payment);
        $payment->setCreditCardLabel('Mastercard');
        $payment->setCreditCardNumber('6787');
        $payment->setCreditCardHolder('T. TEST');

        $subscriber = new ZugferdInvoiceGeneratedSubscriber();
        $subscriber->onInvoiceGenerated($this->buildEvent($document, $order));

        $xml = $builder->getContent();
        $this->assertStringContainsString('<ram:TypeCode>48</ram:TypeCode>', $xml);
        $this->assertStringContainsString('ApplicableTradeSettlementFinancialCard', $xml);
        $this->assertStringContainsString('<ram:ID>6787</ram:ID>', $xml);
        $this->assertStringNotContainsString('schemeID="Mastercard"', $xml);
        $this->assertStringContainsString('<ram:CardholderName>T. TEST</ram:CardholderName>', $xml);
    }

    public function testFallbackMethodUsesOnlinePaymentServiceCode(): void
    {
        $builder = ZugferdDocumentBuilder::createNew(ZugferdProfiles::PROFILE_XRECHNUNG_3);
        $document = new ZugferdDocument($builder);
        $order = $this->buildOrder(PaymentMethod::IDEAL);

        $subscriber = new ZugferdInvoiceGeneratedSubscriber();
        $subscriber->onInvoiceGenerated($this->buildEvent($document, $order));

        $xml = $builder->getContent();
        $this->assertStringContainsString('<ram:TypeCode>68</ram:TypeCode>', $xml);
    }

    public function testNonMollieTransactionLeavesDocumentUntouched(): void
    {
        $builder = ZugferdDocumentBuilder::createNew(ZugferdProfiles::PROFILE_XRECHNUNG_3);
        $document = new ZugferdDocument($builder);

        $transaction = new OrderTransactionEntity();
        $transaction->setId(Uuid::randomHex());
        $order = new OrderEntity();
        $order->setTransactions(new OrderTransactionCollection([$transaction]));

        $subscriber = new ZugferdInvoiceGeneratedSubscriber();
        $subscriber->onInvoiceGenerated($this->buildEvent($document, $order));

        $xml = $builder->getContent();
        $this->assertStringNotContainsString('SpecifiedTradeSettlementPaymentMeans', $xml);
    }

    private function buildOrder(PaymentMethod $method): OrderEntity
    {
        $paymentMethod = new PaymentMethodEntity();
        $paymentMethod->setId(Uuid::randomHex());
        $paymentMethod->setName('Mollie ' . $method->value);

        $payment = new Payment('tr_' . $method->value);
        $payment->setMethod($method);

        $transaction = new OrderTransactionEntity();
        $transaction->setId(Uuid::randomHex());
        $transaction->setPaymentMethod($paymentMethod);
        $transaction->addExtension(Mollie::EXTENSION, $payment);

        $order = new OrderEntity();
        $order->setTransactions(new OrderTransactionCollection([$transaction]));

        return $order;
    }

    private function buildEvent(ZugferdDocument $document, OrderEntity $order): ZugferdInvoiceGeneratedEvent
    {
        return new ZugferdInvoiceGeneratedEvent(
            $document,
            $order,
            new DocumentConfiguration(),
            Context::createDefaultContext()
        );
    }
}
