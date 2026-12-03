<?php
declare(strict_types=1);

namespace Mollie\Shopware\Component\PaymentLink\Route;

use Shopware\Core\Framework\Struct\ArrayStruct;
use Shopware\Core\System\SalesChannel\StoreApiResponse;

/**
 * @extends StoreApiResponse<ArrayStruct>
 */
final class PaymentLinkResponse extends StoreApiResponse
{
    public function __construct(private string $redirectUrl)
    {
        $object = new ArrayStruct(
            ['redirectUrl' => $this->redirectUrl],
            'mollie_payments_payment_link'
        );

        parent::__construct($object);
    }

    public function getRedirectUrl(): string
    {
        return $this->redirectUrl;
    }
}
