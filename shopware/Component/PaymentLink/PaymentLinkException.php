<?php
declare(strict_types=1);

namespace Mollie\Shopware\Component\PaymentLink;

use Shopware\Core\Framework\HttpException;
use Symfony\Component\HttpFoundation\Response;

final class PaymentLinkException extends HttpException
{
    public const NO_MOLLIE_PAYMENT_METHOD = 'PAYMENT_LINK_NO_MOLLIE_PAYMENT_METHOD';
    public const ALREADY_PAID = 'PAYMENT_LINK_ALREADY_PAID';

    public static function noMolliePaymentMethod(string $orderNumber): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::NO_MOLLIE_PAYMENT_METHOD,
            'Order {{orderNumber}} was not placed with a Mollie payment method',
            ['orderNumber' => $orderNumber]
        );
    }

    public static function alreadyPaid(string $orderNumber): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::ALREADY_PAID,
            'Order {{orderNumber}} was already paid',
            ['orderNumber' => $orderNumber]
        );
    }
}
