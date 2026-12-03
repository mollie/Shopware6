<?php
declare(strict_types=1);

namespace Mollie\Shopware\Component\Payment\ExpressComponents;

use Mollie\Shopware\Component\Mollie\Address;
use Mollie\Shopware\Component\Mollie\CreateSession;
use Mollie\Shopware\Component\Mollie\Exception\ApiException;
use Mollie\Shopware\Component\Mollie\Gateway\SessionGateway;
use Mollie\Shopware\Component\Mollie\Gateway\SessionGatewayInterface;
use Mollie\Shopware\Component\Mollie\Mode;
use Mollie\Shopware\Component\Mollie\Money;
use Mollie\Shopware\Component\Mollie\Session;
use Mollie\Shopware\Component\Router\RouteBuilder;
use Mollie\Shopware\Component\Router\RouteBuilderInterface;
use Mollie\Shopware\Component\Settings\AbstractSettingsService;
use Mollie\Shopware\Component\Settings\SettingsService;
use Mollie\Shopware\Entity\Customer\Customer;
use Mollie\Shopware\Mollie;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Cart\AbstractCartPersister;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartPersister;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerAddress\CustomerAddressEntity;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Struct\ArrayStruct;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class SessionBuilder implements SessionBuilderInterface
{
    /**
     * Cart extension holding the session of the express components. Deliberately not
     * Mollie::EXTENSION, that key already carries the PayPal express session.
     */
    public const CART_EXTENSION = 'mollie_express_components';

    /**
     * Custom field of the order holding the sessions of the express components. An own key and not
     * a part of Mollie::EXTENSION, because savePaymentExtension() replaces that key completely
     * whenever a payment is written and would drop the sessions with it.
     */
    public const ORDER_CUSTOM_FIELD = 'mollie_express_components';
    public const ORDER_CUSTOM_FIELD_SESSION_ID = 'session_id';

    private const REQUIRED_CUSTOMER_DETAILS = ['email', 'billing-address', 'shipping-address'];

    private const SESSION_CUSTOMER_EXTENSION = 'mollie_express_components_customer';
    private const SESSION_CUSTOMER_KEY = 'key';

    /**
     * @param EntityRepository<OrderCollection<OrderEntity>> $orderRepository
     */
    public function __construct(
        #[Autowire(service: SessionGateway::class)]
        private SessionGatewayInterface $sessionGateway,
        #[Autowire(service: SessionLineBuilder::class)]
        private SessionLineBuilderInterface $lineBuilder,
        #[Autowire(service: RouteBuilder::class)]
        private RouteBuilderInterface $routeBuilder,
        #[Autowire(service: SettingsService::class)]
        private AbstractSettingsService $settings,
        #[Autowire(service: CartPersister::class)]
        private AbstractCartPersister $cartPersister,
        #[Autowire(service: 'order.repository')]
        private EntityRepository $orderRepository,
        #[Autowire(service: SessionPaymentRepository::class)]
        private SessionPaymentRepositoryInterface $sessionPaymentRepository,
        #[Autowire(service: 'monolog.logger.mollie')]
        private LoggerInterface $logger
    ) {
    }

    /**
     * A session only exists in the environment it was created in, so test and live sessions are
     * kept apart. Otherwise switching the mode leaves the cart or the order pointing at a session
     * the other environment does not know.
     */
    public static function cartExtensionKey(Mode $mode): string
    {
        return self::CART_EXTENSION . '_' . $mode->value;
    }

    /**
     * @param array<mixed> $customFields
     */
    public static function readOrderSessionId(array $customFields, Mode $mode): ?string
    {
        $sessionId = ($customFields[self::ORDER_CUSTOM_FIELD][$mode->value] ?? [])[self::ORDER_CUSTOM_FIELD_SESSION_ID] ?? null;

        return is_string($sessionId) && $sessionId !== '' ? $sessionId : null;
    }

    public function buildFromCart(Cart $cart, SalesChannelContext $salesChannelContext): Session
    {
        $isCustomer = $salesChannelContext->getCustomer() instanceof CustomerEntity;
        $total = $isCustomer ? $cart->getPrice()->getTotalPrice() : $this->getAmountWithoutShipping($cart);
        $amount = new Money($total, $salesChannelContext->getCurrency()->getIsoCode());
        $mode = $this->getMode($salesChannelContext);
        $customerKey = $this->getCustomerKey($salesChannelContext);

        $existingSession = $this->loadExistingSession($cart, $amount, $customerKey, $mode, $salesChannelContext);
        if ($existingSession instanceof Session) {
            return $existingSession;
        }

        $createSession = $this->buildCreateSession($cart, $amount, $isCustomer, $salesChannelContext);
        $webhookId = $this->applySessionWebhook($createSession);
        $session = $this->createCartSession($createSession, $salesChannelContext);
        $this->sessionPaymentRepository->create($webhookId, $session->getId(), $salesChannelContext->getContext());

        $session->addArrayExtension(self::SESSION_CUSTOMER_EXTENSION, [self::SESSION_CUSTOMER_KEY => $customerKey]);
        $cart->addExtension(self::cartExtensionKey($mode), $session);
        $this->cartPersister->save($cart, $salesChannelContext);

        return $session;
    }

    public function buildFromOrder(OrderEntity $order, SalesChannelContext $salesChannelContext): Session
    {
        $amount = new Money($this->getOrderAmount($order), $salesChannelContext->getCurrency()->getIsoCode());
        $mode = $this->getMode($salesChannelContext);

        $existingSession = $this->loadExistingOrderSession($order, $amount, $mode, $salesChannelContext);
        if ($existingSession instanceof Session) {
            return $existingSession;
        }

        $createSession = new CreateSession(
            $this->buildDescription($salesChannelContext),
            $this->routeBuilder->getExpressComponentsOrderRedirectUrl($salesChannelContext->getSalesChannelId(), $order->getId()),
            $amount
        );
        $lines = $this->lineBuilder->buildFromOrder($order, $amount, $salesChannelContext);
        $createSession->setLines($lines);

        $this->applyCustomer($createSession, $salesChannelContext);
        $webhookId = $this->applySessionWebhook($createSession);

        $session = $this->sessionGateway->createSession($createSession, $salesChannelContext);
        $this->sessionPaymentRepository->create($webhookId, $session->getId(), $salesChannelContext->getContext());

        $this->saveSessionOnOrder($order, $session->getId(), $salesChannelContext);

        return $session;
    }

    /**
     * Once a cart became an order the cart is gone, so the order is the only place that still names
     * the session the shopper paid with.
     */
    public function saveSessionOnOrder(OrderEntity $order, string $sessionId, SalesChannelContext $salesChannelContext): void
    {
        $mode = $this->getMode($salesChannelContext);
        $customFields = $order->getCustomFields() ?? [];
        $modeSessions = is_array($customFields[self::ORDER_CUSTOM_FIELD] ?? null) ? $customFields[self::ORDER_CUSTOM_FIELD] : [];
        $modeSessions[$mode->value] = [self::ORDER_CUSTOM_FIELD_SESSION_ID => $sessionId];
        $customFields[self::ORDER_CUSTOM_FIELD] = $modeSessions;

        $order->setCustomFields($customFields);

        $this->orderRepository->update([
            [
                'id' => $order->getId(),
                'customFields' => $customFields,
            ],
        ], $salesChannelContext->getContext());
    }

    /**
     * Mollie's payment webhook only carries the payment id, so the url carries an own id that the
     * session is stored under.
     */
    private function applySessionWebhook(CreateSession $createSession): string
    {
        $webhookId = Uuid::randomHex();
        $createSession->setWebhookUrl($this->routeBuilder->getSessionWebhookUrl($webhookId));

        return $webhookId;
    }

    private function createCartSession(CreateSession $createSession, SalesChannelContext $salesChannelContext): Session
    {
        try {
            return $this->sessionGateway->createSession($createSession, $salesChannelContext);
        } catch (ApiException $exception) {
            if (! $exception->isShippingCallbackUrlRejected()) {
                throw $exception;
            }

            $this->logger->warning('Mollie rejected the shipping callback url, creating the express components session without it', [
                'shippingCallbackUrl' => $createSession->getShippingCallbackUrl(),
                'salesChannelId' => $salesChannelContext->getSalesChannelId(),
            ]);

            $createSession->setShippingCallbackUrl('');

            return $this->sessionGateway->createSession($createSession, $salesChannelContext);
        }
    }

    private function loadExistingOrderSession(OrderEntity $order, Money $amount, Mode $mode, SalesChannelContext $salesChannelContext): ?Session
    {
        $sessionId = self::readOrderSessionId($order->getCustomFields() ?? [], $mode);
        if ($sessionId === null) {
            return null;
        }

        try {
            $session = $this->sessionGateway->getSession($sessionId, $salesChannelContext);
        } catch (\Throwable $exception) {
            $this->logger->warning('Stored express components order session could not be loaded, creating a new one', [
                'error' => $exception->getMessage(),
                'sessionId' => $sessionId,
                'orderId' => $order->getId(),
                'salesChannelId' => $salesChannelContext->getSalesChannelId(),
            ]);

            return null;
        }

        if (! $session->getStatus()->isOpen() || ! $this->matchesAmount($session, $amount)) {
            return null;
        }

        return $session;
    }

    private function getOrderAmount(OrderEntity $order): float
    {
        $currency = $order->getCurrency();

        return $currency instanceof CurrencyEntity
            ? Money::fromOrder($order, $currency)->getValue()
            : $order->getAmountTotal();
    }

    /**
     * A session cannot be edited after it was created, so it is only reused while it still
     * matches the cart. Any change to the total means a new session has to be created.
     */
    private function loadExistingSession(Cart $cart, Money $amount, string $customerKey, Mode $mode, SalesChannelContext $salesChannelContext): ?Session
    {
        $storedSession = $cart->getExtension(self::cartExtensionKey($mode));
        if (! $storedSession instanceof Session) {
            return null;
        }

        $storedCustomer = $storedSession->getExtension(self::SESSION_CUSTOMER_EXTENSION);
        if (! $storedCustomer instanceof ArrayStruct || $storedCustomer->get(self::SESSION_CUSTOMER_KEY) !== $customerKey) {
            $this->logger->debug('Express components session was created for another customer or address, creating a new one', [
                'sessionId' => $storedSession->getId(),
                'salesChannelId' => $salesChannelContext->getSalesChannelId(),
            ]);

            return null;
        }

        try {
            $session = $this->sessionGateway->getSession($storedSession->getId(), $salesChannelContext);
        } catch (\Throwable $exception) {
            $this->logger->warning('Stored express components session could not be loaded, creating a new one', [
                'error' => $exception->getMessage(),
                'sessionId' => $storedSession->getId(),
                'salesChannelId' => $salesChannelContext->getSalesChannelId(),
            ]);

            return null;
        }

        if (! $session->getStatus()->isOpen()) {
            $this->logger->debug('Express components session is no longer open, creating a new one', [
                'sessionId' => $session->getId(),
                'status' => $session->getStatus()->value,
                'salesChannelId' => $salesChannelContext->getSalesChannelId(),
            ]);

            return null;
        }

        if (! $this->matchesAmount($session, $amount)) {
            $this->logger->debug('Express components session no longer matches the cart total, creating a new one', [
                'sessionId' => $session->getId(),
                'salesChannelId' => $salesChannelContext->getSalesChannelId(),
            ]);

            return null;
        }

        return $session;
    }

    /**
     * The shipping costs are transported as shippingOptions and added by Mollie once the
     * shopper picks one, so neither the amount nor the lines may contain them.
     */
    private function getAmountWithoutShipping(Cart $cart): float
    {
        $shippingCosts = $cart->getDeliveries()->getShippingCosts()->sum();
        $shipping = $shippingCosts->getTotalPrice();

        // in a net cart the line prices are net while the cart total is gross
        if ($cart->getPrice()->getTaxStatus() === CartPrice::TAX_STATE_NET) {
            $shipping += $shippingCosts->getCalculatedTaxes()->getAmount();
        }

        return $cart->getPrice()->getTotalPrice() - $shipping;
    }

    private function getMode(SalesChannelContext $salesChannelContext): Mode
    {
        return $this->settings->getApiSettings($salesChannelContext->getSalesChannelId())->getMode();
    }

    private function matchesAmount(Session $session, Money $amount): bool
    {
        $sessionAmount = $session->getAmount();
        if (! $sessionAmount instanceof Money) {
            return false;
        }

        if ($sessionAmount->getCurrency() !== $amount->getCurrency()) {
            return false;
        }

        $decimals = $amount->getDecimals();

        return round($sessionAmount->getValue(), $decimals) === round($amount->getValue(), $decimals);
    }

    private function buildCreateSession(Cart $cart, Money $amount, bool $isCustomer, SalesChannelContext $salesChannelContext): CreateSession
    {
        $salesChannelId = $salesChannelContext->getSalesChannelId();
        $accountSettings = $this->settings->getAccountSettings($salesChannelId);
        $acceptedDataProtection = ! $isCustomer && $accountSettings->isDataProtectionEnabled();
        $redirectUrl = $this->routeBuilder->getExpressComponentsRedirectUrl($salesChannelId, $cart->getToken(), $acceptedDataProtection);
        $description = $this->buildDescription($salesChannelContext);

        $createSession = new CreateSession($description, $redirectUrl, $amount);
        $withShippingLines = $isCustomer;
        $lines = $this->lineBuilder->build($cart, $amount, $withShippingLines, $salesChannelContext);
        $createSession->setLines($lines);

        $this->applyCustomer($createSession, $salesChannelContext);
        if (! $isCustomer) {
            $createSession->setShippingCallbackUrl(
                $this->routeBuilder->getExpressComponentsShippingCallbackUrl($salesChannelContext->getSalesChannelId(), $cart->getToken())
            );
        }

        return $createSession;
    }

    private function buildDescription(SalesChannelContext $salesChannelContext): string
    {
        return (string) $salesChannelContext->getSalesChannel()->getName();
    }

    private function applyCustomer(CreateSession $createSession, SalesChannelContext $salesChannelContext): void
    {
        $customer = $salesChannelContext->getCustomer();
        if (! $customer instanceof CustomerEntity) {
            $createSession->setRequiredCustomerDetails(self::REQUIRED_CUSTOMER_DETAILS);

            return;
        }

        $billingAddress = $this->getBillingAddress($customer);
        if ($billingAddress instanceof Address) {
            $createSession->setBillingAddress($billingAddress);
        }

        $shippingAddress = $this->getShippingAddress($customer);
        if ($shippingAddress instanceof Address) {
            $createSession->setShippingAddress($shippingAddress);
        }

        $mollieCustomerId = $this->getMollieCustomerId($customer, $salesChannelContext->getSalesChannelId());
        if ($mollieCustomerId !== null) {
            $createSession->setCustomerId($mollieCustomerId);
        }
    }

    private function getCustomerKey(SalesChannelContext $salesChannelContext): string
    {
        $customer = $salesChannelContext->getCustomer();
        if (! $customer instanceof CustomerEntity) {
            return '';
        }

        $payload = (string) json_encode([
            $this->getBillingAddress($customer),
            $this->getShippingAddress($customer),
            $salesChannelContext->getShippingMethod()->getId(),
        ]);

        return hash('sha256', $payload);
    }

    private function getBillingAddress(CustomerEntity $customer): ?Address
    {
        $customerAddress = $customer->getActiveBillingAddress() ?? $customer->getDefaultBillingAddress();
        if (! $customerAddress instanceof CustomerAddressEntity) {
            return null;
        }

        return Address::fromCustomerAddress($customerAddress, $customer->getEmail());
    }

    private function getShippingAddress(CustomerEntity $customer): ?Address
    {
        $customerAddress = $customer->getActiveShippingAddress() ?? $customer->getDefaultShippingAddress();
        if (! $customerAddress instanceof CustomerAddressEntity) {
            return null;
        }

        return Address::fromCustomerAddress($customerAddress, $customer->getEmail());
    }

    private function getMollieCustomerId(CustomerEntity $customer, string $salesChannelId): ?string
    {
        $customerExtension = $customer->getExtension(Mollie::EXTENSION);
        if (! $customerExtension instanceof Customer) {
            return null;
        }

        $apiSettings = $this->settings->getApiSettings($salesChannelId);

        return $customerExtension->getForProfileId($apiSettings->getProfileId(), $apiSettings->getMode());
    }
}
