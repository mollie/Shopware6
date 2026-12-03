<?php
declare(strict_types=1);

namespace Mollie\Shopware\Component\PaymentLink;

use Mollie\Shopware\Component\Mollie\PaymentMethod;
use Mollie\Shopware\Component\Payment\Handler\AbstractMolliePaymentHandler;
use Mollie\Shopware\Component\Payment\Handler\PaymentLinkAwareInterface;
use Mollie\Shopware\Component\Payment\PaymentHandlerLocator;
use Mollie\Shopware\Component\Settings\AbstractSettingsService;
use Mollie\Shopware\Component\Settings\SettingsService;
use Mollie\Shopware\Entity\PaymentMethod\PaymentMethod as MolliePaymentMethodExtension;
use Mollie\Shopware\Mollie;
use Shopware\Core\Checkout\Payment\SalesChannel\AbstractPaymentMethodRoute;
use Shopware\Core\Checkout\Payment\SalesChannel\PaymentMethodRoute;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;

final class PaymentLinkMethodResolver implements PaymentLinkMethodResolverInterface
{
    public function __construct(
        #[Autowire(service: PaymentMethodRoute::class)]
        private AbstractPaymentMethodRoute $paymentMethodRoute,
        #[Autowire(service: SettingsService::class)]
        private AbstractSettingsService $settingsService,
        #[Autowire(service: PaymentHandlerLocator::class)]
        private PaymentHandlerLocator $paymentHandlerLocator,
    ) {
    }

    public function resolve(PaymentMethod $orderPaymentMethod, string $salesChannelId, SalesChannelContext $salesChannelContext): PaymentLinkMethods
    {
        $paymentSettings = $this->settingsService->getPaymentSettings($salesChannelId);
        $methodSelectionAllowed = $paymentSettings->isPaymentLinkMethodSelectionAllowed();

        $allowedMethods = $this->orderMethodAsAllowedMethods($orderPaymentMethod);
        if ($methodSelectionAllowed) {
            $allowedMethods = $this->resolveAvailableMethods($orderPaymentMethod, $salesChannelContext);
        }

        $paymentHandler = $this->resolveSingleHandler($allowedMethods);

        return new PaymentLinkMethods($allowedMethods, $paymentHandler, $methodSelectionAllowed);
    }

    /**
     * When the plugin setting allows it, the customer may pick from all methods available for the
     * order - loaded via the regular payment method route so our removers apply, like the checkout.
     *
     * @return string[]
     */
    private function resolveAvailableMethods(PaymentMethod $orderPaymentMethod, SalesChannelContext $salesChannelContext): array
    {
        $paymentMethodRequest = new Request(['onlyAvailable' => true]);
        $response = $this->paymentMethodRoute->load($paymentMethodRequest, $salesChannelContext, new Criteria());

        $methods = [];
        foreach ($response->getPaymentMethods() as $availablePaymentMethod) {
            $extension = $availablePaymentMethod->getExtension(Mollie::EXTENSION);
            if (! $extension instanceof MolliePaymentMethodExtension) {
                continue;
            }

            // Payment links accept fewer methods than the Payments API in "allowedMethods"; sending
            // an unsupported one makes Mollie reject the whole request, so skip those here.
            $mollieMethod = $extension->getPaymentMethod();
            if ($this->isSupportedForPaymentLink($mollieMethod)) {
                $methods[] = $mollieMethod->value;
            }
        }

        // Several Shopware methods can map to the same Mollie method (e.g. the Orders and Payments
        // API variants of PayPal/Klarna), so drop the duplicates before sending them.
        $methods = array_values(array_unique($methods));

        // The removers/filter may strip every method (e.g. none available or link-supported); fall
        // back to the method the order was placed with so the link still offers a payable option.
        if (count($methods) === 0) {
            return $this->orderMethodAsAllowedMethods($orderPaymentMethod);
        }

        return $methods;
    }

    /**
     * The order's own method as the sole allowed method - but only when payment links support it.
     * Otherwise no restriction is sent (empty), so Mollie offers all methods of the profile instead
     * of rejecting the request over an unsupported method.
     *
     * @return string[]
     */
    private function orderMethodAsAllowedMethods(PaymentMethod $orderPaymentMethod): array
    {
        return $this->isSupportedForPaymentLink($orderPaymentMethod) ? [$orderPaymentMethod->value] : [];
    }

    private function isSupportedForPaymentLink(PaymentMethod $paymentMethod): bool
    {
        return $this->paymentHandlerLocator->findByPaymentMethod($paymentMethod->value) instanceof PaymentLinkAwareInterface;
    }

    /**
     * With exactly one allowed method the link targets a single payment method, so we resolve its
     * handler to let the payload builder apply the method's payment-specific parameters.
     *
     * @param string[] $allowedMethods
     */
    private function resolveSingleHandler(array $allowedMethods): ?AbstractMolliePaymentHandler
    {
        if (count($allowedMethods) !== 1) {
            return null;
        }

        return $this->paymentHandlerLocator->findByPaymentMethod($allowedMethods[0]);
    }
}
