<?php
declare(strict_types=1);

namespace Mollie\Shopware\Component\Mollie\Gateway;

use GuzzleHttp\Exception\ClientException;
use Mollie\Shopware\Component\Mollie\Capture;
use Mollie\Shopware\Component\Mollie\CreateCapture;
use Mollie\Shopware\Component\Mollie\CreateOrder;
use Mollie\Shopware\Component\Mollie\CreatePayment;
use Mollie\Shopware\Component\Mollie\CreateShipment;
use Mollie\Shopware\Component\Mollie\Customer;
use Mollie\Shopware\Component\Mollie\Exception\TransactionWithoutMollieDataException;
use Mollie\Shopware\Component\Mollie\Locale;
use Mollie\Shopware\Component\Mollie\Mandate;
use Mollie\Shopware\Component\Mollie\MandateCollection;
use Mollie\Shopware\Component\Mollie\Money;
use Mollie\Shopware\Component\Mollie\Order;
use Mollie\Shopware\Component\Mollie\Payment;
use Mollie\Shopware\Component\Mollie\PaymentCollection;
use Mollie\Shopware\Component\Mollie\PaymentHydrator;
use Mollie\Shopware\Component\Mollie\Profile;
use Mollie\Shopware\Component\Mollie\Shipment;
use Mollie\Shopware\Component\Mollie\Terminal;
use Mollie\Shopware\Component\Mollie\TerminalCollection;
use Mollie\Shopware\Component\Transaction\MollieOrderTransactionCollection;
use Mollie\Shopware\Component\Transaction\TransactionService;
use Mollie\Shopware\Component\Transaction\TransactionServiceInterface;
use Mollie\Shopware\Mollie;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\System\Language\LanguageEntity;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Response;

final class MollieGateway implements MollieGatewayInterface
{
    use ExceptionTrait;

    public function __construct(
        #[Autowire(service: ClientFactory::class)]
        private ClientFactoryInterface $clientFactory,
        #[Autowire(service: TransactionService::class)]
        private TransactionServiceInterface $transactionService,
        #[Autowire(service: PaymentLinkGateway::class)]
        private PaymentLinkGatewayInterface $paymentLinkGateway,
        #[Autowire(service: PaymentHydrator::class)]
        private PaymentHydrator $paymentHydrator,
        #[Autowire(service: 'monolog.logger.mollie')]
        private LoggerInterface $logger
    ) {
    }

    public function getPaymentByTransactionId(string $transactionId, Context $context): Payment
    {
        $transactionData = $this->transactionService->findById($transactionId, $context);

        $transaction = $transactionData->getTransaction();
        $transactionOrder = $transactionData->getOrder();

        $orderNumber = (string) $transactionOrder->getOrderNumber();
        $salesChannelId = $transactionOrder->getSalesChannelId();

        $logData = [
            'transactionId' => $transactionId,
            'orderNumber' => $orderNumber,
            'salesChannelId' => $salesChannelId,
        ];

        $this->logger->info('Start - load payment data by transaction id', $logData);

        /** @var ?Payment $mollieTransaction */
        $mollieTransaction = $transaction->getExtension(Mollie::EXTENSION);

        $payment = null;

        if ($mollieTransaction instanceof Payment && $mollieTransaction->getId() !== '') {
            $logData['molliePaymentId'] = $mollieTransaction->getId();
            $this->logger->debug('Transaction has mollie payment data, load additional data from mollie', $logData);

            $payment = $this->getPayment($mollieTransaction->getId(), $orderNumber, $salesChannelId);
            $payment->setFinalizeUrl($mollieTransaction->getFinalizeUrl());
            $payment->setOrderId($mollieTransaction->getOrderId());
        }

        if ($payment === null && $mollieTransaction instanceof Payment && $mollieTransaction->getPaymentLinkId() !== null) {
            $logData['paymentLinkId'] = $mollieTransaction->getPaymentLinkId();
            $this->logger->debug('Transaction has a payment link, resolve the payment via the payment link', $logData);

            $payment = $this->resolvePaymentLinkPayment($mollieTransaction->getPaymentLinkId(), $mollieTransaction->getFinalizeUrl(), $transaction, $transactionOrder, $context);
        }

        if ($payment === null) {
            $this->logger->debug('Transaction is without mollie payment data', $logData);
            $payment = $this->repairLegacyTransaction($transaction, $transactionOrder, $context);
            if ($payment === null) {
                throw new TransactionWithoutMollieDataException($transactionId);
            }
        }

        $payment->setShopwareTransaction($transaction);
        $logData['molliePaymentId'] = $payment->getId();
        $logData['paymentStatus'] = $payment->getStatus()->value;
        $this->logger->info('Finished - load payment data by transaction id', $logData);

        return $payment;
    }

    public function createPayment(CreatePayment $molliePayment, string $salesChannelId): Payment
    {
        $shopwareOrderNumber = $molliePayment->getShopwareOrderNumber();
        try {
            $client = $this->clientFactory->create($salesChannelId);
            $requestBody = $molliePayment->toArray();

            $response = $client->post('payments', [
                'json' => $requestBody,
            ]);
            $body = json_decode($response->getBody()->getContents(), true);

            $this->logger->info('Mollie Payment created', [
                'requestParameter' => $requestBody,
                'responseParameter' => $body,
                'orderNumber' => $shopwareOrderNumber,
                'salesChannelId' => $salesChannelId,
            ]);

            return $this->paymentHydrator->hydrate($body, $salesChannelId);
        } catch (ClientException $exception) {
            throw $this->convertException($exception, $shopwareOrderNumber);
        }
    }

    public function updatePayment(string $molliePaymentId, CreatePayment $molliePayment, string $orderNumber, string $salesChannelId): Payment
    {
        try {
            $client = $this->clientFactory->create($salesChannelId);

            // The Mollie update-payment endpoint only accepts a subset of the create payload; amount
            // and lines are immutable (a changed cart total makes Shopware open a new transaction).
            $updatableFields = ['description', 'redirectUrl', 'cancelUrl', 'webhookUrl', 'metadata', 'locale'];
            $requestBody = array_intersect_key($molliePayment->toArray(), array_flip($updatableFields));

            $response = $client->patch('payments/' . $molliePaymentId, [
                'json' => $requestBody,
            ]);
            $body = json_decode($response->getBody()->getContents(), true);

            $this->logger->info('Mollie Payment updated', [
                'molliePaymentId' => $molliePaymentId,
                'requestParameter' => $requestBody,
                'orderNumber' => $orderNumber,
                'salesChannelId' => $salesChannelId,
            ]);

            return $this->paymentHydrator->hydrate($body, $salesChannelId);
        } catch (ClientException $exception) {
            throw $this->convertException($exception, $orderNumber);
        }
    }

    public function createOrder(CreateOrder $createOrder, string $salesChannelId): Order
    {
        $orderNumber = $createOrder->getOrderNumber();
        try {
            $client = $this->clientFactory->create($salesChannelId);
            $requestBody = $createOrder->toArray();

            $response = $client->post('orders', [
                'json' => $requestBody,
                'query' => ['embed' => 'payments'],
            ]);
            $body = json_decode($response->getBody()->getContents(), true);

            $this->logger->info('Mollie Order created', [
                'requestParameter' => $requestBody,
                'responseParameter' => $body,
                'orderNumber' => $orderNumber,
                'salesChannelId' => $salesChannelId,
            ]);

            return Order::createFromClientResponse($body);
        } catch (ClientException $exception) {
            throw $this->convertException($exception, $orderNumber);
        }
    }

    public function getOrder(string $mollieOrderId, string $salesChannelId): Order
    {
        try {
            $client = $this->clientFactory->create($salesChannelId);
            $response = $client->get(sprintf('orders/%s', $mollieOrderId), [
                'query' => ['embed' => 'payments,refunds'],
            ]);
            $body = json_decode($response->getBody()->getContents(), true);

            return Order::createFromClientResponse($body);
        } catch (ClientException $exception) {
            throw $this->convertException($exception);
        }
    }

    public function getCurrentProfile(?string $salesChannelId = null): Profile
    {
        try {
            $client = $this->clientFactory->create($salesChannelId);
            $response = $client->get('profiles/me');
            $body = json_decode($response->getBody()->getContents(), true);
            $this->logger->debug('Fetched profile Id from Mollie');

            return Profile::fromClientResponse($body);
        } catch (ClientException $exception) {
            throw $this->convertException($exception);
        }
    }

    public function getProfileForApiKey(string $apiKey): Profile
    {
        try {
            $client = $this->clientFactory->createForKey($apiKey);
            $response = $client->get('profiles/me');
            $body = json_decode($response->getBody()->getContents(), true);

            return Profile::fromClientResponse($body);
        } catch (ClientException $exception) {
            throw $this->convertException($exception);
        }
    }

    public function createCustomer(CustomerEntity $customer, string $salesChannelId): Customer
    {
        try {
            $client = $this->clientFactory->create($salesChannelId);
            $requestBody = [
                'name' => sprintf('%s %s', $customer->getFirstName(), $customer->getLastName()),
                'email' => $customer->getEmail(),
                'metadata' => [
                    'shopwareCustomerNumber' => $customer->getCustomerNumber(),
                ]
            ];
            $customerLanguage = $customer->getLanguage();
            if ($customerLanguage instanceof LanguageEntity) {
                $requestBody['locale'] = Locale::fromLanguage($customerLanguage)->value;
            }
            $response = $client->post('customers', [
                'json' => $requestBody
            ]);
            $body = json_decode($response->getBody()->getContents(), true);

            return Customer::fromClientResponse($body);
        } catch (ClientException $exception) {
            throw $this->convertException($exception);
        }
    }

    public function listMandates(string $mollieCustomerId, string $salesChannelId): MandateCollection
    {
        try {
            $client = $this->clientFactory->create($salesChannelId);
            $response = $client->get(sprintf('customers/%s/mandates', $mollieCustomerId),[
                'query' => [
                    'scopes' => [
                        'customer-present'
                    ]
                ]
            ]);
            $body = json_decode($response->getBody()->getContents(), true);
            $collection = new MandateCollection();
            foreach ($body['_embedded']['mandates'] as $mandateData) {
                $mandate = Mandate::fromClientResponse($mandateData);
                $collection->set($mandate->getId(), $mandate);
            }

            return $collection;
        } catch (ClientException $exception) {
            throw $this->convertException($exception);
        }
    }

    public function listTerminals(string $salesChannelId): TerminalCollection
    {
        try {
            $client = $this->clientFactory->create($salesChannelId);
            $response = $client->get('terminals');
            $body = json_decode($response->getBody()->getContents(), true);
            $collection = new TerminalCollection();
            foreach ($body['_embedded']['terminals'] as $terminalData) {
                $terminal = Terminal::fromClientResponse($terminalData);
                $collection->set($terminal->getId(), $terminalData);
            }

            return $collection;
        } catch (ClientException $exception) {
            throw $this->convertException($exception);
        }
    }

    public function getActivePaymentMethods(Money $amount, string $billingCountry, string $salesChannelId): array
    {
        try {
            $client = $this->clientFactory->create($salesChannelId);

            $query = [
                'amount' => $amount->toArray(),
                'resource' => 'orders',
                'includeWallets' => 'applepay',
            ];

            if ($billingCountry !== '') {
                $query['billingCountry'] = $billingCountry;
            }

            $response = $client->get('methods', ['query' => $query]);
            $body = json_decode($response->getBody()->getContents(), true);

            $methodIds = [];
            foreach ($body['_embedded']['methods'] ?? [] as $methodData) {
                if (isset($methodData['id'])) {
                    $methodIds[] = (string) $methodData['id'];
                }
            }

            return $methodIds;
        } catch (ClientException $exception) {
            throw $this->convertException($exception);
        }
    }

    public function revokeMandate(string $mollieCustomerId, string $mandateId, string $salesChannelId): bool
    {
        try {
            $client = $this->clientFactory->create($salesChannelId);
            $response = $client->delete('customers/' . $mollieCustomerId . '/mandates/' . $mandateId);

            return $response->getStatusCode() !== Response::HTTP_NOT_FOUND;
        } catch (ClientException $exception) {
            throw $this->convertException($exception);
        }
    }

    public function getPayment(string $molliePaymentId, string $orderNumber, string $salesChannelId): Payment
    {
        try {
            $client = $this->clientFactory->create($salesChannelId);
            $response = $client->get('payments/' . $molliePaymentId, [
                'query' => ['embed' => 'refunds,captures'],
            ]);
            $body = json_decode($response->getBody()->getContents(), true);
            $this->logger->debug('Additional data from mollie loaded', [
                'molliePaymentId' => $molliePaymentId,
                'orderNumber' => $orderNumber,
                'salesChannelId' => $salesChannelId,
                'body' => $body
            ]);

            return $this->paymentHydrator->hydrate($body, $salesChannelId);
        } catch (ClientException $exception) {
            throw $this->convertException($exception, $orderNumber);
        }
    }

    public function cancelPayment(string $molliePaymentId, string $orderNumber, string $salesChannelId): Payment
    {
        try {
            $client = $this->clientFactory->create($salesChannelId);
            $response = $client->delete('payments/' . $molliePaymentId);
            $body = json_decode($response->getBody()->getContents(), true);
            $this->logger->info('Payment cancelled over mollie api', [
                'molliePaymentId' => $molliePaymentId,
                'orderNumber' => $orderNumber,
                'salesChannelId' => $salesChannelId,
                'responseParameter' => $body,
            ]);

            return $this->paymentHydrator->hydrate($body, $salesChannelId);
        } catch (ClientException $exception) {
            throw $this->convertException($exception, $orderNumber);
        }
    }

    public function cancelOrder(string $mollieOrderId, string $orderNumber, string $salesChannelId): Order
    {
        try {
            $client = $this->clientFactory->create($salesChannelId);
            $response = $client->delete('orders/' . $mollieOrderId);
            $body = json_decode($response->getBody()->getContents(), true);
            $this->logger->info('Order cancelled over mollie api', [
                'mollieOrderId' => $mollieOrderId,
                'orderNumber' => $orderNumber,
                'salesChannelId' => $salesChannelId,
                'responseParameter' => $body,
            ]);

            return Order::createFromClientResponse($body);
        } catch (ClientException $exception) {
            throw $this->convertException($exception, $orderNumber);
        }
    }

    public function listSubscriptionPayments(string $mollieCustomerId, string $mollieSubscriptionId, string $orderNumber, string $salesChannelId): PaymentCollection
    {
        try {
            $client = $this->clientFactory->create($salesChannelId);
            $response = $client->get(sprintf('customers/%s/subscriptions/%s/payments', $mollieCustomerId, $mollieSubscriptionId));
            $body = json_decode($response->getBody()->getContents(), true);

            $collection = new PaymentCollection();
            foreach ($body['_embedded']['payments'] ?? [] as $paymentBody) {
                $payment = $this->paymentHydrator->hydrate($paymentBody, $salesChannelId);
                $collection->set($payment->getId(), $payment);
            }

            $this->logger->debug('Subscription payments loaded from mollie api', [
                'customerId' => $mollieCustomerId,
                'subscriptionId' => $mollieSubscriptionId,
                'orderNumber' => $orderNumber,
                'salesChannelId' => $salesChannelId,
                'paymentCount' => $collection->count(),
            ]);

            return $collection;
        } catch (ClientException $exception) {
            throw $this->convertException($exception, $orderNumber);
        }
    }

    public function createCapture(CreateCapture $createCapture, string $paymentId, string $orderNumber, string $salesChannelId): Capture
    {
        try {
            $client = $this->clientFactory->create($salesChannelId);

            $requestBody = $createCapture->toArray();

            $response = $client->post('payments/' . $paymentId . '/captures', [
                'json' => $requestBody,
            ]);

            $body = json_decode($response->getBody()->getContents(), true);

            $this->logger->info('Capture created', [
                'requestParameter' => $requestBody,
                'responseParameter' => $body,
                'paymentId' => $paymentId,
                'orderNumber' => $orderNumber,
                'salesChannelId' => $salesChannelId,
            ]);

            return Capture::createFromClientResponse($body);
        } catch (ClientException $exception) {
            throw $this->convertException($exception);
        }
    }

    public function createShipment(CreateShipment $createShipment, string $mollieOrderId, string $orderNumber, string $salesChannelId): Shipment
    {
        try {
            $client = $this->clientFactory->create($salesChannelId);
            $requestBody = $createShipment->toArray();

            $response = $client->post('orders/' . $mollieOrderId . '/shipments', [
                'json' => $requestBody,
            ]);

            $body = json_decode($response->getBody()->getContents(), true);

            $this->logger->info('Shipment created', [
                'requestParameter' => $requestBody,
                'responseParameter' => $body,
                'mollieOrderId' => $mollieOrderId,
                'orderNumber' => $orderNumber,
                'salesChannelId' => $salesChannelId,
            ]);

            return Shipment::createFromClientResponse($body);
        } catch (ClientException $exception) {
            throw $this->convertException($exception, $orderNumber);
        }
    }

    public function cancelOrderLines(string $mollieOrderId, string $mollieLineId, int $quantity, string $orderNumber, string $salesChannelId): void
    {
        try {
            $client = $this->clientFactory->create($salesChannelId);
            $client->delete('orders/' . $mollieOrderId . '/lines', [
                'json' => [
                    'lines' => [['id' => $mollieLineId, 'quantity' => $quantity]],
                ],
            ]);

            $this->logger->info('Order lines cancelled', [
                'orderNumber' => $orderNumber,
                'mollieOrderId' => $mollieOrderId,
                'mollieLineId' => $mollieLineId,
                'quantity' => $quantity,
            ]);
        } catch (ClientException $exception) {
            throw $this->convertException($exception, $orderNumber);
        }
    }

    public function releaseAuthorization(string $paymentId, string $orderNumber, string $salesChannelId): void
    {
        try {
            $client = $this->clientFactory->create($salesChannelId);
            $client->post('payments/' . $paymentId . '/release-authorization');

            $this->logger->info('Authorization released', [
                'paymentId' => $paymentId,
                'orderNumber' => $orderNumber,
                'salesChannelId' => $salesChannelId,
            ]);
        } catch (ClientException $exception) {
            throw $this->convertException($exception, $orderNumber);
        }
    }

    public function repairLegacyTransaction(OrderTransactionEntity $transaction, OrderEntity $order, Context $context): ?Payment
    {
        $transactionId = $transaction->getId();
        $orderNumber = (string) $order->getOrderNumber();
        $salesChannelId = $order->getSalesChannelId();
        $logData = [
            'transactionId' => $transactionId,
            'orderNumber' => $orderNumber,
            'salesChannelId' => $salesChannelId,
        ];
        $this->logger->debug('Trying to load data based on order entity', $logData);

        $customFields = $order->getCustomFields()[Mollie::EXTENSION] ?? null;
        if ($customFields === null) {
            $this->logger->error('Order does not have mollie custom fields', $logData);

            return null;
        }
        $transactionCustomFields = $transaction->getCustomFields()[Mollie::EXTENSION] ?? [];
        $mollieOrderId = (string) ($transactionCustomFields['order_id'] ?? $transactionCustomFields['orderId'] ?? '');
        if ($mollieOrderId === '') {
            // The order-level Mollie order belongs to the latest attempt only, never to a superseded transaction.
            if ((new MollieOrderTransactionCollection($order->getTransactions()))->hasNewerTransactionThan($transaction)) {
                $this->logger->info('Superseded transaction has no own mollie order id, not using the one of the order', $logData);

                return null;
            }
            $mollieOrderId = (string) ($customFields['order_id'] ?? '');
        }
        $returnUrl = $customFields['transactionReturnUrl'] ?? null;
        if ($mollieOrderId === '' || $returnUrl === null || $returnUrl === '') {
            $logData['mollieOrderId'] = $mollieOrderId;
            $logData['returnUrl'] = $returnUrl;

            $this->logger->error('Order does have mollie custom fields but mollie order id or return url is not set', $logData);

            return null;
        }

        $payment = $this->getPaymentByMollieOrderId($mollieOrderId, $orderNumber, $salesChannelId);
        $payment->setOrderId($mollieOrderId);
        $payment->setFinalizeUrl($returnUrl);

        $this->transactionService->savePaymentExtension($transactionId, $order, $payment, $context);

        return $payment;
    }

    /**
     * A payment link only produces a Mollie payment once the customer actually pays, so the
     * payment id is unknown when the link is created. Here we load the payments belonging to the
     * link, take the newest one, persist it as the regular transaction extension and return it -
     * from then on the order is indistinguishable from a regularly placed Mollie order.
     */
    private function resolvePaymentLinkPayment(string $paymentLinkId, string $finalizeUrl, OrderTransactionEntity $transaction, OrderEntity $order, Context $context): ?Payment
    {
        $salesChannelId = $order->getSalesChannelId();
        $orderNumber = (string) $order->getOrderNumber();
        $payments = $this->paymentLinkGateway->getPaymentLinkPayments($paymentLinkId, $orderNumber, $salesChannelId);

        $latestPayment = null;
        foreach ($payments as $payment) {
            if ($latestPayment === null) {
                $latestPayment = $payment;
                continue;
            }
            $latestCreatedAt = $latestPayment->getCreatedAt();
            $currentCreatedAt = $payment->getCreatedAt();
            if ($currentCreatedAt !== null && ($latestCreatedAt === null || $currentCreatedAt > $latestCreatedAt)) {
                $latestPayment = $payment;
            }
        }

        if (! $latestPayment instanceof Payment) {
            $this->logger->info('Payment link has no payments yet', [
                'paymentLinkId' => $paymentLinkId,
                'orderNumber' => $orderNumber,
                'salesChannelId' => $salesChannelId,
            ]);

            return null;
        }

        // Carry the finalize URL (with the token stored when the link was created) so the return
        // route can run the regular Shopware finalize, and persist it with the payment.
        $latestPayment->setFinalizeUrl($finalizeUrl);

        $this->transactionService->savePaymentExtension($transaction->getId(), $order, $latestPayment, $context);

        return $latestPayment;
    }

    private function getPaymentByMollieOrderId(string $mollieOrderId, string $orderNumber, string $salesChannelId): Payment
    {
        try {
            $client = $this->clientFactory->create($salesChannelId);
            $response = $client->get('orders/' . $mollieOrderId, [
                'query' => [
                    'embed' => 'payments',
                ]
            ]);
            $body = json_decode($response->getBody()->getContents(), true);
            $paymentsBody = $body['_embedded']['payments'][0] ?? [];

            $this->logger->debug('Additional data from mollie loaded based on mollie order id', [
                'mollieOrderId' => $mollieOrderId,
                'orderNumber' => $orderNumber,
                'salesChannelId' => $salesChannelId,
                'body' => $paymentsBody,
            ]);

            return $this->paymentHydrator->hydrate($paymentsBody, $salesChannelId);
        } catch (ClientException $exception) {
            throw $this->convertException($exception, $orderNumber);
        }
    }
}
