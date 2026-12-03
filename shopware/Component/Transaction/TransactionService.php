<?php
declare(strict_types=1);

namespace Mollie\Shopware\Component\Transaction;

use Mollie\Shopware\Component\Mollie\Order as MollieOrder;
use Mollie\Shopware\Component\Mollie\Payment;
use Mollie\Shopware\Mollie;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderAddress\OrderAddressEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderCustomer\OrderCustomerEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * In order to create or load a payment, some data is required from shopware, since many fields are nullable,
 * i have to check for null on multiple parts
 * with this class i want to check once if all data is set and then use data
 */
final class TransactionService implements TransactionServiceInterface
{
    public const TRANSACTION_CUSTOM_FIELD_EXPRESS_CHECKOUT = 'mollie_express_checkout';

    /**
     * @param EntityRepository<OrderTransactionCollection<OrderTransactionEntity>> $orderTransactionRepository
     */
    public function __construct(
        #[Autowire(service: 'order_transaction.repository')]
        private EntityRepository $orderTransactionRepository,
        #[Autowire(service: 'monolog.logger.mollie')]
        private LoggerInterface $logger
    ) {
    }

    public function findById(string $transactionId, Context $context): TransactionDataStruct
    {
        $transactionId = strtolower($transactionId);

        $criteria = new Criteria([$transactionId]);
        $criteria->addAssociation('order.orderCustomer.salutation');
        $criteria->addAssociation('order.orderCustomer.customer.salutation');
        $criteria->addAssociation('order.orderCustomer.customer.country');
        $criteria->addAssociation('order.addresses.country');
        $criteria->addAssociation('order.primaryOrderDelivery.shippingOrderAddress.country');
        $criteria->addAssociation('order.deliveries.shippingOrderAddress.country');
        $criteria->addAssociation('order.deliveries.shippingMethod');
        $criteria->addAssociation('order.billingAddress.country');
        $criteria->addAssociation('order.language.locale');
        $criteria->addAssociation('order.customer.language');
        $criteria->addAssociation('order.currency');
        $criteria->addAssociation('order.salesChannel');
        $criteria->addAssociation('order.lineItems.product.media');
        $criteria->addAssociation('order.stateMachineState.stateMachine');
        $criteria->addAssociation('order.mollieSubscriptions');
        // Load all order transactions together with their state so WebhookRoute can check whether the
        // order already has a paid transaction and skip status updates on already paid orders.
        $criteria->addAssociation('order.transactions.stateMachineState');
        // Load the state of the transaction itself so WebhookRoute can skip the payment status
        // transition when the transaction is already in the target state.
        $criteria->addAssociation('stateMachineState');
        $criteria->addAssociation('paymentMethod');

        $searchResult = $this->orderTransactionRepository->search($criteria, $context);
        $transactionEntity = $searchResult->getEntities()->first();

        if (! $transactionEntity instanceof OrderTransactionEntity) {
            throw TransactionDataException::transactionNotFound($transactionId);
        }

        $order = $transactionEntity->getOrder();
        if (! $order instanceof OrderEntity) {
            throw TransactionDataException::oderNotExists($transactionId);
        }
        $salesChannel = $order->getSalesChannel();
        if (! $salesChannel instanceof SalesChannelEntity) {
            throw TransactionDataException::orderWithoutSalesChannel($order->getId());
        }
        $deliveries = $order->getDeliveries();
        if (! $deliveries instanceof OrderDeliveryCollection) {
            throw TransactionDataException::orderWithoutDeliveries($order->getId());
        }
        /** @var ?OrderDeliveryEntity $firstDeliveryLine */
        $firstDeliveryLine = $deliveries->first();

        /** @phpstan-ignore function.alreadyNarrowedType */
        if (method_exists($order,'getPrimaryOrderDelivery')) {
            $firstDeliveryLine = $order->getPrimaryOrderDelivery();
        }

        $language = $order->getLanguage();
        /** @phpstan-ignore identical.alwaysFalse */
        if ($language === null) {
            throw TransactionDataException::orderWithoutLanguage($order->getId());
        }

        $currency = $order->getCurrency();
        if (! $currency instanceof CurrencyEntity) {
            throw TransactionDataException::orderWithoutCurrency($order->getId());
        }

        $billingAddress = $order->getBillingAddress();
        if (! $billingAddress instanceof OrderAddressEntity) {
            throw TransactionDataException::orderWithoutBillingAddress($order->getId());
        }

        // Digital orders (e.g. downloadable products) have no delivery and therefore no shipping
        // address. Fall back to the billing address so the Mollie payload stays valid.
        $shippingOrderAddress = $billingAddress;
        if ($firstDeliveryLine instanceof OrderDeliveryEntity) {
            $deliveryShippingAddress = $firstDeliveryLine->getShippingOrderAddress();
            if (! $deliveryShippingAddress instanceof OrderAddressEntity) {
                throw TransactionDataException::orderDeliveryWithoutShippingAddress($order->getId(), $firstDeliveryLine->getId());
            }
            $shippingOrderAddress = $deliveryShippingAddress;
        }
        $orderCustomer = $order->getOrderCustomer();
        if (! $orderCustomer instanceof OrderCustomerEntity) {
            throw TransactionDataException::orderWithoutCustomer($order->getId());
        }
        $customer = $orderCustomer->getCustomer();
        if (! $customer instanceof CustomerEntity) {
            throw TransactionDataException::orderWithoutCustomer($order->getId());
        }

        return new TransactionDataStruct(
            $transactionEntity,
            $order,
            $salesChannel,
            $customer,
            $shippingOrderAddress,
            $billingAddress,
            $currency,
            $language,
            $deliveries
        );
    }

    /**
     * The transaction a payment link pays: the newest one still awaiting payment, otherwise the newest
     * one when it failed.
     */
    public function findPayableTransaction(string $orderId, Context $context): TransactionDataStruct
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('orderId', $orderId));
        $criteria->addAssociation('stateMachineState');

        $transactions = $this->orderTransactionRepository->search($criteria, $context)->getEntities();
        if (count($transactions) === 0) {
            throw TransactionDataException::orderNotFound($orderId);
        }

        $transactionCollection = new MollieOrderTransactionCollection($transactions);
        $transaction = $transactionCollection->getLatestPayableTransaction() ?? $transactionCollection->getLatestFailedTransaction();
        if (! $transaction instanceof OrderTransactionEntity) {
            throw TransactionDataException::noPayableTransaction($orderId);
        }

        return $this->findById($transaction->getId(), $context);
    }

    public function savePaymentExtension(string $transactionId, OrderEntity $order, Payment $payment, Context $context, ?MollieOrder $mollieOrder = null, bool $expressCheckout = false): EntityWrittenContainerEvent
    {
        $salesChannel = $order->getSalesChannelId();
        $orderNumber = $order->getOrderNumber();
        $paymentData = $payment->toArray();

        $this->logger->debug('Save payment information in Order Transaction', [
            'transactionId' => $transactionId,
            'data' => $paymentData,
            'orderNumber' => $orderNumber,
            'salesChannelId' => $salesChannel,
        ]);

        // External ERP integrations read these fixed keys (order_id, payment_id, third_party_payment_id)
        // from the custom fields: the JTL connector from the order, ManiacSeller from the transaction.
        // Map the camelCase payment data onto them on both entities so the exports find the values.
        $legacyPaymentData = $paymentData;
        $legacyPaymentData['order_id'] = $payment->getOrderId() ?? '';
        $legacyPaymentData['payment_id'] = $payment->getId();
        $legacyPaymentData['third_party_payment_id'] = $payment->getThirdPartyPaymentId();
        // Shopware allows 4 decimals per currency while Mollie allows only 2, so the line items can
        // differ from the order total by a rounding amount that is not a Shopware line item. Persist it
        // so the shipment capture can add it to the (Payments API) capture on the first shipment.
        $legacyPaymentData['rounding_diff'] = $payment->getRoundingDiff();

        $orderCustomFields = $order->getCustomFields() ?? [];
        $orderCustomFields[Mollie::EXTENSION] = $legacyPaymentData;

        $orderData = [
            'id' => $order->getId(),
            'customFields' => $orderCustomFields,
        ];

        $transactionCustomFields = [
            Mollie::EXTENSION => $legacyPaymentData,
        ];
        if ($expressCheckout) {
            $transactionCustomFields[self::TRANSACTION_CUSTOM_FIELD_EXPRESS_CHECKOUT] = true;
        }

        $upsertArray = [
            'id' => $transactionId,
            'customFields' => $transactionCustomFields,
            'order' => $orderData,
        ];

        if (! $mollieOrder instanceof MollieOrder) {
            return $this->orderTransactionRepository->upsert([$upsertArray], $context);
        }

        $shopwareLineItems = $order->getLineItems() ?? new OrderLineItemCollection();
        $filteredMollieLines = $mollieOrder->getLines()->filterByOrderLineItems($shopwareLineItems);

        $shopwareDeliveries = $order->getDeliveries() ?? new OrderDeliveryCollection();
        $filteredMollieDeliveryLines = $mollieOrder->getLines()->filterByDeliveries($shopwareDeliveries);

        if ($filteredMollieLines->count() === 0 && $filteredMollieDeliveryLines->count() === 0) {
            return $this->orderTransactionRepository->upsert([$upsertArray], $context);
        }

        if ($filteredMollieLines->count() > 0) {
            $lineItemsData = [];

            foreach ($filteredMollieLines->getElements() as $mollieLine) {
                $shopwareLineItem = $shopwareLineItems->get($mollieLine->getShopwareLineItemId());
                if (! $shopwareLineItem instanceof OrderLineItemEntity) {
                    continue;
                }
                $customFields = $shopwareLineItem->getCustomFields() ?? [];
                $customFields[Mollie::EXTENSION] = ['order_line_id' => $mollieLine->getId()];

                $lineItemsData[] = [
                    'id' => $mollieLine->getShopwareLineItemId(),
                    'customFields' => $customFields,
                ];
            }

            $orderData['lineItems'] = $lineItemsData;
        }

        if ($filteredMollieDeliveryLines->count() > 0) {
            $deliveriesData = [];

            foreach ($filteredMollieDeliveryLines->getElements() as $mollieLine) {
                $delivery = $shopwareDeliveries->get($mollieLine->getShopwareLineItemId());
                if (! $delivery instanceof OrderDeliveryEntity) {
                    continue;
                }
                $customFields = $delivery->getCustomFields() ?? [];
                $customFields[Mollie::EXTENSION] = ['order_line_id' => $mollieLine->getId()];

                $deliveriesData[] = [
                    'id' => $mollieLine->getShopwareLineItemId(),
                    'customFields' => $customFields,
                ];
            }

            $orderData['deliveries'] = $deliveriesData;
        }

        $upsertArray['order'] = $orderData;

        return $this->orderTransactionRepository->upsert([$upsertArray], $context);
    }
}
