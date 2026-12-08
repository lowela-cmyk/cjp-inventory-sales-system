<?php

namespace App\Http\Controllers;

use App\Rules\ApprovedFuelType;
use App\Services\DashboardSummaryService;
use App\Services\GarageStockService;
use App\Services\IdempotencyService;
use App\Services\PurchaseStockService;
use App\Services\RecordCodeService;
use App\Services\SaleConfirmationService;
use App\Services\SaleCorrectionService;
use App\Services\StandardSourceAssignmentService;
use App\Services\TruckAvailabilityService;
use App\Support\F1Split;
use App\Support\FilterDates;
use App\Support\TruckLabel;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use App\Support\ActivePayments;

class SalesOfficerCustomerController extends Controller
{
    public function __construct(
        private readonly SaleConfirmationService $saleConfirmationService,
        private readonly IdempotencyService $idempotencyService,
        private readonly SaleCorrectionService $saleCorrectionService,
        private readonly PurchaseStockService $purchaseStock,
        private readonly RecordCodeService $codes,
        private readonly StandardSourceAssignmentService $sourceAssignments
    ) {}

    private array $visibleSaleIds = [];

    public const PAYMENT_STATUSES = ['paid', 'unpaid', 'partially_paid'];

    public const ACCOUNT_STATUSES = ['active', 'inactive'];

    private const SALE_STATUSES = ['draft', 'confirmed', 'partially_paid', 'paid', 'unpaid', 'cancelled'];

    private const DELIVERY_STATUSES = ['pending', 'out_for_delivery', 'delivered', 'cancelled'];

    /** Methods offered for new sales and payments (Part 8 #10 removed Advance Payment). */
    private const PAYMENT_METHODS = ['cash_on_delivery', 'cheque', 'bank_transfer'];

    /** Retired methods: existing records keep and display them, but they can't be chosen again. */
    private const LEGACY_PAYMENT_METHODS = ['advance_payment'];

    /** Terms offered for new sales (Part 8 #11 removed COD). */
    private const PAYMENT_TERMS = ['installment', 'advance'];

    /** Retired terms: an existing sale keeps its value when edited. */
    private const LEGACY_PAYMENT_TERMS = ['cod'];

    /** Receivable statuses shown in the Status column (filter value => label). */
    /** Why a sale is being voided (System Analysis 4.13); "other" needs a note. */
    public const CANCEL_REASONS = [
        'wrong_customer' => 'Wrong customer',
        'wrong_quantity_or_price' => 'Wrong quantity or price',
        'wrong_fuel_type' => 'Wrong fuel type',
        'duplicate_entry' => 'Duplicate entry',
        'customer_cancelled' => 'Customer cancelled the order',
        'other' => 'Other',
    ];

    /**
     * How the order reaches the client (Part 2 revisions). Standard orders are delivered by their own truck (Delivery
     * Details) and deducted from their purchases when Delivered; Depot to Client orders ride on a lift and are
     * deducted when the lift is completed.
     */
    // Part 13: Garage to Client sells from garage stock (a lot in a garage tank) with Standard's Delivery Details.
    public const DELIVERY_TYPES = ['depot_to_client' => 'Depot to Client', 'standard' => 'Standard', 'garage_to_client' => 'Garage to Client'];

    /** Delivery statuses a Standard order can be recorded with (Delivered deducts the stock on save). */
    /**
     * Part 21 #1: only the assigned Driver moves a delivery on (DriverSaleDeliveryController). An order recorded or
     * given a source here always starts Pending; any other value is refused.
     */
    private const NEW_ORDER_DELIVERY_STATUSES = ['pending'];

    private const DRIVER_ONLY_DELIVERY_MESSAGE = 'Only the assigned driver can update the delivery status.';

    /** Part 18 #5: a Depot to Client order's Delivery Details before a lift carries it. */
    private const NOT_ON_A_LIFT = 'Not on a lift yet';

    /** Payment Status shown read-only in the sale modals, worked out from recorded payments. */
    private const PAYMENT_STATUS_LABELS = ['unpaid' => 'Unpaid', 'partially_paid' => 'Partially Paid', 'paid' => 'Paid'];

    private const RECEIVABLE_FILTER_STATUSES = ['paid' => 'Paid', 'unpaid' => 'Unpaid', 'partially_paid' => 'Partially Paid', 'cancelled' => 'Cancelled'];

    public function index(Request $request, DashboardSummaryService $dashboardSummary, string $state = 'receivables'): View
    {
        $activeTab = $state === 'customers' ? 'customers' : 'receivables';
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in($activeTab === 'customers' ? self::ACCOUNT_STATUSES : array_keys(self::RECEIVABLE_FILTER_STATUSES))],
            'delivery_status' => ['nullable', Rule::in(self::DELIVERY_STATUSES)],
            'delivery_type' => ['nullable', Rule::in(array_keys(self::DELIVERY_TYPES))],
            'fuel_type_id' => ['nullable', 'integer', Rule::exists('fuel_types', 'id')],
            'location' => ['nullable', 'string', 'max:255'],
            'payment_status' => ['nullable', Rule::in(self::PAYMENT_STATUSES)],
        ] + FilterDates::rules());
        $dates = FilterDates::range($data);

        $search = trim((string) ($data['search'] ?? ''));
        $normalizedSearch = $search === '' ? null : $search;
        // Filters belong to the tab whose toolbar submitted them; the other tab stays unfiltered.
        $filters = array_filter([
            'status' => $data['status'] ?? null,
            'payment_status' => $data['payment_status'] ?? null,
            'delivery_status' => $data['delivery_status'] ?? null,
            'delivery_type' => $data['delivery_type'] ?? null,
            'date_from' => $dates['from'],
            'date_to' => $dates['to'],
            'fuel_type_id' => $data['fuel_type_id'] ?? null,
            'location' => $data['location'] ?? null,
        ], fn (mixed $value): bool => $value !== null && $value !== '');

        return view('sales-officer.sales', [
            'activeTab' => $activeTab,
            'search' => $normalizedSearch,
            'filters' => $filters,
            'filterOptions' => [
                'receivableStatuses' => self::RECEIVABLE_FILTER_STATUSES,
                'deliveryStatuses' => collect(self::DELIVERY_STATUSES)->mapWithKeys(fn (string $status): array => [$status => $this->label($status)])->all(),
                'deliveryTypes' => self::DELIVERY_TYPES,
                'customerPaymentStatuses' => ['paid' => 'Paid', 'unpaid' => 'Unpaid', 'partially_paid' => 'Partially Paid'],
                'accountStatuses' => collect(self::ACCOUNT_STATUSES)->mapWithKeys(fn (string $status): array => [$status => $this->label($status)])->all(),
                'locations' => DB::table('customers')->whereNotNull('location')->where('location', '!=', '')->distinct()->orderBy('location')->pluck('location', 'location'),
            ],
            // The KPI cards follow the Receivables search and filters; with none set they show the overall figures.
            'summaryCards' => $activeTab === 'receivables' && ($normalizedSearch !== null || $filters !== [])
                ? $this->filteredSalesCards($dashboardSummary, $normalizedSearch, $filters)
                : $dashboardSummary->salesCards(),
            'sales' => $activeTab === 'receivables' ? $this->salesRows($normalizedSearch, perPage: \App\Support\TablePagination::size(), filters: $filters) : collect(),
            'customers' => $activeTab === 'customers' ? $this->customerRows($normalizedSearch, perPage: \App\Support\TablePagination::size(), filters: $filters) : collect(),
            'customerOptions' => $this->customerOptions($state === 'customers' ? $normalizedSearch : null),
            'fuelTypes' => $this->fuelTypeOptions(),
            'deliveryTypes' => self::DELIVERY_TYPES,
            'f1Percentages' => F1Split::PERCENTAGES,
            'f1EligibleCodes' => F1Split::ELIGIBLE_CODES,
            // Part 2 revisions: the purchases an order's fuel and its F1 portion are deducted from.
            'purchaseOptions' => $purchaseOptions = $activeTab === 'receivables' ? $this->purchaseStock->saleOptions($this->purchaseIdsOnSales()) : collect(),
            'f1PurchaseOptions' => $purchaseOptions->where('fuel_code', F1Split::F1_CODE)->values(),
            'stockHints' => $activeTab === 'receivables' ? $this->stockHints() : ['summary' => null, 'fuels' => []],
            // Part 18 add-on: the garage tanks a Garage to Client line, and an F1 portion, sell from ("tank:<id>"), and
            // the lots older open orders still sell from (kept selectable on those orders only).
            'garageTankOptions' => $garageTanks = $activeTab === 'receivables' ? app(GarageStockService::class)->tankOptions(null, $this->garageTankIdsOnSales()) : collect(),
            'f1GarageTankOptions' => $garageTanks->where('fuel_code', F1Split::F1_CODE)->values(),
            'garageOptions' => $garageOptions = $activeTab === 'receivables' ? app(GarageStockService::class)->lots(['with_empty' => true], null, $this->garageIdsOnSales() ?: [0])->values() : collect(),
            'f1GarageOptions' => $garageOptions->where('fuel_code', F1Split::F1_CODE)->values(),
            // Part 24 #1: each truck's max capacity and what it can still carry (open deliveries and fuel on it counted).
            'deliveryTrucks' => app(TruckAvailabilityService::class)->deliveryCapacities()->values(),
            'deliveryDrivers' => DB::table('users')->where('role', 'driver')->where('status', 'active')->orderBy('name')->get(['id', 'name']),
            'paymentStatuses' => self::PAYMENT_STATUSES,
            'accountStatuses' => self::ACCOUNT_STATUSES,
            'saleStatuses' => self::SALE_STATUSES,
            'editableSaleStatuses' => array_values(array_diff(self::SALE_STATUSES, ['paid', 'cancelled'])),
            'paymentMethods' => self::PAYMENT_METHODS,
            'paymentTerms' => self::PAYMENT_TERMS,
            'saleIdempotencyKey' => (string) Str::uuid(),
            // Part 19: refund forms appear only once the sale_refunds migration has run.
            'refundsEnabled' => Schema::hasTable('sale_refunds'),
        ]);
    }

    public function storePayment(Request $request, int $sale): RedirectResponse
    {
        $data = $this->validatedPaymentData($request);
        $token = (string) $data['idempotency_key'];
        $sessionKey = 'payments.created.'.$token;

        if ($request->session()->has($sessionKey)) {
            return redirect()
                ->route($this->salesRedirectRoute($request))
                ->with('status', 'Payment record was already submitted.');
        }

        try {
            $idempotency = $this->idempotencyService->run(
                $token,
                'payments.store',
                (int) $request->user()->id,
                function () use ($request, $sale, $data): array {
                    $saleRow = DB::table('sales')
                        ->join('customers', 'customers.id', '=', 'sales.customer_id')
                        ->leftJoin('receivables', 'receivables.sale_id', '=', 'sales.id')
                        ->where('sales.id', $sale)
                        ->whereNull('sales.deleted_at')
                        ->whereNotIn('sales.status', ['draft', 'cancelled'])
                        ->lockForUpdate()
                        ->first([
                            'sales.id',
                            'sales.sale_code',
                            'sales.customer_id',
                            'sales.status',
                            'receivables.due_date',
                            'customers.status as customer_status',
                        ]);

                    if (! $saleRow || $saleRow->customer_status !== 'active') {
                        throw new \RuntimeException('The selected sale is not eligible for payment.');
                    }

                    DB::table('payments')
                        ->where('sale_id', $saleRow->id)
                        ->lockForUpdate()
                        ->get(['id']);

                    $saleTotal = $this->saleTotalForUpdate((int) $saleRow->id);
                    $previousPaid = $this->paidTotalForSale((int) $saleRow->id);
                    $amount = round((float) $data['amount'], 2);
                    $remaining = round($saleTotal - $previousPaid, 2);

                    if ($saleTotal <= 0) {
                        throw new \RuntimeException('The selected sale has no billable items.');
                    }

                    if ($remaining <= 0) {
                        throw new \RuntimeException('The selected sale is already fully paid.');
                    }

                    if ($amount > $remaining) {
                        throw ValidationException::withMessages([
                            'amount' => 'Amount paid cannot exceed the remaining balance of PHP '.number_format($remaining, 2).'.',
                        ]);
                    }

                    $paymentSchedule = null;

                    if (! empty($data['payment_schedule_id'])) {
                        $paymentSchedule = $this->paymentScheduleForUpdate((int) $data['payment_schedule_id'], (int) $saleRow->id);

                        if (! $paymentSchedule) {
                            throw new \RuntimeException('The selected installment schedule does not belong to this sale.');
                        }

                        $schedulePaid = $this->paidTotalForSchedule((int) $paymentSchedule->id);
                        $scheduleRemaining = round((float) $paymentSchedule->amount_due - $schedulePaid, 2);

                        if ($scheduleRemaining <= 0) {
                            throw new \RuntimeException('The selected installment is already fully paid.');
                        }

                        if ($amount > $scheduleRemaining) {
                            throw ValidationException::withMessages([
                                'amount' => 'Amount paid cannot exceed the selected installment balance of PHP '.number_format($scheduleRemaining, 2).'.',
                            ]);
                        }
                    }

                    $referenceNumber = isset($data['reference_number']) && trim((string) $data['reference_number']) !== ''
                        ? trim((string) $data['reference_number'])
                        : null;

                    return $this->recordPayment(
                        (int) $saleRow->id,
                        $paymentSchedule?->id ? (int) $paymentSchedule->id : null,
                        (string) $data['payment_date'],
                        $amount,
                        (string) $data['method'],
                        $referenceNumber,
                        $data['remarks'] ?? null,
                        (int) $request->user()->id
                    );
                }
            );
        } catch (\RuntimeException $e) {
            return back()
                ->withInput()
                ->withErrors(['payment' => $e->getMessage()]);
        }

        if ($idempotency['duplicate']) {
            return redirect()
                ->route($this->salesRedirectRoute($request))
                ->with('status', 'Payment record was already submitted.');
        }

        $request->session()->put($sessionKey, $idempotency['response_reference']);
        $this->markUpdatedBy($sale, $request);

        return redirect()
            ->route($this->salesRedirectRoute($request))
            ->with('payment_sale_id', $sale)
            ->with('status', 'Payment record '.$idempotency['response_reference'].' recorded successfully.');
    }

    /**
     * Admin only: void a recorded payment. The payment stays in the table and the history; it stops counting toward
     * totals, balances and statuses, and who voided it, when and why are recorded.
     */
    public function voidPayment(Request $request, int $sale, int $payment): RedirectResponse
    {
        $data = $request->validate(['void_reason' => ['required', 'string', 'min:5', 'max:500']], [], ['void_reason' => 'void reason']);
        try {
            app(\App\Services\PaymentVoidService::class)->void($payment, (int) $request->user()->id, $data['void_reason'], $sale);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->with('payment_sale_id', $sale);
        }
        $code = DB::table('payments')->where('id', $payment)->value('payment_code');

        return redirect()->route($this->salesRedirectRoute($request))
            ->with('payment_sale_id', $sale)
            ->with('status', 'Payment '.$code.' voided. It stays in the payment history and no longer counts toward the balance.');
    }

    public function storeRefund(Request $request, int $sale): RedirectResponse
    {
        if (! Schema::hasTable('sale_refunds')) {
            return back()->withErrors(['refund' => 'Refund support is not installed yet. Apply the pending database migration before recording refunds.']);
        }
        $data = $this->validatedRefundData($request, $sale);
        $token = $data['idempotency_key'] ?? null;
        try {
            $write = function () use ($sale, $data, $request): array {
                return DB::transaction(function () use ($sale, $data, $request): array {
                    $this->assertRefundable($sale, null, (float) $data['amount']);
                    $refundId = DB::table('sale_refunds')->insertGetId([
                        'sale_id' => $sale, 'amount' => round((float) $data['amount'], 2), 'refund_date' => $data['refund_date'],
                        'method' => $data['method'], 'reference_number' => $this->blankToNull($data['reference_number'] ?? null),
                        'remarks' => $this->blankToNull($data['remarks'] ?? null), 'recorded_by' => $request->user()->id,
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                    $this->logRefundChanges($sale, $refundId, null, $data, (int) $request->user()->id);
                    return ['reference_id' => $refundId, 'response_reference' => 'REFUND-'.$refundId];
                });
            };
            $idempotency = $token
                ? $this->idempotencyService->run($token, 'sales.refunds.store', (int) $request->user()->id, $write)
                : $write();
        } catch (ValidationException $e) { return back()->withErrors($e->errors())->withInput(); }
        return redirect()->route($this->salesRedirectRoute($request))->with('status', (($idempotency['duplicate'] ?? false) ? 'Refund record was already submitted.' : 'Refund recorded successfully.'));
    }

    public function updateRefund(Request $request, int $sale, int $refund): RedirectResponse
    {
        if (! Schema::hasTable('sale_refunds')) {
            return back()->withErrors(['refund' => 'Refund support is not installed yet. Apply the pending database migration before editing refunds.']);
        }
        $data = $this->validatedRefundData($request, $sale);
        try {
            DB::transaction(function () use ($sale, $refund, $data, $request): void {
                $row = DB::table('sale_refunds')->where('id', $refund)->where('sale_id', $sale)->lockForUpdate()->first();
                abort_unless($row !== null, 404);
                $this->assertRefundable($sale, $refund, (float) $data['amount']);
                $this->logRefundChanges($sale, $refund, $row, $data, (int) $request->user()->id);
                DB::table('sale_refunds')->where('id', $refund)->update([
                    'amount' => round((float) $data['amount'], 2), 'refund_date' => $data['refund_date'], 'method' => $data['method'],
                    'reference_number' => $this->blankToNull($data['reference_number'] ?? null), 'remarks' => $this->blankToNull($data['remarks'] ?? null),
                    'recorded_by' => $request->user()->id, 'updated_at' => now(),
                ]);
            });
        } catch (ValidationException $e) { return back()->withErrors($e->errors())->withInput(); }
        return redirect()->route($this->salesRedirectRoute($request))->with('status', 'Refund updated successfully.');
    }

    /**
     * Part 19: the method is one of the payment methods (stored as its value, e.g. bank_transfer), and a refund is dated
     * no later than today and no earlier than the first payment it gives back.
     */
    private function validatedRefundData(Request $request, int $sale): array
    {
        $firstPayment = ActivePayments::query()->where('sale_id', $sale)->min('payment_date');

        return $request->validate([
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999999.99'],
            'refund_date' => array_merge(['required', 'date', 'before_or_equal:today'], $firstPayment ? ['after_or_equal:'.date('Y-m-d', strtotime((string) $firstPayment))] : []),
            'method' => ['required', Rule::in(self::PAYMENT_METHODS)],
            'reference_number' => ['nullable', 'string', 'max:100'],
            'remarks' => ['nullable', 'string', 'max:1000'],
            'idempotency_key' => ['nullable', 'uuid'],
        ]);
    }

    /**
     * Part 19: field-level audit of a refund (old and new values) in sale_change_logs, when that table is installed.
     *
     * @param  array<string, mixed>  $data
     */
    private function logRefundChanges(int $sale, int $refundId, ?object $before, array $data, int $userId): void
    {
        if (! Schema::hasTable('sale_change_logs')) {
            return;
        }

        $after = [
            'amount' => number_format((float) $data['amount'], 2, '.', ''),
            'refund_date' => (string) $data['refund_date'],
            'method' => (string) $data['method'],
            'reference_number' => (string) ($this->blankToNull($data['reference_number'] ?? null) ?? ''),
            'remarks' => (string) ($this->blankToNull($data['remarks'] ?? null) ?? ''),
        ];
        foreach ($after as $field => $new) {
            $old = $before ? (string) ($before->{$field} ?? '') : '';
            if ($field === 'refund_date' && $old !== '') {
                $old = date('Y-m-d', strtotime($old));
            }
            $this->insertSaleChangeLog($sale, 'refunds.'.$refundId.'.'.$field, $old, $new, $userId);
        }
    }

    private function assertRefundable(int $sale, ?int $refundId, float $amount): void
    {
        $saleRow = DB::table('sales')->where('id', $sale)->where('status', 'cancelled')->whereNull('deleted_at')->first(['id']);
        abort_unless($saleRow !== null, 404);
        $paid = (float) ActivePayments::query()->where('sale_id', $sale)->sum('amount');
        $refunded = (float) DB::table('sale_refunds')->where('sale_id', $sale)->when($refundId, fn (Builder $q) => $q->where('id', '!=', $refundId))->sum('amount');
        if (round($refunded + $amount, 2) > round($paid, 2)) {
            throw ValidationException::withMessages(['amount' => 'Refund cannot exceed the customer refund balance of PHP '.number_format(max(0, $paid - $refunded), 2).'.']);
        }
    }

    public function assignSource(Request $request, int $sale): RedirectResponse
    {
        $garage = $request->input('source_type') === 'garage_tank';
        // Part 18 #3: a garage source makes the order Garage to Client, so its Delivery Details are asked in the same
        // step. Part 18 add-on: the garage source is a tank (its mixed fuel at its average cost), never a lot.
        $data = $request->validate([
            'source_type' => ['required', Rule::in(['scheduled_lift', 'truck', 'garage_tank'])],
            'source_id' => ['required', 'integer'],
            'delivery_truck_id' => $garage ? ['required', 'integer', Rule::exists('trucks', 'id')] : ['exclude'],
            'delivery_driver_user_id' => $garage ? ['required', 'integer', Rule::exists('users', 'id')->where(fn (Builder $query): Builder => $query->where('role', 'driver'))] : ['exclude'],
            'delivery_date' => $garage ? ['required', 'date'] : ['exclude'],
            'delivery_status' => $garage ? ['nullable', Rule::in(self::NEW_ORDER_DELIVERY_STATUSES)] : ['exclude'],
        ], ['delivery_status.in' => self::DRIVER_ONLY_DELIVERY_MESSAGE], [
            'delivery_truck_id' => 'truck',
            'delivery_driver_user_id' => 'driver',
            'delivery_date' => 'delivery date',
        ]);

        try {
            $this->sourceAssignments->assign($sale, (string) $data['source_type'], (int) $data['source_id'], (int) $request->user()->id, $garage ? [
                'delivery_truck_id' => (int) $data['delivery_truck_id'],
                'delivery_driver_user_id' => (int) $data['delivery_driver_user_id'],
                'delivery_date' => $data['delivery_date'],
            ] : []);
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors())->withInput();
        }

        return redirect()->route($this->salesRedirectRoute($request))->with('status', 'The Standard order source was assigned successfully.');
    }

    /**
     * Part 24 #2: the Delivery Status of a Garage to Client order is updated from Sales with a dropdown (Pending, Out
     * for Delivery, Delivered), by Admin or a Sales Officer; the assigned driver keeps their own Update Delivery. The
     * change runs through SaleConfirmationService like the driver's: Delivered releases the order from its garage tank
     * (Stock Out) exactly once and is final; Cancelled stays the Cancel Sale action. Other delivery types keep their
     * own flows (Depot to Client follows its lift; Standard gets a source first).
     */
    public function updateGarageDeliveryStatus(Request $request, int $sale): RedirectResponse
    {
        $row = DB::table('sales')->where('id', $sale)->whereNull('deleted_at')->first(['id', 'sale_code', 'delivery_type', 'delivery_status', 'status']);
        abort_unless((bool) $row, 404);
        $keep = ['edit_sale_id' => $sale];

        if ($row->delivery_type !== 'garage_to_client') {
            return back()->withErrors(['garage_delivery_status' => 'Only a Garage to Client order\'s delivery status is updated here.'])->withInput($keep);
        }

        $data = $request->validate([
            'garage_delivery_status' => ['required', Rule::in(\App\Services\DriverSaleDeliveryService::STATUSES)],
            'idempotency_key' => ['nullable', 'uuid'],
        ], [], ['garage_delivery_status' => 'delivery status']);
        $status = (string) $data['garage_delivery_status'];

        $write = function () use ($sale, $status, $request): array {
            // Checked here, so a resent request (same key) is answered as already saved instead.
            if ($status === DB::table('sales')->where('id', $sale)->value('delivery_status')) {
                throw new \RuntimeException('The order is already '.$this->label($status).'.');
            }
            $this->saleConfirmationService->updateDeliveryStatus($sale, $status, (int) $request->user()->id);
            $this->markUpdatedBy($sale, $request);

            return ['reference_id' => $sale];
        };

        try {
            $result = ($data['idempotency_key'] ?? null)
                ? $this->idempotencyService->run((string) $data['idempotency_key'], 'sales.garage-delivery', (int) $request->user()->id, $write)
                : $write();
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors())->withInput($keep);
        } catch (\RuntimeException $exception) {
            return back()->withErrors(['garage_delivery_status' => $exception->getMessage()])->withInput($keep);
        }

        return redirect()
            ->route($this->salesRedirectRoute($request))
            ->with('status', ($result['duplicate'] ?? false)
                ? 'This delivery update was already saved.'
                : 'Delivery status of '.$row->sale_code.' updated to '.$this->label($status).'.');
    }

    public function storeSale(Request $request): RedirectResponse
    {
        $data = $this->validatedSaleData($request);
        $token = (string) $data['idempotency_key'];
        $sessionKey = 'sales.created.'.$token;

        if ($request->session()->has($sessionKey)) {
            return redirect()
                ->route($this->salesRedirectRoute($request))
                ->with('status', 'Sale record was already submitted.');
        }

        $requestedStatus = $data['status'] ?? 'confirmed';
        $items = $this->normalizedSaleItems($data);
        $this->assertDistinctSources($items, (string) $data['delivery_type']);
        $saleTotal = 0.0;
        foreach ($items as $item) {
            $lineTotal = (float) $item['line_total'];
            if ($lineTotal > 999999999999.99) {
                return back()
                    ->withErrors(['quantity_liters' => 'Calculated line total exceeds allowed limit.'])
                    ->withInput();
            }
            $saleTotal += $lineTotal;
        }

        $initialAmountPaid = round((float) ($data['amount_paid'] ?? 0), 2);
        if ($initialAmountPaid > round($saleTotal, 2)) {
            return back()
                ->withErrors(['amount_paid' => 'Amount paid cannot exceed the sale total.'])
                ->withInput();
        }

        if ($initialAmountPaid > 0 && in_array($requestedStatus, ['draft', 'cancelled'], true)) {
            return back()
                ->withErrors(['amount_paid' => 'Amount paid can only be recorded for a confirmed sale.'])
                ->withInput();
        }

        $initialReference = $this->blankToNull($data['payment_reference_number'] ?? null);
        if ($initialAmountPaid > 0 && $initialReference === null && in_array($data['payment_method'], ['cheque', 'bank_transfer'], true)) {
            return back()
                ->withErrors(['payment_reference_number' => 'Enter the cheque or bank reference number for this payment.'])
                ->withInput();
        }

        try {
            $idempotency = $this->idempotencyService->run(
                $token,
                'sales.store',
                (int) $request->user()->id,
                function () use ($request, $data, $items, $requestedStatus, $initialAmountPaid, $initialReference): array {
                    return $this->idempotencyService->retryOnCollision('sale_code', function () use ($request, $data, $items, $requestedStatus, $initialAmountPaid, $initialReference): array {
                        $saleCode = $this->saleCode($items);
                        // Part 24 #1: the delivery truck must have room for the whole order (row-locked check).
                        if (! empty($data['delivery_truck_id'])) {
                            app(TruckAvailabilityService::class)->assertDeliveryFits((int) $data['delivery_truck_id'], round((float) collect($items)->sum('quantity_liters'), 2));
                        }

                        $saleId = DB::table('sales')->insertGetId([
                            'sale_code' => $saleCode,
                            'sales_order_number' => $this->blankToNull($data['sales_order_number'] ?? null),
                            'delivery_type' => $data['delivery_type'],
                            'customer_id' => $data['customer_id'],
                            'sale_date' => $data['sale_date'],
                            'payment_method' => $data['payment_method'],
                            'payment_terms' => $data['payment_terms'] ?? $this->defaultPaymentTerms($data['payment_method']),
                            'status' => $requestedStatus === 'cancelled' ? 'cancelled' : 'draft',
                            'delivery_status' => $requestedStatus === 'cancelled' ? 'cancelled' : 'pending',
                            // Standard orders: Delivery Details (Depot to Client orders take them from their lift).
                            'delivery_truck_id' => $data['delivery_truck_id'] ?? null,
                            'delivery_driver_user_id' => $data['delivery_driver_user_id'] ?? null,
                            'delivery_date' => $data['delivery_date'] ?? null,
                            'created_by' => $request->user()->id,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);

                        $this->assertPurchaseStock($items, (string) $data['delivery_type']);
                        $now = now();
                        foreach ($items as $item) {
                            DB::table('sale_items')->insertGetId($this->saleItemRow($saleId, $item, $now));
                        }

                        DB::table('receivables')->insert([
                            'sale_id' => $saleId,
                            'due_date' => $data['due_date'] ?? null,
                            'status' => 'unpaid',
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);

                        if (! in_array($requestedStatus, ['draft', 'cancelled'], true)) {
                            $this->saleConfirmationService->confirm((int) $saleId, (int) $request->user()->id);
                        }

                        if ($initialAmountPaid > 0) {
                            $this->recordPayment(
                                (int) $saleId,
                                null,
                                (string) ($data['payment_date'] ?? $data['sale_date']),
                                $initialAmountPaid,
                                (string) $data['payment_method'],
                                $initialReference,
                                $this->blankToNull($data['payment_remarks'] ?? null) ?? 'Initial payment recorded with sale',
                                (int) $request->user()->id
                            );
                        }

                        return [
                            'reference_id' => $saleId,
                            'response_reference' => $saleCode,
                        ];
                    });
                }
            );
        } catch (QueryException $exception) {
            // Caught before RuntimeException (its parent), so a database error never shows its SQL to the user.
            // Part 23 #9: name the actual problem and log the error (it used to be swallowed silently).
            return back()
                ->withInput()
                ->withErrors(['sale' => $this->saleSaveErrorMessage($exception, $data)]);
        } catch (\RuntimeException $exception) {
            return back()
                ->withInput()
                ->withErrors(['sale' => $exception->getMessage()]);
        }

        if ($idempotency['duplicate']) {
            return redirect()
                ->route($this->salesRedirectRoute($request))
                ->with('status', 'Sale record was already submitted.');
        }

        $request->session()->put($sessionKey, $idempotency['response_reference']);

        return redirect()
            ->route($this->salesRedirectRoute($request))
            ->with('status', 'Sale record '.$idempotency['response_reference'].' created successfully.');
    }

    public function updateSale(Request $request, int $sale): RedirectResponse
    {
        $data = $this->validatedSaleData($request, $sale);
        $row = $this->saleForUpdate($sale);

        abort_unless($row !== null, 404);

        if ($row->status === 'cancelled') {
            return back()->withErrors(['sale' => 'Cancelled sales are read-only and remain available for audit history.']);
        }

        if ($row->delivery_status === 'delivered' && ($locked = $this->deliveredSaleChanges($row, $data)) !== []) {
            throw ValidationException::withMessages($locked);
        }

        $hasDependencies = $this->hasSaleDependentActivity($sale);
        // Once payments exist the status is derived from them (Unpaid / Partially Paid / Paid), so the
        // edit form cannot change it; this keeps fully paid sales editable (order no., due date, etc.).
        $requestedStatus = $this->paidTotalForSale($sale) > 0
            ? $row->status
            : ($data['status'] ?? $row->status);

        if ($requestedStatus === 'cancelled') {
            return back()
                ->withInput()
                ->withErrors(['sale' => 'Sales cannot be cancelled through edit. Use the cancel sale action instead.']);
        }

        if ($hasDependencies) {
            // Order lines sent with the form are checked as a Part 19 correction (lineCorrection) in the transaction.
            if ($row->delivery_status !== 'delivered' && empty($data['items']) && $this->changesProtectedSaleFields($row, $data)) {
                return back()
                    ->withInput()
                    ->withErrors(['sale' => 'This sale already has payment, stock-out, inventory release, or haul activity, so its customer and date cannot be changed.']);
            }

            if (in_array($requestedStatus, ['draft', 'cancelled'], true)) {
                return back()
                    ->withInput()
                    ->withErrors(['sale' => 'This sale already has dependent activity and cannot be changed to draft or cancelled.']);
            }
        }

        $saleTotalBefore = $this->saleTotalForUpdate($sale);
        $paidTotalBefore = $this->paidTotalForSale($sale);
        if ($saleTotalBefore > 0 && $paidTotalBefore >= $saleTotalBefore && $requestedStatus !== 'paid') {
            return back()
                ->withInput()
                ->withErrors(['sale' => 'A paid sale cannot be changed to a non-paid status.']);
        }

        $items = $this->normalizedSaleItems($data, $sale);
        foreach ($items as $item) {
            if ((float) $item['line_total'] > 999999999999.99) {
                return back()
                    ->withInput()
                    ->withErrors(['quantity_liters' => 'Calculated line total exceeds allowed limit.']);
            }
        }

        $beforeSale = DB::table('sales')->where('id', $sale)->first(['sales_order_number', 'customer_id', 'sale_date', 'payment_method', 'payment_terms']);
        $beforeDueDate = DB::table('receivables')->where('sale_id', $sale)->value('due_date');
        $beforeItems = DB::table('sale_items')->where('sale_id', $sale)->orderBy('id')->get(['purchase_item_id', 'f1_purchase_item_id', 'quantity_liters', 'unit_price', 'f1_percentage', 'f1_unit_price']);

        try {
            $newCode = null;
            $saleUpdate = [
                'sales_order_number' => $this->blankToNull($data['sales_order_number'] ?? null),
                'customer_id' => $data['customer_id'],
                'sale_date' => $data['sale_date'],
                'payment_method' => $data['payment_method'],
                'payment_terms' => $data['payment_terms'] ?? $this->defaultPaymentTerms($data['payment_method']),
                'updated_at' => now(),
            ];
            if (Schema::hasColumn('sales', 'updated_by')) {
                $saleUpdate['updated_by'] = $request->user()->id;
            }
            if ($data['delivery_type'] !== 'depot_to_client' && $row->delivery_status !== 'delivered') {
                $saleUpdate += [
                    // Standard orders: Delivery Details stay editable until the order is Delivered.
                    'delivery_truck_id' => $data['delivery_truck_id'] ?? null,
                    'delivery_driver_user_id' => $data['delivery_driver_user_id'] ?? null,
                    'delivery_date' => $data['delivery_date'] ?? null,
                ];
            }
            DB::transaction(function () use ($sale, $row, $data, $items, $beforeSale, $beforeDueDate, $beforeItems, $hasDependencies, $request, $requestedStatus, $saleUpdate, &$newCode): void {

                DB::table('sales')
                    ->where('id', $sale)
                    ->update($saleUpdate);

                if ($row->delivery_status !== 'delivered' && ! $hasDependencies && $items !== [] && $this->changesProtectedSaleFields($row, $data)) {
                    $firstFuelBefore = (int) DB::table('sale_items')->where('sale_id', $sale)->orderBy('id')->value('fuel_type_id');
                    $ownLots = $this->garageLotIdsOfSale($sale);
                    DB::table('sale_items')->where('sale_id', $sale)->delete();
                    // Checked after the old lines are gone, so this sale's own reservation is not counted twice.
                    $this->assertPurchaseStock($items, (string) $data['delivery_type'], $ownLots);

                    $now = now();
                    foreach ($items as $item) {
                        DB::table('sale_items')->insert($this->saleItemRow($sale, $item, $now));
                    }

                    // Part 15 #6: nothing depends on the sale yet, so a new first-line fuel gives it the next ID of that fuel.
                    $firstFuel = (int) ($items[0]['fuel_type_id'] ?? 0);
                    if ($firstFuel > 0 && $firstFuel !== $firstFuelBefore) {
                        $newCode = $this->codes->recode(RecordCodeService::SALE, 'sale', $sale, $firstFuel);
                    }
                } elseif (($hasDependencies || $row->delivery_status === 'delivered') && $items !== [] && $this->changesProtectedSaleFields($row, $data)) {
                    // Part 19: payments, deliveries and lifts stay as recorded; only the lines' figures are corrected.
                    foreach ($this->lineCorrection($row, $data, $items) as $itemId => $values) {
                        DB::table('sale_items')->where('id', $itemId)->update($values + ['updated_at' => now()]);
                    }
                }

                // Part 24 #1: a new truck, or a new quantity on the truck, must still fit (this order's own liters are
                // left out of the truck's load). An unchanged assignment is not re-checked.
                $truckId = $saleUpdate['delivery_truck_id'] ?? null;
                if ($truckId) {
                    $openLiters = round((float) DB::table('sale_items')->where('sale_id', $sale)->selectRaw('COALESCE(SUM(CASE WHEN quantity_liters > fulfilled_quantity_liters THEN quantity_liters - fulfilled_quantity_liters ELSE 0 END), 0) as liters')->value('liters'), 2);
                    $litersBefore = round((float) $beforeItems->sum('quantity_liters'), 2);
                    $litersAfter = round((float) DB::table('sale_items')->where('sale_id', $sale)->sum('quantity_liters'), 2);
                    if ((int) $truckId !== (int) $row->delivery_truck_id || $litersAfter !== $litersBefore) {
                        app(TruckAvailabilityService::class)->assertDeliveryFits((int) $truckId, $openLiters, $sale);
                    }
                }

                if (isset($data['due_date'])) {
                    DB::table('receivables')
                        ->where('sale_id', $sale)
                        ->update([
                            'due_date' => $data['due_date'],
                            'updated_at' => now(),
                        ]);
                }

                if ($row->status === 'draft' && $requestedStatus !== 'draft') {
                    $this->saleConfirmationService->confirm($sale, (int) $request->user()->id);
                } else {
                    // Here a draft sale was asked to stay a draft (the branch above handles leaving draft).
                    if ($row->status === 'draft') {
                        DB::table('sales')->where('id', $sale)->update(['status' => 'draft', 'updated_at' => now()]);
                    }
                    $this->saleConfirmationService->reconcile($sale);
                }

                $this->recordSaleChangeLog($sale, $beforeSale, $beforeDueDate, $beforeItems, $request->user()->id);
            });
        } catch (\RuntimeException $exception) {
            return back()
                ->withInput()
                ->withErrors(['sale' => $exception->getMessage()]);
        }

        return redirect()
            ->route($this->salesRedirectRoute($request))
            ->with('status', 'Sale record updated successfully.'.($newCode ? ' New Order ID: '.$newCode.'.' : ''));
    }

    /** Record field-level before/after values for editable sale corrections. */
    private function recordSaleChangeLog(int $saleId, ?object $beforeSale, mixed $beforeDueDate, Collection $beforeItems, int $userId): void
    {
        if (! Schema::hasTable('sale_change_logs') || ! $beforeSale) {
            return;
        }

        $afterSale = DB::table('sales')->where('id', $saleId)->first(['sales_order_number', 'customer_id', 'sale_date', 'payment_method', 'payment_terms']);
        foreach (['sales_order_number', 'customer_id', 'sale_date', 'payment_method', 'payment_terms'] as $field) {
            $old = (string) ($beforeSale->{$field} ?? '');
            $new = (string) ($afterSale->{$field} ?? '');
            if ($old !== $new) {
                $this->insertSaleChangeLog($saleId, $field, $old, $new, $userId);
            }
        }
        $afterDueDate = DB::table('receivables')->where('sale_id', $saleId)->value('due_date');
        if ((string) ($beforeDueDate ?? '') !== (string) ($afterDueDate ?? '')) {
            $this->insertSaleChangeLog($saleId, 'due_date', (string) ($beforeDueDate ?? ''), (string) ($afterDueDate ?? ''), $userId);
        }

        $afterItems = DB::table('sale_items')->where('sale_id', $saleId)->orderBy('id')->get(['purchase_item_id', 'f1_purchase_item_id', 'quantity_liters', 'unit_price', 'f1_percentage', 'f1_unit_price']);
        $fields = ['purchase_item_id', 'f1_purchase_item_id', 'quantity_liters', 'unit_price', 'f1_percentage', 'f1_unit_price'];
        $itemCount = max($beforeItems->count(), $afterItems->count());
        for ($index = 0; $index < $itemCount; $index++) {
            $oldItem = $beforeItems->get($index);
            $newItem = $afterItems->get($index);
            foreach ($fields as $field) {
                $old = (string) ($oldItem->{$field} ?? '');
                $new = (string) ($newItem->{$field} ?? '');
                if (is_numeric($old) && is_numeric($new) ? (float) $old !== (float) $new : $old !== $new) {
                    $this->insertSaleChangeLog($saleId, 'items.'.$index.'.'.$field, $old, $new, $userId);
                }
            }
        }
    }

    private function insertSaleChangeLog(int $saleId, string $field, string $old, string $new, int $userId): void
    {
        $normalize = fn (string $value): string => is_numeric($value) ? (string) (0 + $value) : $value;
        [$old, $new] = [$normalize($old), $normalize($new)];
        if ($old === $new) {
            return;
        }

        $row = [
            'sale_id' => $saleId, 'field' => $field, 'old_value' => $old === '' ? null : $old, 'new_value' => $new === '' ? null : $new,
            'changed_by' => $userId, 'created_at' => now(), 'updated_at' => now(),
        ];
        if (Schema::hasColumn('sale_change_logs', 'sale_code')) {
            $row['sale_code'] = DB::table('sales')->where('id', $saleId)->value('sale_code');
        }

        DB::table('sale_change_logs')->insert($row);
    }

    /**
     * Part 17 #4 (replaces Part 11's Delete of delivered orders): a Delivered order's fuel already left stock (Stock
     * Out), so it can no longer be deleted. Orders that are not delivered yet are taken back with Cancel Sale (voided
     * with a reason, history kept; an untouched draft is removed), so this endpoint refuses every request.
     */
    public function destroySale(Request $request, int $sale): RedirectResponse
    {
        abort_unless($request->user()?->role === 'admin', 403, 'Only admin users can delete orders.');
        $row = DB::table('sales')->where('id', $sale)->whereNull('deleted_at')->first(['sale_code', 'delivery_status']);
        abort_unless($row !== null, 404);

        return back()->withErrors(['sale' => $row->delivery_status === 'delivered'
            ? $row->sale_code.' is Delivered: its fuel was already deducted from stock (Stock Out), so it cannot be deleted.'
            : $row->sale_code.' is not delivered: use Cancel Sale in its View instead.']);
    }

    public function cancelSale(Request $request, int $sale): RedirectResponse
    {
        // An untouched draft is deleted outright; anything else is voided and must say why.
        $reason = null;
        if ($this->saleCorrectionService->correctionMode($sale) === 'cancel') {
            $data = $request->validate([
                'cancel_reason' => ['required', Rule::in(array_keys(self::CANCEL_REASONS))],
                'cancel_note' => ['nullable', 'required_if:cancel_reason,other', 'string', 'max:400'],
            ], [
                'cancel_reason.required' => 'Select why this sale is being cancelled.',
                'cancel_note.required_if' => 'Describe the reason when "Other" is selected.',
            ]);
            $note = trim((string) ($data['cancel_note'] ?? ''));
            $reason = self::CANCEL_REASONS[$data['cancel_reason']].($note !== '' ? ' — '.$note : '');
        }

        try {
            $result = $this->saleCorrectionService->correct(
                $sale,
                (int) $request->user()->id,
                $reason
            );
        } catch (\RuntimeException $exception) {
            if ($exception->getMessage() === 'Sale record not found.') {
                abort(404);
            }

            return back()->withErrors(['sale' => $exception->getMessage()]);
        }
        $this->markUpdatedBy($sale, $request);

        return redirect()
            ->route($this->salesRedirectRoute($request))
            ->with('status', $result === 'deleted'
                ? 'Untouched draft sale deleted successfully.'
                : 'Sale cancelled successfully. Related financial and inventory history was preserved and reconciled.');
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validatedCustomerData($request);

        try {
            DB::table('customers')->insert([
                'customer_code' => $this->nextCustomerCode(),
                'name' => $data['name'] ?? '',
                'company_name' => $data['company_name'],
                'location' => $data['location'] ?? null,
                'phone' => $data['phone'] ?? null,
                'bank_name' => $this->blankToNull($data['bank_name'] ?? null),
                'payment_status' => $data['payment_status'],
                'status' => $data['status'],
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (QueryException) {
            return back()
                ->withInput()
                ->withErrors(['company_name' => 'Customer record could not be saved. Please review the customer details and try again.']);
        }

        return redirect()->route($this->customersRedirectRoute(request()))
            ->with('status', 'Customer record created successfully.');
    }

    public function update(Request $request, int $customer): RedirectResponse
    {
        abort_unless(DB::table('customers')->where('id', $customer)->exists(), 404);

        $data = $this->validatedCustomerData($request, $customer);

        try {
            DB::table('customers')
                ->where('id', $customer)
                ->update([
                    // An explicitly blank name clears the contact; an omitted field preserves it.
                    ...(array_key_exists('name', $data) ? ['name' => $data['name'] ?? ''] : []),
                    'company_name' => $data['company_name'],
                    'location' => $data['location'] ?? null,
                    'phone' => $data['phone'] ?? null,
                    'bank_name' => $this->blankToNull($data['bank_name'] ?? null),
                    'payment_status' => $data['payment_status'],
                    'status' => $data['status'],
                    'updated_at' => now(),
                ]);
        } catch (QueryException) {
            return back()
                ->withInput()
                ->withErrors(['company_name' => 'Customer record could not be updated. Please review the customer details and try again.']);
        }

        return redirect()->route($this->customersRedirectRoute(request()))
            ->with('status', 'Customer record updated successfully.');
    }

    public function deactivate(int $customer): RedirectResponse
    {
        abort_unless(DB::table('customers')->where('id', $customer)->exists(), 404);

        try {
            DB::table('customers')
                ->where('id', $customer)
                ->update([
                    'status' => 'inactive',
                    'updated_at' => now(),
                ]);
        } catch (QueryException) {
            return back()
                ->withErrors(['customer' => 'Customer record could not be deactivated. Please try again.']);
        }

        return redirect()->route($this->customersRedirectRoute(request()))
            ->with('status', 'Customer record deactivated successfully.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedCustomerData(Request $request, ?int $customerId = null): array
    {
        return $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'company_name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('customers', 'company_name')->ignore($customerId),
            ],
            'location' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30', 'regex:/^[0-9+()\\-\\s]+$/'],
            'bank_name' => ['nullable', 'string', 'max:255'],
            'payment_status' => ['required', Rule::in(self::PAYMENT_STATUSES)],
            'status' => ['required', Rule::in(self::ACCOUNT_STATUSES)],
        ]);
    }

    /**
     * @param  array{status?: string, payment_status?: string, location?: string}  $filters
     */
    private function customerRows(?string $search, ?int $perPage = 25, array $filters = [])
    {
        $query = DB::table('customers')
            ->when($filters['payment_status'] ?? null, fn (Builder $query, string $status) => \App\Support\CustomerPaymentStatus::filter($query, $status))
            ->when($filters['status'] ?? null, fn (Builder $query, string $status): Builder => $query->where('status', $status))
            ->when($filters['location'] ?? null, fn (Builder $query, string $location): Builder => $query->where('location', $location))
            ->when($search, fn (Builder $query): Builder => $this->search($query, $search, [
                'customer_code',
                'name',
                'company_name',
                'location',
                'email',
                'phone',
                'bank_name',
                'payment_status',
                'status',
            ]))
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        $columns = [
            'id',
            'customer_code',
            'name',
            'company_name',
            'location',
            'email',
            'phone',
            'bank_name',
            'payment_status',
            'status',
            'created_at',
            'updated_at',
        ];

        \App\Support\TableSort::apply($query, ['date' => 'created_at', 'code' => 'customer_code', 'name' => 'name', 'company' => 'company_name', 'location' => 'location'], 'date', 'id');
        $paginator = null;
        if ($perPage !== null) {
            $paginator = $query->paginate($perPage, $columns, 'customers_page')->withQueryString();
            $rows = $paginator->getCollection();
        } else {
            $rows = $query->get($columns);
        }

        // Empty ids are dropped before the cast, so the list stays Collection<int, int>.
        $customerIds = $rows
            ->pluck('id')
            ->filter()
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values();

        $transactionSummaries = $this->transactionSummaries($customerIds);
        $outstandingTotals = $this->customerOutstandingTotals($customerIds);

        $paidOnOpenTotals = $customerIds->isEmpty()
            ? []
            : DB::table('sales')
                ->leftJoinSub(
                    DB::table('sale_items')->groupBy('sale_id')->selectRaw('sale_id, SUM(line_total) as total'),
                    'co_items',
                    'co_items.sale_id',
                    '=',
                    'sales.id'
                )
                ->leftJoinSub(
                    ActivePayments::query()->groupBy('sale_id')->selectRaw('sale_id, SUM(amount) as paid'),
                    'co_paid',
                    'co_paid.sale_id',
                    '=',
                    'sales.id'
                )
                ->whereIn('sales.customer_id', $customerIds->all())
                ->whereNull('sales.deleted_at')
                ->where('sales.status', '!=', 'cancelled')
                ->whereRaw('ROUND(COALESCE(co_items.total, 0), 2) > ROUND(COALESCE(co_paid.paid, 0), 2)')
                ->groupBy('sales.customer_id')
                ->selectRaw('sales.customer_id, COALESCE(SUM(COALESCE(co_paid.paid, 0)), 0) as paid_on_open')
                ->pluck('paid_on_open', 'customer_id')
                ->all();

        // Payments recorded on cancelled sales are owed back minus recorded refunds.
        $refundDueTotals = $customerIds->isEmpty() ? [] : (function () use ($customerIds): array {
            $paid = ActivePayments::query()->join('sales', 'sales.id', '=', 'payments.sale_id')
                ->whereIn('sales.customer_id', $customerIds->all())->whereNull('sales.deleted_at')->where('sales.status', 'cancelled')
                ->groupBy('sales.customer_id')->selectRaw('sales.customer_id, SUM(payments.amount) as total')->pluck('total', 'customer_id');
            $refunded = Schema::hasTable('sale_refunds')
                ? DB::table('sale_refunds')->join('sales', 'sales.id', '=', 'sale_refunds.sale_id')
                    ->whereIn('sales.customer_id', $customerIds->all())->whereNull('sales.deleted_at')->where('sales.status', 'cancelled')
                    ->groupBy('sales.customer_id')->selectRaw('sales.customer_id, SUM(sale_refunds.amount) as total')->pluck('total', 'customer_id')
                : collect();
            return $customerIds->mapWithKeys(fn (int $id): array => [$id => max(0, (float) ($paid[$id] ?? 0) - (float) ($refunded[$id] ?? 0))])->all();
        })();

        $hasSalesCustomerIds = $customerIds->isEmpty()
            ? []
            : DB::table('sales')
                ->whereIn('customer_id', $customerIds->all())
                ->whereNull('deleted_at')
                ->pluck('customer_id')
                ->map(fn (mixed $id): int => (int) $id)
                ->unique()
                ->flip()
                ->all();

        $transformed = $rows
            ->map(function (\stdClass $row) use ($transactionSummaries, $outstandingTotals, $paidOnOpenTotals, $hasSalesCustomerIds, $refundDueTotals): array {
                $cid = (int) $row->id;
                $outstanding = (float) ($outstandingTotals[$cid] ?? 0);
                $paidOnOpen = (float) ($paidOnOpenTotals[$cid] ?? 0);
                $hasSales = isset($hasSalesCustomerIds[$cid]);
                $refundDue = (float) ($refundDueTotals[$cid] ?? 0);
                $derivedPaymentStatus = $hasSales
                    ? ($outstanding > 0 ? (round($paidOnOpen, 2) > 0 ? 'partially_paid' : 'unpaid') : ($refundDue > 0 ? 'unpaid' : 'paid'))
                    : match ($row->payment_status) {
                        'clear', 'paid' => 'paid',
                        'partial', 'partially_paid' => 'partially_paid',
                        default => 'unpaid',
                    };

                return [
                    'id' => $cid,
                    'modal_id' => 'so-customer-edit-'.$row->id,
                    'customer_code' => $row->customer_code,
                    'name' => $row->name,
                    'company_name' => $row->company_name,
                    'location' => $row->location,
                    'email' => $row->email,
                    'phone' => $row->phone,
                    'bank_name' => $row->bank_name,
                    'payment_status' => $derivedPaymentStatus,
                    'stored_payment_status' => $row->payment_status,
                    'status' => $row->status,
                    'created_at' => $row->created_at,
                    'updated_at' => $row->updated_at,
                    'class' => $this->rowClass($derivedPaymentStatus),
                    'cells' => [
                        $row->customer_code,
                        trim((string) $row->name) === '' ? '—' : $row->name,
                        $row->company_name,
                        $row->location ?: 'N/A',
                        $row->phone ?: 'N/A',
                        $row->bank_name ?: 'N/A',
                        $this->label($derivedPaymentStatus),
                        $this->label($row->status),
                    ],
                    'details' => [
                        'Customer Name' => trim((string) $row->name) === '' ? '—' : $row->name,
                        'Company Name' => $row->company_name,
                        'Location' => $row->location ?: 'N/A',
                        'Contact Number' => $row->phone ?: 'N/A',
                        'Bank Name' => $row->bank_name ?: 'N/A',
                        'Payment Status' => $this->label($derivedPaymentStatus),
                        'Account Status' => $this->label($row->status),
                        'Date Added' => $this->formatDateTime($row->created_at),
                        'Last Updated' => $this->formatDateTime($row->updated_at),
                        'Transactions' => $transactionSummaries[$cid] ?? 'No transaction records found',
                        'Outstanding Receivables' => 'PHP '.$this->formatNumber($outstandingTotals[$cid] ?? 0),
                    ],
                ];
            });

        return $paginator ? $paginator->setCollection($transformed) : $transformed;
    }

    private function customerOptions(?string $search)
    {
        return DB::table('customers')
            ->where('status', 'active')
            ->when($search, fn (Builder $query): Builder => $this->search($query, $search, [
                'customer_code',
                'name',
                'company_name',
                'location',
                'email',
                'phone',
            ]))
            ->orderBy('company_name')
            ->orderBy('name')
            ->get(['id', 'customer_code', 'name', 'company_name']);
    }

    /**
     * The sales the Receivables table lists for a search and filters, with each sale's item totals (items_total) and
     * active payments (payments_total) joined. The table and its KPI cards both read from it.
     */
    private function filteredSalesQuery(?string $search, array $filters): Builder
    {
        $payments = ActivePayments::query()
            ->selectRaw('sale_id, COALESCE(SUM(amount), 0) as total_paid')
            ->groupBy('sale_id');

        $items = DB::table('sale_items')
            ->join('fuel_types', 'fuel_types.id', '=', 'sale_items.fuel_type_id')
            ->selectRaw('sale_items.sale_id, COUNT(*) as item_count, SUM(sale_items.quantity_liters) as total_quantity_liters, SUM(sale_items.line_total) as sale_total, MIN(fuel_types.name) as first_fuel_name')
            ->groupBy('sale_items.sale_id');

        return DB::table('sales')
            ->joinSub($items, 'items_total', 'items_total.sale_id', '=', 'sales.id')
            ->join('customers', 'customers.id', '=', 'sales.customer_id')
            ->leftJoin('receivables', 'receivables.sale_id', '=', 'sales.id')
            ->leftJoinSub($payments, 'payments_total', 'payments_total.sale_id', '=', 'sales.id')
            ->whereNull('sales.deleted_at')
            ->when($search, fn (Builder $query): Builder => $this->search($query, $search, [
                'sales.sale_code',
                'sales.sales_order_number',
                'customers.name',
                'customers.company_name',
                'items_total.first_fuel_name',
                'sales.status',
                'sales.delivery_status',
                'sales.payment_method',
                'receivables.status',
            ]))
            ->tap(fn (Builder $query): Builder => FilterDates::apply($query, 'sales.sale_date', ['from' => $filters['date_from'] ?? null, 'to' => $filters['date_to'] ?? null]))
            ->when($filters['delivery_status'] ?? null, fn (Builder $query, string $status): Builder => $query->where('sales.delivery_status', $status))
            ->when($filters['delivery_type'] ?? null, fn (Builder $query, string $type): Builder => $query->where('sales.delivery_type', $type))
            ->when($filters['fuel_type_id'] ?? null, fn (Builder $query, mixed $fuelTypeId): Builder => $query->whereExists(
                fn (Builder $exists): Builder => $exists->selectRaw('1')->from('sale_items as filter_items')
                    ->whereColumn('filter_items.sale_id', 'sales.id')
                    ->where('filter_items.fuel_type_id', (int) $fuelTypeId)
            ))
            ->when($filters['status'] ?? null, fn (Builder $query, string $status): Builder => $this->whereReceivableStatus($query, $status));
    }

    /**
     * The Receivables KPI cards narrowed to the same search and filters as the table. Like the unfiltered cards, the
     * money figures count valid (not draft or cancelled) sales only.
     *
     * @return array<int, array{label: string, value: string, caption: string}>
     */
    private function filteredSalesCards(DashboardSummaryService $summary, ?string $search, array $filters): array
    {
        $valid = $this->filteredSalesQuery($search, $filters)->whereIn('sales.status', DashboardSummaryService::VALID_SALE_STATUSES);
        $paid = 'COALESCE(payments_total.total_paid, 0)';
        $totals = (clone $valid)
            ->selectRaw("COALESCE(SUM(items_total.sale_total), 0) as total_sales, COALESCE(SUM({$paid}), 0) as collected, COALESCE(SUM(CASE WHEN items_total.sale_total > {$paid} THEN items_total.sale_total - {$paid} ELSE 0 END), 0) as outstanding")
            ->first();
        $today = (float) (clone $valid)->whereDate('sales.sale_date', now()->toDateString())->sum('items_total.sale_total');
        $customers = (int) $this->filteredSalesQuery($search, $filters)->where('customers.status', 'active')->distinct()->count('sales.customer_id');

        return [
            ['label' => 'Total Sales', 'value' => $summary->formatMoney((float) $totals->total_sales), 'caption' => 'Valid sales (filtered)'],
            ['label' => "Today's Sales", 'value' => $summary->formatMoney($today), 'caption' => 'Valid sales today (filtered)'],
            ['label' => 'Payments Collected', 'value' => $summary->formatMoney((float) $totals->collected), 'caption' => 'Recorded payments (filtered)'],
            ['label' => 'Outstanding Receivables', 'value' => $summary->formatMoney((float) $totals->outstanding), 'caption' => 'Unpaid balances (filtered)'],
            ['label' => 'Active Customers', 'value' => number_format($customers), 'caption' => 'Customers in filtered sales'],
        ];
    }

    /**
     * @param  array{status?: ?string, delivery_status?: ?string, delivery_type?: ?string, date_from?: ?string, date_to?: ?string, fuel_type_id?: int|string|null}  $filters
     */
    private function salesRows(?string $search, ?int $perPage = 25, array $filters = [])
    {
        // Existing installations may reach this code before the Part 17 migration has been applied.
        $updatedByJoin = Schema::hasColumn('sales', 'updated_by')
            ? DB::raw('COALESCE(sales.updated_by, sales.delivery_status_updated_by)')
            : 'sales.delivery_status_updated_by';

        $query = $this->filteredSalesQuery($search, $filters)
            ->leftJoin('trucks as delivery_trucks', 'delivery_trucks.id', '=', 'sales.delivery_truck_id')
            ->leftJoin('users as delivery_drivers', 'delivery_drivers.id', '=', 'sales.delivery_driver_user_id')
            // Part 17 #7: who recorded the sale and who last changed it (older sales: whoever last set its delivery status).
            ->leftJoin('users as sale_creators', 'sale_creators.id', '=', 'sales.created_by')
            ->leftJoin('users as sale_updaters', 'sale_updaters.id', '=', $updatedByJoin)
            // Part 20 #2: who last set the delivery status, and when.
            ->leftJoin('users as delivery_updaters', 'delivery_updaters.id', '=', 'sales.delivery_status_updated_by')
            ->orderByDesc('sales.sale_date')
            ->orderByDesc('sales.id');

        $columns = [
            'sales.id as sale_id',
            'sales.sale_code',
            'sales.sales_order_number',
            'sales.delivery_type',
            'sales.sale_date',
            'sales.customer_id',
            'sales.payment_method',
            'sales.payment_terms',
            'sales.status',
            'sales.delivery_status',
            'sales.cancellation_reason',
            'customers.name as customer_name',
            'customers.company_name',
            'items_total.item_count',
            'items_total.total_quantity_liters',
            'items_total.sale_total',
            'items_total.first_fuel_name',
            'receivables.due_date',
            'receivables.status as receivable_status',
            'payments_total.total_paid',
            'sales.delivery_truck_id',
            'sales.delivery_driver_user_id',
            'sales.delivery_date',
            'delivery_trucks.truck_code as delivery_truck_code',
            'delivery_trucks.name as delivery_truck_name',
            'delivery_drivers.name as delivery_driver_name',
            'sales.delivered_at',
            'sales.created_at',
            'sales.updated_at',
            'sale_creators.name as created_by_name',
            'sale_updaters.name as updated_by_name',
            'sales.delivery_status_updated_at',
            'delivery_updaters.name as delivery_updated_by_name',
        ];

        \App\Support\TableSort::apply($query, ['date' => 'sales.sale_date', 'code' => 'sales.sale_code', 'company' => 'customers.company_name', 'total' => 'items_total.sale_total'], 'date', 'sales.id');
        $paginator = null;
        if ($perPage !== null) {
            $paginator = $query->paginate($perPage, $columns, 'sales_page')->withQueryString();
            $rows = $paginator->getCollection();
        } else {
            $rows = $query->get($columns);
        }

        // Empty ids are dropped before the cast, so the list stays Collection<int, int>.
        $saleIds = $rows
            ->pluck('sale_id')
            ->filter()
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values();

        $this->visibleSaleIds = $saleIds->all();
        $itemsBySale = $this->itemsForSales($saleIds);
        $latestPaymentDates = $this->latestPaymentDatesForSales($saleIds);
        $dependencyMap = $this->saleDependencyMap($saleIds);
        $paymentsBySale = $this->paymentsForSales($saleIds);
        $refundsBySale = $this->refundsForSales($saleIds);
        $fuelMovedMap = $this->saleFuelMovedMap($saleIds);
        $changeLogsBySale = $this->changeLogsForSales($saleIds);
        $schedulesBySale = $this->paymentSchedulesForSales($saleIds);
        $liftsBySale = $this->liftsForSales($saleIds);
        $sourceChanges = $this->sourceChangeFields($saleIds);
        $correctionModes = $this->saleCorrectionService->correctionModes($saleIds->all());

        $transformed = $rows
            ->map(function (\stdClass $row) use ($itemsBySale, $latestPaymentDates, $dependencyMap, $paymentsBySale, $refundsBySale, $fuelMovedMap, $changeLogsBySale, $schedulesBySale, $liftsBySale, $sourceChanges, $correctionModes): array {
                $saleId = (int) $row->sale_id;
                $paid = (float) ($row->total_paid ?? 0);
                $saleTotal = (float) $row->sale_total;
                $isCancelled = $row->status === 'cancelled';
                $balance = $isCancelled ? 0 : max(0, $saleTotal - $paid);
                // Payments on a voided sale are owed back to the customer, so they are never classified as paid.
                $refundDue = $isCancelled ? round(max(0, $paid - collect($refundsBySale[$saleId] ?? [])->sum('amount_raw')), 2) : 0.0;
                $receivableStatus = $isCancelled ? 'unpaid' : $this->receivableStatusForSale($saleTotal, $paid, $row->due_date);
                $status = match (true) {
                    $refundDue > 0 => 'Refund due: ₱'.number_format($refundDue, 2),
                    $isCancelled => 'Cancelled',
                    default => $this->receivableStatusLabel($receivableStatus),
                };
                $saleItems = $itemsBySale[$saleId] ?? [];
                $latestPaymentDate = $latestPaymentDates[$saleId] ?? null;
                $sourceChange = $sourceChanges[$saleId] ?? null;
                $correctionAction = $correctionModes[$saleId] ?? null;
                $deliveryType = self::DELIVERY_TYPES[$row->delivery_type] ?? self::DELIVERY_TYPES['standard'];
                $isStandard = $row->delivery_type !== 'depot_to_client';
                $deliveryTruck = $row->delivery_truck_code ? TruckLabel::make($row->delivery_truck_name, $row->delivery_truck_code) : 'N/A';
                // Part 9: Payment Status is read-only and follows the recorded payments.
                $paymentStatus = self::PAYMENT_STATUS_LABELS[$this->salePaymentStatus($saleTotal, $paid)];
                $f1Summary = collect($saleItems)->filter(fn (array $item): bool => $item['f1_quantity_liters'] > 0)
                    ->map(fn (array $item): string => $item['fuel_name'].' '.$this->formatNumber($item['main_quantity_liters']).' L + F1 '.$this->formatNumber($item['f1_quantity_liters']).' L ('.rtrim(rtrim(number_format($item['f1_percentage'], 2), '0'), '.').'%)')
                    ->implode('; ');

                return [
                    'id' => $saleId,
                    'modal_id' => 'so-sales-edit-'.$row->sale_id,
                    'payment_id' => 'so-payment-history-'.$row->sale_id,
                    'payment_token' => (string) Str::uuid(),
                    'sale_code' => $row->sale_code,
                    'sales_order_number' => $row->sales_order_number,
                    'delivery_type' => $row->delivery_type,
                    'delivery_type_label' => $deliveryType,
                    'delivery_truck_id' => $row->delivery_truck_id,
                    'delivery_driver_user_id' => $row->delivery_driver_user_id,
                    'delivery_date' => $row->delivery_date ? date('Y-m-d\\TH:i', strtotime((string) $row->delivery_date)) : null,
                    'payment_status' => $paymentStatus,
                    'sale_date' => $row->sale_date,
                    'customer_id' => (int) $row->customer_id,
                    'payment_method' => $row->payment_method,
                    'payment_terms' => $row->payment_terms,
                    'status' => $row->status,
                    'delivery_status' => $row->delivery_status,
                    // Part 21 #1: view only here; the assigned driver updates it. Who last changed it stays in Export.
                    'delivery_last_update' => $row->delivery_status_updated_at
                        ? $this->actorLine($row->delivery_updated_by_name, $row->delivery_status_updated_at)
                        : null,
                    'receivable_status' => $receivableStatus,
                    'due_date' => $row->due_date,
                    'latest_payment_date' => $latestPaymentDate,
                    'has_dependencies' => $dependencyMap[$saleId] ?? false,
                    // Part 19: once fuel moved, a correction may change the prices only.
                    'fuel_moved' => $row->delivery_status === 'delivered' || ($fuelMovedMap[$saleId] ?? false),
                    'change_logs' => $changeLogsBySale[$saleId] ?? [],
                    'correction_action' => $correctionAction,
                    'refund_due' => $refundDue,
                    'refunds' => $refundsBySale[$saleId] ?? [],
                    'items' => $saleItems,
                    'source_options' => $row->delivery_type === 'standard' && ! in_array($row->delivery_status, ['delivered', 'cancelled'], true)
                        ? $this->sourceAssignments->displayOptions((object) ['id' => $saleId, 'delivery_type' => $row->delivery_type, 'delivery_status' => $row->delivery_status], collect($saleItems)->map(fn ($item) => (object) $item))
                        : ['scheduled' => [], 'truck' => [], 'garage' => []],
                    'source_change_note' => $sourceChange,
                    // Part 13: white by default; red only for a Cancelled sale or a fully Unpaid one (nothing paid yet).
                    // Partially paid sales stay white.
                    'class' => $isCancelled || ($balance > 0 && $paid <= 0) ? 'row-danger' : '',
                    'cells' => [
                        $row->sale_code,
                        $row->sales_order_number ?: 'N/A',
                        $this->formatDate($row->sale_date),
                        $row->customer_name,
                        $row->company_name,
                        $this->fuelSummary((string) $row->first_fuel_name, (int) $row->item_count, $saleItems),
                        $this->formatNumber($row->total_quantity_liters),
                        $this->itemPriceSummary($saleItems),
                        $this->formatNumber($saleTotal),
                        $this->formatNumber($paid),
                        $this->formatNumber($balance),
                        $row->due_date ? $this->formatDate($row->due_date) : 'N/A',
                        $latestPaymentDate ? $this->formatDate($latestPaymentDate) : 'N/A',
                        $this->label($row->delivery_status),
                        $status,
                    ],
                    'recorded' => $this->actorLine($row->created_by_name, $row->created_at),
                    'updated' => $this->actorLine($row->updated_by_name, $row->updated_at),
                    // Part 17 #1-2: the View shows one section at a time (Order, Delivery, Payment Details).
                    'detail_pages' => $pages = [
                        ['title' => 'Order Details', 'fields' => [
                            'Delivery Type' => $deliveryType,
                            'Sales Order Number' => $row->sales_order_number ?: 'N/A',
                            'Transaction Date' => $this->formatDate($row->sale_date),
                            'Customer Name' => $row->customer_name,
                            'Company Name' => $row->company_name,
                            'Fuel Type' => $this->fuelSummary((string) $row->first_fuel_name, (int) $row->item_count, $saleItems),
                            'Quantity Ordered' => $this->formatLiters($row->total_quantity_liters),
                            'Purchase ID' => collect($saleItems)->pluck('source')->implode('; ') ?: 'N/A',
                        ] + ($f1Summary !== '' ? ['F1 Split' => $f1Summary] : []) + [
                            // Part 17 #7.
                            'Recorded By' => $this->actorLine($row->created_by_name, $row->created_at),
                            'Last Updated By' => $this->actorLine($row->updated_by_name, $row->updated_at),
                        ] + ($sourceChange ? ['Source Change' => $sourceChange] : [])],
                        ['title' => 'Delivery Details', 'fields' => ($isStandard ? [
                            'Truck ID' => $deliveryTruck,
                            'Driver Name' => $row->delivery_driver_name ?: 'N/A',
                            'Delivery Date' => $row->delivery_date ? $this->formatDateTime($row->delivery_date) : 'N/A',
                        ] : [
                            // Depot to Client (Part 18 #5): read-only from the lift that carries the order.
                            'Lift ID' => $liftsBySale[$saleId]['codes'] ?? self::NOT_ON_A_LIFT,
                            'Truck ID' => $liftsBySale[$saleId]['trucks'] ?? self::NOT_ON_A_LIFT,
                            'Driver Name' => $liftsBySale[$saleId]['drivers'] ?? self::NOT_ON_A_LIFT,
                            'Delivery Date' => $liftsBySale[$saleId]['dates'] ?? self::NOT_ON_A_LIFT,
                        ]) + [
                            'Quantity Fulfilled' => $this->formatLiters(collect($saleItems)->sum('fulfilled_quantity_liters')),
                        ]],
                        ['title' => 'Payment Details', 'fields' => [
                            'Payment Status' => $paymentStatus,
                            'Due Date' => $row->due_date ? $this->formatDate($row->due_date) : 'N/A',
                            'Latest Payment Date' => $latestPaymentDate ? $this->formatDate($latestPaymentDate) : 'N/A',
                            'Receivable Status' => $status,
                            'Delivery Status' => $this->label($row->delivery_status),
                            'Payment Terms' => $row->payment_terms === 'cod' ? 'COD' : $this->label($row->payment_terms),
                            'Payment Method' => $this->paymentMethodLabel($row->payment_method),
                            'Order Status' => $this->label($row->status),
                        ] + ($isCancelled ? ['Cancellation Reason' => $row->cancellation_reason ?: 'N/A'] : [])],
                    ],
                    'details' => array_merge(...array_column($pages, 'fields')),
                    'payments' => $paymentsBySale[$saleId] ?? [],
                    'payment_schedules' => $schedulesBySale[$saleId] ?? [],
                    'sale_total' => $this->formatNumber($saleTotal),
                    'total_paid' => $this->formatNumber($paid),
                    'balance' => $this->formatNumber($balance),
                ];
            });

        return $paginator ? $paginator->setCollection($transformed) : $transformed;
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedSaleData(Request $request, ?int $saleId = null): array
    {
        $current = $saleId ? DB::table('sales')->where('id', $saleId)->first(['payment_method', 'payment_terms', 'delivery_type', 'delivery_status']) : null;
        // The delivery type is chosen when the order is recorded and stays fixed (lifts may link to it).
        $deliveryType = $current->delivery_type ?? ($request->input('delivery_type') ?: 'standard');
        $isDepot = $deliveryType === 'depot_to_client';
        // Standard and Garage to Client orders carry their own Delivery Details.
        $isStandard = ! $isDepot;
        // Part 18 #3: a Garage to Client order needs its truck, driver and delivery date until it is Delivered.
        $deliveryRule = $deliveryType === 'garage_to_client' && ! in_array($current->delivery_status ?? null, ['delivered', 'cancelled'], true) ? 'required' : 'nullable';
        $this->splitGarageSources($request);

        $data = $request->validate([
            'idempotency_key' => [$saleId ? 'nullable' : 'required', 'uuid'],
            // Part 13: "garage_to_client" is Garage to Client (its pre-October 22 meaning, Standard, is retired).
            'delivery_type' => [$saleId ? 'exclude' : 'nullable', Rule::in(array_keys(self::DELIVERY_TYPES))],
            'sales_order_number' => ['nullable', 'string', 'max:60', Rule::unique('sales', 'sales_order_number')->ignore($saleId)->whereNull('deleted_at')],
            'customer_id' => ['required', 'integer', Rule::exists('customers', 'id')->where(fn (Builder $query): Builder => $query->where('status', 'active'))],
            'sale_date' => ['required', 'date'],
            // Part 2 revisions: an order line names the purchase its fuel is deducted from ("PUR-022 · PREMIUM").
            'items' => [$saleId ? 'nullable' : 'required', 'array', 'min:1'],
            // Part 18 add-on: a Garage to Client line names its tank instead of a purchase.
            'items.*.purchase_item_id' => [$saleId || $deliveryType === 'garage_to_client' ? 'nullable' : 'required', 'integer', Rule::exists('purchase_items', 'id')],
            // Part 13: the garage lot an older Garage to Client line (and its F1 portion) sells from.
            'items.*.garage_stock_id' => ['nullable', 'integer', Rule::exists('garage_stocks', 'id')],
            'items.*.f1_garage_stock_id' => ['nullable', 'integer', Rule::exists('garage_stocks', 'id')],
            // Part 18 add-on: the garage tank a Garage to Client line (and an F1 portion) sells from.
            'items.*.garage_tank_id' => [$deliveryType === 'garage_to_client' && ! $saleId ? 'required' : 'nullable', 'integer', Rule::exists('storage_locations', 'id')->where('type', 'garage')],
            'items.*.f1_garage_tank_id' => ['nullable', 'integer', Rule::exists('storage_locations', 'id')->where('type', 'garage')],
            // Only lines recorded before purchases were chosen send their fuel instead.
            'items.*.fuel_type_id' => ['nullable', 'integer', ApprovedFuelType::rule()],
            'items.*.quantity_liters' => ['required_with:items', 'numeric', 'gt:0', 'max:1000000'],
            'items.*.unit_price' => ['required_with:items', 'numeric', 'gt:0', 'max:10000'],
            // F1 portion (Unleaded / Premium lines): its own F1 purchase and F1 price.
            'items.*.f1_percentage' => [
                'nullable',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if ($value !== null && $value !== '' && (float) $value !== 0.0 && ! in_array((float) $value, array_map('floatval', F1Split::PERCENTAGES), true)) {
                        $fail('Select an F1 % of 10%, 15% or 17%.');
                    }
                },
            ],
            'items.*.f1_purchase_item_id' => ['nullable', 'integer', Rule::exists('purchase_items', 'id')],
            // f1_unit_price remains accepted for existing forms/API clients; f1_price is the canonical field.
            'items.*.f1_price' => ['nullable', 'numeric', 'gte:0', 'max:10000'],
            'items.*.f1_unit_price' => ['nullable', 'numeric', 'gte:0', 'max:10000'],
            'amount_paid' => [$saleId ? 'prohibited' : 'nullable', 'numeric', 'gte:0', 'max:999999999999.99'],
            'payment_reference_number' => [$saleId ? 'prohibited' : 'nullable', 'string', 'max:100'],
            'payment_date' => [$saleId ? 'prohibited' : 'nullable', 'date', 'after_or_equal:sale_date'],
            'payment_remarks' => [$saleId ? 'prohibited' : 'nullable', 'string', 'max:1000'],
            'payment_method' => ['required', Rule::in($this->allowedValues(self::PAYMENT_METHODS, self::LEGACY_PAYMENT_METHODS, $current?->payment_method))],
            'payment_terms' => ['nullable', Rule::in($this->allowedValues(self::PAYMENT_TERMS, self::LEGACY_PAYMENT_TERMS, $current?->payment_terms))],
            'status' => ['nullable', Rule::in(array_diff(self::SALE_STATUSES, ['paid']))],
            'due_date' => ['nullable', 'date', 'after_or_equal:sale_date'],
            // Standard orders only: Delivery Details. Depot to Client orders are delivered through their lift.
            'delivery_truck_id' => $isStandard ? [$deliveryRule, 'integer', Rule::exists('trucks', 'id')] : ['exclude'],
            'delivery_driver_user_id' => $isStandard ? [$deliveryRule, 'integer', Rule::exists('users', 'id')->where(fn (Builder $query): Builder => $query->where('role', 'driver'))] : ['exclude'],
            'delivery_date' => $isStandard ? [$deliveryRule, 'date'] : ['exclude'],
            'delivery_status' => $isStandard && ! $saleId ? ['nullable', Rule::in(self::NEW_ORDER_DELIVERY_STATUSES)] : ['prohibited'],
            'created_by' => ['prohibited'],
            'line_total' => ['prohibited'],
            'total' => ['prohibited'],
            'total_paid' => ['prohibited'],
            'balance' => ['prohibited'],
            'delivered_at' => ['prohibited'],
            'delivery_status_updated_by' => ['prohibited'],
        ], [
            'items.required' => 'Add the order line.',
            'items.*.purchase_item_id.required' => 'Select the Fuel Type purchase.',
            'items.*.garage_tank_id.required' => 'Select the garage tank to sell from.',
            'delivery_status.in' => self::DRIVER_ONLY_DELIVERY_MESSAGE,
        ], [
            'delivery_truck_id' => 'truck',
            'delivery_driver_user_id' => 'driver',
            'delivery_date' => 'delivery date',
        ]);
        $data['delivery_type'] = $deliveryType;

        return $data;
    }

    /**
     * Part 13: the stock dropdowns of a Garage to Client line list garage lots as "garage:<lot id>" (the F1 dropdown
     * lists F1 lots the same way, next to F1 purchases). Each such value becomes the line's garage lot, and its
     * purchase becomes the lot's purchase, so costs and margins stay with the purchase.
     *
     * Part 18 add-on: they list garage TANKS as "tank:<tank id>"; such a value becomes the line's tank and the line has
     * no purchase of its own (a tank release draws from the purchases in the tank). Lots stay only on older orders.
     */
    private function splitGarageSources(Request $request): void
    {
        $items = $request->input('items');
        if (! is_array($items)) {
            return;
        }

        foreach ($items as $index => $item) {
            foreach (['purchase_item_id' => ['garage_stock_id', 'garage_tank_id'], 'f1_purchase_item_id' => ['f1_garage_stock_id', 'f1_garage_tank_id']] as $purchaseField => [$lotField, $tankField]) {
                $value = is_array($item) ? (string) ($item[$purchaseField] ?? '') : '';
                if (str_starts_with($value, 'tank:')) {
                    $items[$index][$tankField] = (int) substr($value, 5);
                    $items[$index][$purchaseField] = null;
                } elseif (str_starts_with($value, 'garage:')) {
                    $lotId = (int) substr($value, 7);
                    $items[$index][$lotField] = $lotId;
                    $items[$index][$purchaseField] = DB::table('garage_stocks')->where('id', $lotId)->value('purchase_item_id');
                }
            }
        }

        $request->merge(['items' => $items]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedPaymentData(Request $request): array
    {
        return $request->validate([
            'idempotency_key' => ['required', 'uuid'],
            'payment_date' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999999.99'],
            'method' => ['required', Rule::in(self::PAYMENT_METHODS)],
            'payment_schedule_id' => ['nullable', 'integer', Rule::exists('payment_schedules', 'id')],
            'reference_number' => ['nullable', 'string', 'max:100', 'required_if:method,cheque,bank_transfer'],
            'remarks' => ['nullable', 'string', 'max:1000'],
            'sale_id' => ['prohibited'],
            'customer_id' => ['prohibited'],
            'sale_total' => ['prohibited'],
            'total_paid' => ['prohibited'],
            'remaining_balance' => ['prohibited'],
            'balance' => ['prohibited'],
            'status' => ['prohibited'],
            'received_by' => ['prohibited'],
        ]);
    }

    /**
     * Order lines as saved (Part 2 revisions). The fuel comes from the selected purchase. An F1 % only counts on an
     * Unleaded or Premium line (otherwise 0%): f1_percentage of the ordered liters is F1, the rest the line's own fuel.
     * Line Total = main liters x Fuel Price + F1 liters x F1 Price.
     *
     * @param  array<string, mixed>  $data
     * @return array<int, array<string, mixed>>
     */
    private function normalizedSaleItems(array $data, ?int $saleId = null): array
    {
        $rows = collect($data['items'] ?? [])->sortKeys()->values()->all();
        $existing = $saleId ? DB::table('sale_items')->where('sale_id', $saleId)->orderBy('id')->pluck('fuel_type_id')->values() : collect();
        $purchaseFuel = DB::table('purchase_items')
            ->whereIn('id', collect($rows)->pluck('purchase_item_id')->filter()->map(fn (mixed $id): int => (int) $id)->all() ?: [0])
            ->pluck('fuel_type_id', 'id');
        $tankFuel = DB::table('storage_locations')
            ->whereIn('id', collect($rows)->pluck('garage_tank_id')->filter()->map(fn (mixed $id): int => (int) $id)->all() ?: [0])
            ->pluck('fuel_type_id', 'id');
        $eligible = F1Split::eligibleFuelIds();

        $items = [];
        foreach ($rows as $index => $row) {
            $tankId = ($row['garage_tank_id'] ?? null) ? (int) $row['garage_tank_id'] : null;
            $purchaseId = ! $tankId && ($row['purchase_item_id'] ?? null) ? (int) $row['purchase_item_id'] : null;
            // A tank line's fuel is the tank's.
            $fuelTypeId = match (true) {
                $tankId !== null => (int) ($tankFuel[$tankId] ?? 0),
                $purchaseId !== null => (int) ($purchaseFuel[$purchaseId] ?? 0),
                default => (int) ($row['fuel_type_id'] ?? ($existing[$index] ?? 0)),
            };
            $quantity = round((float) $row['quantity_liters'], 2);
            $price = round((float) $row['unit_price'], 2);
            $percentage = in_array($fuelTypeId, $eligible, true) ? (float) ($row['f1_percentage'] ?? 0) : 0.0;
            [$main, $f1] = F1Split::split($quantity, $percentage);
            $f1TankId = $f1 > 0 && ($row['f1_garage_tank_id'] ?? null) ? (int) $row['f1_garage_tank_id'] : null;
            $f1PurchaseId = $f1 > 0 && ! $f1TankId && ($row['f1_purchase_item_id'] ?? null) ? (int) $row['f1_purchase_item_id'] : null;
            $lotId = ! $tankId && ($row['garage_stock_id'] ?? null) ? (int) $row['garage_stock_id'] : null;
            $f1LotId = $f1 > 0 && ! $f1TankId && ($row['f1_garage_stock_id'] ?? null) ? (int) $row['f1_garage_stock_id'] : null;
            $f1Price = $f1 > 0 ? round((float) ($row['f1_price'] ?? $row['f1_unit_price'] ?? 0), 2) : 0.0;

            $items[$index] = [
                'purchase_item_id' => $purchaseId,
                'fuel_type_id' => $fuelTypeId,
                'quantity_liters' => $quantity,
                'unit_price' => $price,
                'f1_percentage' => $percentage,
                'f1_purchase_item_id' => $f1PurchaseId,
                'garage_stock_id' => $lotId,
                'f1_garage_stock_id' => $f1LotId,
                'garage_tank_id' => $tankId,
                'f1_garage_tank_id' => $f1TankId,
                'f1_price' => $f1Price,
                'f1_unit_price' => $f1Price,
                'main_quantity_liters' => $main,
                'f1_quantity_liters' => $f1,
                'line_total' => round($main * $price + $f1 * $f1Price, 2),
            ];
        }

        return $items;
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function saleItemRow(int $saleId, array $item, mixed $now): array
    {
        return [
            'sale_id' => $saleId,
            'fuel_type_id' => $item['fuel_type_id'],
            'purchase_item_id' => $item['purchase_item_id'],
            'f1_purchase_item_id' => $item['f1_purchase_item_id'],
            'garage_stock_id' => $item['garage_stock_id'] ?? null,
            'f1_garage_stock_id' => $item['f1_garage_stock_id'] ?? null,
            'garage_tank_id' => $item['garage_tank_id'] ?? null,
            'f1_garage_tank_id' => $item['f1_garage_tank_id'] ?? null,
            'stock_in_movement_id' => null,
            'quantity_liters' => $item['quantity_liters'],
            'unit_price' => $item['unit_price'],
            'f1_price' => $item['f1_price'],
            'f1_unit_price' => $item['f1_unit_price'],
            'line_total' => $item['line_total'],
            'f1_percentage' => $item['f1_percentage'],
            'main_quantity_liters' => $item['main_quantity_liters'],
            'f1_quantity_liters' => $item['f1_quantity_liters'],
            'fulfilled_quantity_liters' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    /**
     * Each line names a usable source of its fuel and has the liters available; sources are row-locked so two orders
     * can't promise the same liters.
     * - Standard / Depot to Client (Part 13): the purchase's liters in the depot (remaining in depot less what other
     *   open orders will take from the depot). Part 26: a Depot to Client order's own fuel may also take the purchase's
     *   lifted fuel that is still on a truck and claimed by no order or garage unload.
     * - Garage to Client (Part 18 add-on): a garage tank of the line's fuel; its liters less what open orders were
     *   promised from it (and what older orders hold on its lots). Its F1 portion may come from an F1 tank or an F1
     *   purchase. A lot is accepted only when it is already on the order being changed ($ownLots, older orders).
     *
     * @param  array<int, array<string, mixed>>  $items
     * @param  array<int, int>  $ownLots
     *
     * @throws ValidationException
     */
    private function assertPurchaseStock(array $items, string $deliveryType = 'standard', array $ownLots = []): void
    {
        $ids = collect($items)->flatMap(fn (array $item): array => [$item['purchase_item_id'], $item['f1_purchase_item_id']])->filter()->unique()->values()->all();
        $lines = $this->purchaseStock->lines($ids, true);
        $garageStock = app(GarageStockService::class);
        $lotIds = collect($items)->flatMap(fn (array $item): array => [$item['garage_stock_id'] ?? null, $item['f1_garage_stock_id'] ?? null])->filter()->unique()->values()->all();
        $lots = $garageStock->lots(['with_empty' => true], null, $lotIds ?: [0], true);
        $tankIds = collect($items)->flatMap(fn (array $item): array => [$item['garage_tank_id'] ?? null, $item['f1_garage_tank_id'] ?? null])->filter()->map(fn (mixed $id): int => (int) $id)->unique()->values()->all();
        $tankFuels = DB::table('storage_locations')->whereIn('id', $tankIds ?: [0])->pluck('fuel_type_id')->map(fn (mixed $id): int => (int) $id)->unique()->values()->all();
        $tanks = $tankIds === [] ? collect() : $garageStock->tanks($tankFuels, true)->only($tankIds);
        $isGarage = $deliveryType === 'garage_to_client';
        $f1FuelId = F1Split::f1FuelId();
        $requested = [];
        $requestedFromLot = [];
        $requestedFromTank = [];
        $errors = [];
        $ownLot = fn (?object $lot): bool => $lot !== null && in_array((int) $lot->id, $ownLots, true);

        // Liters asked of a tank, a lot or a purchase's depot stock, with the error when they are not there. Part 26: a
        // Depot to Client order's own fuel may also come from the purchase's lifted fuel no order or unload claimed yet
        // (depot_to_client_available); a Standard order and every F1 portion stay with the depot liters (available).
        $requestedTruckPool = [];
        $take = function (string $key, ?object $tank, ?object $lot, ?object $line, float $liters, string $what, bool $truckFuel = false) use (&$requested, &$requestedFromLot, &$requestedFromTank, &$requestedTruckPool, &$errors): void {
            if ($tank) {
                $requestedFromTank[$tank->id] = round(($requestedFromTank[$tank->id] ?? 0) + $liters, 2);
                if ($requestedFromTank[$tank->id] > $tank->available) {
                    $errors[$key] = 'Only '.number_format($tank->available, 2).' L of '.$tank->fuel_name.' are available in '.$tank->name.' for '.$what.'.';
                }

                return;
            }
            if ($lot) {
                $requestedFromLot[$lot->id] = round(($requestedFromLot[$lot->id] ?? 0) + $liters, 2);
                if ($requestedFromLot[$lot->id] > $lot->available) {
                    $errors[$key] = 'Only '.number_format($lot->available, 2).' L of '.$lot->fuel_name.' are available in '.$lot->tank_name.' ('.$lot->purchase_code.') for '.$what.'.';
                }

                return;
            }
            $requested[$line->id] = round(($requested[$line->id] ?? 0) + $liters, 2);
            if ($truckFuel) {
                // Depot to Client: one pool of depot and free truck liters, shared with any depot-only portion asked of
                // the same purchase on this order.
                $requestedTruckPool[$line->id] = round(($requestedTruckPool[$line->id] ?? 0) + $liters, 2);
                $limit = (float) $line->depot_to_client_available;
                if ($requestedTruckPool[$line->id] > $limit || $requested[$line->id] > (float) $line->depot_to_client_pool) {
                    $errors[$key] = 'Only '.number_format(min($limit, (float) $line->depot_to_client_pool), 2).' L of '.$line->purchase_code.' ('.$line->fuel_name.') are left for '.$what
                        .($line->truck_free > 0 ? ' (in the depot or still unclaimed on a truck of this purchase).' : ' in the depot.');
                }

                return;
            }
            if ($requested[$line->id] > $line->available) {
                $errors[$key] = 'Only '.number_format($line->available, 2).' L of '.$line->purchase_code.' ('.$line->fuel_name.') are left in the depot for '.$what.'.';
            }
        };

        foreach ($items as $index => $item) {
            $tank = ($item['garage_tank_id'] ?? null) ? $tanks->get((int) $item['garage_tank_id']) : null;
            $lot = ($item['garage_stock_id'] ?? null) ? $lots->get((int) $item['garage_stock_id']) : null;
            $line = $item['purchase_item_id'] ? $lines->get($item['purchase_item_id']) : null;
            if (($item['garage_stock_id'] ?? null) && ! $ownLot($lot)) {
                $errors["items.$index.purchase_item_id"] = $isGarage ? 'Select the garage tank to sell from; fuel in a tank is mixed, so it is no longer sold by lot.' : 'Only a Garage to Client order sells from garage stock.';
            } elseif ($isGarage && ! $tank && ! $lot) {
                $errors["items.$index.purchase_item_id"] = 'Select the garage tank to sell from.';
            } elseif (! $isGarage && ($item['garage_tank_id'] ?? null)) {
                $errors["items.$index.purchase_item_id"] = 'Only a Garage to Client order sells from a garage tank.';
            } elseif ($tank && (int) $tank->fuel_type_id !== (int) $item['fuel_type_id']) {
                $errors["items.$index.purchase_item_id"] = 'Select a garage tank of the line\'s fuel.';
            } elseif (! $tank && ! $line) {
                $errors["items.$index.purchase_item_id"] = 'Select an available Fuel Type purchase.';
            } else {
                $take("items.$index.quantity_liters", $tank, $lot, $line, $item['main_quantity_liters'], 'this order', $deliveryType === 'depot_to_client');
            }

            if ($item['f1_quantity_liters'] <= 0) {
                continue;
            }
            $f1Tank = ($item['f1_garage_tank_id'] ?? null) ? $tanks->get((int) $item['f1_garage_tank_id']) : null;
            $f1Lot = ($item['f1_garage_stock_id'] ?? null) ? $lots->get((int) $item['f1_garage_stock_id']) : null;
            $f1Line = $item['f1_purchase_item_id'] ? $lines->get($item['f1_purchase_item_id']) : null;
            $f1Portion = 'the '.number_format($item['f1_quantity_liters'], 2).' L F1 portion';
            // Part 16 #1: the F1 portion may come from an F1 purchase in the depot or an F1 garage tank, whatever the
            // delivery type (it is blended in, so it does not ride with the order's own fuel).
            if (($item['f1_garage_stock_id'] ?? null) && ! $ownLot($f1Lot)) {
                $errors["items.$index.f1_purchase_item_id"] = 'Select the F1 purchase or F1 garage tank for '.$f1Portion.'.';
            } elseif ($f1Tank ? (int) $f1Tank->fuel_type_id !== $f1FuelId : (! $f1Line || (int) $f1Line->fuel_type_id !== $f1FuelId || ($f1Lot && (int) $f1Lot->fuel_type_id !== $f1FuelId))) {
                $errors["items.$index.f1_purchase_item_id"] = 'Select the F1 purchase or F1 garage tank for '.$f1Portion.'.';
            } else {
                $take("items.$index.f1_purchase_item_id", $f1Tank, $f1Lot, $f1Line, $item['f1_quantity_liters'], $f1Portion);
            }
            if ($item['f1_unit_price'] <= 0) {
                $errors["items.$index.f1_unit_price"] = 'Enter the F1 Price.';
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Part 24 #3: an order may take its fuel from several purchases (one line per purchase), but a purchase (or a
     * garage tank) appears on one line only; raise that line's quantity instead. Liters asked of a purchase across the
     * order are still summed and checked against what it has (assertPurchaseStock), so nothing is allocated twice.
     *
     * @param  array<int, array<string, mixed>>  $items
     *
     * @throws ValidationException
     */
    private function assertDistinctSources(array $items, string $deliveryType = 'standard'): void
    {
        $seen = [];
        $errors = [];
        // A Depot to Client order rides on one lift, and a lift carries one fuel: every purchase line is that fuel.
        $firstFuel = (int) ($items[array_key_first($items) ?? 0]['fuel_type_id'] ?? 0);
        foreach ($items as $index => $item) {
            if ($deliveryType === 'depot_to_client' && $firstFuel && (int) $item['fuel_type_id'] && (int) $item['fuel_type_id'] !== $firstFuel) {
                $errors["items.$index.purchase_item_id"] = 'Every purchase line of a Depot to Client order must be the same fuel as line 1 (one lift carries one fuel).';

                continue;
            }
            $key = $item['garage_tank_id'] ? 'tank:'.$item['garage_tank_id'] : ($item['purchase_item_id'] ? 'purchase:'.$item['purchase_item_id'] : null);
            if ($key === null) {
                continue;
            }
            if (isset($seen[$key])) {
                $errors["items.$index.purchase_item_id"] = 'This '.($item['garage_tank_id'] ? 'garage tank' : 'purchase').' is already on line '.($seen[$key] + 1).' of this order. Change that line\'s quantity instead of adding it twice.';
            } else {
                $seen[$key] = $index;
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** @return array<int, int> the garage lots a sale's lines (and F1 portions) already sell from (older orders) */
    private function garageLotIdsOfSale(int $saleId): array
    {
        return DB::table('sale_items')->where('sale_id', $saleId)->get(['garage_stock_id', 'f1_garage_stock_id'])
            ->flatMap(fn (object $item): array => [$item->garage_stock_id, $item->f1_garage_stock_id])
            ->filter()->map(fn (mixed $id): int => (int) $id)->unique()->values()->all();
    }

    private function saleForUpdate(int $sale): ?object
    {
        return DB::table('sales')
            ->where('sales.id', $sale)
            ->whereNull('sales.deleted_at')
            ->first([
                'sales.id',
                'sales.sales_order_number',
                'sales.delivery_type',
                'sales.customer_id',
                'sales.sale_date',
                'sales.payment_method',
                'sales.payment_terms',
                'sales.status',
                'sales.delivery_status',
                'sales.delivery_truck_id',
                'sales.delivery_driver_user_id',
                'sales.delivery_date',
            ]);
    }

    /**
     * Part 12: once a sale is Delivered its order details are final: customer, transaction date, every line (fuel,
     * purchase, quantity, F1, prices), the delivery type and the delivery details (truck, driver, delivery date). Only
     * the sales order number, payment method / terms and due date can still change (and payments can be added).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, string> field => message for each locked field the request tries to change
     */
    private function deliveredSaleChanges(object $row, array $data): array
    {
        $message = fn (string $what): string => 'This sale is already Delivered, so its '.$what.' can no longer be changed.';
        $minute = fn (mixed $value): ?string => $value ? date('Y-m-d H:i', strtotime((string) $value)) : null;
        $errors = [];

        // The Edit form of a delivered sale sends no order lines (they are read-only); missing lines mean unchanged.
        $headerChanged = (int) $row->customer_id !== (int) ($data['customer_id'] ?? $row->customer_id)
            || (string) $row->sale_date !== (string) ($data['sale_date'] ?? $row->sale_date);
        // Part 19: its prices may still be corrected (lineCorrection checks every line; quantities and F1 stay).
        if ($headerChanged) {
            $errors['sale'] = $message('customer and date');
        }
        if ($row->delivery_type !== 'depot_to_client') {
            foreach ([
                'delivery_truck_id' => ['truck', fn (mixed $value): ?int => $value ? (int) $value : null],
                'delivery_driver_user_id' => ['driver', fn (mixed $value): ?int => $value ? (int) $value : null],
                'delivery_date' => ['delivery date', $minute],
            ] as $field => [$label, $normalize]) {
                if (array_key_exists($field, $data) && $normalize($data[$field]) !== $normalize($row->{$field})) {
                    $errors[$field] = $message($label);
                }
            }
        }

        return $errors;
    }

    /**
     * Part 19: corrections to a sale that already has payment, delivery or lift activity. Each line keeps its fuel and
     * sources (purchase, garage lot, F1 source); only QTY, F1 %, Fuel Price and F1 Price may change, and only when it
     * is safe:
     * - once any of the order's fuel was released, delivered or put on a lift, QTY and F1 % are final (those records
     *   were made from them), so only the prices change;
     * - extra liters must still be available from the line's sources;
     * - the corrected total may not fall below what the customer already paid.
     * Payments, stock-outs and lifts are never changed. Throws on an unsafe change.
     *
     * @param  array<string, mixed>  $data
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>> sale_item id => new values
     *
     * @throws ValidationException
     */
    private function lineCorrection(object $row, array $data, array $items): array
    {
        if ((int) $row->customer_id !== (int) $data['customer_id'] || (string) $row->sale_date !== (string) $data['sale_date']) {
            throw ValidationException::withMessages(['sale' => 'This sale already has payment, delivery or lift activity, so its customer and date cannot be changed.']);
        }

        $existing = DB::table('sale_items')->where('sale_id', $row->id)->orderBy('id')->lockForUpdate()
            ->get(['id', 'purchase_item_id', 'fuel_type_id', 'garage_stock_id', 'f1_purchase_item_id', 'f1_garage_stock_id', 'garage_tank_id', 'f1_garage_tank_id', 'quantity_liters', 'f1_percentage', 'main_quantity_liters', 'f1_quantity_liters', 'fulfilled_quantity_liters'])
            ->values();
        $items = array_values($items);
        if (count($items) !== $existing->count()) {
            throw ValidationException::withMessages(['sale' => 'Order lines cannot be added or removed once a sale has payment, delivery or lift activity.']);
        }

        $fuelMoved = $row->delivery_status === 'delivered' || ($this->saleFuelMovedMap(collect([(int) $row->id]))[(int) $row->id] ?? false);
        $same = fn (mixed $a, mixed $b): bool => (int) ($a ?? 0) === (int) ($b ?? 0);
        $errors = [];
        $updates = [];
        $extra = [];
        foreach ($existing as $index => $old) {
            $new = $items[$index];
            if (! $same($old->purchase_item_id, $new['purchase_item_id']) || ! $same($old->fuel_type_id, $new['fuel_type_id']) || ! $same($old->garage_stock_id, $new['garage_stock_id'] ?? null) || ! $same($old->garage_tank_id, $new['garage_tank_id'] ?? null)) {
                $errors["items.$index.purchase_item_id"] = 'The fuel and purchase of this line cannot change any more; only QTY, F1 % and prices can be corrected.';

                continue;
            }
            if ($new['f1_quantity_liters'] > 0 && ((! $old->f1_purchase_item_id && ! $old->f1_garage_tank_id) || ! $same($old->f1_purchase_item_id, $new['f1_purchase_item_id']) || ! $same($old->f1_garage_stock_id, $new['f1_garage_stock_id'] ?? null) || ! $same($old->f1_garage_tank_id, $new['f1_garage_tank_id'] ?? null))) {
                $errors["items.$index.f1_percentage"] = 'This line has no F1 source of its own, so an F1 % cannot be added any more.';

                continue;
            }
            $quantityChanged = round((float) $old->quantity_liters, 2) !== round((float) $new['quantity_liters'], 2)
                || round((float) $old->f1_percentage, 2) !== round((float) $new['f1_percentage'], 2);
            if ($fuelMoved && $quantityChanged) {
                $errors["items.$index.quantity_liters"] = 'Fuel of this order was already released, delivered or put on a lift, so its QTY and F1 % are final. Only the prices can be corrected.';

                continue;
            }
            if ($new['quantity_liters'] < round((float) $old->fulfilled_quantity_liters, 2)) {
                $errors["items.$index.quantity_liters"] = 'QTY cannot be less than the '.number_format((float) $old->fulfilled_quantity_liters, 2).' L already delivered.';

                continue;
            }
            if ($new['f1_quantity_liters'] > 0 && $new['f1_unit_price'] <= 0) {
                $errors["items.$index.f1_unit_price"] = 'Enter the F1 Price.';

                continue;
            }

            // Only liters added to a source need stock (what the line already holds stays reserved for it).
            $addMain = round(max(0, $new['main_quantity_liters'] - (float) $old->main_quantity_liters), 2);
            $addF1 = round(max(0, $new['f1_quantity_liters'] - (float) $old->f1_quantity_liters), 2);
            if ($addMain > 0 || $addF1 > 0) {
                $extra[$index] = ['main_quantity_liters' => $addMain, 'f1_quantity_liters' => $addF1] + $new;
            }

            $updates[(int) $old->id] = [
                'quantity_liters' => $new['quantity_liters'],
                'unit_price' => $new['unit_price'],
                'f1_percentage' => $new['f1_percentage'],
                'f1_purchase_item_id' => $new['f1_quantity_liters'] > 0 ? $old->f1_purchase_item_id : null,
                'f1_garage_stock_id' => $new['f1_quantity_liters'] > 0 ? $old->f1_garage_stock_id : null,
                'f1_garage_tank_id' => $new['f1_quantity_liters'] > 0 ? $old->f1_garage_tank_id : null,
                'f1_price' => $new['f1_price'],
                'f1_unit_price' => $new['f1_unit_price'],
                'main_quantity_liters' => $new['main_quantity_liters'],
                'f1_quantity_liters' => $new['f1_quantity_liters'],
                'line_total' => $new['line_total'],
            ];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        if ($extra !== []) {
            $this->assertPurchaseStock($extra, (string) $row->delivery_type, $this->garageLotIdsOfSale((int) $row->id));
        }

        $total = round(collect($updates)->sum('line_total'), 2);
        $paid = $this->paidTotalForSale((int) $row->id);
        if ($total < $paid) {
            throw ValidationException::withMessages(['sale' => 'The corrected total (PHP '.number_format($total, 2).') would be less than the PHP '.number_format($paid, 2).' already paid. Payments are never changed, so the total must stay at or above it.']);
        }

        return $updates;
    }

    /**
     * Part 19: sales whose fuel already moved: a stock-out (not cancelled), a lift row (not cancelled, lift not deleted)
     * or delivered liters.
     *
     * @param  Collection<int, int>  $saleIds
     * @return array<int, bool>
     */
    private function saleFuelMovedMap(Collection $saleIds): array
    {
        $ids = $saleIds->map(fn (mixed $id): int => (int) $id)->filter()->unique()->values()->all();
        if ($ids === []) {
            return [];
        }

        $moved = collect()
            ->merge(DB::table('stock_outs')->whereIn('sale_id', $ids)->where('status', '!=', 'cancelled')->pluck('sale_id'))
            ->merge(DB::table('haul_allocations')->join('hauls', 'hauls.id', '=', 'haul_allocations.haul_id')->whereNull('hauls.deleted_at')
                ->where('haul_allocations.status', '!=', 'cancelled')->whereIn('haul_allocations.sale_id', $ids)->pluck('haul_allocations.sale_id'))
            ->merge(DB::table('sale_items')->whereIn('sale_id', $ids)->where('fulfilled_quantity_liters', '>', 0)->pluck('sale_id'))
            ->map(fn (mixed $id): int => (int) $id)
            ->flip();

        return collect($ids)->mapWithKeys(fn (int $id): array => [$id => $moved->has($id)])->all();
    }

    private function hasSaleDependentActivity(int $saleId): bool
    {
        return DB::table('payments')->where('sale_id', $saleId)->exists()
            || DB::table('stock_outs')->where('sale_id', $saleId)->exists()
            // A deleted lift's delivery rows no longer hold the order.
            || DB::table('haul_allocations')->join('hauls', 'hauls.id', '=', 'haul_allocations.haul_id')->whereNull('hauls.deleted_at')->where('haul_allocations.sale_id', $saleId)->exists()
            || DB::table('sale_items')->where('sale_id', $saleId)->where('fulfilled_quantity_liters', '>', 0)->exists();
    }

    /**
     * @param  Collection<int, int>  $saleIds
     * @return array<int, bool>
     */
    private function saleDependencyMap(Collection $saleIds): array
    {
        $ids = $saleIds
            ->map(fn (mixed $id): int => (int) $id)
            ->filter()
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return [];
        }

        $dependentIds = collect()
            ->merge(DB::table('payments')->whereIn('sale_id', $ids->all())->pluck('sale_id'))
            ->merge(DB::table('stock_outs')->whereIn('sale_id', $ids->all())->pluck('sale_id'))
            ->merge(DB::table('haul_allocations')->join('hauls', 'hauls.id', '=', 'haul_allocations.haul_id')->whereNull('hauls.deleted_at')->whereIn('haul_allocations.sale_id', $ids->all())->pluck('haul_allocations.sale_id'))
            ->merge(DB::table('sale_items')->whereIn('sale_id', $ids->all())->where('fulfilled_quantity_liters', '>', 0)->pluck('sale_id'))
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->all();

        $dependentSet = array_fill_keys($dependentIds, true);

        return $ids
            ->mapWithKeys(fn (int $id): array => [$id => isset($dependentSet[$id])])
            ->all();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function changesProtectedSaleFields(object $row, array $data): bool
    {
        $shape = fn (array $item): array => [
            'purchase_item_id' => $item['purchase_item_id'] ? (int) $item['purchase_item_id'] : null,
            'fuel_type_id' => (int) $item['fuel_type_id'],
            'quantity_liters' => number_format((float) $item['quantity_liters'], 2, '.', ''),
            'unit_price' => number_format((float) $item['unit_price'], 2, '.', ''),
            'f1_percentage' => number_format((float) $item['f1_percentage'], 2, '.', ''),
            'f1_purchase_item_id' => (float) $item['f1_quantity_liters'] > 0 && $item['f1_purchase_item_id'] ? (int) $item['f1_purchase_item_id'] : null,
            'garage_stock_id' => ($item['garage_stock_id'] ?? null) ? (int) $item['garage_stock_id'] : null,
            'f1_garage_stock_id' => (float) $item['f1_quantity_liters'] > 0 && ($item['f1_garage_stock_id'] ?? null) ? (int) $item['f1_garage_stock_id'] : null,
            'garage_tank_id' => ($item['garage_tank_id'] ?? null) ? (int) $item['garage_tank_id'] : null,
            'f1_garage_tank_id' => (float) $item['f1_quantity_liters'] > 0 && ($item['f1_garage_tank_id'] ?? null) ? (int) $item['f1_garage_tank_id'] : null,
            'f1_unit_price' => number_format((float) $item['f1_quantity_liters'] > 0 ? (float) ($item['f1_price'] ?? $item['f1_unit_price']) : 0, 2, '.', ''),
        ];

        // Part 18 #4: an Edit form whose lines can no longer change sends none; missing lines mean unchanged.
        if (empty($data['items'])) {
            return (int) $row->customer_id !== (int) $data['customer_id']
                || (string) $row->sale_date !== (string) $data['sale_date'];
        }

        $existingItems = DB::table('sale_items')
            ->where('sale_id', $row->id)
            ->orderBy('id')
            ->get(['purchase_item_id', 'fuel_type_id', 'quantity_liters', 'unit_price', 'f1_percentage', 'f1_purchase_item_id', 'garage_stock_id', 'f1_garage_stock_id', 'garage_tank_id', 'f1_garage_tank_id', 'f1_price', 'f1_unit_price', 'f1_quantity_liters'])
            ->map(fn (object $item): array => $shape((array) $item))
            ->all();

        $submittedItems = collect($this->normalizedSaleItems($data, (int) $row->id))
            ->map(fn (array $item): array => $shape($item))
            ->all();

        return (int) $row->customer_id !== (int) $data['customer_id']
            || (string) $row->sale_date !== (string) $data['sale_date']
            || $existingItems !== $submittedItems;
    }

    /**
     * Part 15 #6: SLS-FUEL-NUMBER, FUEL being the main fuel of the first order line (F1 portions don't change it).
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    private function saleCode(array $items): string
    {
        return $this->codes->next(RecordCodeService::SALE, (int) ($items[0]['fuel_type_id'] ?? 0));
    }

    private function blankToNull(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function saleTotalForUpdate(int $saleId): float
    {
        DB::table('sale_items')
            ->where('sale_id', $saleId)
            ->lockForUpdate()
            ->get(['id']);

        return round((float) DB::table('sale_items')
            ->where('sale_id', $saleId)
            ->sum('line_total'), 2);
    }

    private function paidTotalForSale(int $saleId): float
    {
        return round((float) ActivePayments::query()
            ->where('sale_id', $saleId)
            ->sum('amount'), 2);
    }

    private function paymentScheduleForUpdate(int $paymentScheduleId, int $saleId): ?object
    {
        return DB::table('payment_schedules')
            ->where('id', $paymentScheduleId)
            ->where('sale_id', $saleId)
            ->lockForUpdate()
            ->first([
                'id',
                'sale_id',
                'due_date',
                'amount_due',
                'status',
            ]);
    }

    private function paidTotalForSchedule(int $paymentScheduleId): float
    {
        return round((float) ActivePayments::query()
            ->where('payment_schedule_id', $paymentScheduleId)
            ->sum('amount'), 2);
    }

    /**
     * Record an actual customer payment and reconcile the authoritative balances.
     *
     * @return array{reference_id: int, response_reference: string}
     */
    private function recordPayment(
        int $saleId,
        ?int $paymentScheduleId,
        string $paymentDate,
        float $amount,
        string $method,
        ?string $referenceNumber,
        ?string $remarks,
        int $receivedBy
    ): array {
        if ($this->duplicatePaymentExists(
            $saleId,
            $paymentScheduleId,
            $paymentDate,
            $amount,
            $method,
            $referenceNumber
        )) {
            throw new \RuntimeException('This payment has already been recorded.');
        }

        return $this->idempotencyService->retryOnCollision('payment_code', function () use (
            $saleId,
            $paymentScheduleId,
            $paymentDate,
            $amount,
            $method,
            $referenceNumber,
            $remarks,
            $receivedBy
        ): array {
            $paymentCode = $this->nextCode('payments', 'payment_code', 'PAY');

            $paymentId = DB::table('payments')->insertGetId([
                'payment_code' => $paymentCode,
                'sale_id' => $saleId,
                'payment_schedule_id' => $paymentScheduleId,
                'payment_date' => $paymentDate,
                'amount' => $amount,
                'method' => $method,
                'reference_number' => $referenceNumber,
                'remarks' => $remarks,
                'received_by' => $receivedBy,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->saleConfirmationService->reconcile($saleId);
            $this->updatePaymentScheduleStatuses($saleId);

            return [
                'reference_id' => $paymentId,
                'response_reference' => $paymentCode,
            ];
        });
    }

    private function duplicatePaymentExists(
        int $saleId,
        ?int $paymentScheduleId,
        string $paymentDate,
        float $amount,
        string $method,
        ?string $referenceNumber
    ): bool {
        $query = ActivePayments::query()
            ->where('sale_id', $saleId)
            ->where('payment_date', $paymentDate)
            ->where('amount', $amount)
            ->where('method', $method);

        if ($paymentScheduleId) {
            $query->where('payment_schedule_id', $paymentScheduleId);
        } else {
            $query->whereNull('payment_schedule_id');
        }

        if ($referenceNumber === null) {
            $query->whereNull('reference_number');
        } else {
            $query->where('reference_number', $referenceNumber);
        }

        return $query->exists();
    }

    private function updatePaymentScheduleStatuses(int $saleId): void
    {
        $schedules = DB::table('payment_schedules')
            ->where('sale_id', $saleId)
            ->lockForUpdate()
            ->get(['id', 'due_date', 'amount_due']);

        $scheduleIds = $schedules
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->filter()
            ->values();

        $paidBySchedule = $scheduleIds->isEmpty()
            ? collect()
            : ActivePayments::query()
                ->whereIn('payment_schedule_id', $scheduleIds->all())
                ->selectRaw('payment_schedule_id, COALESCE(SUM(amount), 0) as paid')
                ->groupBy('payment_schedule_id')
                ->pluck('paid', 'payment_schedule_id');

        foreach ($schedules as $schedule) {
            $paid = round((float) ($paidBySchedule[(int) $schedule->id] ?? 0), 2);
            $status = $this->paymentScheduleStatus((float) $schedule->amount_due, $paid, (string) $schedule->due_date);

            DB::table('payment_schedules')
                ->where('id', $schedule->id)
                ->update([
                    'status' => $status,
                    'updated_at' => now(),
                ]);
        }
    }

    private function paymentScheduleStatus(float $amountDue, float $paid, string $dueDate): string
    {
        if (round($paid, 2) >= round($amountDue, 2)) {
            return 'paid';
        }

        if ($paid > 0) {
            return 'partially_paid';
        }

        return 'unpaid';
    }

    private function salePaymentStatus(float $saleTotal, float $totalPaid): string
    {
        if ($totalPaid <= 0) {
            return 'unpaid';
        }

        return round($totalPaid, 2) >= round($saleTotal, 2) ? 'paid' : 'partially_paid';
    }

    private function receivableStatusForSale(float $saleTotal, float $totalPaid, mixed $dueDate = null): string
    {
        if ($totalPaid <= 0) {
            return 'unpaid';
        }

        if (round($totalPaid, 2) >= round($saleTotal, 2)) {
            return 'paid';
        }

        return 'partially_paid';
    }

    /**
     * SQL mirror of receivableStatusForSale() so the Status filter matches the Status column.
     */
    private function whereReceivableStatus(Builder $query, string $status): Builder
    {
        if ($status === 'cancelled') {
            return $query->where('sales.status', 'cancelled');
        }

        $paid = 'ROUND(COALESCE(payments_total.total_paid, 0), 2)';
        $total = 'ROUND(items_total.sale_total, 2)';

        $query->where('sales.status', '!=', 'cancelled');

        return match ($status) {
            'paid', 'clear' => $query->whereRaw("{$paid} >= {$total}"),
            'unpaid', 'pending' => $query->whereRaw("{$paid} <= 0"),
            default => $query->whereRaw("{$paid} > 0 AND {$paid} < {$total}"),
        };
    }

    /**
     * @param  Collection<int, int>  $saleIds
     * @return array<int, string|null>
     */
    private function latestPaymentDatesForSales(Collection $saleIds): array
    {
        $ids = $saleIds
            ->map(fn (mixed $id): int => (int) $id)
            ->filter()
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return [];
        }

        return ActivePayments::query()
            ->whereIn('sale_id', $ids->all())
            ->selectRaw('sale_id, MAX(payment_date) as latest_payment_date')
            ->groupBy('sale_id')
            ->pluck('latest_payment_date', 'sale_id')
            ->mapWithKeys(fn (mixed $date, mixed $saleId): array => [(int) $saleId => $date ? (string) $date : null])
            ->all();
    }

    private function nextCode(string $table, string $column, string $prefix): string
    {
        do {
            $code = $prefix.'-'.now()->format('ymd').'-'.Str::upper(Str::random(5));
        } while (DB::table($table)->where($column, $code)->exists());

        return $code;
    }

    private function defaultPaymentTerms(string $paymentMethod): string
    {
        return $paymentMethod === 'advance_payment' ? 'advance' : 'installment';
    }

    /**
     * Offered values, plus a retired one only when the record being edited already uses it.
     *
     * @param  array<int, string>  $offered
     * @param  array<int, string>  $legacy
     * @return array<int, string>
     */
    private function allowedValues(array $offered, array $legacy, ?string $current): array
    {
        return in_array($current, $legacy, true) ? [...$offered, $current] : $offered;
    }

    /**
     * @param  Collection<int, int>  $saleIds
     * @return array<int, array<int, array<string, mixed>>>
     */
    private function itemsForSales(Collection $saleIds): array
    {
        $ids = $saleIds
            ->map(fn (mixed $id): int => (int) $id)
            ->filter()
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return [];
        }

        $items = DB::table('sale_items')
            ->join('fuel_types', 'fuel_types.id', '=', 'sale_items.fuel_type_id')
            ->leftJoin('purchase_items as main_items', 'main_items.id', '=', 'sale_items.purchase_item_id')
            ->leftJoin('purchases as main_purchases', 'main_purchases.id', '=', 'main_items.purchase_id')
            ->leftJoin('purchase_items as f1_items', 'f1_items.id', '=', 'sale_items.f1_purchase_item_id')
            ->leftJoin('purchases as f1_purchases', 'f1_purchases.id', '=', 'f1_items.purchase_id')
            ->leftJoin('storage_locations as main_tanks', 'main_tanks.id', '=', 'sale_items.garage_tank_id')
            ->leftJoin('storage_locations as f1_tanks', 'f1_tanks.id', '=', 'sale_items.f1_garage_tank_id')
            ->whereIn('sale_items.sale_id', $ids->all())
            ->orderBy('sale_items.sale_id')
            ->orderBy('sale_items.id')
            ->get([
                'sale_items.sale_id',
                'sale_items.fuel_type_id',
                'sale_items.purchase_item_id',
                'sale_items.f1_purchase_item_id',
                'sale_items.garage_stock_id',
                'sale_items.f1_garage_stock_id',
                'sale_items.garage_tank_id',
                'sale_items.f1_garage_tank_id',
                'main_tanks.name as tank_name',
                'f1_tanks.name as f1_tank_name',
                'sale_items.id as sale_item_id',
                'sale_items.quantity_liters',
                'sale_items.unit_price',
                'sale_items.f1_price',
                'sale_items.f1_unit_price',
                'sale_items.line_total',
                'sale_items.fulfilled_quantity_liters',
                'sale_items.f1_percentage',
                'sale_items.f1_quantity_liters',
                'fuel_types.name as fuel_name',
                'fuel_types.code as fuel_code',
                'main_purchases.purchase_code as purchase_code',
                'f1_purchases.purchase_code as f1_purchase_code',
            ])
            ->groupBy(fn (object $item): int => (int) $item->sale_id);

        // Part 18 add-on: a tank line's source is "Garage — Premium Tank 1 (avg ₱55.20/L)": the average its release was costed
        // at (and the purchases it drew from), or the tank's current average until it is released.
        $tankLines = $items->flatten(1)->filter(fn (object $item): bool => $item->garage_tank_id || $item->f1_garage_tank_id);
        $tankAverages = $tankLines->isEmpty() ? collect() : app(GarageStockService::class)->tanks()->map(fn (object $tank): ?float => $tank->avg_cost);
        $tankReleases = collect();
        if ($tankLines->isNotEmpty()) {
            $releases = DB::table('stock_outs')
                ->where('status', 'released')
                ->whereIn('sale_item_id', $tankLines->pluck('sale_item_id')->all())
                ->whereExists(fn (Builder $query): Builder => $query->selectRaw('1')->from('stock_out_draws')->whereColumn('stock_out_draws.stock_out_id', 'stock_outs.id'))
                ->orderBy('id')
                ->get(['id', 'sale_item_id', 'portion', 'unit_cost']);
            $draws = app(GarageStockService::class)->drawsByStockOut($releases->pluck('id')->map(fn (mixed $id): int => (int) $id)->all());
            $tankReleases = $releases->groupBy(fn (object $release): string => $release->sale_item_id.':'.($release->portion === 'f1' ? 'f1' : 'main'))
                ->map(fn ($rows): array => [
                    'unit_cost' => (float) $rows->last()->unit_cost,
                    'codes' => $rows->flatMap(fn (object $release) => $draws->get((int) $release->id, collect())->pluck('purchase_code'))->unique()->implode(', '),
                ]);
        }
        $tankSource = function (?string $name, mixed $tankId, int $saleItemId, string $portion) use ($tankAverages, $tankReleases): string {
            $release = $tankReleases->get($saleItemId.':'.$portion);
            $average = $release['unit_cost'] ?? $tankAverages->get((int) $tankId);

            return 'Garage — '.($name ?: 'tank').($average !== null ? ' (avg ₱'.number_format((float) $average, 2).'/L)' : '').($release ? ': '.$release['codes'] : '');
        };

        return $ids
            ->mapWithKeys(fn (int $saleId): array => [
                $saleId => ($items[$saleId] ?? collect())
                    ->map(function (\stdClass $item) use ($tankSource): array {
                        $main = round((float) $item->quantity_liters - (float) $item->f1_quantity_liters, 2);
                        $mainSource = $item->garage_tank_id ? $tankSource($item->tank_name, $item->garage_tank_id, (int) $item->sale_item_id, 'main') : ($item->purchase_code ?: '—');
                        $f1Source = $item->f1_garage_tank_id ? $tankSource($item->f1_tank_name, $item->f1_garage_tank_id, (int) $item->sale_item_id, 'f1') : ($item->f1_purchase_code ?: '—');

                        return [
                            'fuel_type_id' => (int) $item->fuel_type_id,
                            'fuel_name' => $item->fuel_name,
                            'fuel_code' => $item->fuel_code,
                            'purchase_item_id' => $item->purchase_item_id ? (int) $item->purchase_item_id : null,
                            'purchase_code' => $item->purchase_code,
                            'f1_purchase_item_id' => $item->f1_purchase_item_id ? (int) $item->f1_purchase_item_id : null,
                            'f1_purchase_code' => $item->f1_purchase_code,
                            'garage_stock_id' => $item->garage_stock_id ? (int) $item->garage_stock_id : null,
                            'f1_garage_stock_id' => $item->f1_garage_stock_id ? (int) $item->f1_garage_stock_id : null,
                            'garage_tank_id' => $item->garage_tank_id ? (int) $item->garage_tank_id : null,
                            'f1_garage_tank_id' => $item->f1_garage_tank_id ? (int) $item->f1_garage_tank_id : null,
                            'quantity_liters' => $item->quantity_liters,
                            'unit_price' => $item->unit_price,
                            'f1_price' => (float) ($item->f1_price ?? $item->f1_unit_price),
                            'f1_unit_price' => (float) ($item->f1_price ?? $item->f1_unit_price),
                            'line_total' => $item->line_total,
                            'fulfilled_quantity_liters' => $item->fulfilled_quantity_liters,
                            // Where the liters are deducted from (Part 2 revisions).
                            'source' => trim($mainSource.((float) $item->f1_quantity_liters > 0 ? ' + F1 '.$f1Source : '')),
                            'f1_percentage' => (float) $item->f1_percentage,
                            'f1_quantity_liters' => (float) $item->f1_quantity_liters,
                            'main_quantity_liters' => $main,
                            'main_total' => round($main * (float) $item->unit_price, 2),
                            'f1_total' => round((float) $item->f1_quantity_liters * (float) ($item->f1_price ?? $item->f1_unit_price), 2),
                        ];
                    })
                    ->all(),
            ])
            ->all();
    }

    /**
     * Purchases already chosen on recorded sales stay selectable in their Edit forms even when sold out.
     *
     * @return array<int, int>
     */
    /** @return array<int, int> Part 18 add-on: garage tanks on open sales, so editing such a sale keeps its tank selectable */
    private function garageTankIdsOnSales(): array
    {
        return DB::table('sale_items')->whereIn('sale_items.sale_id', $this->visibleSaleIds)
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->whereNull('sales.deleted_at')
            ->whereNotIn('sales.delivery_status', ['delivered', 'cancelled'])
            ->get(['sale_items.garage_tank_id', 'sale_items.f1_garage_tank_id'])
            ->flatMap(fn (object $item): array => [$item->garage_tank_id, $item->f1_garage_tank_id])
            ->filter()->map(fn (mixed $id): int => (int) $id)->unique()->values()->all();
    }

    /** @return array<int, int> garage lots on open sales, so editing such a sale keeps its lot selectable */
    private function garageIdsOnSales(): array
    {
        return DB::table('sale_items')->whereIn('sale_items.sale_id', $this->visibleSaleIds)
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->whereNull('sales.deleted_at')
            ->whereNotIn('sales.delivery_status', ['delivered', 'cancelled'])
            ->selectRaw('sale_items.garage_stock_id as lot_id')->whereNotNull('sale_items.garage_stock_id')
            ->union(DB::table('sale_items')->whereIn('sale_id', $this->visibleSaleIds)->whereNotNull('f1_garage_stock_id')->selectRaw('f1_garage_stock_id as lot_id'))
            ->pluck('lot_id')->map(fn (mixed $id): int => (int) $id)->unique()->values()->all();
    }

    /**
     * Record Sales hint. Part 23 #9: one short line per fuel, shown once a fuel is chosen, e.g.
     * "Unleaded: 0 L in depot, 10,000 L in garage, 30,808 L on trucks". The numbers come from the same sources the
     * dropdown offers and assertPurchaseStock() validates: purchase lines' available depot liters (lines held for
     * reconciliation excluded), garage tanks' available liters, and fuel still on Lifted trucks.
     *
     * @return array{summary: ?string, fuels: array<string, string>}
     */
    private function stockHints(): array
    {
        $liters = fn (float $value): string => number_format($value, fmod($value, 1.0) === 0.0 ? 0 : 2).' L';
        $depot = $this->purchaseStock->lines()->reject(fn (object $line): bool => (bool) $line->requires_reconciliation)
            ->groupBy('fuel_code')->map(fn ($lines): float => round((float) $lines->sum(fn (object $line): float => max(0, (float) $line->available)), 2));
        $garage = app(GarageStockService::class)->tankOptions()->groupBy('fuel_code')->map(fn ($tanks): float => round((float) $tanks->sum('available'), 2));
        $carrying = DB::table('hauls')->join('fuel_types', 'fuel_types.id', '=', 'hauls.fuel_type_id')->whereNull('hauls.deleted_at')
            ->whereIn('hauls.status', \App\Services\LiftAllocationService::CARRYING_STATUSES)->get(['hauls.id', 'fuel_types.code as fuel_code']);
        $load = app(\App\Services\LiftAllocationService::class)->loadSummaryByHaul($carrying->pluck('id')->map(fn (mixed $id): int => (int) $id)->all());
        $truck = $carrying->groupBy('fuel_code')->map(fn ($hauls): float => round((float) $hauls->sum(fn (object $haul): float => (float) ($load[(int) $haul->id]['remaining'] ?? 0)), 2));

        $fuels = DB::table('fuel_types')->where('status', 'active')->whereIn('code', array_keys(config('fuels.approved', [])))->orderBy('name')->get(['code', 'name'])
            ->mapWithKeys(fn (object $fuel): array => [$fuel->code => $fuel->name.': '.$liters($depot[$fuel->code] ?? 0.0).' in depot, '
                .$liters($garage[$fuel->code] ?? 0.0).' in garage, '.$liters($truck[$fuel->code] ?? 0.0).' on trucks'])
            ->all();

        return ['summary' => null, 'fuels' => $fuels];
    }

    /** Part 23 #9: a specific, user-safe reason for a database error while saving a sale (the details go to the log). */
    private function saleSaveErrorMessage(QueryException $exception, array $data): string
    {
        $reference = 'SALE-'.now()->format('YmdHis').'-'.substr(md5($exception->getMessage()), 0, 6);
        \Illuminate\Support\Facades\Log::error('Sale could not be saved', ['reference' => $reference, 'sql_state' => $exception->getCode(), 'error' => $exception->getMessage()]);
        // The driver's own error text names the violated key; getMessage() also carries the whole INSERT (every column).
        $message = (string) ($exception->errorInfo[2] ?? $exception->getPrevious()?->getMessage() ?? $exception->getMessage());
        $duplicate = str_contains($message, 'UNIQUE constraint failed') || str_contains($message, 'Duplicate entry');

        return match (true) {
            $duplicate && str_contains($message, 'sales_order_number') => 'Sales Order No. '.($data['sales_order_number'] ?? '').' is already used by another sale. Enter a different Sales Order No.',
            $duplicate && str_contains($message, 'sale_code') => 'A new Sales ID could not be assigned because the next number is already in use. Please try again; if it repeats, contact the administrator (reference '.$reference.').',
            str_contains($message, 'foreign key') || $exception->getCode() === '23000' => 'The sale refers to a customer, purchase, truck or driver that no longer exists. Reload the page and choose again (reference '.$reference.').',
            default => 'The sale could not be saved because of a database error. Nothing was recorded. Please try again or contact the administrator (reference '.$reference.').',
        };
    }

    private function purchaseIdsOnSales(): array
    {
        return DB::table('sale_items')->whereIn('sale_items.sale_id', $this->visibleSaleIds)->whereNotNull('purchase_item_id')->distinct()->pluck('purchase_item_id')
            ->merge(DB::table('sale_items')->whereIn('sale_id', $this->visibleSaleIds)->whereNotNull('f1_purchase_item_id')->distinct()->pluck('f1_purchase_item_id'))
            ->map(fn (mixed $id): int => (int) $id)->unique()->values()->all();
    }

    private function fuelTypeOptions()
    {
        // Part 2 revisions: a fuel's stock is the remaining liters of its purchases.
        $onHand = $this->purchaseStock->onHandByFuel();

        return DB::table('fuel_types')
            ->where('status', 'active')
            ->whereIn('code', array_keys(config('fuels.approved', ['F1' => true, 'UNL' => true, 'DSL' => true, 'PREM' => true])))
            ->orderBy('name')
            ->get(['id', 'name', 'code'])
            ->map(function (object $fuel) use ($onHand): object {
                $fuel->available_liters = round((float) ($onHand[$fuel->id] ?? 0), 2);

                return $fuel;
            });
    }

    private function refundsForSales(Collection $saleIds): array
    {
        if ($saleIds->isEmpty() || ! Schema::hasTable('sale_refunds')) return [];
        return DB::table('sale_refunds')->whereIn('sale_id', $saleIds->all())->orderBy('id')->get()
            ->groupBy('sale_id')->map(fn (Collection $rows) => $rows->map(fn (object $r): array => [
                'id' => (int) $r->id, 'amount_raw' => (float) $r->amount, 'amount' => $this->formatNumber($r->amount),
                'date' => $this->formatDate($r->refund_date), 'date_value' => (string) $r->refund_date,
                // Part 19: refunds saved before the method list kept labels ("Bank Transfer"); read them as the stored value.
                'method_value' => $method = $this->refundMethodValue((string) $r->method), 'method' => ucwords(str_replace('_', ' ', $method)),
                'reference' => $r->reference_number ?: 'N/A', 'remarks' => $r->remarks ?: 'N/A',
            ])->all())->all();
    }

    private function refundMethodValue(string $method): string
    {
        return strtolower(str_replace([' ', '-'], '_', trim($method)));
    }

    /**
     * Part 19: field-level history of sale corrections and refund edits (newest first), for the sale's Edit modal.
     *
     * @param  Collection<int, int>  $saleIds
     * @return array<int, array<int, array<string, string>>>
     */
    private function changeLogsForSales(Collection $saleIds): array
    {
        if ($saleIds->isEmpty() || ! Schema::hasTable('sale_change_logs')) {
            return [];
        }

        // `sale_code` was added after the original audit table. Keep the history
        // page usable while an existing installation is between migrations (or
        // when a deployment is rolled back) instead of making the whole sales
        // page fail with an unknown-column exception.
        $columns = [
            'sale_change_logs.sale_id',
            'sale_change_logs.field',
            'sale_change_logs.old_value',
            'sale_change_logs.new_value',
            'sale_change_logs.created_at',
            'users.name as changed_by_name',
        ];
        if (Schema::hasColumn('sale_change_logs', 'sale_code')) {
            $columns[] = 'sale_change_logs.sale_code';
        }

        return DB::table('sale_change_logs')
            ->leftJoin('users', 'users.id', '=', 'sale_change_logs.changed_by')
            ->whereIn('sale_change_logs.sale_id', $saleIds->all())
            ->orderByDesc('sale_change_logs.id')
            ->get($columns)
            ->groupBy('sale_id')
            ->map(fn (Collection $rows): array => $rows->map(fn (object $log): array => [
                'field' => $this->changeLogFieldLabel((string) $log->field),
                'old' => $log->old_value ?? '—',
                'new' => $log->new_value ?? '—',
                'by' => $log->changed_by_name ?? 'N/A',
                'at' => $this->formatDateTime($log->created_at),
            ])->all())
            ->all();
    }

    /** "items.0.quantity_liters" reads "Line 1 QTY"; "refunds.4.amount" reads "Refund #4 Amount". */
    private function changeLogFieldLabel(string $field): string
    {
        $labels = [
            'quantity_liters' => 'QTY', 'unit_price' => 'Fuel Price', 'f1_percentage' => 'F1 %', 'f1_unit_price' => 'F1 Price',
            'purchase_item_id' => 'Purchase', 'f1_purchase_item_id' => 'F1 Purchase', 'amount' => 'Amount', 'refund_date' => 'Date',
            'method' => 'Method', 'reference_number' => 'Reference', 'remarks' => 'Remarks', 'sales_order_number' => 'Sales Order Number',
            'customer_id' => 'Customer', 'sale_date' => 'Transaction Date', 'payment_method' => 'Payment Method',
            'payment_terms' => 'Payment Terms', 'due_date' => 'Due Date',
        ];
        $parts = explode('.', $field);
        $name = $labels[end($parts)] ?? ucwords(str_replace('_', ' ', (string) end($parts)));

        return match (true) {
            count($parts) === 3 && $parts[0] === 'items' => 'Line '.((int) $parts[1] + 1).' '.$name,
            count($parts) === 3 && $parts[0] === 'refunds' => 'Refund #'.$parts[1].' '.$name,
            default => $name,
        };
    }

    /**
     * @param  Collection<int, int>  $saleIds
     * @return array<int, array<int, array<string, mixed>>>
     */
    private function paymentsForSales(Collection $saleIds): array
    {
        $ids = $saleIds
            ->map(fn (mixed $id): int => (int) $id)
            ->filter()
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return [];
        }

        $payments = DB::table('payments')
            ->leftJoin('users', 'users.id', '=', 'payments.received_by')
            ->leftJoin('payment_schedules', 'payment_schedules.id', '=', 'payments.payment_schedule_id')
            // Voided payments stay in the history, labelled, with who voided them, when and why.
            ->when(ActivePayments::voidSupported(), fn (Builder $query): Builder => $query->leftJoin('users as voiders', 'voiders.id', '=', 'payments.voided_by'))
            ->whereIn('payments.sale_id', $ids->all())
            ->orderBy('payments.sale_id')
            ->orderBy('payment_date')
            ->orderBy('payments.id')
            ->get([
                'payments.sale_id',
                'payments.id',
                'payments.payment_code',
                'payments.payment_date',
                'payments.amount',
                'payments.method',
                'payments.reference_number',
                'payments.remarks',
                'payment_schedules.due_date as schedule_due_date',
                'users.name as received_by_name',
                ...(ActivePayments::voidSupported()
                    ? ['payments.voided_at', 'payments.void_reason', 'voiders.name as voided_by_name']
                    : [DB::raw('NULL as voided_at'), DB::raw('NULL as void_reason'), DB::raw('NULL as voided_by_name')]),
            ])
            ->groupBy(fn (object $row): int => (int) $row->sale_id);

        return $ids
            ->mapWithKeys(fn (int $saleId): array => [
                $saleId => (function () use ($payments, $saleId): array {
                    $installment = 0;

                    // A by-reference closure: an arrow function would copy $installment and number every row #1.
                    return ($payments[$saleId] ?? collect())->values()->map(function (\stdClass $row) use (&$installment): array {
                        return [
                        'id' => (int) $row->id,
                        // Only payments that still count are numbered as installments.
                        'sequence' => $row->voided_at ? 'Voided' : 'Installment #'.(++$installment),
                        'code' => $row->payment_code,
                        'date' => $this->formatDate($row->payment_date),
                        'amount' => $this->formatNumber($row->amount),
                        'method' => $this->paymentMethodLabel($row->method),
                        'reference' => $row->reference_number ?: 'N/A',
                        'schedule' => $row->schedule_due_date ? 'Due '.$this->formatDate($row->schedule_due_date) : 'Unscheduled',
                        'recorded_by' => $row->received_by_name ?: 'N/A',
                        'remarks' => $row->remarks ?: 'N/A',
                        'status' => $row->voided_at ? 'Voided' : 'Recorded',
                        'voided' => $row->voided_at !== null,
                        'void_note' => $row->voided_at
                            ? 'Voided '.$this->formatDate($row->voided_at).' by '.($row->voided_by_name ?: 'N/A').': '.($row->void_reason ?: 'No reason recorded')
                            : null,
                        ];
                    })->all();
                })(),
            ])
            ->all();
    }

    /**
     * @param  Collection<int, int>  $saleIds
     * @return array<int, array<int, array<string, mixed>>>
     */
    private function paymentSchedulesForSales(Collection $saleIds): array
    {
        $ids = $saleIds
            ->map(fn (mixed $id): int => (int) $id)
            ->filter()
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return [];
        }

        $schedulePayments = ActivePayments::query()
            ->selectRaw('payment_schedule_id, COALESCE(SUM(amount), 0) as paid')
            ->whereNotNull('payment_schedule_id')
            ->groupBy('payment_schedule_id');

        $schedules = DB::table('payment_schedules')
            ->leftJoinSub($schedulePayments, 'schedule_payments', 'schedule_payments.payment_schedule_id', '=', 'payment_schedules.id')
            ->whereIn('payment_schedules.sale_id', $ids->all())
            ->orderBy('payment_schedules.sale_id')
            ->orderBy('payment_schedules.due_date')
            ->orderBy('payment_schedules.id')
            ->get([
                'payment_schedules.sale_id',
                'payment_schedules.id',
                'payment_schedules.due_date',
                'payment_schedules.amount_due',
                'payment_schedules.status',
                DB::raw('COALESCE(schedule_payments.paid, 0) as paid'),
            ])
            ->groupBy(fn (object $row): int => (int) $row->sale_id);

        return $ids
            ->mapWithKeys(fn (int $saleId): array => [
                $saleId => ($schedules[$saleId] ?? collect())
                    ->values()
                    ->map(function (object $row, int $index): array {
                        $remaining = max(0, round((float) $row->amount_due - (float) $row->paid, 2));

                        return [
                            'id' => (int) $row->id,
                            'sequence' => 'Installment #'.($index + 1),
                            'due_date' => $this->formatDate($row->due_date),
                            'amount_due' => $this->formatNumber($row->amount_due),
                            'paid' => $this->formatNumber($row->paid),
                            'remaining' => $this->formatNumber($remaining),
                            'status' => $this->label($row->status),
                            'is_payable' => $remaining > 0,
                            'label' => 'Installment #'.($index + 1).' / Due '.$this->formatDate($row->due_date).' / Remaining '.$this->formatNumber($remaining),
                        ];
                    })
                    ->all(),
            ])
            ->all();
    }

    /**
     * @param  array<int, string>  $columns
     */
    private function search(Builder $query, string $term, array $columns): Builder
    {
        return $query->where(function (Builder $query) use ($term, $columns): void {
            foreach ($columns as $column) {
                $query->orWhere($column, 'like', '%'.$term.'%');
            }
        });
    }

    /**
     * @param  Collection<int, int>  $customerIds
     * @return array<int, string>
     */
    private function transactionSummaries(Collection $customerIds): array
    {
        $ids = $customerIds
            ->map(fn (mixed $id): int => (int) $id)
            ->filter()
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return [];
        }

        $salesCounts = DB::table('sales')
            ->whereIn('customer_id', $ids->all())
            ->whereNull('deleted_at')
            ->selectRaw('customer_id, COUNT(*) as sales_count')
            ->groupBy('customer_id')
            ->pluck('sales_count', 'customer_id');

        return $ids
            ->mapWithKeys(function (int $customerId) use ($salesCounts): array {
                $sales = (int) ($salesCounts[$customerId] ?? 0);

                return [
                    $customerId => $sales === 0
                        ? 'No transaction records found'
                        : $sales.' sales',
                ];
            })
            ->all();
    }

    private function salesRedirectRoute(Request $request): string
    {
        return str_starts_with((string) $request->route()?->getName(), 'admin.')
            ? 'admin.sales'
            : 'sales-officer.sales';
    }

    private function customersRedirectRoute(Request $request): string
    {
        return str_starts_with((string) $request->route()?->getName(), 'admin.')
            ? 'admin.sales.customers'
            : 'sales-officer.sales.customers';
    }

    /**
     * @param  Collection<int, int>  $customerIds
     * @return array<int, float>
     */
    private function customerOutstandingTotals(Collection $customerIds): array
    {
        $ids = $customerIds
            ->map(fn (mixed $id): int => (int) $id)
            ->filter()
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return [];
        }

        $payments = ActivePayments::query()
            ->selectRaw('sale_id, COALESCE(SUM(amount), 0) as total_paid')
            ->groupBy('sale_id');

        $items = DB::table('sale_items')
            ->selectRaw('sale_id, COALESCE(SUM(line_total), 0) as sale_total')
            ->groupBy('sale_id');

        $totals = DB::table('sales')
            ->joinSub($items, 'items_total', 'items_total.sale_id', '=', 'sales.id')
            ->leftJoinSub($payments, 'payments_total', 'payments_total.sale_id', '=', 'sales.id')
            ->whereIn('sales.customer_id', $ids->all())
            ->whereNull('sales.deleted_at')
            ->where('sales.status', '!=', 'cancelled')
            ->selectRaw('sales.customer_id, COALESCE(SUM(CASE WHEN items_total.sale_total > COALESCE(payments_total.total_paid, 0) THEN items_total.sale_total - COALESCE(payments_total.total_paid, 0) ELSE 0 END), 0) as outstanding')
            ->groupBy('sales.customer_id')
            ->pluck('outstanding', 'customer_id');

        return $ids
            ->mapWithKeys(fn (int $customerId): array => [$customerId => round((float) ($totals[$customerId] ?? 0), 2)])
            ->all();
    }

    private function nextCustomerCode(): string
    {
        do {
            $code = 'CSM-'.now()->format('ymd').'-'.Str::upper(Str::random(5));
        } while (DB::table('customers')->where('customer_code', $code)->exists());

        return $code;
    }

    private function rowClass(?string $status): string
    {
        return match (strtolower(str_replace(' ', '_', (string) $status))) {
            // Part 13: only Unpaid rows are tinted (red); every other row is plain white and its pill keeps its color.
            'unpaid' => 'row-danger',
            default => '',
        };
    }

    private function label(?string $value): string
    {
        return ucwords(str_replace('_', ' ', (string) $value));
    }

    private function receivableStatusLabel(string $status): string
    {
        return match ($status) {
            'paid', 'clear', 'settled' => 'Paid',
            'partially_paid', 'partial' => 'Partially Paid',
            'unpaid', 'pending', 'overdue' => 'Unpaid',
            default => $this->label($status),
        };
    }

    private function paymentMethodLabel(?string $value): string
    {
        return match ($value) {
            'cash_on_delivery' => 'COD',
            'bank_transfer' => 'Banking',
            'advance_payment' => 'Advance Payment',
            'cheque' => 'Cheque',
            // Imported historical payment whose source states the amount and date but not the method.
            'not_recorded' => 'Not recorded (historical)',
            default => $value ? $this->label($value) : 'N/A',
        };
    }

    /**
     * Part 25 #2: the fuel with the Purchase ID(s) its liters come from, e.g. "Diesel · PUR-DSL-002" or, for a Depot
     * to Client order taking fuel from two purchases, "Diesel · PUR-DSL-002 + PUR-DSL-003". Garage tank lines and lines
     * recorded before purchases were chosen show the fuel alone.
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    private function fuelSummary(string $firstFuel, int $itemCount, array $items = []): string
    {
        $fuels = collect($items)->groupBy('fuel_name');
        if ($fuels->isNotEmpty()) {
            return $fuels->map(function ($lines, string $fuel): string {
                $codes = collect($lines)->pluck('purchase_code')->filter()->unique()->values();

                return trim($fuel).($codes->isNotEmpty() ? ' · '.$codes->implode(' + ') : '');
            })->implode('; ');
        }
        if ($itemCount <= 1) {
            return $firstFuel;
        }

        return trim($firstFuel).' + '.($itemCount - 1);
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     */
    private function itemPriceSummary(array $items): string
    {
        $prices = collect($items)
            ->pluck('unit_price')
            ->map(fn (mixed $price): string => $this->formatNumber($price))
            ->unique()
            ->values();

        return $prices->count() === 1 ? $prices->first() : 'Mixed';
    }

    private function formatDate(mixed $date): string
    {
        return $date ? date('n/j/Y', strtotime((string) $date)) : 'N/A';
    }

    private function formatDateTime(mixed $date): string
    {
        return $date ? date('n/j/Y h:i A', strtotime((string) $date)) : 'N/A';
    }

    private function formatNumber(mixed $value): string
    {
        return number_format((float) ($value ?? 0), 2);
    }

    /** Part 17 #7: the user who last changed the sale (edit, delivery status, payment, cancel). */
    private function markUpdatedBy(int $sale, Request $request): void
    {
        $updates = ['updated_at' => now()];
        if (Schema::hasColumn('sales', 'updated_by')) {
            $updates['updated_by'] = $request->user()->id;
        }

        DB::table('sales')->where('id', $sale)->update($updates);
    }

    /** Part 17 #7: "Name · 10/31/2026 09:54 AM" (N/A when the user is unknown). */
    private function actorLine(?string $name, mixed $at): string
    {
        return ($name ?: 'N/A').($at ? ' · '.$this->formatDateTime($at) : '');
    }

    private function sourceChangeFields(Collection $saleIds): array
    {
        if ($saleIds->isEmpty() || ! Schema::hasTable('sale_source_changes')) return [];
        return DB::table('sale_source_changes')->leftJoin('users as source_change_users', 'source_change_users.id', '=', 'sale_source_changes.changed_by')
            ->whereIn('sale_source_changes.sale_id', $saleIds)->orderByDesc('sale_source_changes.changed_at')->orderByDesc('sale_source_changes.id')
            ->get(['sale_source_changes.sale_id', 'sale_source_changes.to_delivery_type', 'sale_source_changes.source_label', 'sale_source_changes.changed_at', 'source_change_users.name as changed_by_name'])
            ->groupBy('sale_id')->map(function ($changes): string {
                $change = $changes->first();
                $type = self::DELIVERY_TYPES[$change->to_delivery_type] ?? $this->label($change->to_delivery_type);
                return 'Changed from Standard to '.$type.' ('.$change->source_label.') on '.$this->formatDateTime($change->changed_at).' by '.($change->changed_by_name ?: 'N/A');
            })->all();
    }

    /**
     * Depot to Client orders: the lift(s) carrying each sale, with their trucks (name), drivers and dates.
     *
     * @param  Collection<int, int>  $saleIds
     * @return array<int, array{codes: string, trucks: string, drivers: string, dates: string}>
     */
    private function liftsForSales(Collection $saleIds): array
    {
        if ($saleIds->isEmpty()) {
            return [];
        }

        return DB::table('haul_allocations')
            ->join('hauls', 'hauls.id', '=', 'haul_allocations.haul_id')
            ->join('trucks', 'trucks.id', '=', 'hauls.truck_id')
            ->join('users as drivers', 'drivers.id', '=', 'hauls.driver_user_id')
            ->whereNull('hauls.deleted_at')
            ->whereIn('haul_allocations.sale_id', $saleIds->all())
            ->orderBy('hauls.id')
            ->get(['haul_allocations.sale_id', 'haul_allocations.destination_type', 'haul_allocations.status as allocation_status', 'hauls.status as haul_status', 'hauls.haul_code', 'hauls.scheduled_at', 'hauls.hauled_at', 'trucks.name as truck_name', 'trucks.truck_code', 'drivers.name as driver_name'])
            ->groupBy('sale_id')
            ->map(fn (Collection $lifts): array => [
                'codes' => $lifts->pluck('haul_code')->unique()->implode(', '),
                'trucks' => $lifts->map(fn (object $lift): string => TruckLabel::make($lift->truck_name, $lift->truck_code))->unique()->implode(', '),
                'drivers' => $lifts->pluck('driver_name')->unique()->implode(', '),
                // The lift's date: when it was lifted, else when it is scheduled.
                'dates' => $lifts->map(fn (object $lift): string => $this->formatDateTime($lift->hauled_at ?? $lift->scheduled_at))->unique()->implode(', '),
                // Part 20 #2: the order is on a lift that already left the depot (what Delivered needs, see SaleConfirmationService).
                'lifted' => $lifts->contains(fn (object $lift): bool => $lift->destination_type === 'customer'
                    && $lift->allocation_status !== 'cancelled'
                    && in_array($lift->haul_status, ['lifted', 'completed'], true)),
            ])
            ->all();
    }

    private function formatLiters(mixed $value): string
    {
        return $this->formatNumber($value).' L';
    }
}
