<?php
declare(strict_types=1);

namespace Mollie\Shopware\Unit\Payment\Token\Fake;

use Shopware\Core\Checkout\Payment\Cart\Token\PaymentToken;
use Shopware\Core\Checkout\Payment\Cart\Token\PaymentTokenGenerator;
use Shopware\Core\Framework\JWT\JWTException;
use Shopware\Core\Framework\JWT\Struct\JWTStruct;

final class FakePaymentTokenGenerator extends PaymentTokenGenerator
{
    private ?PaymentToken $lastPaymentToken = null;

    public function __construct(
        private string $encodedToken = 'generated-payment-token',
        private bool $assignTokenId = true,
        private ?string $decodedTokenId = 'token-id-1',
    ) {
    }

    /**
     * Like the real generator, the token id and expiry are written back onto the struct.
     */
    public function encode(JWTStruct $jwt): string
    {
        if ($jwt instanceof PaymentToken) {
            $this->lastPaymentToken = $jwt;
        }

        if ($this->assignTokenId) {
            $jwt->jti = 'token-id-1';
            $jwt->exp = new \DateTimeImmutable('2026-12-03 12:00:00');
        }

        return $this->encodedToken;
    }

    /**
     * A null token id stands for a token that cannot be read.
     */
    public function decode(string $token, bool $disableValidation = false): JWTStruct
    {
        if ($this->decodedTokenId === null) {
            throw JWTException::invalidJwt('Failed to parse JWT');
        }

        $paymentToken = new PaymentToken();
        $paymentToken->jti = $this->decodedTokenId;

        return $paymentToken;
    }

    public function getLastPaymentToken(): PaymentToken
    {
        if ($this->lastPaymentToken === null) {
            throw new \RuntimeException('No payment token was encoded.');
        }

        return $this->lastPaymentToken;
    }
}
