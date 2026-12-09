<?php
declare(strict_types=1);

namespace Mollie\Shopware\Unit\Subscription;

use Mollie\Shopware\Component\Mollie\CreatePaymentRefund;
use Mollie\Shopware\Component\Mollie\Money;
use Mollie\Shopware\Component\Mollie\Payment;
use Mollie\Shopware\Component\Mollie\PaymentStatus;
use Mollie\Shopware\Component\Subscription\DAL\Subscription\SubscriptionEntity;
use Mollie\Shopware\Component\Subscription\RenewalAddresses;
use Mollie\Shopware\Component\Subscription\RenewalOrderCreator;
use Mollie\Shopware\Component\Subscription\Route\RenewException;
use Mollie\Shopware\Component\Subscription\SubscriptionGroupCart;
use Mollie\Shopware\Component\Subscription\SubscriptionTag;
use Mollie\Shopware\Mollie;
use Mollie\Shopware\Unit\Fake\FakeLogger;
use Mollie\Shopware\Unit\Fake\FakeOrderRepository;
use Mollie\Shopware\Unit\Fake\FakeSalesChannelContext;
use Mollie\Shopware\Unit\Payment\Fake\FakeOrderTransactionStateHandler;
use Mollie\Shopware\Unit\Payment\Fake\FakeRefundGateway;
use Mollie\Shopware\Unit\Subscription\Builder\SubscriptionEntityBuilder;
use Mollie\Shopware\Unit\Subscription\Fake\FakeCartOrderRoute;
use Mollie\Shopware\Unit\Subscription\Fake\FakeSubscriptionGroupCartBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Psr\Log\NullLogger;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderCustomer\OrderCustomerEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateEntity;

#[CoversClass(RenewalOrderCreator::class)]
final class RenewalOrderCreatorTest extends TestCase
{
    public function testCreateThrowsRenewExceptionWhenGroupCartCannotBeBuilt(): void
    {
        $groupCartBuilder = new FakeSubscriptionGroupCartBuilder(null);
        $creator = new RenewalOrderCreator(
            $groupCartBuilder,
            new FakeCartOrderRoute(),
            new FakeOrderRepository(),
            new FakeRefundGateway(),            new FakeOrderTransactionStateHandler(),            new NullLogger()
        );

        $this->expectException(RenewException::class);

        $creator->create(
            new OrderEntity(),
            'subscription-id',
            '1 months',
            new RenewalAddresses('billing-id', 'shipping-id'),
            new Payment('payment-id'),
            Context::createDefaultContext()
        );
    }

    public function testCreateThrowsRenewExceptionWhenNewOrderHasNoTransaction(): void
    {
        $groupCart = new SubscriptionGroupCart(new Cart('cart-token'), new FakeSalesChannelContext());
        $groupCartBuilder = new FakeSubscriptionGroupCartBuilder($groupCart);

        $cartOrderRoute = new FakeCartOrderRoute();
        $newOrder = new OrderEntity();
        $newOrder->setId('new-order-id');
        $newOrder->setOrderNumber('20000');
        $newOrder->setTransactions(new OrderTransactionCollection());
        $cartOrderRoute->setResponse($newOrder);

        $creator = new RenewalOrderCreator(
            $groupCartBuilder,
            $cartOrderRoute,
            new FakeOrderRepository(),
            new FakeRefundGateway(),            new FakeOrderTransactionStateHandler(),            new NullLogger()
        );

        $this->expectException(RenewException::class);

        $creator->create(
            new OrderEntity(),
            'subscription-id',
            '1 months',
            new RenewalAddresses('billing-id', 'shipping-id'),
            new Payment('payment-id'),
            Context::createDefaultContext()
        );
    }

    public function testCreateUpsertsSubscriptionTagAndTransactionCustomFields(): void
    {
        $groupCart = new SubscriptionGroupCart(new Cart('cart-token'), new FakeSalesChannelContext());
        $groupCartBuilder = new FakeSubscriptionGroupCartBuilder($groupCart);

        $transaction = new OrderTransactionEntity();
        $transaction->setId('new-transaction-id');

        $newOrder = new OrderEntity();
        $newOrder->setId('new-order-id');
        $newOrder->setOrderNumber('20000');
        $newOrder->setTransactions(new OrderTransactionCollection([$transaction]));

        $cartOrderRoute = new FakeCartOrderRoute();
        $cartOrderRoute->setResponse($newOrder);

        $orderRepository = new FakeOrderRepository();
        $creator = new RenewalOrderCreator(
            $groupCartBuilder,
            $cartOrderRoute,
            $orderRepository,
            new FakeRefundGateway(),            new FakeOrderTransactionStateHandler(),            new NullLogger()
        );

        $payment = new Payment('payment-id');

        $resultTransaction = $creator->create(
            new OrderEntity(),
            'subscription-id',
            '1 months',
            new RenewalAddresses('billing-id', 'shipping-id'),
            $payment,
            Context::createDefaultContext()
        );

        $this->assertSame($transaction, $resultTransaction);
        $this->assertSame(1, $orderRepository->getUpsertCount());

        $payload = $orderRepository->getLastUpsert();
        $this->assertSame('new-order-id', $payload['id']);
        $this->assertSame(SubscriptionTag::ID, $payload['tags'][0]['id']);
        $this->assertSame('new-transaction-id', $payload['transactions'][0]['id']);
        $this->assertArrayHasKey(Mollie::EXTENSION, $payload['transactions'][0]['customFields']);
    }

    public function testCreatePassesAddressesToGroupCartBuilder(): void
    {
        $groupCart = new SubscriptionGroupCart(new Cart('cart-token'), new FakeSalesChannelContext());
        $groupCartBuilder = new FakeSubscriptionGroupCartBuilder($groupCart);

        $transaction = new OrderTransactionEntity();
        $transaction->setId('new-transaction-id');

        $newOrder = new OrderEntity();
        $newOrder->setId('new-order-id');
        $newOrder->setOrderNumber('20000');
        $newOrder->setTransactions(new OrderTransactionCollection([$transaction]));

        $cartOrderRoute = new FakeCartOrderRoute();
        $cartOrderRoute->setResponse($newOrder);

        $creator = new RenewalOrderCreator(
            $groupCartBuilder,
            $cartOrderRoute,
            new FakeOrderRepository(),
            new FakeRefundGateway(),            new FakeOrderTransactionStateHandler(),            new NullLogger()
        );

        $addresses = new RenewalAddresses('billing-id', 'shipping-id');
        $creator->create(
            new OrderEntity(),
            'subscription-id',
            '2 weeks',
            $addresses,
            new Payment('payment-id'),
            Context::createDefaultContext()
        );

        $this->assertSame(1, $groupCartBuilder->getCallCount());
        $call = $groupCartBuilder->getCalls()[0];
        $this->assertSame('2 weeks', $call['intervalKey']);
        $this->assertSame($addresses, $call['addresses']);
    }

    public function testCreateAttachesTransactionToPayment(): void
    {
        $groupCart = new SubscriptionGroupCart(new Cart('cart-token'), new FakeSalesChannelContext());
        $groupCartBuilder = new FakeSubscriptionGroupCartBuilder($groupCart);

        $transaction = new OrderTransactionEntity();
        $transaction->setId('new-transaction-id');

        $newOrder = new OrderEntity();
        $newOrder->setId('new-order-id');
        $newOrder->setOrderNumber('20000');
        $newOrder->setTransactions(new OrderTransactionCollection([$transaction]));

        $cartOrderRoute = new FakeCartOrderRoute();
        $cartOrderRoute->setResponse($newOrder);

        $creator = new RenewalOrderCreator(
            $groupCartBuilder,
            $cartOrderRoute,
            new FakeOrderRepository(),
            new FakeRefundGateway(),            new FakeOrderTransactionStateHandler(),            new NullLogger()
        );

        $payment = new Payment('payment-id');
        $creator->create(
            new OrderEntity(),
            'subscription-id',
            '1 months',
            new RenewalAddresses('billing-id', 'shipping-id'),
            $payment,
            Context::createDefaultContext()
        );

        $this->assertSame($transaction, $payment->getShopwareTransaction());
    }

    public function testLinkExistingOrderThrowsWhenOrderIdIsNotAUuid(): void
    {
        $creator = $this->buildCreator(new FakeOrderRepository());

        $errorCode = $this->captureLinkError($creator, '10000', SubscriptionEntityBuilder::create()->build());

        $this->assertSame(RenewException::ORDER_NOT_FOUND, $errorCode);
    }

    public function testLinkExistingOrderThrowsWhenOrderBelongsToAnotherCustomer(): void
    {
        $orderId = Uuid::randomHex();
        $orderRepository = new FakeOrderRepository();
        $orderRepository->add($this->buildExistingOrder($orderId, 'someone-else', 'sales-channel-id'));

        $creator = $this->buildCreator($orderRepository);

        $errorCode = $this->captureLinkError($creator, $orderId, SubscriptionEntityBuilder::create()->build());

        $this->assertSame(RenewException::ORDER_NOT_FOUND, $errorCode);
    }

    public function testLinkExistingOrderThrowsWhenOrderBelongsToAnotherSalesChannel(): void
    {
        $orderId = Uuid::randomHex();
        $orderRepository = new FakeOrderRepository();
        $orderRepository->add($this->buildExistingOrder($orderId, 'customer-id', 'another-sales-channel-id'));

        $creator = $this->buildCreator($orderRepository);

        $errorCode = $this->captureLinkError($creator, $orderId, SubscriptionEntityBuilder::create()->build());

        $this->assertSame(RenewException::ORDER_NOT_FOUND, $errorCode);
    }

    public function testLinkExistingOrderThrowsWhenOrderHasNoTransaction(): void
    {
        $orderId = Uuid::randomHex();
        $order = $this->buildExistingOrder($orderId, 'customer-id', 'sales-channel-id');
        $order->setTransactions(new OrderTransactionCollection());

        $orderRepository = new FakeOrderRepository();
        $orderRepository->add($order);

        $creator = $this->buildCreator($orderRepository);

        $errorCode = $this->captureLinkError($creator, $orderId, SubscriptionEntityBuilder::create()->build());

        $this->assertSame(RenewException::EXISTING_ORDER_WITHOUT_TRANSACTION, $errorCode);
    }

    public function testLinkExistingOrderThrowsWhenTransactionAlreadyHasAMolliePayment(): void
    {
        $orderId = Uuid::randomHex();
        $order = $this->buildExistingOrder($orderId, 'customer-id', 'sales-channel-id');
        $order->getTransactions()?->first()?->setCustomFields([Mollie::EXTENSION => ['id' => 'other-payment-id']]);

        $orderRepository = new FakeOrderRepository();
        $orderRepository->add($order);

        $creator = $this->buildCreator($orderRepository);

        $errorCode = $this->captureLinkError($creator, $orderId, SubscriptionEntityBuilder::create()->build());

        $this->assertSame(RenewException::ORDER_ALREADY_LINKED, $errorCode);
    }

    public function testLinkExistingOrderUpsertsSubscriptionTagAndTransactionCustomFields(): void
    {
        $orderId = Uuid::randomHex();
        $orderRepository = new FakeOrderRepository();
        $orderRepository->add($this->buildExistingOrder($orderId, 'customer-id', 'sales-channel-id'));

        $creator = $this->buildCreator($orderRepository);
        $payment = new Payment('payment-id');

        $transaction = $creator->linkExistingOrder(
            $orderId,
            SubscriptionEntityBuilder::create()->build(),
            $payment,
            Context::createDefaultContext()
        );

        $this->assertSame('existing-transaction-id', $transaction->getId());
        $this->assertSame($transaction, $payment->getShopwareTransaction());

        $payload = $orderRepository->getLastUpsert();
        $this->assertSame($orderId, $payload['id']);
        $this->assertSame(SubscriptionTag::ID, $payload['tags'][0]['id']);
        $this->assertSame('existing-transaction-id', $payload['transactions'][0]['id']);
        $this->assertSame('payment-id', $payload['transactions'][0]['customFields'][Mollie::EXTENSION]['id']);
    }

    public function testLinkExistingOrderSkipsACancelledTransaction(): void
    {
        $orderId = Uuid::randomHex();
        $order = $this->buildExistingOrder($orderId, 'customer-id', 'sales-channel-id');
        $order->setTransactions(new OrderTransactionCollection([
            $this->buildTransaction('cancelled-transaction-id', OrderTransactionStates::STATE_CANCELLED, '2026-01-01'),
            $this->buildTransaction('paid-transaction-id', OrderTransactionStates::STATE_PAID, '2026-01-02'),
        ]));

        $orderRepository = new FakeOrderRepository();
        $orderRepository->add($order);

        $creator = $this->buildCreator($orderRepository);

        $transaction = $creator->linkExistingOrder(
            $orderId,
            SubscriptionEntityBuilder::create()->build(),
            new Payment('payment-id'),
            Context::createDefaultContext()
        );

        $this->assertSame('paid-transaction-id', $transaction->getId());
    }

    public function testCreateChecksNoStockAndRefundsNothingWhenStockIsIgnored(): void
    {
        $groupCartBuilder = new FakeSubscriptionGroupCartBuilder($this->groupCart(50.0));
        $refundGateway = new FakeRefundGateway();
        $creator = $this->buildRefundCreator($groupCartBuilder, $this->renewalOrder(30.0), $refundGateway);

        $this->createRenewal($creator, $this->paidPayment(50.0), false);

        $this->assertSame([false], array_column($groupCartBuilder->getCalls(), 'validateStock'));
        $this->assertSame([], $refundGateway->getCreatedRefunds());
    }

    public function testCreateOrdersTheCartLeftOverByTheStockCheck(): void
    {
        $stockCart = $this->groupCart(30.0, 'product-1');
        $groupCartBuilder = new FakeSubscriptionGroupCartBuilder($this->groupCart(50.0, 'product-1', 'product-2'));
        $groupCartBuilder->setStockResponse($stockCart);
        $cartOrderRoute = new FakeCartOrderRoute();
        $cartOrderRoute->setResponse($this->renewalOrder(30.0));

        $creator = new RenewalOrderCreator($groupCartBuilder, $cartOrderRoute, new FakeOrderRepository(), new FakeRefundGateway(), new FakeOrderTransactionStateHandler(), new NullLogger());
        $this->createRenewal($creator, $this->paidPayment(50.0), true);

        $this->assertSame($stockCart->getCart(), $cartOrderRoute->getCalls()[0]['cart']);
    }

    public function testCreateRefundsTheAmountOfTheProductsWithoutStock(): void
    {
        $groupCartBuilder = new FakeSubscriptionGroupCartBuilder($this->groupCart(50.0, 'product-1', 'product-2'));
        $groupCartBuilder->setStockResponse($this->groupCart(30.0, 'product-1'));
        $refundGateway = new FakeRefundGateway();
        $creator = $this->buildRefundCreator($groupCartBuilder, $this->renewalOrder(30.0), $refundGateway);

        $this->createRenewal($creator, $this->paidPayment(50.0), true);

        $refund = $refundGateway->getCreatedRefunds()[0];
        $this->assertInstanceOf(CreatePaymentRefund::class, $refund);
        $this->assertSame('payment-id', $refund->getPaymentId());
        $this->assertSame(20.0, $refund->getAmount()->getValue());
    }

    /**
     * Mollie still charges the old subscription amount after a price change; that difference is not
     * caused by missing stock and must not be refunded.
     */
    public function testCreateDoesNotRefundAChangedProductPrice(): void
    {
        $groupCartBuilder = new FakeSubscriptionGroupCartBuilder($this->groupCart(40.0, 'product-1'));
        $refundGateway = new FakeRefundGateway();
        $creator = $this->buildRefundCreator($groupCartBuilder, $this->renewalOrder(40.0), $refundGateway);

        $this->createRenewal($creator, $this->paidPayment(50.0), true);

        $this->assertSame([], $refundGateway->getCreatedRefunds());
    }

    public function testCreateOrdersAllProductsAndRefundsEverythingWhenNoProductIsInStock(): void
    {
        $fullCart = $this->groupCart(50.0, 'product-1');
        $groupCartBuilder = new FakeSubscriptionGroupCartBuilder($fullCart);
        $groupCartBuilder->setStockResponse($this->groupCart(0.0));
        $cartOrderRoute = new FakeCartOrderRoute();
        $cartOrderRoute->setResponse($this->renewalOrder(50.0));
        $refundGateway = new FakeRefundGateway();

        $creator = new RenewalOrderCreator($groupCartBuilder, $cartOrderRoute, new FakeOrderRepository(), $refundGateway, new FakeOrderTransactionStateHandler(), new NullLogger());
        $this->createRenewal($creator, $this->paidPayment(50.0), true);

        $this->assertSame($fullCart->getCart(), $cartOrderRoute->getCalls()[0]['cart']);
        $this->assertSame(50.0, $refundGateway->getCreatedRefunds()[0]->getAmount()?->getValue());
    }

    /**
     * The payment webhook only moves a paid transaction to (partially) refunded; from open the
     * transition does not exist and the order would stay open.
     */
    public function testCreateMarksTheTransactionPaidBeforeRefunding(): void
    {
        $groupCartBuilder = new FakeSubscriptionGroupCartBuilder($this->groupCart(50.0, 'product-1', 'product-2'));
        $groupCartBuilder->setStockResponse($this->groupCart(30.0, 'product-1'));
        $stateHandler = new FakeOrderTransactionStateHandler();
        $cartOrderRoute = new FakeCartOrderRoute();
        $cartOrderRoute->setResponse($this->renewalOrder(30.0));

        $creator = new RenewalOrderCreator($groupCartBuilder, $cartOrderRoute, new FakeOrderRepository(), new FakeRefundGateway(), $stateHandler, new NullLogger());
        $this->createRenewal($creator, $this->paidPayment(50.0), true);

        $this->assertSame(['paid'], $stateHandler->getTransitions());
    }

    public function testCreateLogsAnErrorAndKeepsTheOrderWhenTheRefundFails(): void
    {
        $groupCartBuilder = new FakeSubscriptionGroupCartBuilder($this->groupCart(50.0, 'product-1', 'product-2'));
        $groupCartBuilder->setStockResponse($this->groupCart(30.0, 'product-1'));
        $cartOrderRoute = new FakeCartOrderRoute();
        $cartOrderRoute->setResponse($this->renewalOrder(30.0));
        $refundGateway = new FakeRefundGateway();
        $refundGateway->withFailure(new \RuntimeException('Mollie API unavailable'));
        $logger = new FakeLogger();

        $creator = new RenewalOrderCreator($groupCartBuilder, $cartOrderRoute, new FakeOrderRepository(), $refundGateway, new FakeOrderTransactionStateHandler(), $logger);
        $transaction = $this->createRenewal($creator, $this->paidPayment(50.0), true);

        $this->assertSame('new-transaction-id', $transaction->getId());
        $this->assertTrue($logger->hasRecordThatContains(LogLevel::ERROR, 'please refund manually'));
    }

    private function createRenewal(RenewalOrderCreator $creator, Payment $payment, bool $refundMissingStock): OrderTransactionEntity
    {
        return $creator->create(
            new OrderEntity(),
            'subscription-id',
            '1 months',
            new RenewalAddresses('billing-id', 'shipping-id'),
            $payment,
            Context::createDefaultContext(),
            $refundMissingStock
        );
    }

    private function buildRefundCreator(FakeSubscriptionGroupCartBuilder $groupCartBuilder, OrderEntity $renewalOrder, FakeRefundGateway $refundGateway): RenewalOrderCreator
    {
        $cartOrderRoute = new FakeCartOrderRoute();
        $cartOrderRoute->setResponse($renewalOrder);

        return new RenewalOrderCreator($groupCartBuilder, $cartOrderRoute, new FakeOrderRepository(), $refundGateway, new FakeOrderTransactionStateHandler(), new NullLogger());
    }

    private function groupCart(float $totalPrice, string ...$productIds): SubscriptionGroupCart
    {
        $cart = new Cart('cart-token');
        foreach ($productIds as $productId) {
            $cart->add(new LineItem($productId, LineItem::PRODUCT_LINE_ITEM_TYPE, $productId));
        }
        $cart->setPrice(new CartPrice($totalPrice, $totalPrice, $totalPrice, new CalculatedTaxCollection(), new TaxRuleCollection(), CartPrice::TAX_STATE_GROSS));

        return new SubscriptionGroupCart($cart, new FakeSalesChannelContext());
    }

    private function renewalOrder(float $amountTotal): OrderEntity
    {
        $transaction = new OrderTransactionEntity();
        $transaction->setId('new-transaction-id');

        $order = new OrderEntity();
        $order->setId('new-order-id');
        $order->setOrderNumber('20000');
        $order->setSalesChannelId('sales-channel-id');
        $order->setAmountTotal($amountTotal);
        $order->setTransactions(new OrderTransactionCollection([$transaction]));

        return $order;
    }

    private function paidPayment(float $amount): Payment
    {
        $payment = new Payment('payment-id');
        $payment->setStatus(PaymentStatus::PAID);
        $payment->setAmount(new Money($amount, 'EUR'));

        return $payment;
    }

    private function captureLinkError(RenewalOrderCreator $creator, string $orderId, SubscriptionEntity $subscription): string
    {
        try {
            $creator->linkExistingOrder($orderId, $subscription, new Payment('payment-id'), Context::createDefaultContext());
        } catch (RenewException $exception) {
            return (string) $exception->getErrorCode();
        }

        $this->fail('linkExistingOrder did not throw a RenewException');
    }

    private function buildCreator(FakeOrderRepository $orderRepository): RenewalOrderCreator
    {
        return new RenewalOrderCreator(
            new FakeSubscriptionGroupCartBuilder(null),
            new FakeCartOrderRoute(),
            $orderRepository,
            new FakeRefundGateway(),            new FakeOrderTransactionStateHandler(),            new NullLogger()
        );
    }

    private function buildExistingOrder(string $orderId, string $customerId, string $salesChannelId): OrderEntity
    {
        $orderCustomer = new OrderCustomerEntity();
        $orderCustomer->setId('order-customer-id');
        $orderCustomer->setCustomerId($customerId);

        $order = new OrderEntity();
        $order->setId($orderId);
        $order->setOrderNumber('10042');
        $order->setSalesChannelId($salesChannelId);
        $order->setOrderCustomer($orderCustomer);
        $order->setTransactions(new OrderTransactionCollection([$this->buildTransaction('existing-transaction-id')]));

        return $order;
    }

    private function buildTransaction(string $id, ?string $state = null, string $createdAt = '2026-01-01'): OrderTransactionEntity
    {
        $transaction = new OrderTransactionEntity();
        $transaction->setId($id);
        $transaction->setCreatedAt(new \DateTimeImmutable($createdAt));

        if ($state !== null) {
            $stateMachineState = new StateMachineStateEntity();
            $stateMachineState->setId($id . '-state');
            $stateMachineState->setTechnicalName($state);
            $transaction->setStateMachineState($stateMachineState);
        }

        return $transaction;
    }
}
