<?php
declare(strict_types=1);

namespace Mollie\Shopware\Component\Transaction;

use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Checkout\Order\OrderEntity;

final class MollieOrderTransactionCollection
{
    private const PRIMARY_TRANSACTION_PROPERTY = 'primaryOrderTransactionId';
    private const SETTLED_WITHOUT_PAYMENT_STATES = [OrderTransactionStates::STATE_CANCELLED, OrderTransactionStates::STATE_FAILED];

    public function __construct(
        private readonly ?OrderTransactionCollection $transactions,
        private readonly string $primaryTransactionId = '',
    ) {
    }

    public static function fromOrder(OrderEntity $order): self
    {
        $primaryTransactionId = $order->has(self::PRIMARY_TRANSACTION_PROPERTY) ? (string) $order->get(self::PRIMARY_TRANSACTION_PROPERTY) : '';

        return new self($order->getTransactions(), $primaryTransactionId);
    }

    public function getCurrentOrderTransaction(): ?OrderTransactionEntity
    {
        $primaryTransaction = $this->transactions?->get($this->primaryTransactionId);
        $primaryState = $primaryTransaction?->getStateMachineState()?->getTechnicalName();
        if ($primaryTransaction instanceof OrderTransactionEntity && $primaryState !== null && ! in_array($primaryState, self::SETTLED_WITHOUT_PAYMENT_STATES, true)) {
            return $primaryTransaction;
        }

        // Oldest first, fall back to the newest: additional cancelled/failed retries are skipped, so
        // the transaction the merchant sees as current is the one we ship/cancel/refund.
        return $this->findTransaction(
            self::SETTLED_WITHOUT_PAYMENT_STATES,
            false,
            true,
            true
        );
    }

    /**
     * Whether the order has a transaction that was created after the given one - the given transaction
     * has then been superseded by a later payment attempt and no longer represents the order's current
     * payment. Returns false when it cannot be decided, so nothing is skipped on incomplete data.
     */
    public function hasNewerTransactionThan(OrderTransactionEntity $transaction): bool
    {
        $createdAt = $transaction->getCreatedAt();
        if ($this->transactions === null || $createdAt === null) {
            return false;
        }

        foreach ($this->transactions as $candidate) {
            $candidateCreatedAt = $candidate->getCreatedAt();
            if ($candidate->getId() === $transaction->getId() || $candidateCreatedAt === null) {
                continue;
            }

            if ($candidateCreatedAt > $createdAt) {
                return true;
            }
        }

        return false;
    }

    /**
     * The newest transaction (by createdAt) that still awaits payment (state open, reminded or
     * unconfirmed) - i.e. the one a payment link should be paid for. Returns null when there is none.
     */
    public function getLatestPayableTransaction(): ?OrderTransactionEntity
    {
        return $this->findTransaction(
            [OrderTransactionStates::STATE_OPEN, OrderTransactionStates::STATE_REMINDED, OrderTransactionStates::STATE_UNCONFIRMED],
            true,
            false,
            false
        );
    }

    /**
     * The newest transaction, but only when it failed - a payment link may then be paid for it again.
     */
    public function getLatestFailedTransaction(): ?OrderTransactionEntity
    {
        $latestTransaction = $this->findTransaction([], true, true, false);
        if ($latestTransaction?->getStateMachineState()?->getTechnicalName() !== OrderTransactionStates::STATE_FAILED) {
            return null;
        }

        return $latestTransaction;
    }

    /**
     * Returns the first transaction (by createdAt, newest first when $newestFirst) whose state is
     * in $states, or - when $exclude - the first whose state is not in $states. Falls back to the
     * newest transaction when nothing matches and $fallbackToNewest is set, otherwise to null.
     *
     * @param string[] $states
     */
    private function findTransaction(array $states, bool $newestFirst, bool $exclude, bool $fallbackToNewest): ?OrderTransactionEntity
    {
        if ($this->transactions === null) {
            return null;
        }

        $elements = array_values($this->transactions->getElements());
        usort($elements, function (OrderTransactionEntity $a, OrderTransactionEntity $b) use ($newestFirst): int {
            $comparison = ($a->getCreatedAt()?->getTimestamp() ?? 0) <=> ($b->getCreatedAt()?->getTimestamp() ?? 0);

            return $newestFirst ? -$comparison : $comparison;
        });

        foreach ($elements as $transaction) {
            $state = $transaction->getStateMachineState();
            if ($state === null) {
                continue;
            }

            if (in_array($state->getTechnicalName(), $states, true) !== $exclude) {
                return $transaction;
            }
        }

        if (! $fallbackToNewest || count($elements) === 0) {
            return null;
        }

        // Elements are sorted, so the newest is first when $newestFirst, otherwise last.
        return $newestFirst ? $elements[0] : $elements[array_key_last($elements)];
    }
}
