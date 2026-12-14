<?php
declare(strict_types=1);

namespace Mollie\Shopware\Component\Payment;

use Kiener\MolliePayments\MolliePayments;
use Mollie\Shopware\Component\Mollie\PaymentMethod;
use Mollie\Shopware\Component\Mollie\PaymentMethodCollection as MolliePaymentMethodCollection;
use Mollie\Shopware\Mollie;
use Shopware\Core\Checkout\Payment\PaymentMethodCollection;
use Shopware\Core\Checkout\Payment\PaymentMethodEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Plugin\Util\PluginIdProvider;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class PaymentMethodRepository implements PaymentMethodRepositoryInterface
{
    /**
     * @param EntityRepository<PaymentMethodCollection<PaymentMethodEntity>> $paymentMethodRepository
     */
    public function __construct(
        #[Autowire(service: 'payment_method.repository')]
        private EntityRepository $paymentMethodRepository,
        private PluginIdProvider $pluginIdProvider
    ) {
    }

    public function getIdByPaymentHandler(string $handlerIdentifier, string $salesChannelId, Context $context): ?string
    {
        $criteria = $this->getCriteria($salesChannelId);
        $criteria->addFilter(new EqualsFilter('handlerIdentifier', $handlerIdentifier));
        $searchResult = $this->paymentMethodRepository->searchIds($criteria, $context);

        return $searchResult->firstId();
    }

    public function getIdByPaymentMethod(PaymentMethod $paymentMethod, string $salesChannelId, Context $context): ?string
    {
        $criteria = $this->getCriteria($salesChannelId);
        $criteria->addFilter(new EqualsFilter('technicalName', Mollie::PAYMENT_METHOD_TECHNICAL_NAME_PREFIX . $paymentMethod->value));

        $searchResult = $this->paymentMethodRepository->searchIds($criteria, $context);

        return $searchResult->firstId();
    }

    public function filterActive(MolliePaymentMethodCollection $paymentMethods, SalesChannelContext $salesChannelContext): MolliePaymentMethodCollection
    {
        if ($paymentMethods->count() === 0) {
            return $paymentMethods;
        }

        $criteria = $this->getCriteria($salesChannelContext->getSalesChannelId());
        $criteria->setLimit(null);
        $criteria->addFilter(new EqualsAnyFilter('technicalName', $paymentMethods->getTechnicalNames()));

        return $paymentMethods->filterByEntities($this->paymentMethodRepository->search($criteria, $salesChannelContext->getContext())->getEntities());
    }

    public function findAllMollieMethods(Context $context): PaymentMethodCollection
    {
        $pluginId = $this->pluginIdProvider->getPluginIdByBaseClass(MolliePayments::class, $context);

        $criteria = new Criteria();
        $pluginFilter = new EqualsFilter('pluginId', $pluginId);
        $criteria->addFilter($pluginFilter);

        /** @var PaymentMethodCollection<PaymentMethodEntity> */
        return $this->paymentMethodRepository->search($criteria, $context)->getEntities();
    }

    private function getCriteria(string $salesChannelId): Criteria
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('active', true));
        $criteria->addFilter(new EqualsFilter('salesChannels.id', $salesChannelId));
        $criteria->setLimit(1);

        return $criteria;
    }
}
