<?php
declare(strict_types=1);

namespace Mollie\Shopware\Component\Router;

use Mollie\Shopware\Component\Mollie\Payment;

interface RouteBuilderInterface
{
    public function getReturnUrl(string $transactionId): string;

    public function getWebhookUrl(string $transactionId): string;

    public function getPosCheckoutUrl(Payment $payment,string $transactionId, string $orderNumber): string;

    public function getPaypalExpressRedirectUrl(): string;

    public function getPaypalExpressCancelUrl(): string;

    public function getExpressComponentsRedirectUrl(string $salesChannelId, string $cartToken, bool $acceptedDataProtection): string;

    public function getExpressComponentsOrderRedirectUrl(string $salesChannelId, string $orderId): string;

    public function getExpressComponentsShippingCallbackUrl(string $salesChannelId, string $cartToken): string;

    public function getCheckoutFinishUrl(string $orderId): string;

    public function getEditOrderUrl(string $orderId): string;

    public function getLoginFinishUrl(string $orderId): string;

    public function getFinalizeUrl(string $paymentToken): string;

    public function getSubscriptionWebhookUrl(string $subscriptionId): string;

    public function getSessionWebhookUrl(string $webhookId): string;

    public function getSubscriptionPaymentUpdateReturnUrl(string $subscriptionId): string;

    public function getSubscriptionPaymentUpdateWebhookUrl(string $subscriptionId): string;
}
