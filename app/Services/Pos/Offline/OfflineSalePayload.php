<?php

namespace App\Services\Pos\Offline;

use App\Exceptions\BusinessRuleException;
use App\Services\Pos\CartCalculator;
use App\Support\Decimal;
use Illuminate\Support\Facades\Validator;

/**
 * The offline sale contract (schema 1), produced by
 * resources/js/pos/offline/outbox.js and consumed by the Phase 3 sync.
 *
 * It is a RECORD of what happened at the till: every price, discount, tax
 * and total as charged, plus the catalogue version they came from. This
 * class only checks that the record is well-formed and internally
 * consistent (its own arithmetic, recomputed with CartCalculator). It never
 * re-prices: comparing the snapshot with today's server prices, stock,
 * grant and permissions is the sync's job, and a difference there becomes
 * a review item, never a silent change.
 *
 * checkoutLines()/checkoutPayments() are exactly the arguments
 * CheckoutService::checkout() takes (payments as TENDERED, cash only).
 */
final class OfflineSalePayload
{
    public const SCHEMA = 1;

    private function __construct(public readonly array $data) {}

    /** @throws BusinessRuleException */
    public static function fromArray(array $data, CartCalculator $calculator): self
    {
        $dec = ['required', 'string', 'regex:/^\d+(\.\d+)?$/'];
        $uuid = ['required', 'string', 'regex:/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i'];

        $v = Validator::make($data, [
            'schema' => ['required', 'integer', 'in:'.self::SCHEMA],
            'client_uuid' => $uuid,
            'local_ref' => ['required', 'string', 'max:40'],
            'device_uuid' => $uuid, 'company_uuid' => $uuid, 'branch_uuid' => $uuid, 'grant_uuid' => $uuid,
            'cashier_id' => ['required', 'integer', 'min:1'],
            'created_at' => ['required', 'date'],
            'clock_offset_s' => ['required', 'integer'],
            'catalogue_version' => ['required', 'string', 'max:64'],
            'catalogue_generated_at' => ['required', 'date'],
            'currency' => ['required', 'string', 'size:3'],
            'prices_include_tax' => ['required', 'boolean'],
            'lines' => ['required', 'array', 'min:1', 'max:500'],
            'lines.*.product_id' => ['required', 'integer', 'min:1'],
            'lines.*.product_unit_id' => ['required', 'integer', 'min:1'],
            'lines.*.barcode' => ['nullable', 'string', 'max:64'],
            'lines.*.quantity' => $dec, 'lines.*.quantity_base' => $dec, 'lines.*.factor' => $dec,
            'lines.*.unit_price' => $dec, 'lines.*.discount' => $dec, 'lines.*.tax_rate' => $dec,
            'lines.*.gross' => $dec, 'lines.*.tax' => $dec, 'lines.*.net' => $dec, 'lines.*.total' => $dec,
            'lines.*.price_source' => ['required', 'string', 'max:30'],
            'lines.*.product_price_id' => ['nullable', 'integer'],
            'lines.*.name' => ['required', 'string', 'max:150'],
            'totals.subtotal' => $dec, 'totals.discount' => $dec, 'totals.tax' => $dec, 'totals.net' => $dec, 'totals.total' => $dec,
            'payment.payment_method_id' => ['required', 'integer', 'min:1'],
            'payment.method_type' => ['required', 'in:cash'],                 // phase 2: cash only
            'payment.tendered' => $dec, 'payment.change' => $dec, 'payment.amount' => $dec,
            // how the till was unlocked for this sale (Phase 4): online sign-in or offline PIN credential
            'auth' => ['nullable', 'array'],
            'auth.method' => ['required_with:auth', 'in:online,pin'],
            'auth.credential_uuid' => ['nullable', 'string', 'regex:/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i'],
        ]);
        if ($v->fails()) {
            throw BusinessRuleException::make('payload', __('Offline sale record is malformed: :error', ['error' => $v->errors()->first()]));
        }

        // internal consistency: the record's own figures, recomputed with the server's rules
        $lines = [];
        foreach ($data['lines'] as $i => $l) {
            $money = $calculator->line($l['quantity'], $l['unit_price'], $l['discount'], $l['tax_rate'], (bool) $data['prices_include_tax'], "lines.{$i}.discount");
            foreach (['gross', 'discount', 'tax', 'net', 'total'] as $k) {
                if (Decimal::cmp($money[$k], $l[$k]) !== 0) {
                    throw BusinessRuleException::make("lines.{$i}.{$k}", __('Offline sale :ref: line :n does not add up.', ['ref' => $data['local_ref'], 'n' => $i + 1]));
                }
            }
            if (Decimal::cmp(Decimal::mul($l['quantity'], $l['factor']), $l['quantity_base']) !== 0) {
                throw BusinessRuleException::make("lines.{$i}.quantity_base", __('Offline sale :ref: line :n does not add up.', ['ref' => $data['local_ref'], 'n' => $i + 1]));
            }
            $lines[] = $money;
        }
        foreach ($calculator->totals($lines) as $k => $value) {
            if (Decimal::cmp($value, $data['totals'][$k]) !== 0) {
                throw BusinessRuleException::make("totals.{$k}", __('Offline sale :ref: totals do not add up.', ['ref' => $data['local_ref']]));
            }
        }
        $p = $data['payment'];
        if (Decimal::cmp($p['tendered'], $data['totals']['total']) < 0
            || Decimal::cmp(Decimal::sub($p['tendered'], $data['totals']['total'], Decimal::MONEY), $p['change']) !== 0
            || Decimal::cmp($p['amount'], $data['totals']['total']) !== 0) {
            throw BusinessRuleException::make('payment', __('Offline sale :ref: cash payment does not add up.', ['ref' => $data['local_ref']]));
        }

        return new self($data);
    }

    public function clientUuid(): string
    {
        return strtolower($this->data['client_uuid']);
    }

    /** @return list<array{product_id: int, product_unit_id: int, quantity: string, discount: string, barcode: ?string}> */
    public function checkoutLines(): array
    {
        return array_map(fn ($l) => [
            'product_id' => (int) $l['product_id'], 'product_unit_id' => (int) $l['product_unit_id'],
            'quantity' => $l['quantity'], 'discount' => $l['discount'], 'barcode' => $l['barcode'] ?? null,
        ], $this->data['lines']);
    }

    /** @return list<array{payment_method_id: int, amount: string}> amounts as tendered */
    public function checkoutPayments(): array
    {
        return [['payment_method_id' => (int) $this->data['payment']['payment_method_id'], 'amount' => $this->data['payment']['tendered']]];
    }

    /** Snapshot as charged (for the sync's price/stock comparison and the review queue). */
    public function chargedLines(): array
    {
        return array_map(fn ($l) => array_intersect_key($l, array_flip(['product_id', 'product_unit_id', 'quantity', 'quantity_base', 'unit_price', 'price_source', 'product_price_id', 'discount', 'tax_rate', 'total'])), $this->data['lines']);
    }
}
