<?php
declare(strict_types=1);

namespace Mollie\Shopware\Unit\Subscription\Route;

use Mollie\Shopware\Component\Mollie\IntervalUnit;
use Mollie\Shopware\Component\Mollie\Payment;
use Mollie\Shopware\Component\Mollie\PaymentStatus;
use Mollie\Shopware\Component\Mollie\SubscriptionStatus;
use Mollie\Shopware\Component\Settings\Struct\EnvironmentSettings;
use Mollie\Shopware\Component\Settings\Struct\SubscriptionSettings;
use Mollie\Shopware\Component\Subscription\Action\RenewAction;
use Mollie\Shopware\Component\Subscription\RenewalOrderCreator;
use Mollie\Shopware\Component\Subscription\Route\RenewException;
use Mollie\Shopware\Component\Subscription\Route\RenewRoute;
use Mollie\Shopware\Component\Subscription\Route\WebhookException;
use Mollie\Shopware\Component\Subscription\SubscriptionDataStruct;
use Mollie\Shopware\Component\Subscription\SubscriptionGroupCart;
use Mollie\Shopware\Component\Subscription\SubscriptionMetadata;
use Mollie\Shopware\Unit\Builder\CustomerBuilder;
use Mollie\Shopware\Unit\Fake\EventSpy;
use Mollie\Shopware\Unit\Fake\FakeOrderRepository;
use Mollie\Shopware\Unit\Fake\FakeSalesChannelContext;
use Mollie\Shopware\Unit\Fake\FakeSettingsService;
use Mollie\Shopware\Unit\Payment\Fake\FakeGateway;
use Mollie\Shopware\Unit\Payment\Fake\FakeOrderTransactionStateHandler;
use Mollie\Shopware\Unit\Payment\Fake\FakeRefundGateway;
use Mollie\Shopware\Unit\Subscription\Builder\MollieSubscriptionBuilder;
use Mollie\Shopware\Unit\Subscription\Builder\SubscriptionAddressBuilder;
use Mollie\Shopware\Unit\Subscription\Builder\SubscriptionEntityBuilder;
use Mollie\Shopware\Unit\Subscription\Fake\FakeCartOrderRoute;
use Mollie\Shopware\Unit\Subscription\Fake\FakePaymentWebhookRoute;
use Mollie\Shopware\Unit\Subscription\Fake\FakeSubscriptionActionHandler;
use Mollie\Shopware\Unit\Subscription\Fake\FakeSubscriptionAddressSyncer;
use Mollie\Shopware\Unit\Subscription\Fake\FakeSubscriptionDataService;
use Mollie\Shopware\Unit\Subscription\Fake\FakeSubscriptionGateway;
use Mollie\Shopware\Unit\Subscription\Fake\FakeSubscriptionGroupCartBuilder;
use Mollie\Shopware\Unit\Subscription\Fake\FakeSubscriptionRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Order\Aggregate\OrderCustomer\OrderCustomerEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Request;

#[CoversClass(RenewRoute::class)]
final class RenewRouteTest extends TestCase
{
    public function testRenewThrowsWhenPaymentIdMissing(): void
    {
        $route = $this->buildRoute();

        $this->expectException(WebhookException::class);

        $route->renew('subscription-id', new Request(), Context::createDefaultContext());
    }

    public function testRenewThrowsWhenSubscriptionsAreDisabled(): void
    {
        $settings = new FakeSettingsService(subscriptionSettings: new SubscriptionSettings(enabled: false));
        $route = $this->buildRoute(settings: $settings);

        $this->expectException(RenewException::class);

        $route->renew('subscription-id', new Request(query: ['id' => 'mollie-payment-id']), Context::createDefaultContext());
    }

    public function testRenewThrowsOnInvalidPaymentIdInProductionMode(): void
    {
        $payment = $this->buildPayment();
        $payment->setSubscriptionId('different-mollie-subscription-id');

        $route = $this->buildRoute(payment: $payment);

        $this->expectException(RenewException::class);

        $route->renew('subscription-id', new Request(query: ['id' => 'mollie-payment-id']), Context::createDefaultContext());
    }

    public function testRenewSkipsCreationWhenPaymentFailedAndSkipIfFailedEnabled(): void
    {
        $payment = $this->buildPayment();
        $payment->setStatus(PaymentStatus::FAILED);

        $orderRepository = new FakeOrderRepository();
        $subscriptionRepository = new FakeSubscriptionRepository();
        $paymentWebhookRoute = new FakePaymentWebhookRoute();

        $route = $this->buildRoute(
            settings: new FakeSettingsService(subscriptionSettings: new SubscriptionSettings(enabled: true, skipIfFailed: true)),
            payment: $payment,
            orderRepository: $orderRepository,
            subscriptionRepository: $subscriptionRepository,
            paymentWebhookRoute: $paymentWebhookRoute,
        );

        $response = $route->renew('subscription-id', new Request(query: ['id' => 'mollie-payment-id']), Context::createDefaultContext());

        $this->assertSame($payment, $response->getPayment());
        $this->assertSame(0, $orderRepository->getUpsertCount());
        $this->assertSame(0, $subscriptionRepository->getUpsertCount());
        $this->assertSame(0, $paymentWebhookRoute->getCallCount());
    }

    public function testRenewBypassesPaymentValidationInDevMode(): void
    {
        $payment = $this->buildPayment();
        $payment->setSubscriptionId('different-mollie-subscription-id');

        $settings = new FakeSettingsService(
            subscriptionSettings: new SubscriptionSettings(enabled: true),
            environmentSettings: new EnvironmentSettings(true, false),
        );
        $paymentWebhookRoute = new FakePaymentWebhookRoute();

        $route = $this->buildRoute(payment: $payment, settings: $settings, paymentWebhookRoute: $paymentWebhookRoute);

        $route->renew('subscription-id', new Request(query: ['id' => 'mollie-payment-id']), Context::createDefaultContext());

        $this->assertSame(1, $paymentWebhookRoute->getCallCount());
    }

    public function testRenewLowercasesSubscriptionIdBeforeLoadingData(): void
    {
        $dataService = new FakeSubscriptionDataService($this->buildSubscriptionData());
        $route = $this->buildRoute(dataService: $dataService);

        $route->renew('SUBSCRIPTION-ID', new Request(query: ['id' => 'mollie-payment-id']), Context::createDefaultContext());

        $this->assertSame('subscription-id', $dataService->getCalls()[0]['subscriptionId']);
    }

    public function testRenewDelegatesToOrderCreatorAndPersistsRenewal(): void
    {
        $orderRepository = new FakeOrderRepository();
        $subscriptionRepository = new FakeSubscriptionRepository();
        $paymentWebhookRoute = new FakePaymentWebhookRoute();

        $route = $this->buildRoute(
            orderRepository: $orderRepository,
            subscriptionRepository: $subscriptionRepository,
            paymentWebhookRoute: $paymentWebhookRoute,
        );

        $route->renew('subscription-id', new Request(query: ['id' => 'mollie-payment-id']), Context::createDefaultContext());

        $this->assertSame(1, $orderRepository->getUpsertCount());
        $this->assertSame(1, $subscriptionRepository->getUpsertCount());
        $this->assertSame('renewed', $subscriptionRepository->getLastUpsert()['historyEntries'][0]['comment']);
        $this->assertSame(1, $paymentWebhookRoute->getCallCount());
        $this->assertSame('new-transaction-id', $paymentWebhookRoute->getCalls()[0]['transactionId']);
    }

    public function testRenewLinksExistingOrderInsteadOfCreatingOne(): void
    {
        $existingOrderId = Uuid::randomHex();
        $orderRepository = new FakeOrderRepository();
        $orderRepository->add($this->buildManuallyCreatedOrder($existingOrderId));

        $cartOrderRoute = new FakeCartOrderRoute();
        $route = $this->buildRoute(orderRepository: $orderRepository, cartOrderRoute: $cartOrderRoute);

        $request = new Request(query: ['id' => 'mollie-payment-id', 'orderId' => $existingOrderId]);
        $response = $route->renew('subscription-id', $request, Context::createDefaultContext());

        $this->assertSame(0, $cartOrderRoute->getCallCount());
        $this->assertSame($existingOrderId, $orderRepository->getLastUpsert()['id']);
        $this->assertSame('existing-transaction-id', $orderRepository->getLastUpsert()['transactions'][0]['id']);
        $this->assertSame('mollie-payment-id', $response->getPayment()->getId());
    }

    public function testRenewKeepsTheAddressesOfAnExistingOrder(): void
    {
        $existingOrderId = Uuid::randomHex();
        $orderRepository = new FakeOrderRepository();
        $orderRepository->add($this->buildManuallyCreatedOrder($existingOrderId));

        $addressSyncer = new FakeSubscriptionAddressSyncer();
        $route = $this->buildRoute(orderRepository: $orderRepository, addressSyncer: $addressSyncer);

        $request = new Request(query: ['id' => 'mollie-payment-id', 'orderId' => $existingOrderId]);
        $route->renew('subscription-id', $request, Context::createDefaultContext());

        $this->assertSame(0, $addressSyncer->getCallCount());
    }

    public function testRenewDoesNotTouchThePaymentStatusOfAnExistingOrder(): void
    {
        $existingOrderId = Uuid::randomHex();
        $orderRepository = new FakeOrderRepository();
        $orderRepository->add($this->buildManuallyCreatedOrder($existingOrderId));

        $paymentWebhookRoute = new FakePaymentWebhookRoute();
        $route = $this->buildRoute(orderRepository: $orderRepository, paymentWebhookRoute: $paymentWebhookRoute);

        $request = new Request(query: ['id' => 'mollie-payment-id', 'orderId' => $existingOrderId]);
        $route->renew('subscription-id', $request, Context::createDefaultContext());

        $this->assertSame(0, $paymentWebhookRoute->getCallCount());
    }

    public function testRenewStillPersistsTheRenewalWhenAnExistingOrderIsLinked(): void
    {
        $existingOrderId = Uuid::randomHex();
        $orderRepository = new FakeOrderRepository();
        $orderRepository->add($this->buildManuallyCreatedOrder($existingOrderId));

        $subscriptionRepository = new FakeSubscriptionRepository();

        $route = $this->buildRoute(orderRepository: $orderRepository, subscriptionRepository: $subscriptionRepository);

        $request = new Request(query: ['id' => 'mollie-payment-id', 'orderId' => $existingOrderId]);
        $route->renew('subscription-id', $request, Context::createDefaultContext());

        $this->assertSame(1, $subscriptionRepository->getUpsertCount());
        $this->assertSame('renewed', $subscriptionRepository->getLastUpsert()['historyEntries'][0]['comment']);
    }

    /**
     * A SEPA renewal is pending first; Mollie calls the webhook again once it is paid or failed,
     * and only then the renewal order is created.
     */
    #[DataProvider('notFinalPaymentStatusProvider')]
    public function testRenewWaitsForAFinalPaymentStatus(PaymentStatus $status): void
    {
        $payment = $this->buildPayment();
        $payment->setStatus($status);

        $cartOrderRoute = new FakeCartOrderRoute();
        $subscriptionRepository = new FakeSubscriptionRepository();
        $paymentWebhookRoute = new FakePaymentWebhookRoute();

        $route = $this->buildRoute(
            payment: $payment,
            subscriptionRepository: $subscriptionRepository,
            paymentWebhookRoute: $paymentWebhookRoute,
            cartOrderRoute: $cartOrderRoute,
        );

        $response = $route->renew('subscription-id', new Request(query: ['id' => 'mollie-payment-id']), Context::createDefaultContext());

        $this->assertSame($payment, $response->getPayment());
        $this->assertSame(0, $cartOrderRoute->getCallCount());
        $this->assertSame(0, $subscriptionRepository->getUpsertCount());
        $this->assertSame(0, $paymentWebhookRoute->getCallCount());
    }

    /**
     * @return array<string, array{PaymentStatus}>
     */
    public static function notFinalPaymentStatusProvider(): array
    {
        return [
            'open' => [PaymentStatus::OPEN],
            'pending' => [PaymentStatus::PENDING],
        ];
    }

    public function testRenewChecksTheStockWhenProductsWithoutStockAreRefunded(): void
    {
        $groupCartBuilder = new FakeSubscriptionGroupCartBuilder(new SubscriptionGroupCart(new Cart('cart-token'), new FakeSalesChannelContext()));
        $settings = new FakeSettingsService(subscriptionSettings: new SubscriptionSettings(enabled: true, renewalStockMode: SubscriptionSettings::RENEWAL_STOCK_MODE_REFUND));

        $route = $this->buildRoute(settings: $settings, groupCartBuilder: $groupCartBuilder);
        $route->renew('subscription-id', new Request(query: ['id' => 'mollie-payment-id']), Context::createDefaultContext());

        $this->assertContains(true, array_column($groupCartBuilder->getCalls(), 'validateStock'));
    }

    /**
     * A failed renewal took no money, so there is nothing to refund and the stock is not checked.
     */
    public function testRenewDoesNotCheckTheStockForAFailedPayment(): void
    {
        $payment = $this->buildPayment();
        $payment->setStatus(PaymentStatus::FAILED);
        $groupCartBuilder = new FakeSubscriptionGroupCartBuilder(new SubscriptionGroupCart(new Cart('cart-token'), new FakeSalesChannelContext()));
        $settings = new FakeSettingsService(subscriptionSettings: new SubscriptionSettings(enabled: true, renewalStockMode: SubscriptionSettings::RENEWAL_STOCK_MODE_REFUND));

        $route = $this->buildRoute(settings: $settings, payment: $payment, groupCartBuilder: $groupCartBuilder);
        $route->renew('subscription-id', new Request(query: ['id' => 'mollie-payment-id']), Context::createDefaultContext());

        $this->assertNotContains(true, array_column($groupCartBuilder->getCalls(), 'validateStock'));
    }

    private function buildManuallyCreatedOrder(string $orderId): OrderEntity
    {
        $orderCustomer = new OrderCustomerEntity();
        $orderCustomer->setId('order-customer-id');
        $orderCustomer->setCustomerId('customer-id');

        $transaction = new OrderTransactionEntity();
        $transaction->setId('existing-transaction-id');

        $order = new OrderEntity();
        $order->setId($orderId);
        $order->setOrderNumber('10042');
        $order->setSalesChannelId('sales-channel-id');
        $order->setOrderCustomer($orderCustomer);
        $order->setTransactions(new OrderTransactionCollection([$transaction]));

        return $order;
    }

    private function buildRoute(
        ?FakeSettingsService $settings = null,
        ?FakeSubscriptionDataService $dataService = null,
        ?Payment $payment = null,
        ?FakeOrderRepository $orderRepository = null,
        ?FakeSubscriptionRepository $subscriptionRepository = null,
        ?FakePaymentWebhookRoute $paymentWebhookRoute = null,
        ?FakeSubscriptionAddressSyncer $addressSyncer = null,
        ?FakeCartOrderRoute $cartOrderRoute = null,
        ?FakeSubscriptionGroupCartBuilder $groupCartBuilder = null,
    ): RenewRoute {
        $settings ??= new FakeSettingsService(subscriptionSettings: new SubscriptionSettings(enabled: true));
        $dataService ??= new FakeSubscriptionDataService($this->buildSubscriptionData());
        $payment ??= $this->buildPayment();
        $orderRepository ??= new FakeOrderRepository();
        $subscriptionRepository ??= new FakeSubscriptionRepository();
        $paymentWebhookRoute ??= new FakePaymentWebhookRoute();
        $addressSyncer ??= new FakeSubscriptionAddressSyncer();
        $cartOrderRoute ??= new FakeCartOrderRoute();

        $subscriptionGateway = new FakeSubscriptionGateway();
        $mollieSubscription = MollieSubscriptionBuilder::create()
            ->withId('sub_test123')
            ->withStatus(SubscriptionStatus::ACTIVE)
            ->withNextPaymentDate(new \DateTimeImmutable('2099-06-01'))
            ->build()
        ;
        $subscriptionGateway->register($mollieSubscription);

        $mollieGateway = new FakeGateway(payment: $payment);

        $newTransaction = new OrderTransactionEntity();
        $newTransaction->setId('new-transaction-id');
        $newOrder = new OrderEntity();
        $newOrder->setId('new-order-id');
        $newOrder->setOrderNumber('20000');
        $newOrder->setTransactions(new OrderTransactionCollection([$newTransaction]));

        $cartOrderRoute->setResponse($newOrder);

        $groupCartBuilder ??= new FakeSubscriptionGroupCartBuilder(new SubscriptionGroupCart(new Cart('cart-token'), new FakeSalesChannelContext()));

        $renewalOrderCreator = new RenewalOrderCreator(
            $groupCartBuilder,
            $cartOrderRoute,
            $orderRepository,
            new FakeRefundGateway(),            new FakeOrderTransactionStateHandler(),            new NullLogger()
        );

        $renewAction = new RenewAction(
            $subscriptionRepository,
            new EventSpy(),
            new FakeSubscriptionActionHandler(),
            new NullLogger()
        );

        return new RenewRoute(
            $settings,
            $dataService,
            $subscriptionGateway,
            $mollieGateway,
            $addressSyncer,
            $renewalOrderCreator,
            $renewAction,
            $paymentWebhookRoute,
            new NullLogger()
        );
    }

    private function buildPayment(): Payment
    {
        $payment = new Payment('mollie-payment-id');
        $payment->setStatus(PaymentStatus::PAID);
        $payment->setSubscriptionId('sub_test123');

        return $payment;
    }

    private function buildSubscriptionData(): SubscriptionDataStruct
    {
        $billingAddress = SubscriptionAddressBuilder::create()->withFirstName('Bill')->build();
        $shippingAddress = SubscriptionAddressBuilder::create()->withFirstName('Ship')->build();

        $subscription = SubscriptionEntityBuilder::create()
            ->withId('subscription-id')
            ->withMollieId('sub_test123')
            ->withStatus(SubscriptionStatus::ACTIVE)
            ->withMetadata(new SubscriptionMetadata('2026-06-01', 1, IntervalUnit::MONTHS, 0))
            ->withBillingAddress($billingAddress)
            ->withShippingAddress($shippingAddress)
            ->build()
        ;

        $order = new OrderEntity();
        $order->setId('order-id');
        $order->setOrderNumber('10000');

        return new SubscriptionDataStruct(
            $subscription,
            $order,
            CustomerBuilder::create()->build(),
            $billingAddress,
            $shippingAddress
        );
    }
}
