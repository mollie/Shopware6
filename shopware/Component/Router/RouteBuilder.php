<?php
declare(strict_types=1);

namespace Mollie\Shopware\Component\Router;

use Mollie\Shopware\Component\Mollie\Payment;
use Mollie\Shopware\Component\Payment\ExpressComponents\FinishUrls;
use Mollie\Shopware\Component\Payment\ExpressComponents\Route\FinishCheckoutRoute;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\RouterInterface;

final class RouteBuilder implements RouteBuilderInterface
{
    private string $shopDomain;

    public function __construct(
        #[Autowire(service: 'router')]
        private RouterInterface $router,
        #[Autowire(service: 'request_stack')]
        private RequestStack $requestStack,
        #[Autowire(value: '%env(default::APP_URL)%')]
        private string $appUrl = '',
        #[Autowire(env: 'default::MOLLIE_SHOP_DOMAIN')]
        ?string $shopDomain = null)
    {
        $this->shopDomain = rtrim(trim((string) $shopDomain), '/');
    }

    public function getReturnUrl(string $transactionId): string
    {
        $routeName = 'frontend.mollie.payment';

        if ($this->isStoreApiRequest()) {
            $routeName = 'api.mollie.payment-return';
        }

        $url = $this->router->generate($routeName, ['transactionId' => $transactionId], RouterInterface::ABSOLUTE_URL);

        return $this->normalizeUrl($url);
    }

    public function getWebhookUrl(string $transactionId): string
    {
        $routeName = 'frontend.mollie.webhook';
        if ($this->isStoreApiRequest()) {
            $routeName = 'api.mollie.webhook';
        }

        $url = $this->router->generate($routeName, ['transactionId' => $transactionId], RouterInterface::ABSOLUTE_URL);

        $normalizedUrl = $this->normalizeUrl($url);

        return $this->applyShopDomain($normalizedUrl);
    }

    public function getSubscriptionWebhookUrl(string $subscriptionId): string
    {
        $routeName = 'frontend.mollie.webhook.subscription';
        if ($this->isStoreApiRequest()) {
            $routeName = 'api.mollie.webhook.subscription';
        }

        $url = $this->router->generate($routeName, ['subscriptionId' => $subscriptionId], RouterInterface::ABSOLUTE_URL);

        $normalizedUrl = $this->normalizeUrl($url);

        return $this->applyShopDomain($normalizedUrl);
    }

    public function getSessionWebhookUrl(string $webhookId): string
    {
        $routeName = 'frontend.mollie.webhook.session';
        if ($this->isStoreApiRequest()) {
            $routeName = 'api.mollie.webhook.session';
        }

        $url = $this->router->generate($routeName, ['webhookId' => $webhookId], RouterInterface::ABSOLUTE_URL);

        $normalizedUrl = $this->normalizeUrl($url);

        return $this->applyShopDomain($normalizedUrl);
    }

    public function getSubscriptionPaymentUpdateReturnUrl(string $subscriptionId): string
    {
        return $this->router->generate(
            'frontend.account.mollie.subscriptions.payment.update-success',
            ['subscriptionId' => $subscriptionId],
            RouterInterface::ABSOLUTE_URL
        );
    }

    public function getSubscriptionPaymentUpdateWebhookUrl(string $subscriptionId): string
    {
        $url = $this->router->generate(
            'api.mollie.webhook.subscription.mandate.update',
            ['subscriptionId' => $subscriptionId],
            RouterInterface::ABSOLUTE_URL
        );

        $normalizedUrl = $this->normalizeUrl($url);

        return $this->applyShopDomain($normalizedUrl);
    }

    public function getPaypalExpressRedirectUrl(): string
    {
        $routeName = 'frontend.mollie.paypal-express.finish';
        if ($this->isStoreApiRequest()) {
            $routeName = 'store-api.mollie.paypal-express.checkout.finish';
        }

        $url = $this->router->generate($routeName, [], RouterInterface::ABSOLUTE_URL);

        return $this->normalizeUrl($url);
    }

    public function getPaypalExpressCancelUrl(): string
    {
        $routeName = 'frontend.mollie.paypal-express.cancel';
        if ($this->isStoreApiRequest()) {
            $routeName = 'store-api.mollie.paypal-express.checkout.cancel';
        }

        $url = $this->router->generate($routeName, [], RouterInterface::ABSOLUTE_URL);

        return $this->normalizeUrl($url);
    }

    /**
     * There is no order yet when the session is created, and a cart cannot be looked up by
     * the Mollie session id, so the cart token is handed to Mollie as a query parameter and
     * comes back with the redirect. The same goes for the data protection consent: the component
     * can only be clicked once the checkbox is checked, and no other request reaches the shop.
     */
    public function getExpressComponentsRedirectUrl(string $salesChannelId, string $cartToken, bool $acceptedDataProtection): string
    {
        $parameters = [FinishCheckoutRoute::CART_TOKEN_PARAMETER => $cartToken];
        if ($acceptedDataProtection) {
            $parameters[FinishCheckoutRoute::ACCEPTED_DATA_PROTECTION_PARAMETER] = '1';
        }

        if ($this->isStoreApiRequest()) {
            return $this->buildExpressComponentsFinishUrl($salesChannelId, $parameters);
        }

        return $this->router->generate('frontend.mollie.express-components.finish', $parameters, RouterInterface::ABSOLUTE_URL);
    }

    /**
     * On the edit order page there is no cart, so the order takes the place of the cart token.
     */
    public function getExpressComponentsOrderRedirectUrl(string $salesChannelId, string $orderId): string
    {
        $parameters = [FinishCheckoutRoute::ORDER_ID_PARAMETER => $orderId];

        if ($this->isStoreApiRequest()) {
            return $this->buildExpressComponentsFinishUrl($salesChannelId, $parameters);
        }

        return $this->router->generate('frontend.mollie.express-components.finish', $parameters, RouterInterface::ABSOLUTE_URL);
    }

    public function getExpressComponentsShippingCallbackUrl(string $salesChannelId, string $cartToken): string
    {
        $url = $this->router->generate(
            'api.mollie.express-components.shipping-options',
            [
                'salesChannelId' => $salesChannelId,
                FinishCheckoutRoute::CART_TOKEN_PARAMETER => $cartToken,
            ],
            RouterInterface::ABSOLUTE_URL
        );

        return $this->applyShopDomain($this->normalizeUrl($url));
    }

    /**
     * Where the storefront checkout sends the customer after the payment was handled. Shopware
     * builds both urls in its own checkout controller and hands them to the payment handling,
     * which turns them into the return url of the transaction.
     */
    public function getCheckoutFinishUrl(string $orderId): string
    {
        return $this->router->generate('frontend.checkout.finish.page', ['orderId' => $orderId], RouterInterface::ABSOLUTE_URL);
    }

    public function getEditOrderUrl(string $orderId): string
    {
        return $this->router->generate('frontend.account.edit-order.page', ['orderId' => $orderId], RouterInterface::ABSOLUTE_URL);
    }

    /**
     * The customer may not be logged in; Shopware's login page then shows the login and forwards to
     * the finish page afterwards, or forwards right away if logged in.
     */
    public function getLoginFinishUrl(string $orderId): string
    {
        return $this->router->generate('frontend.account.login.page', [
            'redirectTo' => 'frontend.checkout.finish.page',
            'redirectParameters' => (string) json_encode(['orderId' => $orderId]),
        ], RouterInterface::ABSOLUTE_URL);
    }

    public function getFinalizeUrl(string $paymentToken): string
    {
        $url = $this->router->generate('payment.finalize.transaction', ['_sw_payment_token' => $paymentToken], RouterInterface::ABSOLUTE_URL);

        return $this->normalizeUrl($url);
    }

    public function getPosCheckoutUrl(Payment $payment,string $transactionId, string $orderNumber): string
    {
        $parameters = [
            'transactionId' => $transactionId,
            'orderNumber' => $orderNumber,
            'paymentId' => $payment->getId(),
        ];
        $changePaymentStatusUrl = $payment->getChangePaymentStateUrl();
        if (mb_strlen($changePaymentStatusUrl) > 0) {
            $parameters['changePaymentStateUrl'] = $changePaymentStatusUrl;
        }

        return $this->router->generate('frontend.mollie.pos.checkout', $parameters, RouterInterface::ABSOLUTE_URL);
    }

    /**
     * @param array<string, string> $parameters
     */
    private function buildExpressComponentsFinishUrl(string $salesChannelId, array $parameters): string
    {
        $finishUrls = $this->getFinishUrls();

        $parameters['salesChannelId'] = $salesChannelId;
        $parameters[FinishUrls::FINISH_URL_PARAMETER] = $finishUrls->getFinishUrlTemplate();
        $parameters[FinishUrls::ERROR_URL_PARAMETER] = $finishUrls->getErrorUrlTemplate();

        $url = $this->router->generate('api.mollie.express-components.finish', $parameters, RouterInterface::ABSOLUTE_URL);

        return $this->normalizeUrl($url);
    }

    private function getFinishUrls(): FinishUrls
    {
        $request = $this->requestStack->getCurrentRequest();
        if (! $request instanceof Request) {
            return new FinishUrls('', '');
        }

        return FinishUrls::fromRequest($request);
    }

    private function isStoreApiRequest(): bool
    {
        $request = $this->requestStack->getCurrentRequest();
        if ($request === null) {
            return false;
        }

        return str_starts_with($request->getPathInfo(), '/store-api');
    }

    /**
     * Mollie refuses a payment whose webhook URL it cannot reach, which is every URL of a local
     * development machine. MOLLIE_SHOP_DOMAIN points the webhooks at a publicly reachable domain
     * instead. The value has to carry the scheme, e.g. https://123.eu.ngrok.io.
     */
    private function applyShopDomain(string $url): string
    {
        if ($this->shopDomain === '') {
            return $url;
        }

        return $this->replaceOrigin($url, $this->shopDomain);
    }

    private function replaceOrigin(string $url, string $origin): string
    {
        $parts = parse_url($url);
        if ($parts === false || ! isset($parts['path'])) {
            return $url;
        }

        $replaced = $origin . $parts['path'];
        if (isset($parts['query'])) {
            $replaced .= '?' . $parts['query'];
        }
        if (isset($parts['fragment'])) {
            $replaced .= '#' . $parts['fragment'];
        }

        return $replaced;
    }

    /**
     * In a headless setup the store-api request originates from the storefront proxy (e.g. a Nuxt/Nitro
     * server), so the router builds absolute URLs against the proxy host instead of Shopware's public
     * domain. The resulting webhook and return URLs then point to a host Mollie cannot reach. For store-api
     * requests we therefore rebuild the origin (scheme/host/port) from Shopware's configured APP_URL, which
     * is the actual public domain of the backend. This only applies to the api.mollie.* routes served by
     * Shopware itself; storefront routes and their sales channel domains are left untouched. It is a no-op
     * for the classic (non-headless) checkout and when APP_URL is unset or points at localhost.
     */
    private function normalizeUrl(string $url): string
    {
        if (! $this->isStoreApiRequest()) {
            return $url;
        }

        $appHost = parse_url($this->appUrl, PHP_URL_HOST);
        if (! is_string($appHost) || $appHost === '' || $appHost === 'localhost') {
            return $url;
        }

        $appScheme = parse_url($this->appUrl, PHP_URL_SCHEME);
        $appPort = parse_url($this->appUrl, PHP_URL_PORT);

        $origin = (is_string($appScheme) && $appScheme !== '' ? $appScheme : 'https') . '://' . $appHost;
        if (is_int($appPort)) {
            $origin .= ':' . $appPort;
        }

        return $this->replaceOrigin($url, $origin);
    }
}
