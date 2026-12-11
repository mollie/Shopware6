<?php
declare(strict_types=1);

namespace Mollie\Shopware\Component\Mollie;

use Mollie\Shopware\Mollie;
use Shopware\Core\Checkout\Payment\PaymentMethodCollection as PaymentMethodEntityCollection;
use Shopware\Core\Checkout\Payment\PaymentMethodEntity;
use Shopware\Core\Framework\Struct\Collection;

/**
 * @extends Collection<PaymentMethod>
 */
final class PaymentMethodCollection extends Collection
{
    /**
     * @return string[]
     */
    public function getTechnicalNames(): array
    {
        $technicalNames = [];
        foreach ($this->elements as $paymentMethod) {
            $technicalNames[] = Mollie::PAYMENT_METHOD_TECHNICAL_NAME_PREFIX . $paymentMethod->value;
        }

        return $technicalNames;
    }

    /**
     * @param PaymentMethodEntityCollection<PaymentMethodEntity> $entities
     */
    public function filterByEntities(PaymentMethodEntityCollection $entities): self
    {
        $technicalNames = [];
        foreach ($entities as $entity) {
            $technicalNames[] = $entity->getTechnicalName();
        }

        $collection = new self();
        foreach ($this->elements as $paymentMethod) {
            if (\in_array(Mollie::PAYMENT_METHOD_TECHNICAL_NAME_PREFIX . $paymentMethod->value, $technicalNames, true)) {
                $collection->add($paymentMethod);
            }
        }

        return $collection;
    }

    /**
     * @return string[]
     */
    public function toArray(): array
    {
        $values = [];
        foreach ($this->elements as $paymentMethod) {
            $values[] = $paymentMethod->value;
        }

        return $values;
    }
}
