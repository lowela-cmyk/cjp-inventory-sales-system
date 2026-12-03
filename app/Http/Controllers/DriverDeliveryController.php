<?php

namespace App\Http\Controllers;

use App\Rules\ApprovedFuelType;
use App\Services\DriverSaleDeliveryService;
use App\Support\DepotLabel;
use App\Support\FilterDates;
use App\Support\TruckLabel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class DriverDeliveryController extends Controller
{
    private const TASK_STATUSES = ['scheduled', 'in_transit', 'lifted', 'completed', 'cancelled'];

    public function index(Request $request, DriverSaleDeliveryService $deliveries, string $state = 'tasks'): View
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'task_status' => ['nullable', Rule::in(self::TASK_STATUSES)],
            'depot_id' => ['nullable', 'integer', Rule::exists('depots', 'id')],
            'destination_type' => ['nullable', Rule::in(['garage', 'customer'])],
            'fuel_type_id' => [
                'nullable',
                'integer',
                ApprovedFuelType::rule(),
            ],
        ] + FilterDates::rules(single: null));
        $dates = FilterDates::range($data, single: null);
        $search = trim((string) ($data['search'] ?? ''));
        $filters = [
            'task_status' => $data['task_status'] ?? null,
            'depot_id' => $data['depot_id'] ?? null,
            'destination_type' => $data['destination_type'] ?? null,
            'fuel_type_id' => $data['fuel_type_id'] ?? null,
            'date_from' => $dates['from'],
            'date_to' => $dates['to'],
        ];
        $driverId = (int) $request->user()->id;
        // The Deliveries tab has its own search; it does not filter the lifts.
        $rows = $this->rows($driverId, $search === '' || $state === 'deliveries' ? null : $search, $filters);

        $activeTab = match (true) {
            in_array($state, ['hauled', 'no-hauled'], true) => 'hauled',
            $state === 'deliveries' => 'deliveries',
            default => 'schedule',
        };
        // Part 21 #1: the orders this driver delivers; the search box of the Deliveries tab filters them.
        $deliveryRows = $request->user()->role === 'driver'
            ? $deliveries->rows($driverId, $activeTab === 'deliveries' && $search !== '' ? $search : null)
            : collect();

        $schedulePages = \App\Support\TablePagination::collection($rows->where('group', 'schedule')->values(), 'driver_schedule_page');
        $hauledPages = \App\Support\TablePagination::collection($rows->where('group', 'hauled')->values(), 'driver_hauled_page');
        $deliveryPages = \App\Support\TablePagination::collection($deliveryRows, 'driver_deliveries_page');

        return view('driver.fuel-lifting', [
            'schedulePages' => $schedulePages,
            'hauledPages' => $hauledPages,
            'deliveryPages' => $deliveryPages,
            'activeTab' => $activeTab,
            'deliveryRows' => $deliveryPages->getCollection(),
            'driverName' => $request->user()->name,
            'search' => $search === '' ? null : $search,
            'filters' => $filters,
            'filterOptions' => $this->filterOptions($driverId),
            'driverProfile' => $this->driverProfile($driverId),
            'summaryCards' => $this->summaryCards($driverId),
            'scheduleRows' => $schedulePages->getCollection(),
            'hauledRows' => $hauledPages->getCollection(),
            'liftingStatusIdempotencyKey' => (string) Str::uuid(),
        ]);
    }

    public function storeWithdrawalReceipt(Request $request, int $haul): RedirectResponse|JsonResponse
    {
        $data = $request->validate([
            // Part 26 #5: a JPG, JPEG, PNG or WEBP photo, or a PDF scan. The extension and the detected content must
            // both match, so a renamed file is refused.
            'withdrawal_receipt' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'mimetypes:image/jpeg,image/png,image/webp,application/pdf', 'max:5120'],
            'withdrawal_notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $actorId = (int) $request->user()->id;
        $actingForDriver = in_array($request->user()->role, ['admin', 'dispatch_officer'], true);
        $redirectRoute = $request->user()->role === 'admin' ? 'admin.fuel-lifting.hauled' : 'dispatch.fuel-lifting.hauled';
        $row = $this->receiptLift($haul, $actorId, $actingForDriver);

        if (! $row) {
            $message = 'The selected lifting task is not assigned to your driver account or is not ready for receipt upload.';

            return $request->expectsJson()
                ? response()->json(['message' => $message, 'errors' => ['withdrawal_receipt' => [$message]]], 422)
                : back()->withErrors(['withdrawal_receipt' => $message])->withInput();
        }

        $file = $request->file('withdrawal_receipt');
        $extension = $file->guessExtension() ?: $file->extension();
        // Part 24 #4: the local disk does not throw (filesystems.php 'throw' => false), so a failed write (missing or
        // read-only storage/app/private on the host) used to return false. That false was saved as the receipt path,
        // read back as "no receipt", and the upload still reported success. The file must exist before the lift is
        // linked to it; otherwise nothing is saved and the user is told.
        $path = $file->storeAs('withdrawal-receipts', (string) Str::uuid().'.'.$extension, 'local');
        if (! is_string($path) || $path === '' || ! Storage::disk('local')->exists($path)) {
            if (is_string($path) && $path !== '') {
                Storage::disk('local')->delete($path);
            }
            \Illuminate\Support\Facades\Log::error('Withdrawal receipt could not be written to storage.', ['haul_id' => $row->id, 'disk_root' => config('filesystems.disks.local.root')]);
            $message = 'The receipt could not be saved on the server, so it was not linked to '.$row->haul_code.'. Try again; if it keeps failing, ask the administrator to check that the storage folder is writable.';

            return $request->expectsJson()
                ? response()->json(['message' => $message, 'errors' => ['withdrawal_receipt' => [$message]]], 500)
                : back()->withErrors(['withdrawal_receipt' => $message])->withInput();
        }
        $uploadedAt = now();

        try {
            // Part 20 #1: the replaced file is read under a row lock, so two uploads at once never delete each other's file.
            $previousPath = DB::transaction(function () use ($row, $path, $data, $uploadedAt, $actorId): ?string {
                $previous = DB::table('hauls')->where('id', $row->id)->lockForUpdate()->value('withdrawal_receipt_path');
                DB::table('hauls')
                    ->where('id', $row->id)
                    ->update([
                        'withdrawal_receipt_path' => $path,
                        'withdrawal_receipt_notes' => $data['withdrawal_notes'] ?? null,
                        'withdrawal_receipt_uploaded_at' => $uploadedAt,
                        'withdrawal_receipt_uploaded_by' => $actorId,
                        'updated_at' => $uploadedAt,
                    ]);

                return $previous;
            });
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete($path);

            throw $exception;
        }

        $this->deleteStoredReceipt($previousPath);

        // Part 11: the Schedule modal uploads in the background and updates itself from this answer.
        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Withdrawal receipt uploaded successfully.',
                'uploaded_at' => $this->formatDateTime($uploadedAt),
                'notes' => $data['withdrawal_notes'] ?? null,
                'url' => route('withdrawal-receipts.show', $row->id).'?v='.$uploadedAt->timestamp,
                'is_pdf' => str_ends_with(strtolower($path), '.pdf'),
            ]);
        }

        return redirect()
            ->route($redirectRoute)
            ->with('status', 'Withdrawal receipt uploaded successfully.');
    }

    /**
     * Part 20 #1: remove a lift's withdrawal receipt (Dispatch or Admin). The lift keeps
     * its quantity, truck, driver and dates; only the receipt reference and its file go. The request itself is kept in
     * activity_logs (RecordActivity), so the removal stays auditable.
     */
    public function destroyWithdrawalReceipt(Request $request, int $haul): RedirectResponse|JsonResponse
    {
        $actingForDriver = in_array($request->user()->role, ['admin', 'dispatch_officer'], true);
        $redirectRoute = $request->user()->role === 'admin' ? 'admin.fuel-lifting.hauled' : 'dispatch.fuel-lifting.hauled';
        $row = $this->receiptLift($haul, (int) $request->user()->id, $actingForDriver);
        $message = 'There is no withdrawal receipt to remove on this lift.';

        $removedPath = $row ? DB::transaction(function () use ($row): ?string {
            $path = DB::table('hauls')->where('id', $row->id)->lockForUpdate()->value('withdrawal_receipt_path');
            if (! $path) {
                return null;
            }
            DB::table('hauls')->where('id', $row->id)->update([
                'withdrawal_receipt_path' => null,
                'withdrawal_receipt_notes' => null,
                'withdrawal_receipt_uploaded_at' => null,
                'withdrawal_receipt_uploaded_by' => null,
                'updated_at' => now(),
            ]);

            return $path;
        }) : null;

        if (! $removedPath) {
            return $request->expectsJson()
                ? response()->json(['message' => $message, 'errors' => ['withdrawal_receipt' => [$message]]], 422)
                : back()->withErrors(['withdrawal_receipt' => $message]);
        }

        $this->deleteStoredReceipt($removedPath);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Withdrawal receipt removed.']);
        }

        return redirect()
            ->route($redirectRoute)
            ->with('status', 'Withdrawal receipt removed.');
    }

    /** The lift a receipt may be uploaded to or removed from: Lifted or Completed, and the user's own unless Admin. */
    private function receiptLift(int $haul, int $actorId, bool $actingForDriver): ?object
    {
        return DB::table('hauls')
            ->join('purchases', 'purchases.id', '=', 'hauls.purchase_id')
            ->where('hauls.id', $haul)
            ->when(! $actingForDriver, fn (Builder $query): Builder => $query->where('hauls.driver_user_id', $actorId))
            ->whereNull('hauls.deleted_at')
            ->whereNull('purchases.deleted_at')
            ->whereIn('hauls.status', ['lifted', 'completed'])
            ->first(['hauls.id', 'hauls.haul_code', 'hauls.withdrawal_receipt_path']);
    }

    private function deleteStoredReceipt(?string $path): void
    {
        if ($path && str_starts_with($path, 'withdrawal-receipts/') && ! str_contains($path, '..') && Storage::disk('local')->exists($path)) {
            Storage::disk('local')->delete($path);
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function rows(int $driverId, ?string $search, array $filters)
    {
        return $this->haulRows($driverId, $search, $filters)
            ->sortByDesc('sort_at')
            ->sortByDesc('id')
            ->values();
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function haulRows(int $driverId, ?string $search, array $filters)
    {
        $allocations = DB::table('haul_allocations')
            ->leftJoin('storage_locations', 'storage_locations.id', '=', 'haul_allocations.storage_location_id')
            ->leftJoin('customers', 'customers.id', '=', 'haul_allocations.customer_id')
            ->leftJoin('sales', 'sales.id', '=', 'haul_allocations.sale_id')
            ->selectRaw("
                haul_allocations.haul_id,
                GROUP_CONCAT(COALESCE(storage_locations.name, customers.company_name, customers.name, 'Unassigned')) as destination_names,
                GROUP_CONCAT(DISTINCT sales.sale_code) as sale_codes,
                GROUP_CONCAT(DISTINCT haul_allocations.destination_type) as destination_types,
                GROUP_CONCAT(DISTINCT haul_allocations.status) as allocation_statuses
            ")
            ->groupBy('haul_allocations.haul_id');

        $rows = DB::table('hauls')
            ->join('purchases', 'purchases.id', '=', 'hauls.purchase_id')
            ->join('depots', 'depots.id', '=', 'hauls.depot_id')
            ->join('fuel_types', 'fuel_types.id', '=', 'hauls.fuel_type_id')
            ->join('trucks', 'trucks.id', '=', 'hauls.truck_id')
            ->leftJoin('lifting_schedules', 'lifting_schedules.id', '=', 'hauls.lifting_schedule_id')
            ->leftJoinSub($allocations, 'allocations', 'allocations.haul_id', '=', 'hauls.id')
            ->where('hauls.driver_user_id', $driverId)
            ->whereNull('hauls.deleted_at')
            ->whereNull('purchases.deleted_at')
            ->when($search, fn (Builder $query): Builder => $this->search($query, $search, [
                'hauls.haul_code',
                'purchases.purchase_code',
                'fuel_types.name',
                'depots.name',
                'trucks.truck_code',
                'trucks.name',
                'hauls.status',
                'allocations.destination_names',
                'allocations.sale_codes',
            ]))
            ->when($filters['task_status'] ?? null, fn (Builder $query, string $status): Builder => $query->where('hauls.status', $status))
            ->when($filters['depot_id'] ?? null, fn (Builder $query, mixed $depotId): Builder => $query->where('hauls.depot_id', (int) $depotId))
            ->when($filters['destination_type'] ?? null, fn (Builder $query, string $destinationType): Builder => $query->whereExists(function ($subQuery) use ($destinationType): void {
                $subQuery->selectRaw('1')
                    ->from('haul_allocations')
                    ->whereColumn('haul_allocations.haul_id', 'hauls.id')
                    ->where('haul_allocations.destination_type', $destinationType);
            }))
            ->when($filters['fuel_type_id'] ?? null, fn (Builder $query, mixed $fuelTypeId): Builder => $query->where('hauls.fuel_type_id', (int) $fuelTypeId))
            ->when($filters['date_from'] ?? null, fn (Builder $query, string $date): Builder => $query->where('hauls.scheduled_at', '>=', CarbonImmutable::parse($date)->startOfDay()->toDateTimeString()))
            ->when($filters['date_to'] ?? null, fn (Builder $query, string $date): Builder => $query->where('hauls.scheduled_at', '<=', CarbonImmutable::parse($date)->endOfDay()->toDateTimeString()))
            ->orderByDesc('hauls.scheduled_at')
            ->orderByDesc('hauls.id')
            ->get([
                'hauls.id',
                'hauls.lifting_schedule_id',
                'hauls.haul_code',
                'hauls.atl_number',
                'hauls.scheduled_at',
                'hauls.hauled_at',
                'hauls.source_location',
                'hauls.withdrawal_receipt_path',
                'hauls.withdrawal_receipt_notes',
                'hauls.withdrawal_receipt_uploaded_at',
                'hauls.quantity_liters',
                'hauls.status',
                'purchases.purchase_code',
                'depots.name as depot_name',
                'depots.address as depot_address',
                'fuel_types.name as fuel_name',
                'lifting_schedules.schedule_code',
                'trucks.truck_code',
                'trucks.name as truck_name',
                'trucks.capacity_liters',
                'allocations.destination_names',
                'allocations.sale_codes',
                'allocations.destination_types',
                'allocations.allocation_statuses',
            ]);
        $f1Loads = $this->f1LoadsByHaul($rows->pluck('id')->all());

        return $rows
            ->map(function (object $row) use ($f1Loads): array {
                $truck = $row->truck_code
                    ? TruckLabel::make($row->truck_name, $row->truck_code)
                    : 'N/A';
                $destination = $row->destination_names ?: 'N/A';

                return [
                    'id' => 'driver-haul-'.$row->id,
                    'record_id' => (int) $row->id,
                    'kind' => 'Lift',
                    'raw_status' => $row->status,
                    'allowed_driver_statuses' => DriverLiftingStatusController::STATUS_TRANSITIONS[$row->status] ?? [],
                    'group' => in_array($row->status, ['lifted', 'completed', 'cancelled'], true) ? 'hauled' : 'schedule',
                    'sort_at' => (string) ($row->hauled_at ?: $row->scheduled_at ?: $row->id),
                    'cells' => [
                        $row->haul_code,
                        $row->purchase_code,
                        $row->depot_name,
                        $this->formatDateTime($row->hauled_at ?: $row->scheduled_at),
                        DepotLabel::make($row->depot_name, $row->depot_address),
                        $truck,
                        $this->formatNumber($row->capacity_liters),
                        $this->formatNumber($row->quantity_liters),
                        $this->label($row->status),
                    ],
                    'details' => [
                        'Assignment Type' => 'Lift',
                        'Lift Reference' => $row->haul_code,
                        'Schedule Reference' => $row->schedule_code ?: 'N/A',
                        'Purchase ID' => $row->purchase_code,
                        'Sale Reference' => $row->sale_codes ?: 'N/A',
                        'Source' => 'Depot',
                        'Pickup Depot' => $row->depot_name,
                        'Depot Address' => $row->depot_address ?: 'N/A',
                        'Source Reference' => $row->depot_name,
                        'Destination' => $destination,
                        'Destination Type' => $row->destination_types ? $this->label(str_replace(',', ', ', $row->destination_types)) : 'N/A',
                        'Fuel Type' => $row->fuel_name,
                        'ATL' => $row->atl_number ?: 'N/A',
                        // Part 9: F1 of a Depot to Client order is loaded at the garage onto this truck first.
                        'Load F1 at Garage' => $f1Loads[(int) $row->id] ?? 'None',
                        'Truck-ID' => $truck,
                        'Capacity' => $this->formatLiters($row->capacity_liters),
                        'Scheduled Quantity' => $this->formatLiters($row->quantity_liters),
                        'Scheduled Date' => $this->formatDateTime($row->scheduled_at),
                        'Completed Date' => $row->hauled_at ? $this->formatDateTime($row->hauled_at) : 'N/A',
                        'Allocation Status' => $row->allocation_statuses ? $this->label(str_replace(',', ', ', $row->allocation_statuses)) : 'N/A',
                        'Withdrawal Receipt' => $row->withdrawal_receipt_path ? 'Uploaded' : 'Not Uploaded',
                        'Withdrawal Uploaded At' => $row->withdrawal_receipt_uploaded_at ? $this->formatDateTime($row->withdrawal_receipt_uploaded_at) : 'N/A',
                        'Withdrawal Notes' => $row->withdrawal_receipt_notes ?: 'N/A',
                        'Status' => $this->label($row->status),
                    ],
                    'can_upload_withdrawal' => in_array($row->status, ['lifted', 'completed'], true),
                    'withdrawal_uploaded' => (bool) $row->withdrawal_receipt_path,
                    'withdrawal_uploaded_at' => $row->withdrawal_receipt_uploaded_at ? $this->formatDateTime($row->withdrawal_receipt_uploaded_at) : null,
                    'withdrawal_notes' => $row->withdrawal_receipt_notes ?: null,
                    // The uploaded image (served privately; the driver of the lift, admins and inventory may view it).
                    'withdrawal_url' => $row->withdrawal_receipt_path
                        ? route('withdrawal-receipts.show', $row->id).'?v='.strtotime((string) $row->withdrawal_receipt_uploaded_at)
                        : null,
                    'withdrawal_is_pdf' => str_ends_with(strtolower((string) $row->withdrawal_receipt_path), '.pdf'),
                ];
            })
            ->values();
    }

    /**
     * "400.00 L from F1 Tank 1 (SLS-...)" per haul, for lifts that carry a Depot to Client order's F1 portion.
     *
     * @param  array<int, int>  $haulIds
     * @return array<int, string>
     */
    private function f1LoadsByHaul(array $haulIds): array
    {
        if ($haulIds === []) {
            return [];
        }

        return DB::table('haul_allocations')
            ->leftJoin('storage_locations', 'storage_locations.id', '=', 'haul_allocations.f1_storage_location_id')
            ->leftJoin('sales', 'sales.id', '=', 'haul_allocations.sale_id')
            ->whereIn('haul_allocations.haul_id', $haulIds)
            ->where('haul_allocations.f1_quantity_liters', '>', 0)
            ->where('haul_allocations.status', '!=', 'cancelled')
            ->orderBy('haul_allocations.id')
            ->get(['haul_allocations.haul_id', 'haul_allocations.f1_quantity_liters', 'storage_locations.name as tank_name', 'sales.sale_code'])
            ->groupBy('haul_id')
            ->map(fn ($group): string => $group->map(fn (object $row): string => $this->formatLiters($row->f1_quantity_liters).' from '.($row->tank_name ?: 'N/A').' ('.$row->sale_code.')')->implode('; '))
            ->all();
    }

    private function filterOptions(int $driverId): array
    {
        $fuelIds = DB::table('hauls')
            ->where('driver_user_id', $driverId)
            ->whereNull('deleted_at')
            ->pluck('fuel_type_id')
            ->unique()
            ->values();
        $depotIds = DB::table('hauls')
            ->where('driver_user_id', $driverId)
            ->whereNull('deleted_at')
            ->pluck('depot_id')
            ->unique()
            ->values();

        return [
            // The days this driver has lifts on (From / To date dropdowns).
            'statuses' => self::TASK_STATUSES,
            'fuelTypes' => DB::table('fuel_types')
                ->when(
                    $fuelIds->isNotEmpty(),
                    fn (Builder $query): Builder => $query->whereIn('id', $fuelIds),
                    fn (Builder $query): Builder => $query->whereRaw('1 = 0')
                )
                ->orderBy('name')
                ->get(['id', 'name']),
            'depots' => DB::table('depots')
                ->where(fn (Builder $query): Builder => $query
                    ->where('status', 'active')
                    ->when($depotIds->isNotEmpty(), fn (Builder $query): Builder => $query->orWhereIn('id', $depotIds)))
                ->orderBy('name')
                ->get(['id', 'name']),
        ];
    }

    private function driverProfile(int $driverId): array
    {
        $row = DB::table('users')
            ->leftJoin('driver_profiles', 'driver_profiles.user_id', '=', 'users.id')
            ->where('users.id', $driverId)
            ->where('users.role', 'driver')
            ->first([
                'users.name',
                'users.email',
                'users.phone',
                'users.status as user_status',
                'driver_profiles.driver_code',
                'driver_profiles.license_number',
                'driver_profiles.emergency_contact',
                'driver_profiles.status as profile_status',
            ]);

        return [
            'Name' => $row->name ?? 'N/A',
            'Driver ID' => $row->driver_code ?? 'N/A',
            'Contact No.' => $row->phone ?? 'N/A',
            'Email' => $row->email ?? 'N/A',
            'License No.' => $row->license_number ?? 'N/A',
            'Emergency Contact' => $row->emergency_contact ?? 'N/A',
            'Account Status' => $this->label($row->user_status ?? null),
            'Profile Status' => $this->label($row->profile_status ?? null),
        ];
    }

    private function summaryCards(int $driverId): array
    {
        $hauls = DB::table('hauls')
            ->where('driver_user_id', $driverId)
            ->whereNull('deleted_at')
            ->selectRaw("
                COUNT(*) as total,
                SUM(CASE WHEN status = 'scheduled' THEN 1 ELSE 0 END) as scheduled,
                SUM(CASE WHEN status = 'in_transit' THEN 1 ELSE 0 END) as active,
                SUM(CASE WHEN status IN ('lifted', 'completed') THEN 1 ELSE 0 END) as completed
            ")
            ->first();

        return [
            ['label' => 'Assigned Lifts', 'value' => number_format((int) ($hauls->total ?? 0))],
            ['label' => 'Scheduled', 'value' => number_format((int) ($hauls->scheduled ?? 0))],
            ['label' => 'Active', 'value' => number_format((int) ($hauls->active ?? 0))],
            ['label' => 'Completed', 'value' => number_format((int) ($hauls->completed ?? 0))],
        ];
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

    private function label(?string $value): string
    {
        return $value ? ucwords(str_replace('_', ' ', $value)) : 'N/A';
    }

    private function formatDateTime(mixed $date): string
    {
        return $date ? CarbonImmutable::parse($date)->format('M d, Y h:i A') : 'N/A';
    }

    private function formatLiters(mixed $value): string
    {
        return $this->formatNumber($value).' L';
    }

    private function formatNumber(mixed $value): string
    {
        return number_format((float) ($value ?? 0), 2);
    }
}
