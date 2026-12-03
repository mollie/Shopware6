<?php
declare(strict_types=1);

namespace Mollie\Shopware\Unit\PaymentLink\Fake;

use Mollie\Shopware\Component\PaymentLink\Route\AbstractPaymentLinkRoute;
use Mollie\Shopware\Component\PaymentLink\Route\PaymentLinkResponse;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;

final class FakePaymentLinkRoute extends AbstractPaymentLinkRoute
{
    private ?Request $lastRequest = null;

    public function __construct(
        private string $redirectUrl = 'https://mollie.test/pl_created',
        private ?\Throwable $failure = null,
    ) {
    }

    public function getDecorated(): AbstractPaymentLinkRoute
    {
        throw new \RuntimeException('FakePaymentLinkRoute has no decorated route.');
    }

    public function create(string $orderId, Request $request, SalesChannelContext $salesChannelContext): PaymentLinkResponse
    {
        $this->lastRequest = $request;

        if ($this->failure !== null) {
            throw $this->failure;
        }

        return new PaymentLinkResponse($this->redirectUrl);
    }

    public function getLastRequest(): ?Request
    {
        return $this->lastRequest;
    }
}
