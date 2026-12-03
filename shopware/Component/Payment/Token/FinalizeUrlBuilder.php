<?php
declare(strict_types=1);

namespace Mollie\Shopware\Component\Payment\Token;

use Mollie\Shopware\Component\Compatibility\FeatureFlag;
use Mollie\Shopware\Component\Router\RouteBuilder;
use Mollie\Shopware\Component\Router\RouteBuilderInterface;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Payment\Cart\Token\JWTFactoryV2;
use Shopware\Core\Checkout\Payment\Cart\Token\PaymentToken;
use Shopware\Core\Checkout\Payment\Cart\Token\PaymentTokenGenerator;
use Shopware\Core\Checkout\Payment\Cart\Token\PaymentTokenLifecycle;
use Shopware\Core\Checkout\Payment\Cart\Token\TokenFactoryInterfaceV2;
use Shopware\Core\Checkout\Payment\Cart\Token\TokenStruct;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Builds the Shopware finalize URL for flows that do not run through Shopware's own payment
 * handling. The token carries the finish/error redirect targets and has to be one the core
 * finalize controller accepts.
 *
 * The token services are optional: JWTFactoryV2 is removed with Shopware 6.8, PaymentTokenGenerator
 * and PaymentTokenLifecycle only exist since 6.7.5.
 */
final class FinalizeUrlBuilder implements FinalizeUrlBuilderInterface
{
    private const FINALIZE_TRANSACTION_TIME_KEY = 'core.cart.paymentFinalizeTransactionTime';
    private const NEXT_MAJOR_FLAG = 'v6.8.0.0';

    public function __construct(
        #[Autowire(service: SystemConfigService::class)]
        private SystemConfigService $systemConfigService,
        #[Autowire(service: RouteBuilder::class)]
        private RouteBuilderInterface $routeBuilder,
        /** @phpstan-ignore classConstant.deprecatedClass, parameter.deprecatedInterface */
        #[Autowire(service: JWTFactoryV2::class)]
        private ?TokenFactoryInterfaceV2 $tokenFactory = null,
        #[Autowire(service: PaymentTokenGenerator::class)]
        private ?PaymentTokenGenerator $paymentTokenGenerator = null,
        #[Autowire(service: PaymentTokenLifecycle::class)]
        private ?PaymentTokenLifecycle $paymentTokenLifecycle = null,
    ) {
    }

    public function build(OrderTransactionEntity $transaction, string $salesChannelId, string $finishUrl, string $errorUrl): string
    {
        $token = $this->generateToken($transaction, $salesChannelId, $finishUrl, $errorUrl);

        return $this->routeBuilder->getFinalizeUrl($token);
    }

    /**
     * Same switch as Shopware's PaymentProcessor: until 6.8 its finalize controller only reads tokens
     * of JWTFactoryV2, even where PaymentTokenGenerator already exists.
     */
    private function generateToken(OrderTransactionEntity $transaction, string $salesChannelId, string $finishUrl, string $errorUrl): string
    {
        $paymentTokenGenerator = $this->paymentTokenGenerator;
        $paymentTokenLifecycle = $this->paymentTokenLifecycle;
        if ($paymentTokenGenerator instanceof PaymentTokenGenerator && $paymentTokenLifecycle instanceof PaymentTokenLifecycle && $this->isPaymentTokenGeneratorActive()) {
            return $this->generatePaymentToken($paymentTokenGenerator, $paymentTokenLifecycle, $transaction, $salesChannelId, $finishUrl, $errorUrl);
        }

        $tokenFactory = $this->tokenFactory;
        if (! $tokenFactory instanceof TokenFactoryInterfaceV2) {
            throw PaymentTokenException::noTokenGenerator();
        }

        return $this->generateLegacyToken($tokenFactory, $transaction, $salesChannelId, $finishUrl, $errorUrl);
    }

    private function isPaymentTokenGeneratorActive(): bool
    {
        return $this->tokenFactory === null || FeatureFlag::isActive(self::NEXT_MAJOR_FLAG);
    }

    private function generatePaymentToken(PaymentTokenGenerator $paymentTokenGenerator, PaymentTokenLifecycle $paymentTokenLifecycle, OrderTransactionEntity $transaction, string $salesChannelId, string $finishUrl, string $errorUrl): string
    {
        $paymentToken = new PaymentToken();
        $paymentToken->paymentMethodId = $transaction->getPaymentMethodId();
        $paymentToken->transactionId = $transaction->getId();
        $paymentToken->salesChannelId = $salesChannelId;
        $paymentToken->finishUrl = $finishUrl;
        $paymentToken->errorUrl = $errorUrl;

        $encodedToken = $paymentTokenGenerator->encode($paymentToken);

        $tokenId = $paymentToken->jti;
        $expiresAt = $paymentToken->exp;
        if ($tokenId === null || $expiresAt === null) {
            throw PaymentTokenException::tokenNotRegistered($transaction->getId());
        }

        $paymentTokenLifecycle->addToken($tokenId, $expiresAt);

        return $encodedToken;
    }

    /**
     * @phpstan-ignore parameter.deprecatedInterface
     */
    private function generateLegacyToken(TokenFactoryInterfaceV2 $tokenFactory, OrderTransactionEntity $transaction, string $salesChannelId, string $finishUrl, string $errorUrl): string
    {
        $tokenLifetime = $this->resolveTokenLifetime($salesChannelId);

        /** @phpstan-ignore method.deprecatedClass, new.deprecatedClass */
        $tokenStruct = new TokenStruct(
            null,
            null,
            $transaction->getPaymentMethodId(),
            $transaction->getId(),
            $finishUrl,
            $tokenLifetime,
            $errorUrl,
        );

        /** @phpstan-ignore method.deprecatedInterface */
        return $tokenFactory->generateToken($tokenStruct);
    }

    /**
     * Mirrors Shopware core: the configured finalize transaction time (in minutes) is converted to
     * seconds. Null when unconfigured, so TokenStruct applies its own default.
     */
    private function resolveTokenLifetime(string $salesChannelId): ?int
    {
        $finalizeTransactionTime = $this->systemConfigService->get(self::FINALIZE_TRANSACTION_TIME_KEY, $salesChannelId);
        if (! is_numeric($finalizeTransactionTime)) {
            return null;
        }

        return (int) $finalizeTransactionTime * 60;
    }
}
