<?php

declare(strict_types=1);

namespace Mollie\Shopware\Unit\Router;

use Mollie\Shopware\Component\Mollie\Payment;
use Mollie\Shopware\Component\Router\RouteBuilder;
use Mollie\Shopware\Unit\Fake\FakeRouter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

#[CoversClass(RouteBuilder::class)]
final class RouteBuilderTest extends TestCase
{
    public function testWebhookUrlIsNormalizedToAppUrlOnStoreApiRequest(): void
    {
        $routeBuilder = $this->createRouteBuilder(
            'https://storefront.example:3000/store-api/mollie/webhook/txn-1',
            $this->createStoreApiRequestStack(),
            'https://shop.example'
        );

        $this->assertSame('https://shop.example/store-api/mollie/webhook/txn-1', $routeBuilder->getWebhookUrl('txn-1'));
    }

    public function testReturnUrlIsNormalizedToAppUrlOnStoreApiRequest(): void
    {
        $routeBuilder = $this->createRouteBuilder(
            'https://storefront.example:3000/store-api/mollie/payment/txn-1',
            $this->createStoreApiRequestStack(),
            'https://shop.example'
        );

        $this->assertSame('https://shop.example/store-api/mollie/payment/txn-1', $routeBuilder->getReturnUrl('txn-1'));
    }

    public function testAppUrlPortAndQueryArePreserved(): void
    {
        $routeBuilder = $this->createRouteBuilder(
            'https://storefront.example:3000/store-api/mollie/webhook/txn-1?foo=bar',
            $this->createStoreApiRequestStack(),
            'https://shop.example:8000'
        );

        $this->assertSame('https://shop.example:8000/store-api/mollie/webhook/txn-1?foo=bar', $routeBuilder->getWebhookUrl('txn-1'));
    }

    public function testSubscriptionWebhookUrlIsNormalizedToAppUrlOnStoreApiRequest(): void
    {
        $routeBuilder = $this->createRouteBuilder(
            'https://storefront.example:3000/store-api/mollie/webhook/subscription/sub-1',
            $this->createStoreApiRequestStack(),
            'https://shop.example'
        );

        $this->assertSame('https://shop.example/store-api/mollie/webhook/subscription/sub-1', $routeBuilder->getSubscriptionWebhookUrl('sub-1'));
    }

    public function testSubscriptionPaymentUpdateWebhookUrlIsNormalizedToAppUrlOnStoreApiRequest(): void
    {
        $routeBuilder = $this->createRouteBuilder(
            'https://storefront.example:3000/store-api/mollie/webhook/subscription/sub-1/mandate/update',
            $this->createStoreApiRequestStack(),
            'https://shop.example'
        );

        $this->assertSame('https://shop.example/store-api/mollie/webhook/subscription/sub-1/mandate/update', $routeBuilder->getSubscriptionPaymentUpdateWebhookUrl('sub-1'));
    }

    public function testFragmentIsPreserved(): void
    {
        $routeBuilder = $this->createRouteBuilder(
            'https://storefront.example:3000/store-api/mollie/webhook/txn-1?foo=bar#section',
            $this->createStoreApiRequestStack(),
            'https://shop.example'
        );

        $this->assertSame('https://shop.example/store-api/mollie/webhook/txn-1?foo=bar#section', $routeBuilder->getWebhookUrl('txn-1'));
    }

    public function testStorefrontRequestIsNotNormalized(): void
    {
        $generated = 'https://storefront.example/mollie/webhook/txn-1';
        $routeBuilder = $this->createRouteBuilder(
            $generated,
            $this->createStorefrontRequestStack(),
            'https://shop.example'
        );

        $this->assertSame($generated, $routeBuilder->getWebhookUrl('txn-1'));
    }

    public function testEmptyAppUrlIsNoOp(): void
    {
        $generated = 'https://storefront.example:3000/store-api/mollie/webhook/txn-1';
        $routeBuilder = $this->createRouteBuilder(
            $generated,
            $this->createStoreApiRequestStack(),
            ''
        );

        $this->assertSame($generated, $routeBuilder->getWebhookUrl('txn-1'));
    }

    public function testLocalhostAppUrlIsNoOp(): void
    {
        $generated = 'https://storefront.example:3000/store-api/mollie/webhook/txn-1';
        $routeBuilder = $this->createRouteBuilder(
            $generated,
            $this->createStoreApiRequestStack(),
            'http://localhost'
        );

        $this->assertSame($generated, $routeBuilder->getWebhookUrl('txn-1'));
    }

    public function testWebhookUrlUsesTheShopDomain(): void
    {
        $routeBuilder = $this->createRouteBuilder(
            'https://storefront.example/mollie/webhook/txn-1',
            $this->createStorefrontRequestStack(),
            'https://shop.example',
            'https://123.eu.ngrok.io'
        );

        $this->assertSame('https://123.eu.ngrok.io/mollie/webhook/txn-1', $routeBuilder->getWebhookUrl('txn-1'));
    }

    public function testSubscriptionWebhookUrlUsesTheShopDomain(): void
    {
        $routeBuilder = $this->createRouteBuilder(
            'https://storefront.example/mollie/webhook/subscription/sub-1',
            $this->createStorefrontRequestStack(),
            'https://shop.example',
            'https://123.eu.ngrok.io'
        );

        $this->assertSame('https://123.eu.ngrok.io/mollie/webhook/subscription/sub-1', $routeBuilder->getSubscriptionWebhookUrl('sub-1'));
    }

    public function testSubscriptionPaymentUpdateWebhookUrlUsesTheShopDomain(): void
    {
        $routeBuilder = $this->createRouteBuilder(
            'https://storefront.example/api/mollie/webhook/subscription/sub-1/mandate/update',
            $this->createStorefrontRequestStack(),
            'https://shop.example',
            'https://123.eu.ngrok.io'
        );

        $this->assertSame('https://123.eu.ngrok.io/api/mollie/webhook/subscription/sub-1/mandate/update', $routeBuilder->getSubscriptionPaymentUpdateWebhookUrl('sub-1'));
    }

    public function testShopDomainOverridesTheAppUrlOnStoreApiRequest(): void
    {
        $routeBuilder = $this->createRouteBuilder(
            'https://storefront.example:3000/store-api/mollie/webhook/txn-1',
            $this->createStoreApiRequestStack(),
            'https://shop.example',
            'https://123.eu.ngrok.io'
        );

        $this->assertSame('https://123.eu.ngrok.io/store-api/mollie/webhook/txn-1', $routeBuilder->getWebhookUrl('txn-1'));
    }

    public function testReturnUrlIgnoresTheShopDomain(): void
    {
        $generated = 'https://storefront.example/mollie/payment/txn-1';
        $routeBuilder = $this->createRouteBuilder(
            $generated,
            $this->createStorefrontRequestStack(),
            'https://shop.example',
            'https://123.eu.ngrok.io'
        );

        // The customer is redirected here in their browser, so it has to stay on the shop domain.
        $this->assertSame($generated, $routeBuilder->getReturnUrl('txn-1'));
    }

    public function testSubscriptionPaymentUpdateReturnUrlIgnoresTheShopDomain(): void
    {
        $generated = 'https://storefront.example/account/mollie/subscriptions/sub-1/payment/update-success';
        $routeBuilder = $this->createRouteBuilder(
            $generated,
            $this->createStorefrontRequestStack(),
            'https://shop.example',
            'https://123.eu.ngrok.io'
        );

        // 4.x did rewrite this url as well. It is a browser redirect, so it must stay on the shop domain.
        $this->assertSame($generated, $routeBuilder->getSubscriptionPaymentUpdateReturnUrl('sub-1'));
    }

    #[DataProvider('sloppyShopDomainProvider')]
    public function testShopDomainIsCleanedUpBeforeItIsUsed(string $shopDomain): void
    {
        $routeBuilder = $this->createRouteBuilder(
            'https://storefront.example/mollie/webhook/txn-1',
            $this->createStorefrontRequestStack(),
            'https://shop.example',
            $shopDomain
        );

        $this->assertSame('https://123.eu.ngrok.io/mollie/webhook/txn-1', $routeBuilder->getWebhookUrl('txn-1'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function sloppyShopDomainProvider(): array
    {
        return [
            'trailing slash' => ['https://123.eu.ngrok.io/'],
            'surrounding whitespace' => ['  https://123.eu.ngrok.io  '],
            'whitespace and trailing slash' => [' https://123.eu.ngrok.io/ '],
        ];
    }

    public function testShopDomainWithoutASchemeIsUsedAsGiven(): void
    {
        $routeBuilder = $this->createRouteBuilder(
            'https://storefront.example/mollie/webhook/txn-1',
            $this->createStorefrontRequestStack(),
            'https://shop.example',
            '123.eu.ngrok.io'
        );

        // The value is never repaired, so a missing scheme surfaces as a url Mollie rejects.
        $this->assertSame('123.eu.ngrok.io/mollie/webhook/txn-1', $routeBuilder->getWebhookUrl('txn-1'));
    }

    public function testPaypalExpressCancelUrlIgnoresTheShopDomain(): void
    {
        $generated = 'https://storefront.example/mollie/paypal-express/cancel';
        $routeBuilder = $this->createRouteBuilder(
            $generated,
            $this->createStorefrontRequestStack(),
            'https://shop.example',
            'https://123.eu.ngrok.io'
        );

        $this->assertSame($generated, $routeBuilder->getPaypalExpressCancelUrl());
    }

    #[DataProvider('missingShopDomainProvider')]
    public function testWebhookUrlStaysOnTheShopDomainWithoutAShopDomain(?string $shopDomain): void
    {
        $generated = 'https://storefront.example/mollie/webhook/txn-1';
        $routeBuilder = $this->createRouteBuilder(
            $generated,
            $this->createStorefrontRequestStack(),
            'https://shop.example',
            $shopDomain
        );

        $this->assertSame($generated, $routeBuilder->getWebhookUrl('txn-1'));
    }

    /**
     * @return array<string, array{?string}>
     */
    public static function missingShopDomainProvider(): array
    {
        return [
            'variable not set at all' => [null],
            'variable set to an empty value' => [''],
            'variable set to whitespace' => ['   '],
        ];
    }

    public function testWebhookUrlUsesTheStorefrontRouteWithoutARequest(): void
    {
        $router = new FakeRouter('https://shop.example/mollie/webhook/txn-1');
        $routeBuilder = new RouteBuilder($router, new RequestStack(), 'https://shop.example');

        $routeBuilder->getWebhookUrl('txn-1');

        $this->assertSame('frontend.mollie.webhook', $router->getLastRouteName());
    }

    public function testReturnUrlUsesTheStoreApiRouteOnAStoreApiRequest(): void
    {
        $router = new FakeRouter('https://shop.example/store-api/mollie/payment/txn-1');
        $routeBuilder = new RouteBuilder($router, $this->createStoreApiRequestStack(), 'https://shop.example');

        $routeBuilder->getReturnUrl('txn-1');

        $this->assertSame('api.mollie.payment-return', $router->getLastRouteName());
        $this->assertSame(['transactionId' => 'txn-1'], $router->getLastParameters());
    }

    public function testSubscriptionWebhookUrlUsesTheStoreApiRouteOnAStoreApiRequest(): void
    {
        $router = new FakeRouter('https://shop.example/store-api/mollie/webhook/subscription/sub-1');
        $routeBuilder = new RouteBuilder($router, $this->createStoreApiRequestStack(), 'https://shop.example');

        $routeBuilder->getSubscriptionWebhookUrl('sub-1');

        $this->assertSame('api.mollie.webhook.subscription', $router->getLastRouteName());
    }

    public function testUrlWithoutPathIsNotNormalized(): void
    {
        $generated = 'https://storefront.example:3000';
        $routeBuilder = $this->createRouteBuilder($generated, $this->createStoreApiRequestStack(), 'https://shop.example');

        $this->assertSame($generated, $routeBuilder->getWebhookUrl('txn-1'));
    }

    public function testSubscriptionPaymentUpdateReturnUrlPointsAtTheAccountPage(): void
    {
        $router = new FakeRouter('https://storefront.example/account/mollie/subscriptions/sub-1/payment/update-success');
        $routeBuilder = new RouteBuilder($router, $this->createStoreApiRequestStack(), 'https://shop.example');

        // The customer has to land in the storefront, so this url is never rewritten to APP_URL.
        $url = $routeBuilder->getSubscriptionPaymentUpdateReturnUrl('sub-1');

        $this->assertSame('https://storefront.example/account/mollie/subscriptions/sub-1/payment/update-success', $url);
        $this->assertSame('frontend.account.mollie.subscriptions.payment.update-success', $router->getLastRouteName());
        $this->assertSame(['subscriptionId' => 'sub-1'], $router->getLastParameters());
    }

    public function testPaypalExpressRedirectUrlUsesTheStorefrontRoute(): void
    {
        $router = new FakeRouter('https://storefront.example/mollie/paypal-express/finish');
        $routeBuilder = new RouteBuilder($router, $this->createStorefrontRequestStack(), 'https://shop.example');

        $routeBuilder->getPaypalExpressRedirectUrl();

        $this->assertSame('frontend.mollie.paypal-express.finish', $router->getLastRouteName());
    }

    public function testPaypalExpressRedirectUrlUsesTheStoreApiRouteOnAStoreApiRequest(): void
    {
        $router = new FakeRouter('https://shop.example/store-api/mollie/paypal-express/finish');
        $routeBuilder = new RouteBuilder($router, $this->createStoreApiRequestStack(), 'https://shop.example');

        $routeBuilder->getPaypalExpressRedirectUrl();

        $this->assertSame('store-api.mollie.paypal-express.checkout.finish', $router->getLastRouteName());
    }

    public function testPaypalExpressCancelUrlUsesTheStorefrontRoute(): void
    {
        $router = new FakeRouter('https://storefront.example/mollie/paypal-express/cancel');
        $routeBuilder = new RouteBuilder($router, $this->createStorefrontRequestStack(), 'https://shop.example');

        $routeBuilder->getPaypalExpressCancelUrl();

        $this->assertSame('frontend.mollie.paypal-express.cancel', $router->getLastRouteName());
    }

    public function testPaypalExpressCancelUrlUsesTheStoreApiRouteOnAStoreApiRequest(): void
    {
        $router = new FakeRouter('https://shop.example/store-api/mollie/paypal-express/cancel');
        $routeBuilder = new RouteBuilder($router, $this->createStoreApiRequestStack(), 'https://shop.example');

        $routeBuilder->getPaypalExpressCancelUrl();

        $this->assertSame('store-api.mollie.paypal-express.checkout.cancel', $router->getLastRouteName());
    }

    public function testExpressComponentsRedirectUrlCarriesTheCartToken(): void
    {
        $router = new FakeRouter('https://storefront.example/mollie/express-components/finish');
        $routeBuilder = new RouteBuilder($router, $this->createStorefrontRequestStack(), 'https://shop.example');

        $routeBuilder->getExpressComponentsRedirectUrl('sales-channel-id', 'cart-token', false);

        $this->assertSame('frontend.mollie.express-components.finish', $router->getLastRouteName());
        $this->assertSame(['cartToken' => 'cart-token'], $router->getLastParameters());
    }

    public function testExpressComponentsOrderRedirectUrlCarriesTheOrderId(): void
    {
        $router = new FakeRouter('https://storefront.example/mollie/express-components/finish');
        $routeBuilder = new RouteBuilder($router, $this->createStorefrontRequestStack(), 'https://shop.example');

        $routeBuilder->getExpressComponentsOrderRedirectUrl('sales-channel-id', 'order-id');

        $this->assertSame('frontend.mollie.express-components.finish', $router->getLastRouteName());
        $this->assertSame(['orderId' => 'order-id'], $router->getLastParameters());
    }

    /**
     * Mollie redirects a browser back, which cannot send the sw-access-key header, so a headless
     * shop is returned to the api route instead of the store-api one.
     */
    public function testExpressComponentsRedirectUrlAvoidsTheStoreApiOnAStoreApiRequest(): void
    {
        $router = new FakeRouter('https://storefront.example:3000/api/mollie/express-components/finish/sales-channel-id');
        $routeBuilder = new RouteBuilder($router, $this->createStoreApiRequestStack(), 'https://shop.example');

        $routeBuilder->getExpressComponentsRedirectUrl('sales-channel-id', 'cart-token', false);

        $this->assertSame('api.mollie.express-components.finish', $router->getLastRouteName());
        $this->assertSame('sales-channel-id', $router->getLastParameters()['salesChannelId']);
        $this->assertSame('cart-token', $router->getLastParameters()['cartToken']);
    }

    public function testExpressComponentsOrderRedirectUrlAvoidsTheStoreApiOnAStoreApiRequest(): void
    {
        $router = new FakeRouter('https://storefront.example:3000/api/mollie/express-components/finish/sales-channel-id');
        $routeBuilder = new RouteBuilder($router, $this->createStoreApiRequestStack(), 'https://shop.example');

        $routeBuilder->getExpressComponentsOrderRedirectUrl('sales-channel-id', 'order-id');

        $this->assertSame('api.mollie.express-components.finish', $router->getLastRouteName());
        $this->assertSame('sales-channel-id', $router->getLastParameters()['salesChannelId']);
        $this->assertSame('order-id', $router->getLastParameters()['orderId']);
    }

    /**
     * The return request is Mollie's and carries nothing the client put into the create-session
     * call, so its pages have to travel inside the url.
     */
    public function testExpressComponentsRedirectUrlCarriesTheFinishUrlsOfTheClient(): void
    {
        $router = new FakeRouter('https://storefront.example:3000/api/mollie/express-components/finish/sales-channel-id');
        $requestStack = $this->createStoreApiRequestStack([
            'finishUrl' => 'https://frontend.example/checkout/finish/{orderId}',
            'errorUrl' => 'https://frontend.example/checkout/failed',
        ]);
        $routeBuilder = new RouteBuilder($router, $requestStack, 'https://shop.example');

        $routeBuilder->getExpressComponentsRedirectUrl('sales-channel-id', 'cart-token', false);

        $parameters = $router->getLastParameters();

        $this->assertSame('https://frontend.example/checkout/finish/{orderId}', $parameters['finishUrl']);
        $this->assertSame('https://frontend.example/checkout/failed', $parameters['errorUrl']);
    }

    public function testExpressComponentsRedirectUrlCarriesEmptyFinishUrlsWhenTheClientNamedNone(): void
    {
        $router = new FakeRouter('https://storefront.example:3000/api/mollie/express-components/finish/sales-channel-id');
        $routeBuilder = new RouteBuilder($router, $this->createStoreApiRequestStack(), 'https://shop.example');

        $routeBuilder->getExpressComponentsRedirectUrl('sales-channel-id', 'cart-token', false);

        $parameters = $router->getLastParameters();

        $this->assertSame('', $parameters['finishUrl']);
        $this->assertSame('', $parameters['errorUrl']);
    }

    public function testExpressComponentsRedirectUrlIsNormalizedToAppUrlOnStoreApiRequest(): void
    {
        $router = new FakeRouter('https://storefront.example:3000/api/mollie/express-components/finish/sales-channel-id?cartToken=cart-token');
        $routeBuilder = new RouteBuilder($router, $this->createStoreApiRequestStack(), 'https://shop.example');

        $url = $routeBuilder->getExpressComponentsRedirectUrl('sales-channel-id', 'cart-token', false);

        $this->assertSame('https://shop.example/api/mollie/express-components/finish/sales-channel-id?cartToken=cart-token', $url);
    }

    public function testPaypalExpressRedirectUrlIsNormalizedToAppUrlOnStoreApiRequest(): void
    {
        $router = new FakeRouter('https://storefront.example:3000/store-api/mollie/paypal-express/finish');
        $routeBuilder = new RouteBuilder($router, $this->createStoreApiRequestStack(), 'https://shop.example');

        $url = $routeBuilder->getPaypalExpressRedirectUrl();

        $this->assertSame('https://shop.example/store-api/mollie/paypal-express/finish', $url);
    }

    public function testPaypalExpressCancelUrlIsNormalizedToAppUrlOnStoreApiRequest(): void
    {
        $router = new FakeRouter('https://storefront.example:3000/store-api/mollie/paypal-express/cancel');
        $routeBuilder = new RouteBuilder($router, $this->createStoreApiRequestStack(), 'https://shop.example');

        $url = $routeBuilder->getPaypalExpressCancelUrl();

        $this->assertSame('https://shop.example/store-api/mollie/paypal-express/cancel', $url);
    }

    public function testExpressComponentsShippingCallbackUrlCarriesSalesChannelAndCartToken(): void
    {
        $router = new FakeRouter('https://shop.example/api/mollie/express-components/shipping-options');
        $routeBuilder = new RouteBuilder($router, $this->createStorefrontRequestStack(), 'https://shop.example');

        $routeBuilder->getExpressComponentsShippingCallbackUrl('sales-channel-id', 'cart-token');

        $this->assertSame('api.mollie.express-components.shipping-options', $router->getLastRouteName());
        $this->assertSame(['salesChannelId' => 'sales-channel-id', 'cartToken' => 'cart-token'], $router->getLastParameters());
    }

    public function testExpressComponentsShippingCallbackUrlUsesTheShopDomain(): void
    {
        $routeBuilder = $this->createRouteBuilder(
            'https://storefront.example/api/mollie/express-components/shipping-options/sales-channel-id/cart-token',
            $this->createStorefrontRequestStack(),
            'https://shop.example',
            'https://123.eu.ngrok.io'
        );

        $url = $routeBuilder->getExpressComponentsShippingCallbackUrl('sales-channel-id', 'cart-token');

        $this->assertSame('https://123.eu.ngrok.io/api/mollie/express-components/shipping-options/sales-channel-id/cart-token', $url);
    }

    public function testCheckoutFinishUrlPointsAtTheOrder(): void
    {
        $router = new FakeRouter('https://storefront.example/checkout/finish?orderId=order-id');
        $routeBuilder = new RouteBuilder($router, $this->createStorefrontRequestStack(), 'https://shop.example');

        $url = $routeBuilder->getCheckoutFinishUrl('order-id');

        $this->assertSame('https://storefront.example/checkout/finish?orderId=order-id', $url);
        $this->assertSame('frontend.checkout.finish.page', $router->getLastRouteName());
        $this->assertSame(['orderId' => 'order-id'], $router->getLastParameters());
    }

    public function testEditOrderUrlPointsAtTheOrder(): void
    {
        $router = new FakeRouter('https://storefront.example/account/order/edit/order-id');
        $routeBuilder = new RouteBuilder($router, $this->createStorefrontRequestStack(), 'https://shop.example');

        $routeBuilder->getEditOrderUrl('order-id');

        $this->assertSame('frontend.account.edit-order.page', $router->getLastRouteName());
        $this->assertSame(['orderId' => 'order-id'], $router->getLastParameters());
    }

    public function testFinalizeUrlCarriesThePaymentToken(): void
    {
        $router = new FakeRouter('https://storefront.example/payment/finalize-transaction?_sw_payment_token=token');
        $routeBuilder = new RouteBuilder($router, $this->createStorefrontRequestStack(), 'https://shop.example');

        $url = $routeBuilder->getFinalizeUrl('token');

        $this->assertSame('https://storefront.example/payment/finalize-transaction?_sw_payment_token=token', $url);
        $this->assertSame('payment.finalize.transaction', $router->getLastRouteName());
        $this->assertSame(['_sw_payment_token' => 'token'], $router->getLastParameters());
    }

    public function testPosCheckoutUrlCarriesTheChangePaymentStateUrl(): void
    {
        $payment = new Payment('tr_123');
        $payment->setChangePaymentStateUrl('https://api.mollie.com/v2/payments/tr_123');

        $router = new FakeRouter('https://storefront.example/mollie/pos/checkout');
        $routeBuilder = new RouteBuilder($router, $this->createStorefrontRequestStack(), 'https://shop.example');

        $routeBuilder->getPosCheckoutUrl($payment, 'txn-1', '10000');

        $this->assertSame('frontend.mollie.pos.checkout', $router->getLastRouteName());
        $this->assertSame([
            'transactionId' => 'txn-1',
            'orderNumber' => '10000',
            'paymentId' => 'tr_123',
            'changePaymentStateUrl' => 'https://api.mollie.com/v2/payments/tr_123',
        ], $router->getLastParameters());
    }

    public function testPosCheckoutUrlOmitsAnEmptyChangePaymentStateUrl(): void
    {
        $payment = new Payment('tr_123');
        $payment->setChangePaymentStateUrl('');

        $router = new FakeRouter('https://storefront.example/mollie/pos/checkout');
        $routeBuilder = new RouteBuilder($router, $this->createStorefrontRequestStack(), 'https://shop.example');

        $routeBuilder->getPosCheckoutUrl($payment, 'txn-1', '10000');

        $this->assertArrayNotHasKey('changePaymentStateUrl', $router->getLastParameters());
    }

    /**
     * Shopware's login page forwards a logged-in customer to the finish page right away and shows
     * everyone else the login first.
     */
    public function testLoginFinishUrlLetsTheLoginPageForwardToTheFinishPage(): void
    {
        $router = new FakeRouter('https://storefront.example/account/login');
        $routeBuilder = new RouteBuilder($router, $this->createStorefrontRequestStack(), 'https://shop.example');

        $routeBuilder->getLoginFinishUrl('order-1');

        $this->assertSame('frontend.account.login.page', $router->getLastRouteName());
        $this->assertSame([
            'redirectTo' => 'frontend.checkout.finish.page',
            'redirectParameters' => '{"orderId":"order-1"}',
        ], $router->getLastParameters());
    }

    private function createRouteBuilder(string $generatedUrl, RequestStack $requestStack, string $appUrl, ?string $shopDomain = ''): RouteBuilder
    {
        $router = new FakeRouter($generatedUrl);

        return new RouteBuilder($router, $requestStack, $appUrl, $shopDomain);
    }

    /**
     * @param array<string, string> $parameters
     */
    private function createStoreApiRequestStack(array $parameters = []): RequestStack
    {
        $requestStack = new RequestStack();
        $requestStack->push(Request::create('https://storefront.example:3000/store-api/mollie/webhook/txn-1', 'GET', $parameters));

        return $requestStack;
    }

    private function createStorefrontRequestStack(): RequestStack
    {
        $requestStack = new RequestStack();
        $requestStack->push(Request::create('https://storefront.example/mollie/webhook/txn-1'));

        return $requestStack;
    }
}
