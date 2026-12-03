<?php
declare(strict_types=1);

namespace Mollie\Shopware\Component\Payment\Token;

use Shopware\Core\Framework\HttpException;
use Symfony\Component\HttpFoundation\Response;

final class PaymentTokenException extends HttpException
{
    public const NO_TOKEN_GENERATOR = 'MOLLIE_PAYMENT_NO_TOKEN_GENERATOR';
    public const TOKEN_NOT_REGISTERED = 'MOLLIE_PAYMENT_TOKEN_NOT_REGISTERED';

    public static function noTokenGenerator(): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::NO_TOKEN_GENERATOR,
            'Neither the Shopware payment token generator nor the token factory is available'
        );
    }

    public static function tokenNotRegistered(string $transactionId): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::TOKEN_NOT_REGISTERED,
            'The payment token for transaction {{transactionId}} has no id or expiry and cannot be registered',
            ['transactionId' => $transactionId]
        );
    }
}
