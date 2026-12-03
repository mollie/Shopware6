<?php
declare(strict_types=1);

namespace Mollie\Shopware\Unit\PaymentLink;

use Mollie\Shopware\Component\Mollie\PaymentMethod as MolliePaymentMethod;
use Mollie\Shopware\Component\Payment\Handler\AbstractMolliePaymentHandler;
use Mollie\Shopware\Component\Payment\PaymentHandlerLocator;
use Mollie\Shopware\Component\PaymentLink\PaymentLinkMethodResolver;
use Mollie\Shopware\Component\Settings\Struct\PaymentSettings;
use Mollie\Shopware\Unit\Builder\PaymentMethodBuilder;
use Mollie\Shopware\Unit\Fake\FakeSalesChannelContext;
use Mollie\Shopware\Unit\Fake\FakeSettingsService;
use Mollie\Shopware\Unit\Payment\Fake\FakePaymentLinkAwarePaymentHandler;
use Mollie\Shopware\Unit\Payment\Fake\FakePaymentMethodHandler;
use Mollie\Shopware\Unit\Payment\MethodRemover\Fake\FakePaymentMethodRoute;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Payment\PaymentMethodCollection;

#[CoversClass(PaymentLinkMethodResolver::class)]
final class PaymentLinkMethodResolverTest extends TestCase
{
    private PaymentSettings $paymentSettings;

    private FakePaymentMethodRoute $paymentMethodRoute;

    protected function setUp(): void
    {
        $this->paymentSettings = new PaymentSettings('', 0);
        $this->paymentMethodRoute = new FakePaymentMethodRoute(new PaymentMethodCollection());
    }

    public function testOnlyTheMethodTheOrderWasPlacedWithIsAllowed(): void
    {
        $methods = $this->resolver()->resolve(MolliePaymentMethod::PAYPAL, 'sales-channel-1', new FakeSalesChannelContext());

        $this->assertSame(['paypal'], $methods->getAllowedMethods());
    }

    /**
     * Sending an unsupported method makes Mollie reject the whole request, so no restriction is
     * sent instead - Mollie then offers every method of the profile.
     */
    public function testNoRestrictionIsSentWhenTheOrdersMethodHasNoPaymentLinkSupport(): void
    {
        $methods = $this->resolver()->resolve(MolliePaymentMethod::DIRECT_DEBIT, 'sales-channel-1', new FakeSalesChannelContext());

        $this->assertSame([], $methods->getAllowedMethods());
    }

    public function testEveryAvailableMollieMethodIsOfferedWhenTheSettingAllowsIt(): void
    {
        $this->allowMethodSelection();
        $this->givenAvailableMethods(MolliePaymentMethod::CREDIT_CARD, MolliePaymentMethod::BLIK);

        $methods = $this->resolver()->resolve(MolliePaymentMethod::PAYPAL, 'sales-channel-1', new FakeSalesChannelContext());

        $this->assertSame(['creditcard', 'blik'], $methods->getAllowedMethods());
    }

    public function testAnAvailableMethodThatPaymentLinksDoNotSupportIsDropped(): void
    {
        $this->allowMethodSelection();
        $this->givenAvailableMethods(MolliePaymentMethod::CREDIT_CARD, MolliePaymentMethod::DIRECT_DEBIT);

        $methods = $this->resolver()->resolve(MolliePaymentMethod::PAYPAL, 'sales-channel-1', new FakeSalesChannelContext());

        $this->assertSame(['creditcard'], $methods->getAllowedMethods());
    }

    /**
     * Several Shopware methods map to the same Mollie method - the Orders and Payments API variants
     * of PayPal, for instance. Mollie must not receive it twice.
     */
    public function testDuplicateMollieMethodsAreDropped(): void
    {
        $this->allowMethodSelection();
        $this->givenAvailableMethods(MolliePaymentMethod::PAYPAL, MolliePaymentMethod::PAYPAL);

        $methods = $this->resolver()->resolve(MolliePaymentMethod::PAYPAL, 'sales-channel-1', new FakeSalesChannelContext());

        $this->assertSame(['paypal'], $methods->getAllowedMethods());
    }

    public function testANonMollieMethodAmongTheAvailableOnesIsIgnored(): void
    {
        $this->allowMethodSelection();
        $this->paymentMethodRoute = new FakePaymentMethodRoute(new PaymentMethodCollection([
            PaymentMethodBuilder::create()->withId('method-1')->withMollieMethod(MolliePaymentMethod::BLIK)->build(),
            PaymentMethodBuilder::create()->withId('method-2')->withName('Invoice')->build(),
        ]));

        $methods = $this->resolver()->resolve(MolliePaymentMethod::PAYPAL, 'sales-channel-1', new FakeSalesChannelContext());

        $this->assertSame(['blik'], $methods->getAllowedMethods());
    }

    /**
     * The removers can strip every link-supported method. Falling back to the order's own method
     * keeps the link payable instead of offering nothing.
     */
    public function testTheOrdersMethodIsTheFallbackWhenNoAvailableMethodIsLinkSupported(): void
    {
        $this->allowMethodSelection();
        $this->givenAvailableMethods(MolliePaymentMethod::DIRECT_DEBIT);

        $methods = $this->resolver()->resolve(MolliePaymentMethod::PAYPAL, 'sales-channel-1', new FakeSalesChannelContext());

        $this->assertSame(['paypal'], $methods->getAllowedMethods());
    }

    /**
     * With a single allowed method the link targets that method, so its handler applies the
     * method's payment-specific parameters.
     */
    public function testTheHandlerOfASingleAllowedMethodIsResolved(): void
    {
        $methods = $this->resolver()->resolve(MolliePaymentMethod::PAYPAL, 'sales-channel-1', new FakeSalesChannelContext());

        $handler = $methods->getPaymentHandler();
        $this->assertInstanceOf(FakePaymentLinkAwarePaymentHandler::class, $handler);
        $this->assertSame(MolliePaymentMethod::PAYPAL, $handler->getPaymentMethod());
    }

    public function testNoHandlerIsResolvedForSeveralAllowedMethods(): void
    {
        $this->allowMethodSelection();
        $this->givenAvailableMethods(MolliePaymentMethod::CREDIT_CARD, MolliePaymentMethod::BLIK);

        $methods = $this->resolver()->resolve(MolliePaymentMethod::PAYPAL, 'sales-channel-1', new FakeSalesChannelContext());

        $this->assertNull($methods->getPaymentHandler());
    }

    public function testNoHandlerIsResolvedWhenNoMethodIsRestricted(): void
    {
        $methods = $this->resolver()->resolve(MolliePaymentMethod::DIRECT_DEBIT, 'sales-channel-1', new FakeSalesChannelContext());

        $this->assertNull($methods->getPaymentHandler());
    }

    private function allowMethodSelection(): void
    {
        $this->paymentSettings = new PaymentSettings('', 0, paymentLinkAllowMethodSelection: true);
    }

    private function givenAvailableMethods(MolliePaymentMethod ...$mollieMethods): void
    {
        $collection = new PaymentMethodCollection();
        foreach ($mollieMethods as $index => $mollieMethod) {
            $collection->add(
                PaymentMethodBuilder::create()
                    ->withId('available-method-' . $index)
                    ->withMollieMethod($mollieMethod)
                    ->build()
            );
        }

        $this->paymentMethodRoute = new FakePaymentMethodRoute($collection);
    }

    private function resolver(): PaymentLinkMethodResolver
    {
        /** @var list<AbstractMolliePaymentHandler> $paymentHandlers */
        $paymentHandlers = [
            new FakePaymentLinkAwarePaymentHandler(MolliePaymentMethod::PAYPAL),
            new FakePaymentLinkAwarePaymentHandler(MolliePaymentMethod::CREDIT_CARD),
            new FakePaymentLinkAwarePaymentHandler(MolliePaymentMethod::BLIK),
            new FakePaymentMethodHandler(MolliePaymentMethod::DIRECT_DEBIT),
        ];

        return new PaymentLinkMethodResolver(
            $this->paymentMethodRoute,
            new FakeSettingsService(paymentSettings: $this->paymentSettings),
            new PaymentHandlerLocator($paymentHandlers)
        );
    }
}
