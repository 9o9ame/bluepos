<?php

namespace App\Http\Controllers\Api\Reports;

use App\Actions\Sales\BuildSaleEffectiveSnapshotAction;
use App\Actions\Sales\BuildSaleReturnEffectiveSnapshotAction;
use App\Authz\PermissionService;
use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\DocumentRevision;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Reports\PostedStockTradeValues;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Report-only commissions. No journals, liabilities or payments are created. */
final class SalesmanCommissionReportController extends Controller
{
    private const DOCUMENT_LIMIT = 500;
    private const LINE_LIMIT = 10000;

    public function __construct(
        private readonly PermissionService $permissions,
        private readonly BuildSaleEffectiveSnapshotAction $saleSnapshots,
        private readonly BuildSaleReturnEffectiveSnapshotAction $returnSnapshots,
        private readonly PostedStockTradeValues $tradeValues,
    ) {}

    public function __invoke(Request $request, TenantContext $context): array
    {
        if (! $this->permissions->can('reports.accounting')) {
            throw new ApiException('FORBIDDEN', 'You are not allowed to view sales reports.', 403);
        }
        $data = $request->validate([
            'from_date' => ['required', 'date_format:Y-m-d'],
            'to_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:from_date'],
            'salesman_ulid' => ['nullable', 'ulid', Rule::exists('party_profiles', 'ulid')
                ->where('tenant_id', $context->tenantId())],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $from = CarbonImmutable::parse($data['from_date'])->startOfDay();
        $to = CarbonImmutable::parse($data['to_date'])->startOfDay();
        if ($from->diffInDays($to) > 30) {
            throw new ApiException('REPORT_DATE_RANGE_TOO_LARGE', 'Select at most 31 days.', 422);
        }

        $selected = $data['salesman_ulid'] ?? null;
        $rows = [];
        $documents = 0;
        $excludedReturns = 0;
        $scope = [
            'tenant_id' => $context->tenantId(),
            'branch_id' => $context->branchId(),
            'warehouse_id' => $context->warehouseId(),
        ];
        $specs = [
            'sale' => [Sale::class, 'sale_date', 'sale_invoice', $this->saleSnapshots,
                ['customer', 'salesmanParty', 'branch', 'warehouse', 'items.product', 'items.unit', 'items.saleScheme']],
            'sale_return' => [SaleReturn::class, 'return_date', 'sale_return', $this->returnSnapshots,
                ['sale.salesmanParty', 'sale.items.product', 'customer', 'settlementAccount', 'salesmanParty', 'branch', 'warehouse', 'lines.product.category', 'lines.unit', 'lines.saleItem', 'refunds.account']],
        ];
        foreach ($specs as $kind => [$model, $date, $revisionType, $reader, $relations]) {
            $base = $model::query()->where($scope)->where('status', 'posted');
            $originals = (clone $base)->whereBetween($date, [$data['from_date'], $data['to_date']]);
            $documents += (clone $originals)->count();
            $this->guard($documents, self::DOCUMENT_LIMIT);
            foreach ($originals->with($relations)->orderBy('id')->lazyById(100) as $document) {
                $source = $this->sourceSale($document, $scope);
                if ($source === null) {
                    if ($kind === 'sale_return' && $selected === null) $excludedReturns++;
                    continue;
                }
                if (! $this->matches($source, $selected, $scope['tenant_id'])) continue;
                // Original sales/return rows are unchanged by revision posting.
                // Never use a future amendment's latest effective snapshot here.
                $document->setRelation('latestRevision', null);
                $snapshot = $reader->current($document);
                $originalRows = $this->snapshotRows($kind, $document, $source, $snapshot, $document->{$date}->toDateString());
                array_push($rows, ...$originalRows);
                $this->guard(count($rows), self::LINE_LIMIT);
            }

            $revisions = DocumentRevision::query()->where($scope)->where('document_type', $revisionType)
                ->whereBetween('created_at', [$from, $to->endOfDay()]);
            $documents += (clone $revisions)->count();
            $this->guard($documents, self::DOCUMENT_LIMIT);
            $revisionRows = $revisions->orderBy('id')->get();
            $verified = (clone $base)->whereIn('ulid', $revisionRows->pluck('document_ulid')->unique()->all())
                ->with($relations)->get()->keyBy('ulid');
            foreach ($revisionRows as $revision) {
                $document = $verified->get($revision->document_ulid);
                if (! $document) continue;
                $source = $this->sourceSale($document, $scope);
                if ($source === null) {
                    if ($kind === 'sale_return' && $selected === null) $excludedReturns++;
                    continue;
                }
                if (! $this->matches($source, $selected, $scope['tenant_id'])) continue;
                $revisionDate = $revision->created_at->toDateString();
                $before = $this->byProduct($this->snapshotRows($kind, $document, $source, $revision->before_snapshot ?? [], $revisionDate));
                $after = $this->byProduct($this->snapshotRows($kind, $document, $source, $revision->after_snapshot ?? [], $revisionDate));
                foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $key) {
                    $old = $before[$key] ?? null;
                    $new = $after[$key] ?? null;
                    $row = $new ?? $old;
                    foreach (['base_quantity' => 6, 'line_amount_ex_tax_before_invoice_discount' => 4, 'net_sale_amount' => 4, 'commission_amount' => 4] as $field => $scale) {
                        $oldValue = $old === null ? '0' : $old[$field];
                        $newValue = $new === null ? '0' : $new[$field];
                        $row[$field] = $oldValue === null || $newValue === null ? null : bcsub($newValue, $oldValue, $scale);
                    }
                    if (bccomp($row['base_quantity'], '0', 6) === 0
                        && $row['net_sale_amount'] !== null && bccomp($row['net_sale_amount'], '0', 4) === 0
                        && $row['commission_amount'] !== null && bccomp($row['commission_amount'], '0', 4) === 0) continue;
                    $row['document_type'] = $kind.'_amendment';
                    $row['revision_number'] = $revision->revision_number;
                    $row['line_ulid'] = null; // One signed product delta, not a physical source line.
                    $row['commission_unavailable_reason'] = $row['commission_amount'] === null
                        ? ($old['commission_unavailable_reason'] ?? $new['commission_unavailable_reason'] ?? 'Unverified posted amendment.') : null;
                    $rows[] = $row;
                }
                $this->guard(count($rows), self::LINE_LIMIT);
            }
        }

        usort($rows, static fn (array $a, array $b): int
            => [$a['date'], $a['document_number'], $a['revision_number'], $a['document_ulid'], $a['product']['ulid'], $a['line_ulid']]
            <=> [$b['date'], $b['document_number'], $b['revision_number'], $b['document_ulid'], $b['product']['ulid'], $b['line_ulid']]);
        $totals = [
            'base_quantity' => '0.000000', 'line_amount_ex_tax_before_invoice_discount' => '0.0000',
            'net_sale_amount' => '0.0000', 'commission_amount' => '0.0000',
            'known_net_sale_amount' => '0.0000', 'known_commission_amount' => '0.0000',
            'unavailable_commission_lines' => 0, 'unavailable_net_lines' => 0,
        ];
        foreach ($rows as $row) {
            $totals['base_quantity'] = bcadd($totals['base_quantity'], $row['base_quantity'], 6);
            $totals['line_amount_ex_tax_before_invoice_discount'] = $this->add($totals['line_amount_ex_tax_before_invoice_discount'], $row['line_amount_ex_tax_before_invoice_discount']);
            foreach (['net_sale_amount' => 'unavailable_net_lines', 'commission_amount' => 'unavailable_commission_lines'] as $field => $countField) {
                $totals[$field] = $this->add($totals[$field], $row[$field]);
                if ($row[$field] === null) $totals[$countField]++;
                else $totals['known_'.$field] = bcadd($totals['known_'.$field], $row[$field], 4);
            }
        }

        $total = count($rows);
        $perPage = (int) ($data['per_page'] ?? 100);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min((int) ($data['page'] ?? 1), $lastPage);
        return [
            'data' => array_slice($rows, ($page - 1) * $perPage, $perPage),
            'meta' => [
                'from_date' => $data['from_date'], 'to_date' => $data['to_date'],
                'warehouse' => ['ulid' => $context->warehouse()->ulid, 'name' => $context->warehouse()->name],
                'total' => $total, 'totals' => $totals, 'selected_salesman_ulid' => $selected,
                'current_page' => $page, 'last_page' => $lastPage, 'per_page' => $perPage,
                'commission_calculation_available' => $totals['unavailable_commission_lines'] === 0,
                'excluded_unlinked_returns' => $excludedReturns,
                'limitations' => [
                    'Net sales exclude tax and include all posted discounts; linked returns subtract their actual posted tax-exclusive amount after their own discounts.',
                    'Original documents use their document date; amendments use the recorded revision date and show signed product deltas.',
                    'Rates are snapshotted at original sale posting. A missing historical rate is unavailable, never assumed zero or replaced with today’s rate.',
                    'General or unverified unlinked returns do not belong to any commission. Negative net amounts and commissions can occur.',
                    'Report only: no payable, journal voucher or payment is created.',
                    'At most 500 original documents/revisions and 10,000 output rows can be processed per selected date range.',
                ],
            ],
        ];
    }

    private function sourceSale(Sale|SaleReturn $document, array $scope): ?Sale
    {
        if ($document instanceof Sale) return $document;
        $sale = $document->sale;
        if (! $sale || $sale->status->value !== 'posted') return null;
        foreach ($scope as $field => $id) {
            if ((int) $sale->{$field} !== (int) $id) return null;
        }
        return $sale;
    }

    private function matches(Sale $source, ?string $selected, int $tenantId): bool
    {
        $salesman = $source->salesmanParty;
        return $salesman !== null && (int) $salesman->tenant_id === $tenantId
            && ($selected === null || $selected === $salesman->ulid);
    }

    /** Original rows or full before/after snapshot rows. Commission shares use
     * cumulative 4dp document calculation, preserving exact document totals. */
    private function snapshotRows(string $kind, Sale|SaleReturn $document, Sale $source, array $snapshot, string $date): array
    {
        $allocated = $this->tradeValues->allocate($kind, $snapshot);
        $items = $snapshot[$kind === 'sale' ? 'items' : 'lines'];
        $salesman = $source->salesmanParty;
        $valid = ($snapshot['ulid'] ?? null) === $document->ulid
            && ($snapshot['salesman']['ulid'] ?? null) === $salesman->ulid;
        if ($kind === 'sale_return') {
            $sourceItems = $source->items->keyBy('ulid');
            $valid = $valid && ($snapshot['original_sale']['ulid'] ?? null) === $source->ulid;
            foreach ($items as $item) {
                $linked = $sourceItems->get($item['original_sale_item_ulid'] ?? '');
                if (! $linked || $linked->product?->ulid !== ($item['product']['ulid'] ?? null)) $valid = false;
            }
        }
        $rate = $source->commission_percent;
        $signed = $kind === 'sale' ? '1' : '-1';
        $accumulated = '0.0000';
        $previousCommission = '0.0000';
        $rows = [];
        foreach ($allocated as $index => $line) {
            $item = $items[$index];
            $amount = $valid ? $line['amount'] : null;
            $commission = null;
            if ($amount !== null && $rate !== null) {
                $accumulated = bcadd($accumulated, $amount, 4);
                $cumulativeCommission = bcdiv(bcmul($accumulated, $rate, 12), '100', 4);
                $commission = bcsub($cumulativeCommission, $previousCommission, 4);
                $previousCommission = $cumulativeCommission;
            }
            $rawAmount = $amount === null ? null : ($kind === 'sale_return'
                ? bcsub((string) $item['gross_amount'], (string) $item['discount_amount'], 4)
                : bcsub((string) $item['line_total'], (string) $item['tax_amount'], 4));
            $rows[] = [
                'document_ulid' => $document->ulid,
                'line_ulid' => $line['ulid'],
                'document_number' => $document->document_number,
                'document_type' => $kind, 'date' => $date, 'revision_number' => 0,
                'salesman' => ['ulid' => $salesman->ulid, 'name' => $salesman->name],
                'customer' => $snapshot['customer']['name'] ?? $snapshot['customer_name'] ?? null,
                'product' => [
                    'ulid' => $line['product'],
                    'product_number' => $item['product']['product_number'] ?? null,
                    'name' => $item['product']['name'] ?? null,
                ],
                'base_quantity' => bcmul($line['qty'], $signed, 6),
                'line_amount_ex_tax_before_invoice_discount' => $rawAmount === null ? null : bcmul($rawAmount, $signed, 4),
                'net_sale_amount' => $amount === null ? null : bcmul($amount, $signed, 4),
                'cost_amount' => null, 'commission_percent' => $rate, 'commission_per_base_unit' => null,
                'commission_amount' => $commission === null ? null : bcmul($commission, $signed, 4),
                'commission_unavailable_reason' => $amount === null ? 'Unverified source or invoice totals.'
                    : ($rate === null ? 'No commission rate was captured when the original sale was posted.' : null),
            ];
        }
        return $rows;
    }

    private function byProduct(array $rows): array
    {
        $result = [];
        foreach ($rows as $row) {
            $key = $row['product']['ulid'];
            if (! isset($result[$key])) {
                $result[$key] = $row;
                continue;
            }
            $old = &$result[$key];
            $old['base_quantity'] = bcadd($old['base_quantity'], $row['base_quantity'], 6);
            foreach (['net_sale_amount', 'commission_amount', 'line_amount_ex_tax_before_invoice_discount'] as $field) {
                $old[$field] = $this->add($old[$field], $row[$field]);
            }
            $old['commission_unavailable_reason'] ??= $row['commission_unavailable_reason'];
            unset($old);
        }
        return $result;
    }

    private function add(?string $a, ?string $b): ?string
    {
        return $a === null || $b === null ? null : bcadd($a, $b, 4);
    }

    private function guard(int $count, int $max): void
    {
        if ($count > $max) throw new ApiException('REPORT_TOO_LARGE', 'Select a shorter date range.', 422);
    }
}
