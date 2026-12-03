<?php
declare(strict_types=1);

namespace Mollie\Shopware\Unit\PaymentLink\Route;

use Mollie\Shopware\Component\Mollie\Address;
use Mollie\Shopware\Component\Mollie\CreatePaymentLink;
use Mollie\Shopware\Component\Mollie\LineItemCollection;
use Mollie\Shopware\Component\Mollie\Money;
use Mollie\Shopware\Component\Mollie\Payment;
use Mollie\Shopware\Component\Mollie\PaymentCollection;
use Mollie\Shopware\Component\Mollie\PaymentMethod as MolliePaymentMethod;
use Mollie\Shopware\Component\Mollie\PaymentStatus;
use Mollie\Shopware\Component\Mollie\SequenceType;
use Mollie\Shopware\Component\Payment\Event\ModifyCreatePaymentLinkPayloadEvent;
use Mollie\Shopware\Component\Payment\Event\PaymentLinkCreatedEvent;
use Mollie\Shopware\Component\Payment\ExpressComponents\FinishUrls;
use Mollie\Shopware\Component\PaymentLink\PaymentLinkException;
use Mollie\Shopware\Component\PaymentLink\PaymentLinkMethods;
use Mollie\Shopware\Component\PaymentLink\Route\PaymentLinkResponse;
use Mollie\Shopware\Component\PaymentLink\Route\PaymentLinkRoute;
use Mollie\Shopware\Mollie;
use Mollie\Shopware\Unit\Builder\PaymentMethodBuilder;
use Mollie\Shopware\Unit\Fake\EventSpy;
use Mollie\Shopware\Unit\Fake\FakeSalesChannelContext;
use Mollie\Shopware\Unit\Mollie\Fake\FakeRouteBuilder;
use Mollie\Shopware\Unit\Payment\Fake\FakeBankTransferPaymentHandler;
use Mollie\Shopware\Unit\Payment\Fake\FakeGateway;
use Mollie\Shopware\Unit\Payment\Fake\FakeOrderTransactionStateHandler;
use Mollie\Shopware\Unit\Payment\Fake\FakePayloadBuilder;
use Mollie\Shopware\Unit\Payment\Fake\FakePaymentLinkAwarePaymentHandler;
use Mollie\Shopware\Unit\Payment\Token\Fake\FakeFinalizeUrlBuilder;
use Mollie\Shopware\Unit\PaymentLink\Fake\FakePaymentLinkGateway;
use Mollie\Shopware\Unit\PaymentLink\Fake\FakePaymentLinkMethodResolver;
use Mollie\Shopware\Unit\Transaction\Fake\FakeTransactionService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Framework\Api\Context\SystemSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateEntity;
use Symfony\Component\HttpFoundation\Request;

/**
 * The route turns an order into a Mollie payment link the customer can open from a mail. It reuses
 * an existing link instead of creating a second one.
 */
#[CoversClass(PaymentLinkRoute::class)]
final class PaymentLinkRouteTest extends TestCase
{
    private const ORDER_ID = 'order-1';
    private const TRANSACTION_ID = 'transaction-1';
    private const SALES_CHANNEL_ID = 'sales-channel-1';
    private const CHECKOUT_URL = 'https://mollie.test/checkout/tr_open';
    private const PAYMENT_LINK_URL = 'https://mollie.test/pl_created';
    private const FINALIZE_URL = 'https://shop.test/payment/finalize-transaction?_sw_payment_token=generated-token';

    private FakeSalesChannelContext $salesChannelContext;

    private FakeTransactionService $transactionService;

    private FakePayloadBuilder $payloadBuilder;

    private FakePaymentLinkGateway $paymentLinkGateway;

    private FakeGateway $mollieGateway;

    private FakePaymentLinkMethodResolver $methodResolver;

    private FakeFinalizeUrlBuilder $finalizeUrlBuilder;

    private EventSpy $eventDispatcher;

    private FakeOrderTransactionStateHandler $transactionStateHandler;

    protected function setUp(): void
    {
        $this->salesChannelContext = new FakeSalesChannelContext(self::SALES_CHANNEL_ID, 'context-token', new Context(new SystemSource()));
        $this->transactionService = new FakeTransactionService();
        $this->payloadBuilder = new FakePayloadBuilder();
        $this->paymentLinkGateway = new FakePaymentLinkGateway();
        $this->givenMolliePayment(PaymentStatus::EXPIRED);
        $this->givenMethods(new PaymentLinkMethods(['paypal'], new FakePaymentLinkAwarePaymentHandler(MolliePaymentMethod::PAYPAL), false));
        $this->finalizeUrlBuilder = new FakeFinalizeUrlBuilder(self::FINALIZE_URL);
        $this->eventDispatcher = new EventSpy();
        $this->transactionStateHandler = new FakeOrderTransactionStateHandler();
    }

    // -------------------------------------------------------------- early exits

    public function testANonMollieOrderIsRejected(): void
    {
        $this->givenTransaction(mollieMethod: null);

        $this->expectException(PaymentLinkException::class);

        $this->create();
    }

    public function testANonMollieOrderGetsNoLink(): void
    {
        $this->givenTransaction(mollieMethod: null);

        $this->createIgnoringFailures();

        $this->assertSame([], $this->paymentLinkGateway->getCreatedPayloads());
    }

    /**
     * The existing link was already paid, so neither a new nor an updated link makes sense.
     */
    public function testAnAlreadyPaidLinkIsRejected(): void
    {
        $this->givenTransaction(existingPaymentLinkId: 'pl_existing');
        $this->paymentLinkGateway->withPayments($this->paymentsWithStatus(PaymentStatus::PAID));

        try {
            $this->create();
            $this->fail('An already paid link must be rejected.');
        } catch (PaymentLinkException $exception) {
            $this->assertSame(PaymentLinkException::ALREADY_PAID, $exception->getErrorCode());
        }
    }

    public function testAnAlreadyPaidLinkIsNeitherCreatedNorUpdated(): void
    {
        $this->givenTransaction(existingPaymentLinkId: 'pl_existing');
        $this->paymentLinkGateway->withPayments($this->paymentsWithStatus(PaymentStatus::PAID));

        $this->createIgnoringFailures();

        $this->assertSame([], $this->paymentLinkGateway->getCreatedPayloads());
        $this->assertSame([], $this->paymentLinkGateway->getUpdatedPayloads());
    }

    public function testTheExistingLinkIsUpdatedWhenItsPaymentIsStillOpen(): void
    {
        $this->givenTransaction(existingPaymentLinkId: 'pl_existing');
        $this->paymentLinkGateway->withPayments($this->paymentsWithStatus(PaymentStatus::OPEN));

        $this->create();

        $updated = $this->paymentLinkGateway->getUpdatedPayloads();
        $this->assertCount(1, $updated);
        $this->assertSame('pl_existing', $updated[0]['paymentLinkId']);
        $this->assertSame([], $this->paymentLinkGateway->getCreatedPayloads());
    }

    public function testANewLinkIsCreatedWithoutAnExistingOne(): void
    {
        $this->givenTransaction();

        $this->create();

        $this->assertCount(1, $this->paymentLinkGateway->getCreatedPayloads());
        $this->assertSame([], $this->paymentLinkGateway->getUpdatedPayloads());
    }

    // ---------------------------------------------------------- allowed methods

    public function testTheMethodsAreResolvedForTheOrdersMethodAndSalesChannel(): void
    {
        $this->givenTransaction(mollieMethod: MolliePaymentMethod::CREDIT_CARD);

        $this->create();

        $this->assertSame(MolliePaymentMethod::CREDIT_CARD, $this->methodResolver->getLastOrderPaymentMethod());
        $this->assertSame(self::SALES_CHANNEL_ID, $this->methodResolver->getLastSalesChannelId());
    }

    public function testTheResolvedMethodsAndHandlerReachThePayload(): void
    {
        $handler = new FakePaymentLinkAwarePaymentHandler(MolliePaymentMethod::BLIK);
        $this->givenMethods(new PaymentLinkMethods(['blik'], $handler, false));
        $this->givenTransaction();

        $this->create();

        $paymentLinkCall = $this->payloadBuilder->getLastPaymentLinkCall();
        $this->assertSame(['blik'], $paymentLinkCall['allowedMethods']);
        $this->assertSame($handler, $paymentLinkCall['handler']);
    }

    // ------------------------------------------------------------ payload + link

    /**
     * The payload event is an extension point: what a listener puts on the event is what has to
     * reach Mollie.
     */
    public function testThePayloadTheModifyEventCarriesIsSent(): void
    {
        $this->givenTransaction();
        $replacement = $this->paymentLinkPayload();
        $this->eventDispatcher->addListener(
            ModifyCreatePaymentLinkPayloadEvent::class,
            function (ModifyCreatePaymentLinkPayloadEvent $event) use ($replacement): void {
                $event->setPaymentLink($replacement);
            }
        );

        $this->create();

        $created = $this->paymentLinkGateway->getCreatedPayloads();
        $this->assertSame($replacement, $created[0]);
    }

    public function testTheResponseCarriesTheMolliePaymentLink(): void
    {
        $this->givenTransaction();

        $response = $this->create();

        $this->assertSame(self::PAYMENT_LINK_URL, $response->getRedirectUrl());
    }

    public function testThePaymentLinkIdAndTheFinalizeUrlAreSavedOnTheTransaction(): void
    {
        $this->givenTransaction();

        $this->create();

        $saved = $this->transactionService->getSavedPaymentExtensions();
        $this->assertCount(1, $saved);
        $this->assertSame(self::TRANSACTION_ID, $saved[0]['transactionId']);
        $this->assertSame('pl_created', $saved[0]['payment']->getPaymentLinkId());
        $this->assertSame(self::FINALIZE_URL, $saved[0]['payment']->getFinalizeUrl());
    }

    /**
     * The webhook loads the payment id stored on the transaction before it looks at the link. A
     * leftover id of an earlier, failed attempt would set the transaction back to failed.
     */
    public function testThePaymentOfAnEarlierAttemptIsDroppedFromTheTransaction(): void
    {
        $this->givenTransaction(transactionState: OrderTransactionStates::STATE_FAILED, molliePaymentId: 'tr_failed');

        $this->create();

        $saved = $this->transactionService->getSavedPaymentExtensions();
        $this->assertSame('', $saved[0]['payment']->getId());
    }

    public function testThePaymentLinkCreatedEventIsDispatched(): void
    {
        $this->givenTransaction();

        $this->create();

        $event = $this->firstEventOfType(PaymentLinkCreatedEvent::class);
        $this->assertSame(self::PAYMENT_LINK_URL, $event->getPaymentLinkUrl());
    }

    // ------------------------------------------------------------- finalize url

    public function testTheFinalizeUrlIsBuiltForTheOrdersTransactionAndSalesChannel(): void
    {
        $this->givenTransaction();

        $this->create();

        $call = $this->finalizeUrlBuilder->getLastCall();
        $this->assertSame(self::TRANSACTION_ID, $call['transactionId']);
        $this->assertSame(self::SALES_CHANNEL_ID, $call['salesChannelId']);
    }

    /**
     * A headless client passes its own pages, with the order id filled in.
     */
    public function testTheFinishAndErrorUrlOfTheRequestAreUsed(): void
    {
        $this->givenTransaction();
        $request = new Request([], [
            FinishUrls::FINISH_URL_PARAMETER => 'https://pwa.test/finish/' . FinishUrls::ORDER_ID_PLACEHOLDER,
            FinishUrls::ERROR_URL_PARAMETER => 'https://pwa.test/error/' . FinishUrls::ORDER_ID_PLACEHOLDER,
        ]);

        $this->create($request);

        $call = $this->finalizeUrlBuilder->getLastCall();
        $this->assertSame('https://pwa.test/finish/' . self::ORDER_ID, $call['finishUrl']);
        $this->assertSame('https://pwa.test/error/' . self::ORDER_ID, $call['errorUrl']);
    }

    public function testTheContextTokenIsFilledIntoTheFinishUrl(): void
    {
        $this->givenTransaction();
        $request = new Request([], [
            FinishUrls::FINISH_URL_PARAMETER => 'https://pwa.test/finish?contextToken=' . FinishUrls::CONTEXT_TOKEN_PLACEHOLDER,
        ]);

        $this->create($request);

        $this->assertSame('https://pwa.test/finish?contextToken=context-token', $this->finalizeUrlBuilder->getLastCall()['finishUrl']);
    }

    /**
     * Without urls from the client the storefront is used: the login page forwards to the finish
     * page, a failed payment lands on the edit order page.
     */
    public function testTheStorefrontPagesAreTheFallbackWithoutUrlsInTheRequest(): void
    {
        $this->givenTransaction();

        $this->create();

        $call = $this->finalizeUrlBuilder->getLastCall();
        $this->assertSame('https://shop.test/account/login', $call['finishUrl']);
        $this->assertSame('https://shop.test/account/order/edit', $call['errorUrl']);
    }

    // -------------------------------------------------------- failed transaction

    public function testALinkIsCreatedForAFailedTransaction(): void
    {
        $this->givenTransaction(transactionState: OrderTransactionStates::STATE_FAILED);

        $response = $this->create();

        $this->assertCount(1, $this->paymentLinkGateway->getCreatedPayloads());
        $this->assertSame(self::PAYMENT_LINK_URL, $response->getRedirectUrl());
    }

    public function testAFailedTransactionMovesToUnconfirmed(): void
    {
        $this->givenTransaction(transactionState: OrderTransactionStates::STATE_FAILED);

        $this->create();

        $this->assertSame(['processUnconfirmed'], $this->transactionStateHandler->getTransitions());
    }

    /**
     * When the link can only be paid by bank transfer, the transaction is in progress like after a
     * regular bank transfer checkout.
     */
    public function testAFailedBankTransferOnlyTransactionMovesToInProgress(): void
    {
        $this->givenMethods(new PaymentLinkMethods(['banktransfer'], new FakeBankTransferPaymentHandler(), false));
        $this->givenTransaction(transactionState: OrderTransactionStates::STATE_FAILED, mollieMethod: MolliePaymentMethod::BANK_TRANSFER);

        $this->create();

        $this->assertSame(['process'], $this->transactionStateHandler->getTransitions());
    }

    /**
     * Shopware does not let a transaction in progress be paid again, so as soon as the customer may
     * pick a method at Mollie the transaction is unconfirmed.
     */
    public function testAFailedBankTransferTransactionMovesToUnconfirmedWhenMethodSelectionIsAllowed(): void
    {
        $this->givenMethods(new PaymentLinkMethods(['banktransfer'], new FakeBankTransferPaymentHandler(), true));
        $this->givenTransaction(transactionState: OrderTransactionStates::STATE_FAILED, mollieMethod: MolliePaymentMethod::BANK_TRANSFER);

        $this->create();

        $this->assertSame(['processUnconfirmed'], $this->transactionStateHandler->getTransitions());
    }

    public function testAnOpenTransactionStaysInItsState(): void
    {
        $this->givenTransaction();

        $this->create();

        $this->assertSame([], $this->transactionStateHandler->getTransitions());
    }

    /**
     * The transaction only leaves failed once the link exists, so an early exit does not leave it
     * unconfirmed without anything to pay with.
     */
    public function testAFailedTransactionStaysFailedWhenNoLinkIsCreated(): void
    {
        $this->givenTransaction(transactionState: OrderTransactionStates::STATE_FAILED, mollieMethod: null);

        $this->createIgnoringFailures();

        $this->assertSame([], $this->transactionStateHandler->getTransitions());
    }

    public function testTheLinkIsStillReturnedWhenTheTransactionCannotLeaveFailed(): void
    {
        $this->givenTransaction(transactionState: OrderTransactionStates::STATE_FAILED);
        $this->transactionStateHandler->setShouldThrowIllegalTransition(true);

        $response = $this->create();

        $this->assertSame(self::PAYMENT_LINK_URL, $response->getRedirectUrl());
        $this->assertSame(self::PAYMENT_LINK_URL, $this->firstEventOfType(PaymentLinkCreatedEvent::class)->getPaymentLinkUrl());
    }

    public function testAFailedTransactionStaysFailedWhenMollieRejectsTheLink(): void
    {
        $this->givenTransaction(transactionState: OrderTransactionStates::STATE_FAILED);
        $this->paymentLinkGateway->withCreateFailure(new \RuntimeException('Mollie rejected the link'));

        $this->createIgnoringFailures();

        $this->assertSame([], $this->transactionStateHandler->getTransitions());
    }

    public function testAFailedTransactionMovesToUnconfirmedWhenTheExistingLinkIsUpdated(): void
    {
        $this->givenTransaction(transactionState: OrderTransactionStates::STATE_FAILED, existingPaymentLinkId: 'pl_existing');
        $this->paymentLinkGateway->withPayments($this->paymentsWithStatus(PaymentStatus::FAILED));

        $this->create();

        $this->assertCount(1, $this->paymentLinkGateway->getUpdatedPayloads());
        $this->assertSame(['processUnconfirmed'], $this->transactionStateHandler->getTransitions());
    }

    public function testAFailedTransactionStaysFailedWhenTheExistingLinkWasAlreadyPaid(): void
    {
        $this->givenTransaction(transactionState: OrderTransactionStates::STATE_FAILED, existingPaymentLinkId: 'pl_existing');
        $this->paymentLinkGateway->withPayments($this->paymentsWithStatus(PaymentStatus::PAID));

        $this->createIgnoringFailures();

        $this->assertSame([], $this->transactionStateHandler->getTransitions());
    }

    // ------------------------------------------------------------ open payment

    /**
     * The customer is still in a running checkout: sending them back into that payment's checkout
     * keeps them on the page they were on instead of starting a second attempt.
     */
    public function testTheCheckoutOfAnAlreadyOpenPaymentIsReturned(): void
    {
        $this->givenTransaction(molliePaymentId: 'tr_open');
        $this->givenMolliePayment(PaymentStatus::OPEN);

        $response = $this->create();

        $this->assertSame(self::CHECKOUT_URL, $response->getRedirectUrl());
    }

    public function testNoLinkIsCreatedWhileThePaymentIsStillOpen(): void
    {
        $this->givenTransaction(molliePaymentId: 'tr_open');
        $this->givenMolliePayment(PaymentStatus::OPEN);

        $this->create();

        $this->assertSame([], $this->paymentLinkGateway->getCreatedPayloads());
        $this->assertSame([], $this->paymentLinkGateway->getUpdatedPayloads());
    }

    public function testALinkIsCreatedWhenThePaymentIsNoLongerOpen(): void
    {
        $this->givenTransaction(molliePaymentId: 'tr_expired');
        $this->givenMolliePayment(PaymentStatus::EXPIRED);

        $this->create();

        $this->assertCount(1, $this->paymentLinkGateway->getCreatedPayloads());
    }

    /**
     * Mollie leaves the checkout URL out for payments the customer cannot continue in a browser,
     * e.g. a terminal payment. There is nothing to redirect to, so the link is the way to pay.
     */
    public function testALinkIsCreatedWhenTheOpenPaymentHasNoCheckoutUrl(): void
    {
        $this->givenTransaction(molliePaymentId: 'tr_open');
        $this->givenMolliePayment(PaymentStatus::OPEN, '');

        $this->create();

        $this->assertCount(1, $this->paymentLinkGateway->getCreatedPayloads());
    }

    /**
     * A payment id Mollie no longer knows - e.g. after a switch between the test and the live key -
     * must not take the payment link down with it.
     */
    public function testALinkIsCreatedWhenTheExistingPaymentCannotBeLoaded(): void
    {
        $this->givenTransaction(molliePaymentId: 'tr_gone');
        $this->mollieGateway->withGetPaymentThrowing();

        $this->create();

        $this->assertCount(1, $this->paymentLinkGateway->getCreatedPayloads());
    }

    /**
     * A transaction that only ever had a payment link has no payment id, so there is nothing to
     * look up at Mollie.
     */
    public function testNoPaymentIsLookedUpForATransactionWithoutAPaymentId(): void
    {
        $this->givenTransaction(existingPaymentLinkId: 'pl_existing');

        $this->create();

        $this->assertSame(0, $this->mollieGateway->getCallCount('getPayment'));
    }

    // ----------------------------------------------------------------- helpers

    private function givenTransaction(
        string $transactionState = OrderTransactionStates::STATE_OPEN,
        ?MolliePaymentMethod $mollieMethod = MolliePaymentMethod::PAYPAL,
        ?string $existingPaymentLinkId = null,
        ?string $molliePaymentId = null,
    ): void {
        $this->transactionService->createTransaction();
        $transactionData = $this->transactionService->findPayableTransaction(self::ORDER_ID, $this->salesChannelContext->getContext());

        $paymentMethodBuilder = PaymentMethodBuilder::create()->withId('payment-method-1');
        if ($mollieMethod !== null) {
            $paymentMethodBuilder = $paymentMethodBuilder->withMollieMethod($mollieMethod);
        }
        $paymentMethod = $paymentMethodBuilder->build();

        $state = new StateMachineStateEntity();
        $state->setId('state-' . $transactionState);
        $state->setTechnicalName($transactionState);

        $transaction = $transactionData->getTransaction();
        $transaction->setId(self::TRANSACTION_ID);
        $transaction->setPaymentMethodId($paymentMethod->getId());
        $transaction->setPaymentMethod($paymentMethod);
        $transaction->setStateMachineState($state);

        if ($existingPaymentLinkId !== null || $molliePaymentId !== null) {
            $payment = new Payment($molliePaymentId ?? '');
            if ($existingPaymentLinkId !== null) {
                $payment->setPaymentLinkId($existingPaymentLinkId);
            }
            $transaction->addExtension(Mollie::EXTENSION, $payment);
        }

        $order = $transactionData->getOrder();
        $order->setId(self::ORDER_ID);
        $order->setOrderNumber('10000');
        $order->setSalesChannelId(self::SALES_CHANNEL_ID);
    }

    private function givenMethods(PaymentLinkMethods $paymentLinkMethods): void
    {
        $this->methodResolver = new FakePaymentLinkMethodResolver($paymentLinkMethods);
    }

    /**
     * The payment the gateway answers with when the route looks up the transaction's payment.
     */
    private function givenMolliePayment(PaymentStatus $status, string $checkoutUrl = self::CHECKOUT_URL): void
    {
        $payment = new Payment('tr_open');
        $payment->setStatus($status);
        $payment->setCheckoutUrl($checkoutUrl);

        $this->mollieGateway = new FakeGateway(payment: $payment);
    }

    private function paymentsWithStatus(PaymentStatus $status): PaymentCollection
    {
        $payment = new Payment('tr_link');
        $payment->setStatus($status);

        return new PaymentCollection([$payment]);
    }

    private function paymentLinkPayload(): CreatePaymentLink
    {
        $address = new Address('customer@shop.test', 'Mr', 'Max', 'Mustermann', 'Teststreet 1', '12345', 'Testcity', 'DE');

        return new CreatePaymentLink(
            'Replaced by a listener',
            'https://shop.test/return',
            new Money(25.0, 'EUR'),
            new LineItemCollection(),
            $address,
            $address,
            SequenceType::ONEOFF
        );
    }

    private function create(?Request $request = null): PaymentLinkResponse
    {
        return $this->route()->create(self::ORDER_ID, $request ?? new Request(), $this->salesChannelContext);
    }

    /**
     * For tests that look at what did not happen after the route gave up.
     */
    private function createIgnoringFailures(): void
    {
        try {
            $this->create();
        } catch (\Throwable) {
        }
    }

    private function route(): PaymentLinkRoute
    {
        return new PaymentLinkRoute(
            $this->transactionService,
            $this->payloadBuilder,
            $this->paymentLinkGateway,
            $this->mollieGateway,
            $this->methodResolver,
            $this->finalizeUrlBuilder,
            new FakeRouteBuilder(editOrderUrl: 'https://shop.test/account/order/edit', loginFinishUrl: 'https://shop.test/account/login'),
            $this->eventDispatcher,
            $this->transactionStateHandler,
            new NullLogger()
        );
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $eventClass
     *
     * @return T
     */
    private function firstEventOfType(string $eventClass): object
    {
        foreach ($this->eventDispatcher->getEvents() as $event) {
            if ($event instanceof $eventClass) {
                return $event;
            }
        }

        throw new \RuntimeException(sprintf('No %s was dispatched.', $eventClass));
    }
}
