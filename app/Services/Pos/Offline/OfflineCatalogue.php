<?php

namespace App\Services\Pos\Offline;

use App\Enums\PaymentMethodType;
use App\Enums\ProductType;
use App\Enums\TaxClass;
use App\Models\Branch;
use App\Models\Company;
use App\Models\PaymentMethod;
use App\Models\PosDevice;
use App\Services\Catalogue\BarcodeService;
use App\Services\Pos\PosCatalog;
use App\Services\Pos\PosRegisterResolver;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Branch-scoped catalogue snapshot for one provisioned register: what the
 * offline till needs to scan, search, convert units and price a cart.
 *
 * Served in PAGES (id cursor, PAGE_SIZE active products each) so memory and
 * time per request stay bounded whatever the catalogue size (Phase 5: a
 * single response for 10 000 products exceeded a 128 MB PHP worker). All
 * pages of one download are priced at the same pinned instant `at`.
 *
 * Prices are resolved in bulk with EXACTLY the rules of
 * PriceService::resolve() (branch unit price > company unit price > base
 * default price > base price x factor). Stock is a display hint only (the
 * selling location's sellable, non-expired quantity): the server allocates
 * real stock again at sync. Plain query-builder rows, a fixed number of
 * queries per page.
 */
class OfflineCatalogue
{
    public const PAGE_SIZE = 2000;

    public const STOCK_PAGE_SIZE = 5000;

    public function __construct(
        private readonly PosCatalog $catalog,
        private readonly PosRegisterResolver $registers,
    ) {}

    /**
     * Cheap fingerprint of everything the snapshot depends on (no catalogue is built):
     * a till that already has this version gets a short "unchanged" answer.
     */
    public function version(Company $company, Branch $branch, PosDevice $device): string
    {
        $cid = $company->id;
        $agg = fn (string $table, string $col = 'updated_at') => (array) DB::table($table)->where('company_id', $cid)->selectRaw("count(*) c, max({$col}) m")->first();
        $parts = [
            json_encode($company->settings), $company->currency, $company->name, $branch->name, $branch->address, $branch->phone,
            $device->receipt_paper_width, $device->stock_location_id,
            TaxClass::Standard->rateFor($company), $company->vat_enabled,   // VAT switched on/off: tills re-download their rates
            $agg('products'), $agg('product_units'), $agg('product_barcodes'), $agg('units'),
            DB::table('product_prices')->where('company_id', $cid)->where('effective_from', '<=', now())->selectRaw('count(*) c, max(id) m')->first(),
            PaymentMethod::forCompany($company)->where('is_active', true)->where('type', PaymentMethodType::Cash->value)->orderBy('id')->get(['id', 'name', 'code'])->toArray(),
        ];

        return sha1(json_encode($parts));
    }

    /** Stock changes with every sale: versioned (and fetched) separately from the catalogue. */
    public function stockVersion(Company $company, PosDevice $device): string
    {
        // lots expire by date, so the date is part of the stock picture
        return sha1(DB::table('stock_movements')->where('company_id', $company->id)->max('id').'|'.today()->toDateString().'|'.$device->stock_location_id);
    }

    /**
     * Stock hints only (sellable, non-expired quantity at the register's selling location),
     * for active products with id > $after: a till whose catalogue is unchanged refreshes just this.
     *
     * @return array{stock: list<array{0: int, 1: string}>, next: ?int, stock_version: string}
     */
    public function stockPage(Company $company, Branch $branch, PosDevice $device, int $after = 0, int $limit = self::STOCK_PAGE_SIZE): array
    {
        $ids = DB::table('products')->where('company_id', $company->id)->where('is_active', true)->where('id', '>', $after)
            ->orderBy('id')->limit($limit)->pluck('id')->all();
        $location = $this->registers->sellingLocation($branch, $device);
        $available = ($location && $ids) ? $this->catalog->availableMany($location, $ids) : [];

        return [
            'stock' => array_map(fn ($id) => [(int) $id, Decimal::trim($available[$id] ?? '0')], $ids),
            'next' => count($ids) === $limit ? (int) end($ids) : null,
            'stock_version' => $this->stockVersion($company, $device),
        ];
    }

    /**
     * One page of the snapshot: products with id > $after (ascending), their
     * sellable units, prices as of $at, stock hints and barcodes. Page 1
     * ($after = 0) also carries the register context, settings and cash methods.
     */
    public function page(Company $company, Branch $branch, PosDevice $device, int $after = 0, ?CarbonInterface $at = null, int $limit = self::PAGE_SIZE): array
    {
        $at = CarbonImmutable::instance($at ?? now());
        $cid = $company->id;
        $location = $this->registers->sellingLocation($branch, $device);

        $products = DB::table('products as p')->leftJoin('units as bu', 'bu.id', '=', 'p.base_unit_id')
            ->where('p.company_id', $cid)->where('p.is_active', true)->where('p.id', '>', $after)
            ->orderBy('p.id')->limit($limit)
            ->get(['p.id', 'p.uuid', 'p.name', 'p.sku', 'p.product_type', 'p.tax_class', 'p.selling_price', 'bu.name as base_unit']);
        $ids = $products->pluck('id')->all();

        // all units (the base unit prices derived units even when it is not sold itself)
        // two simple queries (a join made MySQL scan every unit of the company per page)
        $unitNames = DB::table('units')->where('company_id', $cid)->get(['id', 'name', 'code'])->keyBy('id');
        $units = DB::table('product_units')->where('company_id', $cid)->whereIn('product_id', $ids)
            ->orderByDesc('is_base')->orderBy('factor')->orderBy('id')
            ->get(['id', 'product_id', 'unit_id', 'factor', 'is_base', 'is_active', 'can_sell'])
            ->each(function ($u) use ($unitNames) {
                $u->name = $unitNames[$u->unit_id]->name ?? null;
                $u->code = $unitNames[$u->unit_id]->code ?? null;
            })->groupBy('product_id');

        // latest effective price per (unit, branch|company) as of $at
        $latest = [];
        $records = DB::table('product_prices')->where('company_id', $cid)->whereIn('product_id', $ids)->where('effective_from', '<=', $at)
            ->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $branch->id))
            ->orderByDesc('effective_from')->orderByDesc('id')->get(['id', 'product_unit_id', 'branch_id', 'price']);
        foreach ($records as $r) {
            $latest[$r->product_unit_id][$r->branch_id === null ? 'company' : 'branch'] ??= $r;
        }
        unset($records);

        $available = ($location && $ids) ? $this->catalog->availableMany($location, $ids) : [];

        $resolve = function (object $p, object $u, ?object $base) use ($latest, &$resolve): array {
            if (($r = $latest[$u->id]['branch'] ?? null) !== null) {
                return [Decimal::normalize((string) $r->price, Decimal::MONEY), 'branch_unit', (int) $r->id];
            }
            if (($r = $latest[$u->id]['company'] ?? null) !== null) {
                return [Decimal::normalize((string) $r->price, Decimal::MONEY), 'company_unit', (int) $r->id];
            }
            if ($u->is_base || $base === null) {
                return [Decimal::normalize((string) $p->selling_price, Decimal::MONEY), 'default_base', null];
            }
            [$basePrice] = $resolve($p, $base, null);

            return [Decimal::round(Decimal::mul($basePrice, (string) $u->factor), Decimal::MONEY), 'derived_from_base', null];
        };

        $out = [];
        $sellable = [];
        foreach ($products as $p) {
            $all = $units[$p->id] ?? collect();
            $base = $all->first(fn ($u) => (bool) $u->is_base);
            $rows = [];
            foreach ($all as $u) {
                if (! $u->is_active || ! $u->can_sell) {
                    continue;
                }
                [$price, $source, $priceId] = $resolve($p, $u, $base);
                $sellable[$u->id] = true;
                $rows[] = ['id' => (int) $u->id, 'name' => $u->name, 'code' => $u->code, 'factor' => Decimal::trim((string) $u->factor),
                    'is_base' => (bool) $u->is_base, 'price' => $price, 'price_source' => $source, 'product_price_id' => $priceId];
            }
            if ($rows === []) {
                continue;                                    // nothing sellable: same as online
            }
            $tax = TaxClass::from($p->tax_class);
            $out[] = [
                'id' => (int) $p->id, 'uuid' => $p->uuid, 'name' => $p->name, 'sku' => $p->sku,
                'base_unit' => $p->base_unit, 'base_product_unit_id' => $base ? (int) $base->id : null,
                'whole' => ProductType::from($p->product_type)->requiresWholeBaseQuantities(),
                'tax_class' => $tax->value, 'tax_rate' => $tax->rateFor($company),
                'available' => Decimal::trim($available[$p->id] ?? '0'),
                'units' => $rows,
            ];
        }

        $barcodes = [];
        foreach (DB::table('product_barcodes')->where('company_id', $cid)->whereIn('product_id', $ids)->get(['barcode', 'product_id', 'product_unit_id']) as $b) {
            if (isset($sellable[$b->product_unit_id])) {
                $barcodes[] = ['code' => BarcodeService::normalize($b->barcode), 'product_id' => (int) $b->product_id, 'product_unit_id' => (int) $b->product_unit_id];
            }
        }

        $page = [
            'at' => $at->toIso8601String(),
            'next' => count($ids) === $limit ? (int) end($ids) : null,
            'products' => $out,
            'barcodes' => $barcodes,
        ];
        if ($after > 0) {
            return $page;
        }

        // first page: register context, settings, cash methods and how long the prices hold
        $nextChange = DB::table('product_prices')->where('company_id', $cid)->where('effective_from', '>', $at)
            ->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $branch->id))->min('effective_from');

        return [
            'version' => $this->version($company, $branch, $device),
            'stock_version' => $this->stockVersion($company, $device),
            'generated_at' => $at->toIso8601String(),
            'valid_until' => $nextChange ? CarbonImmutable::parse($nextChange)->toIso8601String() : null,
            'total' => DB::table('products')->where('company_id', $cid)->where('is_active', true)->count(),
            'company' => ['uuid' => $company->uuid, 'name' => $company->name],
            'branch' => ['uuid' => $branch->uuid, 'name' => $branch->name],
            'device' => ['uuid' => $device->uuid, 'name' => $device->name],
            // cash only offline (no credit, no unverified digital payments)
            'payment_methods' => PaymentMethod::forCompany($company)->where('is_active', true)->where('type', PaymentMethodType::Cash->value)
                ->orderBy('id')->get(['id', 'name', 'code'])->map(fn ($m) => ['id' => $m->id, 'name' => $m->name, 'code' => $m->code])->values()->all(),
            'settings' => [
                'currency' => $company->currency,
                'prices_include_tax' => (bool) data_get($company->settings, 'prices_include_tax', true),
                'receipt_paper_width' => $device->receipt_paper_width,
                'location' => $location?->name,
                'timezone' => $company->timezone,
                'receipt' => [
                    'company' => $company->name,
                    'branch' => $branch->name,
                    'address' => $branch->address ?: $company->address,
                    'phone' => $branch->phone ?: $company->phone,
                    'email' => $company->email,
                    'footer' => data_get($company->settings, 'receipt_footer') ?: __('Thank you for shopping with us!'),
                ],
            ],
        ] + $page;
    }

    /** The whole snapshot in one array (tools and tests; the endpoint serves pages). */
    public function build(Company $company, Branch $branch, PosDevice $device): array
    {
        $first = $this->page($company, $branch, $device);
        $at = CarbonImmutable::parse($first['at']);
        for ($next = $first['next']; $next !== null;) {
            $p = $this->page($company, $branch, $device, $next, $at);
            array_push($first['products'], ...$p['products']);
            array_push($first['barcodes'], ...$p['barcodes']);
            $next = $p['next'];
        }
        $first['next'] = null;

        return $first;
    }
}
