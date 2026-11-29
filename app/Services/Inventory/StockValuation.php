<?php

namespace App\Services\Inventory;

use App\Enums\LocationType;
use App\Enums\TaxClass;
use App\Models\Branch;
use App\Models\Company;
use App\Support\Decimal;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Projected (NOT realised, NOT net) valuation of a branch's stock on hand.
 * Read-only: it never writes stock, costs or prices.
 *
 * Quantities (BASE units, from the ledger tables):
 *   on hand      = inventory_costs.quantity (unchanged definition; = sum of the branch's balances)
 *   unavailable  = balances at Quarantine or inactive locations
 *   expired      = balances of expired lots at other locations
 *   sellable     = everything else (on hand = sellable + expired + unavailable, nothing counted twice)
 *
 * Money, per product (company currency, bcmath, rounded to 2 dp per product;
 * grand totals are sums of the rounded rows, so a printed table adds up):
 *   buying value    = round2(sellable x weighted average cost)          costs are excl. VAT
 *   price per base  = effective current price of the base unit (branch > company > default),
 *                     or, when the base unit is not sold, of the smallest sellable pack / factor
 *   gross sales     = round2(sellable x price per base)
 *   expected sales  = gross sales minus output VAT when prices include VAT
 *                     (VAT = round2(gross x rate / (100 + rate)), the checkout formula); else gross sales
 *   expected profit = expected sales - buying value      (projected gross profit)
 *   margin %        = expected profit / expected sales x 100 (1 dp), only when expected sales > 0
 *   unit sell price = price per base on the sales value's tax basis (VAT removed when prices include it)
 *   status          = profit | loss | break_even | no_stock | cost_missing | price_missing
 *
 * Unknowns are never shown as zero: with sellable stock, an average cost <= 0
 * is "cost missing" and a price <= 0 (or no sellable unit) is "price missing";
 * that product's buying value / sales value / profit is null and it is left
 * out of the matching totals (and counted instead).
 */
class StockValuation
{
    public const CHUNK = 500;

    /** Totals walk products in id order: dense id ranges, so bigger chunks stay cheap. */
    public const TOTALS_CHUNK = 2000;

    public function __construct(private readonly InventoryQueries $queries) {}

    /**
     * Valuation rows for the given products of one branch, keyed by product id.
     *
     * @param  list<int>  $productIds
     * @return array<int, array<string, mixed>>
     */
    public function rows(Company $company, Branch $branch, array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        $cid = $company->id;
        $inclusive = (bool) data_get($company->settings, 'prices_include_tax', true);
        $today = today()->toDateString();          // the same "expired" test as the POS (PosCatalog)

        // A dense id set (totals walk products in id order) is read with an index RANGE scan
        // and filtered in PHP: much cheaper than a long IN list. Sparse sets use IN.
        $wanted = array_fill_keys($productIds, true);
        [$min, $max] = [min($productIds), max($productIds)];
        $dense = ($max - $min) < count($productIds) * 4;
        $scope = fn ($q, string $col) => $dense ? $q->whereBetween($col, [$min, $max]) : $q->whereIn($col, $productIds);

        $products = [];
        foreach ($scope(DB::table('products as p'), 'p.id')
            ->leftJoin('inventory_costs as ic', fn ($j) => $j->on('ic.product_id', '=', 'p.id')->where('ic.branch_id', $branch->id))
            ->where('p.company_id', $cid)
            ->get(['p.id', 'p.tax_class', 'p.selling_price', DB::raw('COALESCE(ic.quantity, 0) as on_hand'), DB::raw('COALESCE(ic.average_cost, 0) as average_cost')]) as $p) {
            if (isset($wanted[$p->id])) {
                $products[$p->id] = $p;
            }
        }

        // where the on-hand quantity sits: sellable / expired / unavailable (one grouped query)
        $quarantine = LocationType::Quarantine->value;
        $buckets = [];
        foreach ($scope(DB::table('stock_balances as sb'), 'sb.product_id')
            ->join('stock_locations as l', 'l.id', '=', 'sb.location_id')
            ->leftJoin('stock_batches as b', 'b.id', '=', 'sb.batch_id')
            ->where('sb.company_id', $cid)->where('sb.branch_id', $branch->id)
            ->where('sb.quantity', '!=', 0)
            ->groupBy('sb.product_id')
            ->selectRaw('sb.product_id,
                COALESCE(SUM(CASE WHEN l.type = ? OR l.is_active = 0 THEN sb.quantity END), 0) as unavailable,
                COALESCE(SUM(CASE WHEN NOT (l.type = ? OR l.is_active = 0) AND b.expires_on < ? THEN sb.quantity END), 0) as expired,
                COALESCE(SUM(CASE WHEN NOT (l.type = ? OR l.is_active = 0) AND (b.expires_on IS NULL OR b.expires_on >= ?) THEN sb.quantity END), 0) as sellable',
                [$quarantine, $quarantine, $today, $quarantine, $today])
            ->get() as $b) {
            $buckets[$b->product_id] = $b;
        }

        $unitNames = DB::table('units')->where('company_id', $cid)->pluck('name', 'id')->all();
        $units = [];
        foreach ($scope(DB::table('product_units'), 'product_id')->where('company_id', $cid)
            ->orderBy('factor')->orderBy('id')
            ->get(['id', 'product_id', 'unit_id', 'factor', 'is_base', 'is_active', 'can_sell']) as $u) {
            if (isset($wanted[$u->product_id])) {
                $units[$u->product_id][] = $u;
            }
        }

        // latest effective price per (unit, branch|company): exactly PriceService::resolve()'s precedence
        $latest = [];
        foreach ($scope(DB::table('product_prices'), 'product_id')->where('company_id', $cid)->where('effective_from', '<=', now())
            ->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $branch->id))
            ->orderByDesc('effective_from')->orderByDesc('id')
            ->get(['product_unit_id', 'branch_id', 'price']) as $r) {
            $latest[$r->product_unit_id][$r->branch_id === null ? 'company' : 'branch'] ??= (string) $r->price;
        }

        $rates = [];
        $out = [];
        foreach ($productIds as $id) {
            if (! isset($products[$id])) {
                continue;
            }
            $p = $products[$id];
            $price = $this->price($p, $units[$id] ?? [], $latest);
            $bucket = $buckets[$id] ?? null;

            $out[$id] = $this->calculate(
                onHand: (string) $p->on_hand,
                sellable: (string) ($bucket->sellable ?? $p->on_hand),
                expired: (string) ($bucket->expired ?? '0'),
                unavailable: (string) ($bucket->unavailable ?? '0'),
                averageCost: (string) $p->average_cost,
                pricePerBase: $price['per_base'],
                taxRate: $rates[$p->tax_class] ??= (TaxClass::tryFrom((string) $p->tax_class)?->rateFor($company) ?? '0'),
                pricesIncludeTax: $inclusive,
            ) + [
                'shelf_price' => $price['price'],
                'price_unit' => $price['unit_id'] ? ($unitNames[$price['unit_id']] ?? null) : null,
                'price_factor' => $price['factor'],
                'price_source' => $price['source'],
            ];
        }

        return $out;
    }

    /**
     * Pure arithmetic for one product (see the class doc). All inputs are decimal strings.
     *
     * @return array<string, mixed>
     */
    public function calculate(string $onHand, string $sellable, string $expired, string $unavailable, string $averageCost,
        ?string $pricePerBase, string $taxRate, bool $pricesIncludeTax): array
    {
        $qty = Decimal::isPositive($sellable) ? Decimal::round($sellable, Decimal::QTY) : '0.0000';
        $hasStock = Decimal::isPositive($qty);
        $costKnown = Decimal::isPositive($averageCost);
        $priceKnown = $pricePerBase !== null && Decimal::isPositive($pricePerBase);

        $buy = ! $hasStock ? '0.00' : ($costKnown ? Decimal::round(Decimal::mul($qty, $averageCost), Decimal::MONEY) : null);

        $sales = null;
        $tax = null;
        if (! $hasStock) {
            $sales = $priceKnown ? '0.00' : null;
            $tax = $priceKnown ? '0.00' : null;
        } elseif ($priceKnown) {
            $gross = Decimal::round(Decimal::mul($qty, $pricePerBase), Decimal::MONEY);
            if ($pricesIncludeTax) {
                $tax = Decimal::round(Decimal::div(Decimal::mul($gross, $taxRate), Decimal::add('100', $taxRate)), Decimal::MONEY);
                $sales = Decimal::sub($gross, $tax, Decimal::MONEY);
            } else {
                $tax = Decimal::round(Decimal::div(Decimal::mul($gross, $taxRate), '100'), Decimal::MONEY);
                $sales = $gross;
            }
        }

        $profit = ($buy !== null && $sales !== null) ? Decimal::sub($sales, $buy, Decimal::MONEY) : null;
        $margin = ($profit !== null && $sales !== null && Decimal::isPositive($sales))
            ? Decimal::round(Decimal::div(Decimal::mul($profit, '100'), $sales), 1) : null;

        // the selling price on the SAME tax basis as the sales value: shelf prices that
        // include VAT are shown without it, so quantity x unit price ~= total (to the cent:
        // the total strips VAT from the line total, exactly like checkout)
        $unitSell = ! $priceKnown ? null : ($pricesIncludeTax
            ? Decimal::round(Decimal::div(Decimal::mul($pricePerBase, '100'), Decimal::add('100', $taxRate)), Decimal::COST)
            : Decimal::round($pricePerBase, Decimal::COST));

        $status = match (true) {
            ! $hasStock => 'no_stock',                     // nothing to sell: neither profit nor loss
            ! $costKnown => 'cost_missing',
            ! $priceKnown => 'price_missing',
            Decimal::isNegative($profit) => 'loss',
            Decimal::isZero($profit) => 'break_even',
            default => 'profit',
        };

        return [
            'status' => $status,
            'unit_sell_ex_vat' => $unitSell,
            'on_hand' => Decimal::round($onHand, Decimal::QTY),
            'sellable' => $qty,
            'expired' => Decimal::round($expired, Decimal::QTY),
            'unavailable' => Decimal::round($unavailable, Decimal::QTY),
            'average_cost' => Decimal::round($averageCost, Decimal::COST),
            'on_hand_value' => Decimal::round(Decimal::mul($onHand, $averageCost), Decimal::MONEY),
            'price_per_base' => $priceKnown ? Decimal::round($pricePerBase, Decimal::COST) : null,
            'buying_value' => $buy,
            'output_tax' => $tax,
            'sales_value' => $sales,
            'profit' => $profit,
            'margin' => $margin,
            'cost_missing' => $hasStock && ! $costKnown,
            'price_missing' => ! $priceKnown,
        ];
    }

    /**
     * Grand totals over EVERY product matching the filters (not one page),
     * computed in chunks (bounded memory) and cached until stock, prices or
     * products change (or for 10 minutes).
     *
     * @return array<string, mixed>
     */
    public function totals(Company $company, Branch $branch, array $filters): array
    {
        return Cache::remember($this->cacheKey($company, $branch, $filters), now()->addMinutes(10), function () use ($company, $branch, $filters) {
            $t = $this->emptyTotals();
            foreach (array_chunk($this->matchingIds($branch, $filters, byId: true), self::TOTALS_CHUNK) as $ids) {
                foreach ($this->rows($company, $branch, $ids) as $row) {
                    $this->accumulate($t, $row);
                }
            }

            return $this->finish($t);
        });
    }

    /**
     * Every matching product with its valuation, in report order (name), a
     * chunk at a time (for the PDF export).
     *
     * @return \Generator<int, array{product: object, valuation: array<string, mixed>}>
     */
    public function each(Company $company, Branch $branch, array $filters): \Generator
    {
        foreach (array_chunk($this->matchingIds($branch, $filters), self::CHUNK) as $ids) {
            $products = DB::table('products as p')->where('p.company_id', $company->id)->whereIn('p.id', $ids)
                ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
                ->leftJoin('units as u', 'u.id', '=', 'p.base_unit_id')
                ->get(['p.id', 'p.name', 'p.sku', 'p.reorder_level', 'c.name as category', 'u.name as base_unit'])->keyBy('id');
            $rows = $this->rows($company, $branch, $ids);
            foreach ($ids as $id) {
                if (isset($products[$id], $rows[$id])) {
                    yield ['product' => $products[$id], 'valuation' => $rows[$id]];
                }
            }
        }
    }

    /** @return list<int> matching product ids in report order, or id order (ints only: small even for 50 000 products) */
    public function matchingIds(Branch $branch, array $filters, bool $byId = false): array
    {
        return $this->queries->stockQuery($branch, $filters)->toBase()
            ->when(! $byId, fn ($q) => $q->orderBy('products.name'))->orderBy('products.id')
            ->pluck('products.id')->map(fn ($id) => (int) $id)->all();
    }

    public function count(Branch $branch, array $filters): int
    {
        return $this->queries->stockQuery($branch, $filters)->count();
    }

    /** @param array<string, mixed> $t */
    public function accumulate(array &$t, array $row): void
    {
        $t['products']++;
        $t['on_hand_value'] = Decimal::add($t['on_hand_value'], $row['on_hand_value'], Decimal::MONEY);
        if (Decimal::isPositive($row['on_hand'])) {
            $t['products_in_stock']++;
        }
        // stock that cannot be sold (expired / quarantine), counted even when nothing else is sellable
        $cost = $row['average_cost'];
        if (! Decimal::isZero($row['expired']) || ! Decimal::isZero($row['unavailable'])) {
            $t['not_sellable_products']++;
            $t['expired_value'] = Decimal::add($t['expired_value'], Decimal::round(Decimal::mul($row['expired'], $cost), Decimal::MONEY), Decimal::MONEY);
            $t['unavailable_value'] = Decimal::add($t['unavailable_value'], Decimal::round(Decimal::mul($row['unavailable'], $cost), Decimal::MONEY), Decimal::MONEY);
        }
        if (! Decimal::isPositive($row['sellable'])) {
            return;
        }
        $t['sellable_products']++;
        if ($row['buying_value'] === null) {
            $t['missing_cost']++;
        } else {
            $t['buying_value'] = Decimal::add($t['buying_value'], $row['buying_value'], Decimal::MONEY);
        }
        if ($row['sales_value'] === null) {
            $t['missing_price']++;
        } else {
            $t['sales_value'] = Decimal::add($t['sales_value'], $row['sales_value'], Decimal::MONEY);
        }
        if ($row['profit'] !== null) {
            $t['profit'] = Decimal::add($t['profit'], $row['profit'], Decimal::MONEY);
            $t['profit_sales_basis'] = Decimal::add($t['profit_sales_basis'], $row['sales_value'], Decimal::MONEY);
            $t['profit_cost_basis'] = Decimal::add($t['profit_cost_basis'], $row['buying_value'], Decimal::MONEY);
            $t['profit_products']++;
            if (Decimal::isNegative($row['profit'])) {
                $t['negative_margin']++;
            }
        }
    }

    /** @return array<string, mixed> */
    public function emptyTotals(): array
    {
        return ['products' => 0, 'products_in_stock' => 0, 'sellable_products' => 0, 'not_sellable_products' => 0, 'on_hand_value' => '0.00',
            'expired_value' => '0.00', 'unavailable_value' => '0.00', 'buying_value' => '0.00', 'sales_value' => '0.00',
            'profit' => '0.00', 'profit_sales_basis' => '0.00', 'profit_cost_basis' => '0.00', 'profit_products' => 0,
            'missing_cost' => 0, 'missing_price' => 0, 'negative_margin' => 0, 'margin' => null];
    }

    /** @param array<string, mixed> $t */
    public function finish(array $t): array
    {
        $t['margin'] = Decimal::isPositive($t['profit_sales_basis'])
            ? Decimal::round(Decimal::div(Decimal::mul($t['profit'], '100'), $t['profit_sales_basis']), 1) : null;

        return $t;
    }

    /**
     * Price per BASE unit as of now, with PriceService::resolve()'s rules.
     *
     * @return array{per_base: ?string, price: ?string, unit_id: ?int, factor: ?string, source: ?string}
     */
    private function price(object $product, array $units, array $latest): array
    {
        $none = ['per_base' => null, 'price' => null, 'unit_id' => null, 'factor' => null, 'source' => null];
        $base = null;
        $smallest = null;                                                  // units arrive ordered by factor
        foreach ($units as $u) {
            $base ??= $u->is_base ? $u : null;
            $smallest ??= ($u->is_active && $u->can_sell) ? $u : null;
        }
        $unit = ($base && $base->is_active && $base->can_sell) ? $base : $smallest;
        if ($unit === null) {
            return $none;                                                  // nothing can be sold: no selling price
        }

        $resolve = function (object $u) use ($product, $latest, $base): array {
            if (isset($latest[$u->id]['branch'])) {
                return [$latest[$u->id]['branch'], 'branch_unit'];
            }
            if (isset($latest[$u->id]['company'])) {
                return [$latest[$u->id]['company'], 'company_unit'];
            }
            if ($u->is_base || $base === null) {
                return [Decimal::normalize((string) $product->selling_price, Decimal::MONEY), 'default_base'];
            }
            $basePrice = $latest[$base->id]['branch'] ?? $latest[$base->id]['company'] ?? Decimal::normalize((string) $product->selling_price, Decimal::MONEY);

            return [Decimal::round(Decimal::mul($basePrice, (string) $u->factor), Decimal::MONEY), 'derived_from_base'];
        };

        [$price, $source] = $resolve($unit);
        $factor = (string) $unit->factor;
        if (! Decimal::isPositive($factor)) {
            return $none;
        }

        return [
            'per_base' => Decimal::div($price, $factor),
            'price' => Decimal::round($price, Decimal::MONEY),
            'unit_id' => (int) $unit->unit_id,
            'factor' => Decimal::trim($factor),
            'source' => $source,
        ];
    }

    /** The totals if they are already computed for the current data (null otherwise): never computes. */
    public function cachedTotals(Company $company, Branch $branch, array $filters): ?array
    {
        return Cache::get($this->cacheKey($company, $branch, $filters));
    }

    private function cacheKey(Company $company, Branch $branch, array $filters): string
    {
        return 'stock-valuation:v2:'.$company->id.':'.$branch->id.':'.sha1(json_encode([$filters, $this->version($company, $branch)]));
    }

    /**
     * Changes whenever this branch's stock or costs (every StockLedger posting adds a
     * movement; the ledger is append-only), prices, products, units, locations or the
     * tax setup change, and daily (lots expire). Cheap: index-only MAX / COUNT lookups.
     */
    private function version(Company $company, Branch $branch): string
    {
        $cid = $company->id;
        $agg = fn (string $table, string $col) => (array) DB::table($table)->where('company_id', $cid)->selectRaw("count(*) c, max({$col}) m")->first();

        return sha1(json_encode([
            DB::table('stock_movements')->where('branch_id', $branch->id)->where('company_id', $cid)->max('id'),
            $agg('product_prices', 'id'), $agg('products', 'updated_at'), $agg('product_units', 'updated_at'),
            DB::table('stock_locations')->where('company_id', $cid)->max('updated_at'),
            DB::table('product_prices')->where('company_id', $cid)->where('effective_from', '<=', now())->max('effective_from'),
            data_get($company->settings, 'prices_include_tax', true), config('inventory.tax_rates'), TaxClass::Standard->rateFor($company),
            today()->toDateString(),
        ]));
    }
}
