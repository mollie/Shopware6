<?php
declare(strict_types=1);

namespace Mollie\Shopware\Component\PaymentLink\Route;

use Mollie\Shopware\Component\Mollie\CreatePaymentLink;
use Mollie\Shopware\Component\Mollie\Gateway\MollieGateway;
use Mollie\Shopware\Component\Mollie\Gateway\MollieGatewayInterface;
use Mollie\Shopware\Component\Mollie\Gateway\PaymentLinkGateway;
use Mollie\Shopware\Component\Mollie\Gateway\PaymentLinkGatewayInterface;
use Mollie\Shopware\Component\Mollie\Payment;
use Mollie\Shopware\Component\Mollie\PaymentLink;
use Mollie\Shopware\Component\Mollie\PaymentMethod;
use Mollie\Shopware\Component\Mollie\PaymentStatus;
use Mollie\Shopware\Component\Payment\Event\ModifyCreatePaymentLinkPayloadEvent;
use Mollie\Shopware\Component\Payment\Event\PaymentLinkCreatedEvent;
use Mollie\Shopware\Component\Payment\ExpressComponents\FinishUrls;
use Mollie\Shopware\Component\Payment\PayloadBuilder;
use Mollie\Shopware\Component\Payment\PayloadBuilderInterface;
use Mollie\Shopware\Component\Payment\Token\FinalizeUrlBuilder;
use Mollie\Shopware\Component\Payment\Token\FinalizeUrlBuilderInterface;
use Mollie\Shopware\Component\PaymentLink\PaymentLinkException;
use Mollie\Shopware\Component\PaymentLink\PaymentLinkMethodResolver;
use Mollie\Shopware\Component\PaymentLink\PaymentLinkMethodResolverInterface;
use Mollie\Shopware\Component\PaymentLink\PaymentLinkMethods;
use Mollie\Shopware\Component\Router\RouteBuilder;
use Mollie\Shopware\Component\Router\RouteBuilderInterface;
use Mollie\Shopware\Component\Transaction\TransactionService;
use Mollie\Shopware\Component\Transaction\TransactionServiceInterface;
use Mollie\Shopware\Entity\PaymentMethod\PaymentMethod as MolliePaymentMethodExtension;
use Mollie\Shopware\Mollie;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\Plugin\Exception\DecorationPatternException;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\StateMachine\Exception\IllegalTransitionException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
#[Route(defaults: ['_routeScope' => ['store-api']])]
final class PaymentLinkRoute extends AbstractPaymentLinkRoute
{
    public function __construct(
        #[Autowire(service: TransactionService::class)]
        private TransactionServiceInterface $transactionService,
        #[Autowire(service: PayloadBuilder::class)]
        private PayloadBuilderInterface $payloadBuilder,
        #[Autowire(service: PaymentLinkGateway::class)]
        private PaymentLinkGatewayInterface $paymentLinkGateway,
        #[Autowire(service: MollieGateway::class)]
        private MollieGatewayInterface $mollieGateway,
        #[Autowire(service: PaymentLinkMethodResolver::class)]
        private PaymentLinkMethodResolverInterface $methodResolver,
        #[Autowire(service: FinalizeUrlBuilder::class)]
        private FinalizeUrlBuilderInterface $finalizeUrlBuilder,
        #[Autowire(service: RouteBuilder::class)]
        private RouteBuilderInterface $routeBuilder,
        #[Autowire(service: 'event_dispatcher')]
        private EventDispatcherInterface $eventDispatcher,
        #[Autowire(service: OrderTransactionStateHandler::class)]
        private OrderTransactionStateHandler $transactionStateHandler,
        #[Autowire(service: 'monolog.logger.mollie')]
        private LoggerInterface $logger,
    ) {
    }

    public function getDecorated(): AbstractPaymentLinkRoute
    {
        throw new DecorationPatternException(self::class);
    }

    #[Route(path: '/store-api/mollie/payment-link/{orderId}', name: 'store-api.mollie.payment-link', methods: ['POST'])]
    public function create(string $orderId, Request $request, SalesChannelContext $salesChannelContext): PaymentLinkResponse
    {
        $baseContext = $salesChannelContext->getContext();
        $logData = ['orderId' => $orderId];

        $transactionData = $this->transactionService->findPayableTransaction($orderId, $baseContext);
        $transaction = $transactionData->getTransaction();
        $order = $transactionData->getOrder();

        $orderNumber = (string) $order->getOrderNumber();
        $salesChannelId = $order->getSalesChannelId();
        $logData['orderNumber'] = $orderNumber;

        $transactionId = $transaction->getId();
        $logData['transactionId'] = $transactionId;

        // An order always has a payment method. Only Mollie payment methods can be paid via a
        // payment link, so bail out for any other method.
        $orderPaymentMethod = $this->getMollieMethod($transaction);
        if ($orderPaymentMethod === null) {
            $this->logger->warning('Payment link requested for an order without a Mollie payment method', $logData);

            throw PaymentLinkException::noMolliePaymentMethod($orderNumber);
        }
        $existingPaymentLinkId = null;

        // Reuse an existing payment link instead of creating a second one. If it already has a
        // settled payment, a new/updated link makes no sense.
        $molliePayment = $this->getPaymentExtension($transaction);

        if ($molliePayment instanceof Payment) {
            $existingPaymentLinkId = $molliePayment->getPaymentLinkId();
            if ($existingPaymentLinkId !== null) {
                $logData['paymentLinkId'] = $existingPaymentLinkId;

                if ($this->isPaymentLinkSettled($existingPaymentLinkId, $orderNumber, $salesChannelId)) {
                    $this->logger->info('Payment link already settled, nothing to pay', $logData);

                    throw PaymentLinkException::alreadyPaid($orderNumber);
                }
            }

            $openCheckoutUrl = $this->getOpenPaymentCheckoutUrl($molliePayment, $orderNumber, $salesChannelId, $logData);
            if ($openCheckoutUrl !== null) {
                $logData['molliePaymentId'] = $molliePayment->getId();
                $this->logger->info('Order has an open Mollie payment, redirecting customer to its checkout', $logData);

                return new PaymentLinkResponse($openCheckoutUrl);
            }
        }

        $paymentLinkMethods = $this->methodResolver->resolve($orderPaymentMethod, $salesChannelId, $salesChannelContext);
        $allowedMethods = $paymentLinkMethods->getAllowedMethods();
        $paymentHandler = $paymentLinkMethods->getPaymentHandler();

        // Like a regular Shopware checkout, finalize has to run on return (persists the payment
        // details, simulates the webhook in dev mode). We build the finalize URL - including a
        // freshly issued token - here and store it on the transaction. The return route (the
        // link's redirect URL) then forwards to it. The token is never sent to Mollie: its
        // redirect URL has a length limit that truncates the long JWT.
        $finishUrls = FinishUrls::fromRequest($request);
        $contextToken = $salesChannelContext->getToken();
        $finishUrl = $this->getFinishUrl($finishUrls, $order->getId(), $contextToken);
        $errorUrl = $this->getErrorUrl($finishUrls, $order->getId(), $contextToken);
        $finalizeUrl = $this->finalizeUrlBuilder->build($transaction, $salesChannelId, $finishUrl, $errorUrl);

        $createPaymentLink = $this->payloadBuilder->buildPaymentLink($transactionData, $allowedMethods, $paymentHandler, $baseContext);

        $modifyEvent = new ModifyCreatePaymentLinkPayloadEvent($createPaymentLink, $baseContext);
        /** @var ModifyCreatePaymentLinkPayloadEvent $modifyEvent */
        $modifyEvent = $this->eventDispatcher->dispatch($modifyEvent);
        $createPaymentLink = $modifyEvent->getPaymentLink();

        $paymentLink = $this->createOrUpdatePaymentLink($createPaymentLink, $orderNumber, $salesChannelId, $existingPaymentLinkId);

        $paymentLinkId = $paymentLink->getId();
        $paymentLinkUrl = $paymentLink->getUrl();
        $logData['paymentLinkId'] = $paymentLinkId;

        $this->savePaymentLink($transaction, $order, $paymentLinkId, $finalizeUrl, $baseContext);
        $this->reopenFailedTransaction($transaction, $paymentLinkMethods, $logData, $baseContext);

        // Mirror the checkout: this creates the pending subscription for a subscription order (the
        // paid webhook confirms it afterwards). PaymentLinkCreatedEvent shares the base event with
        // the checkout's PaymentCreatedEvent, so the subscription subscriber handles both.
        $paymentLinkCreatedEvent = new PaymentLinkCreatedEvent($paymentLinkUrl, $transactionData, $baseContext);
        $this->eventDispatcher->dispatch($paymentLinkCreatedEvent);

        $this->logger->info('Payment link created, redirecting customer', $logData);

        return new PaymentLinkResponse($paymentLinkUrl);
    }

    private function isFailed(OrderTransactionEntity $transaction): bool
    {
        return $transaction->getStateMachineState()?->getTechnicalName() === OrderTransactionStates::STATE_FAILED;
    }

    /**
     * @param array<string, string> $logData
     */
    private function reopenFailedTransaction(OrderTransactionEntity $transaction, PaymentLinkMethods $paymentLinkMethods, array $logData, Context $context): bool
    {
        if (! $this->isFailed($transaction)) {
            return false;
        }

        try {
            $logData['shopwareStatus'] = $this->transitionFailedTransaction($transaction->getId(), $paymentLinkMethods, $context);
        } catch (IllegalTransitionException $exception) {
            $logData['error'] = $exception->getMessage();
            $this->logger->error('Could not reopen the failed transaction for the payment link', $logData);

            return false;
        }

        $this->logger->info('Reopened the failed transaction for the payment link', $logData);

        return true;
    }

    private function transitionFailedTransaction(string $transactionId, PaymentLinkMethods $paymentLinkMethods, Context $context): string
    {
        if (! $paymentLinkMethods->isBankTransferOnly()) {
            $this->transactionStateHandler->processUnconfirmed($transactionId, $context);

            return OrderTransactionStates::STATE_UNCONFIRMED;
        }

        $this->transactionStateHandler->process($transactionId, $context);

        return OrderTransactionStates::STATE_IN_PROGRESS;
    }

    /**
     * The Mollie payment method of the order's transaction, or null when it is not a Mollie method.
     */
    private function getMollieMethod(OrderTransactionEntity $transaction): ?PaymentMethod
    {
        $paymentMethod = $transaction->getPaymentMethod();
        if ($paymentMethod === null) {
            return null;
        }

        $extension = $paymentMethod->getExtension(Mollie::EXTENSION);

        return $extension instanceof MolliePaymentMethodExtension ? $extension->getPaymentMethod() : null;
    }

    private function getPaymentExtension(OrderTransactionEntity $transaction): ?Payment
    {
        $mollieExtension = $transaction->getExtension(Mollie::EXTENSION);

        return $mollieExtension instanceof Payment ? $mollieExtension : null;
    }

    /**
     * @param array<string, string> $logData
     */
    private function getOpenPaymentCheckoutUrl(Payment $payment, string $orderNumber, string $salesChannelId, array $logData): ?string
    {
        if ($payment->getId() === '') {
            return null;
        }

        $logData['molliePaymentId'] = $payment->getId();

        try {
            $molliePayment = $this->mollieGateway->getPayment($payment->getId(), $orderNumber, $salesChannelId);
        } catch (\Throwable $exception) {
            $logData['error'] = $exception->getMessage();
            $this->logger->warning('Could not load the existing Mollie payment for the payment link', $logData);

            return null;
        }

        if ($molliePayment->getStatus() !== PaymentStatus::OPEN) {
            return null;
        }

        $checkoutUrl = $molliePayment->getCheckoutUrl();

        return $checkoutUrl !== '' ? $checkoutUrl : null;
    }

    private function createOrUpdatePaymentLink(CreatePaymentLink $createPaymentLink, string $orderNumber, string $salesChannelId, ?string $existingPaymentLinkId): PaymentLink
    {
        if ($existingPaymentLinkId !== null) {
            return $this->paymentLinkGateway->updatePaymentLink($existingPaymentLinkId, $createPaymentLink, $orderNumber, $salesChannelId);
        }

        return $this->paymentLinkGateway->createPaymentLink($createPaymentLink, $orderNumber, $salesChannelId);
    }

    /**
     * A payment link is "settled" once one of its payments is paid, authorized or refund-related -
     * i.e. it was actually paid. Open/pending payments do not count (a new link is still valid).
     */
    private function isPaymentLinkSettled(string $paymentLinkId, string $orderNumber, string $salesChannelId): bool
    {
        $payments = $this->paymentLinkGateway->getPaymentLinkPayments($paymentLinkId, $orderNumber, $salesChannelId);

        foreach ($payments as $payment) {
            $status = $payment->getStatus();
            if ($status === PaymentStatus::PAID || $status === PaymentStatus::AUTHORIZED || $status->isRefundRelated()) {
                return true;
            }
        }

        return false;
    }

    private function getFinishUrl(FinishUrls $finishUrls, string $orderId, string $contextToken): string
    {
        $finishUrl = $finishUrls->getFinishUrl($orderId, $contextToken);
        if ($finishUrl !== '') {
            return $finishUrl;
        }

        return $this->routeBuilder->getLoginFinishUrl($orderId);
    }

    private function getErrorUrl(FinishUrls $finishUrls, string $orderId, string $contextToken): string
    {
        $errorUrl = $finishUrls->getErrorUrl($orderId, $contextToken);
        if ($errorUrl !== '') {
            return $errorUrl;
        }

        return $this->routeBuilder->getEditOrderUrl($orderId);
    }

    /**
     * A payment link has no Mollie payment until the customer pays, so an empty payment carries the
     * link id and the finalize url the return route forwards to.
     */
    private function savePaymentLink(OrderTransactionEntity $transaction, OrderEntity $order, string $paymentLinkId, string $finalizeUrl, Context $context): EntityWrittenContainerEvent
    {
        $payment = new Payment();
        $payment->setPaymentLinkId($paymentLinkId);
        $payment->setFinalizeUrl($finalizeUrl);

        return $this->transactionService->savePaymentExtension($transaction->getId(), $order, $payment, $context);
    }
}
