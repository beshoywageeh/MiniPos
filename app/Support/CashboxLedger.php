<?php

namespace App\Support;

use App\Enums\PaymentType;
use App\Models\Cashbox;
use App\Models\Payment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Reads cash movement from the payments table, the single source of truth
 * for cashbox balances and ledger entries.
 */
class CashboxLedger
{
    /**
     * Cashboxes with their receipt and payment totals summed in SQL.
     *
     * @return Builder<Cashbox>
     */
    public function query(): Builder
    {
        return Cashbox::query()
            ->withSum(
                ['payments as receipts_total' => fn (Builder $query) => $query->where('type', PaymentType::recipt)],
                'amount',
            )
            ->withSum(
                ['payments as payments_total' => fn (Builder $query) => $query->where('type', PaymentType::payment)],
                'amount',
            );
    }

    /**
     * Opening balance plus receipts minus payments for a single cashbox.
     */
    public function balance(Cashbox $cashbox): float
    {
        $totals = Payment::query()
            ->where('cashbox_id', $cashbox->id)
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN type = ? THEN amount ELSE 0 END), 0) AS receipts_total, '.
                'COALESCE(SUM(CASE WHEN type = ? THEN amount ELSE 0 END), 0) AS payments_total',
                [PaymentType::recipt->value, PaymentType::payment->value],
            )
            ->first();

        return (float) $cashbox->opening_balance
            + (float) $totals->receipts_total
            - (float) $totals->payments_total;
    }

    /**
     * Opening balance plus receipts minus payments across every cashbox.
     */
    public function totalBalance(): float
    {
        return (float) Cashbox::query()->sum('opening_balance')
            + (float) Payment::query()->where('type', PaymentType::recipt)->sum('amount')
            - (float) Payment::query()->where('type', PaymentType::payment)->sum('amount');
    }

    /**
     * Paginated ledger entries for a cashbox, newest first, with a running balance.
     *
     * @param  array{search?: string, type?: string, dateFrom?: string, dateTo?: string}  $filters
     * @return LengthAwarePaginator<int, Payment>
     */
    public function entries(Cashbox $cashbox, array $filters = []): LengthAwarePaginator
    {
        $query = Payment::query()
            ->where('payments.cashbox_id', $cashbox->id)
            ->with(['party', 'expense', 'sale', 'purchase'])
            ->select('payments.*')
            ->selectRaw(
                'SUM(CASE WHEN payments.type = ? THEN payments.amount ELSE -payments.amount END) '.
                'OVER (ORDER BY payments.payment_date, payments.id ROWS UNBOUNDED PRECEDING) + ? AS running_balance',
                [PaymentType::recipt->value, (float) $cashbox->opening_balance],
            );

        $this->applyFilters($query, $filters);

        return $query
            ->orderByDesc('payments.payment_date')
            ->orderByDesc('payments.id')
            ->paginate(10);
    }

    /**
     * Human readable label for where a payment originated.
     */
    public function sourceLabel(Payment $payment): string
    {
        return match (true) {
            $payment->sale_id !== null => __('cashboxes.source_sale'),
            $payment->purchase_id !== null => __('cashboxes.source_purchase'),
            $payment->expense_id !== null => __('cashboxes.source_expense'),
            default => __('cashboxes.source_income'),
        };
    }

    /**
     * @param  Builder<Payment>  $query
     * @param  array{search?: string, type?: string, dateFrom?: string, dateTo?: string}  $filters
     */
    private function applyFilters(Builder $query, array $filters): void
    {
        $type = $filters['type'] ?? null;

        if ($type === 'income') {
            $query->where('payments.type', PaymentType::recipt);
        } elseif ($type === 'expense') {
            $query->where('payments.type', PaymentType::payment);
        }

        $search = $filters['search'] ?? null;

        if (filled($search)) {
            $like = '%'.$search.'%';

            $query->where(function (Builder $query) use ($like): void {
                $query->where('payments.document_number', 'like', $like)
                    ->orWhere('payments.reference_number', 'like', $like)
                    ->orWhereHas('party', fn (Builder $query) => $query->where('name', 'like', $like))
                    ->orWhereHas('expense', fn (Builder $query) => $query->where('description', 'like', $like));
            });
        }

        $dateFrom = $filters['dateFrom'] ?? null;

        if (filled($dateFrom)) {
            $query->whereDate('payments.payment_date', '>=', $dateFrom);
        }

        $dateTo = $filters['dateTo'] ?? null;

        if (filled($dateTo)) {
            $query->whereDate('payments.payment_date', '<=', $dateTo);
        }
    }
}
