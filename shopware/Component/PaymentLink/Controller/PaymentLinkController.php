<?php
declare(strict_types=1);

namespace Mollie\Shopware\Component\PaymentLink\Controller;

use Mollie\Shopware\Component\PaymentLink\PaymentLinkException;
use Mollie\Shopware\Component\PaymentLink\Route\AbstractPaymentLinkRoute;
use Mollie\Shopware\Component\PaymentLink\Route\PaymentLinkRoute;
use Shopware\Core\Framework\HttpException;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Controller\StorefrontController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
#[Route(defaults: ['_routeScope' => ['storefront']])]
final class PaymentLinkController extends StorefrontController
{
    public function __construct(
        #[Autowire(service: PaymentLinkRoute::class)]
        private AbstractPaymentLinkRoute $paymentLinkRoute,
    ) {
    }

    #[Route(path: '/mollie/pay/{orderId}', name: 'mollie.pay', methods: ['GET'], options: ['seo' => false])]
    public function pay(string $orderId, SalesChannelContext $context): Response
    {
        try {
            $response = $this->paymentLinkRoute->create($orderId, new Request(), $context);
        } catch (HttpException $exception) {
            $this->addErrorFlash($exception);

            return $this->redirectToRoute('frontend.account.order.page');
        }

        return new RedirectResponse($response->getRedirectUrl());
    }

    private function addErrorFlash(HttpException $exception): void
    {
        if ($exception->getErrorCode() === PaymentLinkException::ALREADY_PAID) {
            $this->addFlash(self::INFO, $this->trans('molliePayments.messages.paymentLink.alreadyPaid'));

            return;
        }

        $this->addFlash(self::DANGER, $this->trans('molliePayments.messages.paymentLink.error'));
    }
}
