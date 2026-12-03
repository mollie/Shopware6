<?php
declare(strict_types=1);

namespace Mollie\Shopware\Unit\PaymentLink\Controller;

use Mollie\Shopware\Component\PaymentLink\Controller\PaymentLinkController;
use Mollie\Shopware\Component\PaymentLink\PaymentLinkException;
use Mollie\Shopware\Component\Transaction\TransactionDataException;
use Mollie\Shopware\Unit\Fake\FakeRouter;
use Mollie\Shopware\Unit\Fake\FakeSalesChannelContext;
use Mollie\Shopware\Unit\PaymentLink\Fake\FakePaymentLinkRoute;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Translation\IdentityTranslator;

/**
 * The storefront link a mail points to. The route does the work; the controller only redirects
 * and turns a failure into a flash message.
 */
#[CoversClass(PaymentLinkController::class)]
final class PaymentLinkControllerTest extends TestCase
{
    private FakeRouter $router;

    private Session $session;

    protected function setUp(): void
    {
        $this->router = new FakeRouter('https://shop.test/account/order');
        $this->session = new Session(new MockArraySessionStorage());
    }

    public function testTheCustomerIsRedirectedToTheUrlOfTheRoute(): void
    {
        $response = $this->controller(new FakePaymentLinkRoute('https://mollie.test/pl_created'))->pay('order-1', new FakeSalesChannelContext());

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame('https://mollie.test/pl_created', $response->getTargetUrl());
    }

    /**
     * Without finish and error url in the request the route falls back to the storefront pages.
     */
    public function testTheRouteGetsNoFinishOrErrorUrl(): void
    {
        $paymentLinkRoute = new FakePaymentLinkRoute();

        $this->controller($paymentLinkRoute)->pay('order-1', new FakeSalesChannelContext());

        $this->assertSame([], $paymentLinkRoute->getLastRequest()?->request->all());
        $this->assertSame([], $paymentLinkRoute->getLastRequest()?->query->all());
    }

    public function testAnAlreadyPaidOrderRedirectsToTheOrderOverview(): void
    {
        $paymentLinkRoute = new FakePaymentLinkRoute(failure: PaymentLinkException::alreadyPaid('10000'));

        $this->controller($paymentLinkRoute)->pay('order-1', new FakeSalesChannelContext());

        $this->assertSame('frontend.account.order.page', $this->router->getLastRouteName());
    }

    public function testAnAlreadyPaidOrderShowsAnInfo(): void
    {
        $paymentLinkRoute = new FakePaymentLinkRoute(failure: PaymentLinkException::alreadyPaid('10000'));

        $this->controller($paymentLinkRoute)->pay('order-1', new FakeSalesChannelContext());

        $this->assertSame(['molliePayments.messages.paymentLink.alreadyPaid'], $this->session->getFlashBag()->peek('info'));
    }

    public function testAnOrderThatCannotBePaidShowsAnError(): void
    {
        $paymentLinkRoute = new FakePaymentLinkRoute(failure: TransactionDataException::noPayableTransaction('order-1'));

        $this->controller($paymentLinkRoute)->pay('order-1', new FakeSalesChannelContext());

        $this->assertSame('frontend.account.order.page', $this->router->getLastRouteName());
        $this->assertSame(['molliePayments.messages.paymentLink.error'], $this->session->getFlashBag()->peek('danger'));
    }

    private function controller(FakePaymentLinkRoute $paymentLinkRoute): PaymentLinkController
    {
        $controller = new PaymentLinkController($paymentLinkRoute);
        $controller->setContainer($this->buildContainer());

        return $controller;
    }

    /**
     * StorefrontController reaches into the container for the router (redirects), the translator
     * (flash messages), the event dispatcher (StorefrontRedirectEvent) and the request stack (the
     * flash bag).
     */
    private function buildContainer(): Container
    {
        $request = Request::create('https://shop.test/mollie/pay/order-1');
        $request->setSession($this->session);
        $requestStack = new RequestStack();
        $requestStack->push($request);

        $container = new Container();
        $container->set('router', $this->router);
        $container->set('event_dispatcher', new EventDispatcher());
        $container->set('request_stack', $requestStack);
        // Answers every snippet with its own key, which is all the flash messages need here.
        $container->set('translator', new IdentityTranslator());

        return $container;
    }
}
