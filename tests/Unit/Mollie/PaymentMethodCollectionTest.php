<?php
declare(strict_types=1);

namespace Mollie\Shopware\Unit\Mollie;

use Mollie\Shopware\Component\Mollie\PaymentMethod;
use Mollie\Shopware\Component\Mollie\PaymentMethodCollection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Payment\PaymentMethodCollection as PaymentMethodEntityCollection;
use Shopware\Core\Checkout\Payment\PaymentMethodEntity;

#[CoversClass(PaymentMethodCollection::class)]
final class PaymentMethodCollectionTest extends TestCase
{
    public function testOnlyMethodsFoundAsEntityAreKept(): void
    {
        $collection = new PaymentMethodCollection([PaymentMethod::APPLEPAY, PaymentMethod::PAYPAL]);

        $entity = new PaymentMethodEntity();
        $entity->setId('paypal-id');
        $entity->setTechnicalName('payment_mollie_paypal');

        $filtered = $collection->filterByEntities(new PaymentMethodEntityCollection([$entity]));

        $this->assertSame(['payment_mollie_applepay', 'payment_mollie_paypal'], $collection->getTechnicalNames());
        $this->assertSame(['paypal'], $filtered->toArray());
    }
}
