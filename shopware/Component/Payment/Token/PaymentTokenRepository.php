<?php
declare(strict_types=1);

namespace Mollie\Shopware\Component\Payment\Token;

use Doctrine\DBAL\Connection;
use Mollie\Shopware\Component\Compatibility\FeatureFlag;
use Shopware\Core\Checkout\Payment\Cart\Token\JWTFactoryV2;
use Shopware\Core\Checkout\Payment\Cart\Token\PaymentTokenGenerator;
use Shopware\Core\Checkout\Payment\Cart\Token\PaymentTokenLifecycle;
use Shopware\Core\Checkout\Payment\Cart\Token\TokenFactoryInterfaceV2;
use Shopware\Core\Framework\JWT\JWTException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Checks whether a Shopware finalize token has already been consumed.
 *
 * Tokens of PaymentTokenGenerator (Shopware 6.8, or the v6.8.0.0 flag) are tracked by their JWT id
 * in PaymentTokenLifecycle. Tokens of JWTFactoryV2 are stored as a shortened sha256 hash; the row
 * is deleted on finalize, or only marked as consumed with REPEATED_PAYMENT_FINALIZE.
 * PaymentTokenLifecycle does not exist before 6.7.5, so that lookup is done here. The token services are optional for the same reason.
 */
final class PaymentTokenRepository implements PaymentTokenRepositoryInterface
{
    private const NEXT_MAJOR_FLAG = 'v6.8.0.0';
    private const REPEATED_FINALIZE_FLAG = 'REPEATED_PAYMENT_FINALIZE';

    public function __construct(
        private readonly Connection $connection,
        /** @phpstan-ignore classConstant.deprecatedClass, parameter.deprecatedInterface */
        #[Autowire(service: JWTFactoryV2::class)]
        private readonly ?TokenFactoryInterfaceV2 $tokenFactory = null,
        #[Autowire(service: PaymentTokenGenerator::class)]
        private readonly ?PaymentTokenGenerator $paymentTokenGenerator = null,
        #[Autowire(service: PaymentTokenLifecycle::class)]
        private readonly ?PaymentTokenLifecycle $paymentTokenLifecycle = null,
    ) {
    }

    public function isConsumed(string $paymentToken): bool
    {
        $paymentTokenGenerator = $this->paymentTokenGenerator;
        $paymentTokenLifecycle = $this->paymentTokenLifecycle;
        if ($paymentTokenGenerator instanceof PaymentTokenGenerator && $paymentTokenLifecycle instanceof PaymentTokenLifecycle && $this->isPaymentTokenGeneratorActive()) {
            return $this->isPaymentTokenConsumed($paymentTokenGenerator, $paymentTokenLifecycle, $paymentToken);
        }

        return $this->isLegacyTokenConsumed($paymentToken);
    }

    /**
     * Same switch as Shopware's PaymentProcessor, so the token is looked up where it was stored.
     */
    private function isPaymentTokenGeneratorActive(): bool
    {
        return $this->tokenFactory === null || FeatureFlag::isActive(self::NEXT_MAJOR_FLAG);
    }

    /**
     * A token that cannot be read is reported as valid; the finalize then rejects it and the caller
     * handles that.
     */
    private function isPaymentTokenConsumed(PaymentTokenGenerator $paymentTokenGenerator, PaymentTokenLifecycle $paymentTokenLifecycle, string $paymentToken): bool
    {
        try {
            $decodedToken = $paymentTokenGenerator->decode($paymentToken, true);
        } catch (JWTException) {
            return false;
        }

        $tokenId = $decodedToken->jti;
        if ($tokenId === null) {
            return false;
        }

        return ! $paymentTokenLifecycle->isConsumable($tokenId);
    }

    private function isLegacyTokenConsumed(string $paymentToken): bool
    {
        // Mirrors JWTFactoryV2::normalize(): the newer Hasher util does not exist on Shopware 6.5.
        $tokenKey = substr(hash('sha256', $paymentToken), 0, 32);

        if (FeatureFlag::isActive(self::REPEATED_FINALIZE_FLAG)) {
            return $this->isMarkedAsConsumed($tokenKey);
        }

        $result = $this->connection->fetchOne(
            'SELECT 1 FROM payment_token WHERE token = :token',
            ['token' => $tokenKey]
        );

        return $result === false;
    }

    /**
     * With repeated finalize (Shopware 6.7.5+) JWTFactoryV2 keeps the row and only marks it.
     */
    private function isMarkedAsConsumed(string $tokenKey): bool
    {
        $consumed = $this->connection->fetchOne(
            'SELECT consumed FROM payment_token WHERE token = :token',
            ['token' => $tokenKey]
        );

        return $consumed === false || (int) $consumed === 1;
    }
}
