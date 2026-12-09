<?php
declare(strict_types=1);

namespace Mollie\Shopware\Component\Subscription;

use Mollie\Shopware\Component\Mollie\CreatePaymentRefund;
use Mollie\Shopware\Component\Mollie\Gateway\RefundGateway;
use Mollie\Shopware\Component\Mollie\Gateway\RefundGatewayInterface;
use Mollie\Shopware\Component\Mollie\Money;
use Mollie\Shopware\Component\Mollie\Payment;
use Mollie\Shopware\Component\Subscription\DAL\Subscription\SubscriptionEntity;
use Mollie\Shopware\Component\Subscription\Route\RenewException;
use Mollie\Shopware\Component\Transaction\MollieOrderTransactionCollection;
use Mollie\Shopware\Mollie;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartOrderRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\CartOrderRoute;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\DataBag\DataBag;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class RenewalOrderCreator
{
    /**
     * @param EntityRepository<OrderCollection<OrderEntity>> $orderRepository
     */
    public function __construct(
        #[Autowire(service: SubscriptionGroupCartBuilder::class)]
        private readonly SubscriptionGroupCartBuilderInterface $groupCartBuilder,
        #[Autowire(service: CartOrderRoute::class)]
        private readonly AbstractCartOrderRoute $cartOrderRoute,
        #[Autowire(service: 'order.repository')]
        private readonly EntityRepository $orderRepository,
        #[Autowire(service: RefundGateway::class)]
        private readonly RefundGatewayInterface $refundGateway,
        private readonly OrderTransactionStateHandler $transactionStateHandler,
        #[Autowire(service: 'monolog.logger.mollie')]
        private readonly LoggerInterface $logger
    ) {
    }

    public function create(
        OrderEntity $originalOrder,
        string $subscriptionId,
        string $intervalKey,
        RenewalAddresses $addresses,
        Payment $molliePayment,
        Context $context,
        bool $refundMissingStock = false
    ): OrderTransactionEntity {
        $groupCart = $this->buildGroupCart($originalOrder, $subscriptionId, $intervalKey, $addresses, $molliePayment, $context, false);
        $fullAmount = $groupCart->getCart()->getPrice()->getTotalPrice();

        $outOfStock = false;
        if ($refundMissingStock) {
            $stockCart = $this->buildGroupCart($originalOrder, $subscriptionId, $intervalKey, $addresses, $molliePayment, $context, true);
            $outOfStock = $stockCart->getCart()->getLineItems()->count() === 0;
            if (! $outOfStock) {
                $groupCart = $stockCart;
            }
        }

        try {
            $orderResponse = $this->cartOrderRoute->order(
                $groupCart->getCart(),
                $groupCart->getSalesChannelContext(),
                (new DataBag())->toRequestDataBag()
            );
        } catch (\Throwable $exception) {
            $this->logger->error('Renewal order could not be placed', [
                'subscriptionId' => $subscriptionId,
                'intervalKey' => $intervalKey,
                'error' => $exception->getMessage(),
            ] + $this->describeGroupCart($groupCart));

            throw $exception;
        }

        $newOrder = $orderResponse->getOrder();
        $transaction = $newOrder->getTransactions()?->first();
        if (! $transaction instanceof OrderTransactionEntity) {
            $this->logger->error('Renewal order has no transaction', [
                'subscriptionId' => $subscriptionId,
                'orderId' => $newOrder->getId(),
            ]);
            throw RenewException::orderWithoutTransaction($subscriptionId, (string) $newOrder->getOrderNumber());
        }

        $transaction = $this->linkTransaction($newOrder, $transaction, $molliePayment, $context);
        if (! $refundMissingStock) {
            return $transaction;
        }

        $paymentAmount = $molliePayment->getAmount();
        if (! $paymentAmount instanceof Money) {
            return $transaction;
        }

        // only what the stock check removed, a changed product price is no reason to refund
        $missingAmount = min($fullAmount - $newOrder->getAmountTotal(), $paymentAmount->getValue());
        if ($outOfStock) {
            $this->logger->warning('No subscription product is in stock, the renewal order is fully refunded', [
                'subscriptionId' => $subscriptionId,
                'orderNumber' => (string) $newOrder->getOrderNumber(),
            ]);
            $missingAmount = $paymentAmount->getValue();
        }

        $this->refund($transaction, $molliePayment, new Money(round($missingAmount, 2), $paymentAmount->getCurrency()), $newOrder, $context);

        return $transaction;
    }

    public function linkExistingOrder(string $orderId, SubscriptionEntity $subscription, Payment $molliePayment, Context $context): OrderTransactionEntity
    {
        $subscriptionId = $subscription->getId();
        $logData = [
            'subscriptionId' => $subscriptionId,
            'orderId' => $orderId,
        ];

        if (! Uuid::isValid($orderId)) {
            $this->logger->error('Order to link with the subscription renewal is not a valid id', $logData);
            throw RenewException::orderNotFound($subscriptionId, $orderId);
        }

        $criteria = new Criteria([$orderId]);
        $criteria->addFilter(new EqualsFilter('orderCustomer.customerId', $subscription->getCustomerId()));
        $criteria->addFilter(new EqualsFilter('salesChannelId', $subscription->getSalesChannelId()));
        $criteria->addAssociation('transactions.stateMachineState');

        $order = $this->orderRepository->search($criteria, $context)->getEntities()->first();
        if (! $order instanceof OrderEntity) {
            $this->logger->error('Order to link with the subscription renewal was not found for this subscription', $logData);
            throw RenewException::orderNotFound($subscriptionId, $orderId);
        }

        $transactions = MollieOrderTransactionCollection::fromOrder($order);
        $transaction = $transactions->getCurrentOrderTransaction();
        if (! $transaction instanceof OrderTransactionEntity) {
            $this->logger->error('Order to link with the subscription renewal has no transaction', $logData);
            throw RenewException::existingOrderWithoutTransaction($subscriptionId, $orderId);
        }

        $mollieFields = ($transaction->getCustomFields() ?? [])[Mollie::EXTENSION] ?? [];
        if (count($mollieFields) > 0) {
            $this->logger->error('Order to link with the subscription renewal already belongs to a mollie payment', $logData);
            throw RenewException::orderAlreadyLinked($subscriptionId, $orderId);
        }

        $this->logger->info('Subscription renewal is linked to an existing order', $logData);

        return $this->linkTransaction($order, $transaction, $molliePayment, $context);
    }

    private function buildGroupCart(
        OrderEntity $originalOrder,
        string $subscriptionId,
        string $intervalKey,
        RenewalAddresses $addresses,
        Payment $molliePayment,
        Context $context,
        bool $validateStock
    ): SubscriptionGroupCart {
        $groupCart = $this->groupCartBuilder->buildGroupCart($originalOrder, $intervalKey, $context, $addresses, $validateStock);
        if ($groupCart === null) {
            $this->logger->error('Failed to build renewal cart for subscription group', [
                'subscriptionId' => $subscriptionId,
                'intervalKey' => $intervalKey,
            ]);
            throw RenewException::invalidPaymentId($subscriptionId, (string) $molliePayment->getId());
        }

        return $groupCart;
    }

    private function refund(OrderTransactionEntity $transaction, Payment $molliePayment, Money $amount, OrderEntity $order, Context $context): void
    {
        if ($amount->getValue() <= 0.0) {
            return;
        }

        $orderNumber = (string) $order->getOrderNumber();
        $logData = [
            'orderNumber' => $orderNumber,
            'paymentId' => $molliePayment->getId(),
            'refundAmount' => $amount->getValue(),
        ];
        $description = sprintf('Refund of subscription products without stock for order %s', $orderNumber);

        // the webhook only moves a paid transaction to refunded, from open the transition does not exist
        $this->transactionStateHandler->paid($transaction->getId(), $context);

        try {
            $this->refundGateway->createRefund(new CreatePaymentRefund($molliePayment->getId(), $amount, $description), $orderNumber, $order->getSalesChannelId());
        } catch (\Throwable $exception) {
            $logData['error'] = $exception->getMessage();
            $this->logger->error('Refund of subscription products without stock failed, please refund manually', $logData);

            return;
        }

        $this->logger->info('Refunded subscription products without stock', $logData);
    }

    /**
     * @return array<string, array<string>|bool|string>
     */
    private function describeGroupCart(SubscriptionGroupCart $groupCart): array
    {
        $cart = $groupCart->getCart();
        $context = $groupCart->getSalesChannelContext();
        $shippingMethod = $context->getShippingMethod();
        $availabilityRuleId = (string) $shippingMethod->getAvailabilityRuleId();
        $ruleIds = array_values($context->getRuleIds());

        $deliveryShippingMethodIds = [];
        foreach ($cart->getDeliveries() as $delivery) {
            $deliveryShippingMethodIds[] = $delivery->getShippingMethod()->getId();
        }

        $lineItems = [];
        foreach ($cart->getLineItems() as $lineItem) {
            $lineItems[] = $lineItem->getType() . ':' . $lineItem->getId();
        }

        $errors = [];
        foreach ($cart->getErrors() as $error) {
            $errors[] = $error->getId() . ' (level ' . $error->getLevel() . ')';
        }

        return [
            'salesChannelId' => $context->getSalesChannelId(),
            'currencyId' => $context->getCurrencyId(),
            'customerGroupId' => $context->getCurrentCustomerGroup()->getId(),
            'paymentMethodId' => $context->getPaymentMethod()->getId(),
            'shippingMethodId' => $shippingMethod->getId(),
            'shippingMethodTechnicalName' => (string) $shippingMethod->getTechnicalName(),
            'shippingMethodAvailabilityRuleId' => $availabilityRuleId,
            'shippingMethodRuleMatched' => $availabilityRuleId === '' || in_array($availabilityRuleId, $ruleIds, true),
            'shippingCountry' => (string) $context->getShippingLocation()->getCountry()->getIso(),
            'contextRuleIds' => $ruleIds,
            'cartDeliveryShippingMethodIds' => $deliveryShippingMethodIds,
            'cartLineItems' => $lineItems,
            'cartErrors' => $errors,
        ];
    }

    private function linkTransaction(OrderEntity $order, OrderTransactionEntity $transaction, Payment $molliePayment, Context $context): OrderTransactionEntity
    {
        $this->orderRepository->upsert([[
            'id' => $order->getId(),
            'tags' => [
                ['id' => SubscriptionTag::ID],
            ],
            'transactions' => [[
                'id' => $transaction->getId(),
                'customFields' => [
                    Mollie::EXTENSION => $molliePayment->toArray(),
                ],
            ]],
        ]], $context);

        $molliePayment->setShopwareTransaction($transaction);

        return $transaction;
    }
}
