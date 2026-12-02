<?php
declare(strict_types=1);

namespace Mollie\Shopware\Subscriber;

use Mollie\Shopware\Component\Mollie\Payment;
use Mollie\Shopware\Component\Mollie\PaymentMethod;
use Mollie\Shopware\Mollie;
use Shopware\Core\Checkout\Document\Zugferd\ZugferdInvoiceGeneratedEvent;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

final class ZugferdInvoiceGeneratedSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [
            ZugferdInvoiceGeneratedEvent::class => 'onInvoiceGenerated',
        ];
    }

    public function onInvoiceGenerated(ZugferdInvoiceGeneratedEvent $event): void
    {
        $transaction = $event->order->getTransactions()?->last();
        if (! $transaction instanceof OrderTransactionEntity) {
            return;
        }

        $payment = $transaction->getExtension(Mollie::EXTENSION);
        if (! $payment instanceof Payment) {
            return;
        }

        $method = $payment->getMethod();
        if ($method === null) {
            return;
        }

        // Shopware only fills SpecifiedTradeSettlementPaymentMeans for its own cash/invoice/prepayment
        // methods, so Mollie payments would ship without the block. Add it based on the Mollie method.
        $code = $method->eInvoicePaymentMeansCode();
        $cardNumber = $payment->getCreditCardNumber();
        $payeeIban = $payment->getBankAccount();

        // Card and credit transfer codes are only valid with card or payee account data (BR-DE-23-a, BR-DE-24-a).
        if (($code === PaymentMethod::E_INVOICE_CODE_CARD && $cardNumber === '')
            || ($code === PaymentMethod::E_INVOICE_CODE_SEPA_CREDIT_TRANSFER && $payeeIban === '')) {
            $code = PaymentMethod::E_INVOICE_CODE_ONLINE_PAYMENT_SERVICE;
        }

        $isCard = $code === PaymentMethod::E_INVOICE_CODE_CARD;
        $isCreditTransfer = $code === PaymentMethod::E_INVOICE_CODE_SEPA_CREDIT_TRANSFER;

        $event->document->getBuilder()->addDocumentPaymentMean(
            typeCode: (string) $code,
            information: $transaction->getPaymentMethod()?->getName(),
            cardId: $isCard ? $cardNumber : null,
            cardHolderName: $isCard && $payment->getCreditCardHolder() !== '' ? $payment->getCreditCardHolder() : null,
            payeeIban: $isCreditTransfer ? $payeeIban : null,
            payeeAccountName: $isCreditTransfer && $payment->getBankName() !== '' ? $payment->getBankName() : null,
            payeeBic: $isCreditTransfer && $payment->getBankBic() !== '' ? $payment->getBankBic() : null,
        );
    }
}
