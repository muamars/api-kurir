<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Controller;
use App\Http\Requests\CompleteShipmentRequest;
use App\Http\Requests\StoreShipmentRequest;
use App\Http\Requests\UpdateShipmentRequest;
use App\Http\Resources\ShipmentResource;
use App\Models\Shipment;
use App\Models\ShipmentProgress;
use App\Models\ShipmentStatusHistory;
use App\Models\User;
use App\Services\NotificationService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ShipmentController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Shipment::with(['creator.division', 'approver', 'driver', 'destinations', 'items', 'category', 'vehicleType', 'division', 'photos']);

        // Filter by category
        if ($request->has('category_id')) {
            $query->where('category_id', $request->category_id);
        }

        // Filter by vehicle type
        if ($request->has('vehicle_type_id')) {
            $query->where('vehicle_type_id', $request->vehicle_type_id);
        }

        // Filter by status (supports comma-separated: "pending,assigned,in_progress")
        if ($request->has('status')) {
            $statuses = explode(',', $request->status);
            if (count($statuses) > 1) {
                $query->whereIn('status', $statuses);
            } else {
                $query->where('status', $request->status);
            }
        }

        // Filter by priority
        if ($request->has('priority')) {
            $query->where('priority', $request->priority);
        }

        // Filter for driver's assigned shipments
        if ($request->has('driver_id')) {
            $query->where('assigned_driver_id', $request->driver_id);
        }

        // Filter by division (for requesters)
        if ($request->has('division_id')) {
            $query->whereHas('creator', function ($q) use ($request) {
                $q->where('division_id', $request->division_id);
            });
        }

        // Date range filter
        $defaultDateBy = $request->status === 'completed' ? 'completed_at' : 'created_at';
        $dateBy = in_array($request->get('date_by'), ['created_at', 'updated_at', 'scheduled_delivery_datetime', 'completed_at'])
            ? $request->get('date_by')
            : $defaultDateBy;

        $effectiveCompletedExpr = 'COALESCE(completed_at, CASE WHEN is_archived = 1 THEN created_at ELSE updated_at END)';

        if ($request->filled('date_from')) {
            if ($dateBy === 'completed_at') {
                $query->whereDate(DB::raw($effectiveCompletedExpr), '>=', $request->date_from);
            } else {
                $query->whereDate($dateBy, '>=', $request->date_from);
            }
        }
        if ($request->filled('date_to')) {
            if ($dateBy === 'completed_at') {
                $query->whereDate(DB::raw($effectiveCompletedExpr), '<=', $request->date_to);
            } else {
                $query->whereDate($dateBy, '<=', $request->date_to);
            }
        }

        // Search by shipment ID, receiver name/company, delivery address, or driver name
        if ($request->filled('search')) {
            $search = trim($request->search);
            $query->where(function ($q) use ($search) {
                $q->where('shipment_id', 'LIKE', "%{$search}%")
                    ->orWhere('notes', 'LIKE', "%{$search}%")
                    ->orWhereHas('destinations', function ($destQuery) use ($search) {
                        $destQuery->where('receiver_name', 'LIKE', "%{$search}%")
                            ->orWhere('receiver_company', 'LIKE', "%{$search}%")
                            ->orWhere('delivery_address', 'LIKE', "%{$search}%");
                    })
                    ->orWhereHas('driver', function ($driverQuery) use ($search) {
                        $driverQuery->where('name', 'LIKE', "%{$search}%");
                    });
            });
        }

        // Filter by creator
        if ($request->has('created_by')) {
            $query->where('created_by', $request->created_by);
        }

        // ✅ ROLE-BASED FILTERING: User hanya bisa lihat shipment mereka sendiri
        $user = $request->user();
        
        // Admin & Super Admin bisa lihat semua shipment
        if (! $user->hasAnyRole(['Admin', 'Super Admin'])) {
            if ($user->hasRole('Kurir')) {
                // Kurir hanya bisa lihat shipment yang ditugaskan ke mereka
                $query->where('assigned_driver_id', $user->id);
            } else {
                // User biasa hanya bisa lihat shipment yang mereka buat
                $query->where('created_by', $user->id);
            }
        }

        // Sorting
        $defaultSortBy = $request->status === 'completed' ? 'completed_at' : 'created_at';
        $sortBy = $request->get('sort_by', $defaultSortBy);
        $sortOrder = $request->get('sort_order', 'desc');

        if ($sortBy === 'priority') {
            $query->orderByRaw("CASE WHEN priority = 'urgent' THEN 0 ELSE 1 END ".$sortOrder);
        } elseif ($sortBy === 'completed_at') {
            $query->orderByRaw("{$effectiveCompletedExpr} ".$sortOrder);
        } else {
            $query->orderBy($sortBy, $sortOrder);
        }

        // Default secondary sort
        if ($sortBy !== 'created_at' && $sortBy !== 'completed_at') {
            $query->orderBy('created_at', 'desc');
        }

        $perPage = $request->get('per_page', 50);
        $shipments = $query->paginate($perPage);

        return response()->json([
            'data' => ShipmentResource::collection($shipments->items()),
            'pagination' => [
                'current_page' => $shipments->currentPage(),
                'last_page' => $shipments->lastPage(),
                'per_page' => $shipments->perPage(),
                'total' => $shipments->total(),
                'from' => $shipments->firstItem(),
                'to' => $shipments->lastItem(),
            ],
            'links' => [
                'first' => $shipments->url(1),
                'last' => $shipments->url($shipments->lastPage()),
                'prev' => $shipments->previousPageUrl(),
                'next' => $shipments->nextPageUrl(),
            ]
        ]);
    }

    public function store(StoreShipmentRequest $request): JsonResponse
    {
        try {
            DB::beginTransaction();

            // Acquire advisory lock INSIDE the transaction so it's held
            // until commit/rollback — prevents concurrent reads of the same sequence
            $year = date('Y');
            DB::statement("SELECT GET_LOCK('spj_seq_{$year}', 10)");

            $shipmentId = $this->generateShipmentId();

            $shipmentData = [
                'shipment_id' => $shipmentId,
                'created_by' => auth()->id(),
                'category_id'         => $request->category_id,
                'division_id'         => $request->division_id,
                'tugas_pengiriman_id' => $request->tugas_pengiriman_id,
                'vehicle_type_id'     => $request->vehicle_type_id,
                'status' => 'pending', // ✅ FIXED: Use valid status from enum
                'notes' => $request->notes,
                'courier_notes' => $request->courier_notes,
                'priority' => $request->priority ?? 'regular',
                'deadline' => $request->deadline,
                'scheduled_delivery_datetime' => $request->scheduled_delivery_datetime,
            ];

            $shipment = Shipment::create($shipmentData);

            // Create destinations
            foreach ($request->destinations as $index => $destination) {
                $shipment->destinations()->create([
                    'receiver_company' => $destination['receiver_company'],
                    'receiver_name' => $destination['receiver_name'],
                    'receiver_contact' => !empty($destination['receiver_contact']) ? $destination['receiver_contact'] : '-',
                    'delivery_address' => $destination['delivery_address'],
                    'shipment_note' => $destination['shipment_note'] ?? null,
                    'sequence_order' => $index + 1,
                ]);
            }

            // Create items
            foreach ($request->items as $item) {
                $shipment->items()->create([
                    'no_referensi' => !empty($item['no_referensi']) ? $item['no_referensi'] : '-',
                    'item_name' => $item['item_name'],
                    'quantity' => !empty($item['quantity']) ? (int) $item['quantity'] : 1,
                    'description' => $item['description'] ?? null,
                ]);
            }

            // Audit log initial creation
            ShipmentStatusHistory::record(
                $shipment->id,
                null,
                'pending',
                'create',
                auth()->id(),
                null,
                null,
                'Shipment baru dibuat'
            );

            DB::commit();
            DB::statement("SELECT RELEASE_LOCK('spj_seq_{$year}')");

            // Send notification for shipment created
            $shipment->load(['creator', 'destinations', 'items', 'category', 'vehicleType']);
            app(NotificationService::class)->shipmentCreated($shipment);

            return response()->json([
                'message' => 'Shipment created successfully',
                'data' => new ShipmentResource($shipment),
            ], 201);
        } catch (\Exception $e) {
            DB::rollBack();
            DB::statement("SELECT RELEASE_LOCK('spj_seq_" . date('Y') . "')");

            return response()->json([
                'message' => 'Failed to create shipment',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function show(Shipment $shipment): JsonResponse
    {
        $shipment->load(['creator.division', 'approver', 'driver', 'destinations', 'items', 'progress.driver', 'category', 'vehicleType', 'division', 'tugasPengiriman']);

        return response()->json(new ShipmentResource($shipment));
    }

    public function update(UpdateShipmentRequest $request, Shipment $shipment): JsonResponse
    {
        $shipment->update($request->only(['category_id', 'vehicle_type_id', 'notes', 'priority', 'deadline']));

        return response()->json([
            'message' => 'Shipment updated successfully',
            'data' => new ShipmentResource($shipment->load(['creator', 'approver', 'driver', 'destinations', 'items', 'category', 'vehicleType'])),
        ]);
    }

    public function approve(Request $request, Shipment $shipment): JsonResponse
    {
        $this->authorize('approve-shipments');

        $request->validate([
            'driver_id' => [
                'required',
                'exists:users,id',
                function ($attribute, $value, $fail) {
                    $user = User::find($value);
                    if (!$user || !$user->hasRole('Kurir') || !$user->is_active) {
                        $fail('Driver yang dipilih bukan kurir aktif.');
                    }
                },
            ],
        ]);

        $result = DB::transaction(function () use ($request, $shipment) {
            $locked = Shipment::whereKey($shipment->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'pending') {
                return ['error' => 'Only pending shipments can be approved', 'code' => 400];
            }

            $locked->update([
                'assigned_driver_id' => $request->driver_id,
                'status'             => 'assigned',
                'approved_by'        => auth()->id(),
                'approved_at'        => now(),
            ]);

            ShipmentStatusHistory::record(
                $locked->id,
                'pending',
                'assigned',
                'approve',
                auth()->id(),
                $request->driver_id,
                null,
                'Shipment disetujui dan ditugaskan ke kurir',
                ['approved_by' => auth()->id()]
            );

            return ['ok' => true, 'shipment' => $locked];
        });

        if (isset($result['error'])) {
            return response()->json(['message' => $result['error']], $result['code']);
        }

        $fresh = $shipment->fresh(['creator', 'approver', 'driver']);
        app(NotificationService::class)->shipmentAssigned($fresh);
        DashboardController::invalidateFor([$fresh->created_by, $request->driver_id, auth()->id()]);

        return response()->json([
            'message' => 'Shipment approved and driver assigned successfully',
            'data'    => $fresh,
        ]);
    }

    public function assignDriver(Request $request, Shipment $shipment): JsonResponse
    {
        $this->authorize('assign-drivers');

        $request->validate([
            'driver_id' => [
                'required',
                'exists:users,id',
                function ($attribute, $value, $fail) {
                    $user = User::find($value);
                    if (!$user || !$user->hasRole('Kurir') || !$user->is_active) {
                        $fail('Driver yang dipilih bukan kurir aktif.');
                    }
                },
            ],
        ]);

        $result = DB::transaction(function () use ($request, $shipment) {
            // Kunci baris agar tidak balapan dengan takeover / startDelivery
            $locked = Shipment::whereKey($shipment->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'assigned') {
                return ['error' => 'Only assigned shipments can be reassigned', 'code' => 400];
            }

            $previousDriverId = $locked->assigned_driver_id;

            $locked->update([
                'assigned_driver_id' => $request->driver_id,
                'status'             => 'assigned',
            ]);

            ShipmentStatusHistory::record(
                $locked->id,
                'assigned',
                'assigned',
                'reassign',
                auth()->id(),
                $request->driver_id,
                $previousDriverId,
                'Driver pengiriman diganti'
            );

            return ['ok' => true];
        });

        if (isset($result['error'])) {
            return response()->json(['message' => $result['error']], $result['code']);
        }

        // Send notification
        app(NotificationService::class)->shipmentAssigned($shipment->fresh(['driver', 'creator']));

        return response()->json([
            'message' => 'Driver assigned successfully',
            'data' => $shipment->fresh(['driver']),
        ]);
    }

    public function bulkAssignDriver(Request $request): JsonResponse
    {
        $this->authorize('assign-drivers');

        $request->validate([
            'shipment_ids' => 'required|array|min:1',
            'shipment_ids.*' => 'required|exists:shipments,id',
            'driver_id' => [
                'required',
                'exists:users,id',
                function ($attribute, $value, $fail) {
                    $user = User::find($value);
                    if (!$user || !$user->hasRole('Kurir') || !$user->is_active) {
                        $fail('Driver yang dipilih bukan kurir aktif.');
                    }
                },
            ],
            'vehicle_type_id' => [
                'required',
                'exists:vehicle_types,id',
                function ($attribute, $value, $fail) {
                    if ($value) {
                        $vehicleType = \App\Models\VehicleType::find($value);
                        if ($vehicleType && ! $vehicleType->is_active) {
                            $fail('The selected vehicle type is not active.');
                        }
                    }
                },
            ],
        ]);

        try {
            DB::beginTransaction();

            $shipments = Shipment::whereIn('id', $request->shipment_ids)
                ->whereIn('status', ['pending'])
                ->lockForUpdate()
                ->get();

            if ($shipments->count() !== count($request->shipment_ids)) {
                return response()->json([
                    'message' => 'Some shipments are not in pending status',
                ], 400);
            }

            $updatedCount = $shipments->count();
            $approvedBy   = auth()->id();
            $now          = now();

            // Satu UPDATE massal, tidak N×UPDATE
            Shipment::whereIn('id', $shipments->pluck('id'))
                ->update([
                    'assigned_driver_id' => $request->driver_id,
                    'vehicle_type_id'    => $request->vehicle_type_id,
                    'status'             => 'assigned',
                    'approved_by'        => $approvedBy,
                    'approved_at'        => $now,
                    'updated_at'         => $now,
                ]);

            // Catat audit trail untuk setiap shipment yang di-assign
            foreach ($shipments as $s) {
                ShipmentStatusHistory::record(
                    $s->id,
                    'pending',
                    'assigned',
                    'bulk_assign',
                    $approvedBy,
                    $request->driver_id,
                    null,
                    'Penugasan massal ke kurir via bulkAssignDriver',
                    ['approved_by' => $approvedBy, 'vehicle_type_id' => $request->vehicle_type_id]
                );
            }

            DB::commit();

            // Re-fetch from DB so assigned_driver_id is fresh (mass UPDATE leaves in-memory collection stale)
            $shipmentIds = $shipments->pluck('id');
            $shipments = Shipment::whereIn('id', $shipmentIds)
                ->with(['creator', 'approver', 'driver', 'vehicleType', 'destinations', 'items'])
                ->get();

            // Kirim notifikasi setelah commit
            foreach ($shipments as $shipment) {
                app(NotificationService::class)->shipmentAssigned($shipment);
            }

            // Invalidate cache dashboard admin + driver yang ditugaskan
            DashboardController::invalidateFor([$approvedBy, $request->driver_id]);

            // Create bulk assignment record for tracking
            $bulkAssignment = \DB::table('bulk_assignments')->insertGetId([
                'admin_id'       => $approvedBy,
                'driver_id'      => $request->driver_id,
                'vehicle_type_id'=> $request->vehicle_type_id,
                'shipment_count' => $updatedCount,
                'shipment_ids'   => json_encode($request->shipment_ids),
                'assigned_at'    => $now,
                'created_at'     => $now,
                'updated_at'     => $now,
            ]);

            return response()->json([
                'message'           => "{$updatedCount} shipments assigned to driver successfully",
                'assigned_count'    => $updatedCount,
                'bulk_assignment_id'=> $bulkAssignment,
                'shipments'         => ShipmentResource::collection($shipments),
            ]);
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'message' => 'Failed to assign shipments',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function getBulkAssignmentHistory(Request $request): JsonResponse
    {
        $query = DB::table('bulk_assignments as ba')
            ->join('users as admin', 'ba.admin_id', '=', 'admin.id')
            ->join('users as driver', 'ba.driver_id', '=', 'driver.id')
            ->join('vehicle_types as vt', 'ba.vehicle_type_id', '=', 'vt.id')
            ->select([
                'ba.id',
                'ba.shipment_count',
                'ba.shipment_ids',
                'ba.assigned_at',
                'admin.name as admin_name',
                'driver.name as driver_name',
                'vt.name as vehicle_type_name'
            ]);

        // Filter by date range
        if ($request->has('date_from')) {
            $query->whereDate('ba.assigned_at', '>=', $request->date_from);
        }
        if ($request->has('date_to')) {
            $query->whereDate('ba.assigned_at', '<=', $request->date_to);
        }

        // Filter by driver
        if ($request->has('driver_id')) {
            $query->where('ba.driver_id', $request->driver_id);
        }

        // Filter by admin
        if ($request->has('admin_id')) {
            $query->where('ba.admin_id', $request->admin_id);
        }

        $bulkAssignments = $query->orderBy('ba.assigned_at', 'desc')
            ->paginate($request->get('per_page', 20));

        return response()->json([
            'data' => $bulkAssignments->items(),
            'pagination' => [
                'current_page' => $bulkAssignments->currentPage(),
                'last_page' => $bulkAssignments->lastPage(),
                'per_page' => $bulkAssignments->perPage(),
                'total' => $bulkAssignments->total(),
            ],
        ]);
    }

    public function getBulkAssignmentDetail($bulkAssignmentId): JsonResponse
    {
        $bulkAssignment = DB::table('bulk_assignments as ba')
            ->join('users as admin', 'ba.admin_id', '=', 'admin.id')
            ->join('users as driver', 'ba.driver_id', '=', 'driver.id')
            ->join('vehicle_types as vt', 'ba.vehicle_type_id', '=', 'vt.id')
            ->where('ba.id', $bulkAssignmentId)
            ->select([
                'ba.*',
                'admin.name as admin_name',
                'driver.name as driver_name',
                'vt.name as vehicle_type_name'
            ])
            ->first();

        if (!$bulkAssignment) {
            return response()->json([
                'message' => 'Bulk assignment not found'
            ], 404);
        }

        $shipmentIds = json_decode($bulkAssignment->shipment_ids);
        
        // Get shipments with their current status and timing
        $shipments = Shipment::with(['destinations.statusHistories', 'creator', 'category'])
            ->whereIn('id', $shipmentIds)
            ->get();

        $shipmentsData = [];
        foreach ($shipments as $shipment) {
            $destinationData = [];
            foreach ($shipment->destinations as $destination) {
                $timing = $this->calculateDestinationTiming($destination);
                $destinationData[] = [
                    'id' => $destination->id,
                    'delivery_address' => $destination->delivery_address,
                    'receiver_name' => $destination->receiver_name,
                    'receiver_company' => $destination->receiver_company,
                    'receiver_contact' => $destination->receiver_contact,
                    'shipment_note' => $destination->shipment_note,
                    'current_status' => $destination->status,
                    'timing' => $timing,
                ];
            }

            $shipmentsData[] = [
                'id' => $shipment->id,
                'shipment_id' => $shipment->shipment_id,
                'current_status' => $shipment->status,
                'deadline' => $shipment->deadline?->format('Y-m-d H:i:s'),
                'scheduled_delivery_datetime' => $shipment->scheduled_delivery_datetime?->format('Y-m-d H:i:s'),
                'deadline_locked' => (bool) $shipment->deadline_locked,
                'creator' => $shipment->creator->name,
                'category' => $shipment->category ? [
                    'id' => $shipment->category->id,
                    'name' => $shipment->category->name,
                    'description' => $shipment->category->description,
                ] : null,
                'destinations' => $destinationData,
            ];
        }

        return response()->json([
            'data' => [
                'bulk_assignment' => $bulkAssignment,
                'shipments' => $shipmentsData,
                'summary' => $this->calculateBulkSummary($shipmentsData),
            ],
        ]);
    }

    public function pending(Request $request, Shipment $shipment): JsonResponse
    {
        $this->authorize('assign-drivers');

        if (! in_array($shipment->status, ['pending', 'assigned'])) {
            return response()->json([
                'message' => 'Only pending or assigned shipments can be set to pending',
            ], 400);
        }

        $request->validate([
            'scheduled_delivery_datetime' => 'nullable|date_format:Y-m-d H:i:s',
        ]);

        $shipment->update([
            'status' => 'pending',
            'scheduled_delivery_datetime' => $request->scheduled_delivery_datetime,
        ]);

        // Send notification
        app(NotificationService::class)->shipmentPending($shipment->fresh(['creator']));

        return response()->json([
            'message' => 'Shipment set to pending successfully',
            'data' => $shipment->fresh(['creator']),
        ]);
    }

    public function reschedule(Shipment $shipment): JsonResponse
    {
        if (! in_array($shipment->status, ['pending', 'assigned'])) {
            return response()->json([
                'message' => 'Hanya shipment berstatus pending atau assigned yang bisa di-reschedule',
            ], 400);
        }

        $updateData = ['deadline_locked' => false];
        if ($shipment->status === 'assigned') {
            $updateData['status'] = 'pending';
            $updateData['assigned_driver_id'] = null;
        }

        $shipment->update($updateData);

        return response()->json([
            'message' => 'Shipment dibuka untuk reschedule. User dapat mengubah deadline.',
            'data' => new ShipmentResource($shipment->fresh(['creator', 'destinations', 'items', 'category', 'vehicleType'])),
        ]);
    }

    public function updateDeadline(Request $request, Shipment $shipment): JsonResponse
    {
        $user = auth()->user();

        // Admin & Super Admin boleh update deadline kapan saja.
        // User biasa boleh jika merupakan creator atau berasal dari divisi yang sama.
        $isAuthorized = $user->hasAnyRole(['Admin', 'Super Admin'])
            || $shipment->created_by === $user->id
            || ($user->division_id && $shipment->division_id === $user->division_id);

        if (! $isAuthorized) {
            return response()->json(['message' => 'Anda tidak memiliki hak akses untuk mengubah deadline pengiriman ini.'], 403);
        }

        // Pengecekan deadline_locked & status hanya berlaku untuk user biasa (non-admin)
        if (! $user->hasAnyRole(['Admin', 'Super Admin'])) {
            if ($shipment->deadline_locked) {
                return response()->json([
                    'message' => 'Deadline masih terkunci. Admin harus membuka reschedule terlebih dahulu.',
                ], 403);
            }

            if (! in_array($shipment->status, ['pending', 'assigned'])) {
                return response()->json([
                    'message' => 'Hanya shipment berstatus pending atau assigned yang bisa diubah deadlinenya.',
                ], 400);
            }
        }

        $request->validate([
            'deadline'                     => 'required',
            'scheduled_delivery_datetime'  => 'nullable',
        ]);

        try {
            $deadlineRaw = (string) $request->deadline;
            $cleanDeadline = preg_replace('/(:\d{2}):\d{2}$/', '$1', $deadlineRaw);
            $deadlineFormatted = Carbon::parse($cleanDeadline)->format('Y-m-d H:i:s');

            $scheduledFormatted = $deadlineFormatted;
            if ($request->filled('scheduled_delivery_datetime')) {
                $scheduledRaw = (string) $request->scheduled_delivery_datetime;
                $cleanScheduled = preg_replace('/(:\d{2}):\d{2}$/', '$1', $scheduledRaw);
                $scheduledFormatted = Carbon::parse($cleanScheduled)->format('Y-m-d H:i:s');
            }
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Format tanggal atau waktu tidak valid.',
                'error'   => $e->getMessage(),
            ], 422);
        }

        $oldDeadline = $shipment->deadline ? Carbon::parse($shipment->deadline)->format('Y-m-d H:i:s') : null;

        $shipment->update([
            'deadline'                    => $deadlineFormatted,
            'scheduled_delivery_datetime' => $scheduledFormatted,
            'deadline_locked'             => true, // kunci kembali setelah simpan
        ]);

        // Audit log status history
        ShipmentStatusHistory::record(
            $shipment->id,
            $shipment->status,
            $shipment->status,
            'reschedule',
            $user->id,
            null,
            null,
            "Deadline pengiriman diubah dari [{$oldDeadline}] menjadi [{$deadlineFormatted}]"
        );

        return response()->json([
            'message' => 'Deadline berhasil diperbarui.',
            'data' => new ShipmentResource($shipment->fresh(['creator', 'destinations', 'items', 'category', 'vehicleType'])),
        ]);
    }

    public function startDelivery(Shipment $shipment): JsonResponse
    {
        $result = DB::transaction(function () use ($shipment) {
            $locked = Shipment::whereKey($shipment->id)->lockForUpdate()->firstOrFail();

            if ($locked->assigned_driver_id !== auth()->id()) {
                return ['error' => 'You are not assigned to this shipment', 'code' => 403];
            }

            if (! in_array($locked->status, ['assigned', 'pending'])) {
                return ['error' => 'Shipment must be assigned or pending before starting delivery', 'code' => 400];
            }

            // Validasi: Harus ada minimal 1 destination yang sudah di-pickup
            $pickedDestinations = $locked->destinations()->where('status', 'picked')->lockForUpdate()->get();
            if ($pickedDestinations->isEmpty()) {
                return [
                    'error' => 'Please pickup at least one item before starting delivery',
                    'hint'  => 'Use POST /shipments/{id}/destinations/{destination_id}/progress with status=picked',
                    'code'  => 400
                ];
            }

            $oldStatus = $locked->status;
            $locked->update(['status' => 'in_progress']);

            // update semua destinasi yg sudah picked jadi in_progress
            $locked->destinations()
                ->where('status', 'picked')
                ->update(['status' => 'in_progress']);

            ShipmentStatusHistory::record(
                $locked->id,
                $oldStatus,
                'in_progress',
                'start_delivery',
                auth()->id(),
                $locked->assigned_driver_id,
                null,
                'Kurir memulai pengiriman'
            );

            return ['ok' => true, 'shipment' => $locked];
        });

        if (isset($result['error'])) {
            $res = ['message' => $result['error']];
            if (isset($result['hint'])) {
                $res['hint'] = $result['hint'];
            }
            return response()->json($res, $result['code']);
        }

        $fresh = $shipment->fresh(['creator', 'driver', 'destinations']);
        // kirim notifikasi
        app(NotificationService::class)->deliveryStarted($fresh);

        return response()->json([
            'message' => 'Delivery started successfully',
            'data' => $fresh,
        ]);
    }

    public function cancel(Request $request, Shipment $shipment): JsonResponse
    {
        if (! $request->user() || ! $request->user()->can('approve-shipments')) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $request->validate([
            'cancel_reason' => 'nullable|string|max:1000',
        ]);

        $result = DB::transaction(function () use ($request, $shipment) {
            $locked = Shipment::whereKey($shipment->id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, ['pending', 'assigned'])) {
                return ['error' => 'Only pending or assigned shipments can be cancelled', 'code' => 400];
            }

            $oldStatus = $locked->status;

            $locked->update([
                'status'        => 'cancelled',
                'cancelled_by'  => auth()->id(),
                'cancelled_at'  => now(),
                'cancel_reason' => $request->cancel_reason,
            ]);

            ShipmentStatusHistory::record(
                $locked->id,
                $oldStatus,
                'cancelled',
                'cancel',
                auth()->id(),
                $locked->assigned_driver_id,
                null,
                $request->cancel_reason ?? 'Dibatalkan oleh admin',
                ['cancelled_by' => auth()->id(), 'cancel_reason' => $request->cancel_reason]
            );

            return ['ok' => true];
        });

        if (isset($result['error'])) {
            return response()->json(['message' => $result['error']], $result['code']);
        }

        $fresh = $shipment->fresh(['creator', 'driver']);
        app(\App\Services\NotificationService::class)->shipmentCancelled($fresh);

        return response()->json([
            'message' => 'Shipment cancelled successfully',
            'data' => $fresh,
        ]);
    }

    public function takeover(Shipment $shipment): JsonResponse
    {
        $this->authorize('assign-drivers');

        $maxTakeover = config('shipment.max_takeover', 3);

        $result = DB::transaction(function () use ($shipment, $maxTakeover) {
            // Kunci baris agar tidak balapan dengan startDelivery / takeover lain
            $locked = Shipment::whereKey($shipment->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'assigned') {
                return ['error' => 'Only assigned shipments can be taken over', 'code' => 400];
            }

            // Batasi jumlah takeover; bila tercapai, eskalasi ke supervisor (jangan didaur ulang otomatis)
            if ($locked->takeover_count >= $maxTakeover) {
                $locked->update(['needs_review' => true]);

                return [
                    'error' => "Batas {$maxTakeover}x takeover tercapai. Pengiriman ditandai perlu peninjauan supervisor.",
                    'code'  => 422,
                ];
            }

            $previousDriverId = $locked->assigned_driver_id;
            $previousApprovedBy = $locked->approved_by;
            $newTakeoverCount = $locked->takeover_count + 1;

            $locked->update([
                'status'             => 'pending',
                'assigned_driver_id' => null,
                'approved_by'        => null,
                'approved_at'        => null,
                'takeover_count'     => $newTakeoverCount,
                'last_takeover_at'   => now(),
            ]);

            ShipmentStatusHistory::record(
                $locked->id,
                'assigned',
                'pending',
                'takeover',
                auth()->id(),
                null,
                $previousDriverId,
                'Pengiriman di-takeover oleh admin dan dikembalikan ke pending',
                [
                    'takeover_count'        => $newTakeoverCount,
                    'previous_approved_by' => $previousApprovedBy,
                ]
            );

            return ['previous_driver_id' => $previousDriverId];
        });

        if (isset($result['error'])) {
            return response()->json(['message' => $result['error']], $result['code']);
        }

        $fresh = $shipment->fresh(['creator']);
        app(NotificationService::class)->shipmentPending($fresh);

        // Notify the driver who lost the assignment
        if ($result['previous_driver_id']) {
            app(NotificationService::class)->shipmentAdminTakeover($fresh, $result['previous_driver_id']);
        }

        return response()->json([
            'message' => 'Shipment taken over and reset to pending',
            'data' => $shipment->fresh(['creator', 'driver']),
        ]);
    }

    /**
     * Get bulk assignments for current driver (Kurir only)
     */
    public function getMyBulkAssignments(Request $request): JsonResponse
    {
        try {
            $user = $request->user();
            
            // Only drivers can access this endpoint
            if (!$user->hasRole('Kurir')) {
                return response()->json([
                    'message' => 'This endpoint is only for drivers'
                ], 403);
            }

            $request->validate([
                'page' => 'nullable|integer|min:1',
                'per_page' => 'nullable|integer|min:1|max:50',
                'status' => 'nullable|in:assigned,in_progress,completed,all',
            ]);

            $perPage = $request->get('per_page', 10);

            // Get bulk assignments for this driver
            $query = DB::table('bulk_assignments as ba')
                ->join('users as admin', 'ba.admin_id', '=', 'admin.id')
                ->join('vehicle_types as vt', 'ba.vehicle_type_id', '=', 'vt.id')
                ->where('ba.driver_id', $user->id)
                ->select([
                    'ba.id',
                    'ba.shipment_count',
                    'ba.shipment_ids',
                    'ba.assigned_at',
                    'admin.name as admin_name',
                    'vt.name as vehicle_type_name'
                ])
                ->orderBy('ba.assigned_at', 'desc');

            $bulkAssignments = $query->paginate($perPage);

            // Transform data for driver view - ONLY show bulk assignments with active shipments
            $driverData = $bulkAssignments->getCollection()->map(function ($bulkAssignment) use ($request, $user) {
                $shipmentIds = json_decode($bulkAssignment->shipment_ids);
                
                // Get shipments with current status - ONLY active shipments still assigned to this driver
                $shipmentsQuery = Shipment::with([
                    'destinations:id,shipment_id,delivery_address,receiver_name,receiver_company,receiver_contact,status',
                    'items:id,shipment_id,item_name,quantity',
                    'creator:id,name',
                    'category:id,name,description'
                ])
                ->whereIn('id', $shipmentIds)
                ->where('assigned_driver_id', $user->id) // ✅ FILTER: Only shipments still assigned to this driver
                ->whereNotIn('status', ['cancelled', 'completed']); // ✅ FILTER: Exclude terminal statuses — driver has no more action

                // Additional status filter if requested
                if ($request->filled('status') && $request->status !== 'all') {
                    $shipmentsQuery->where('status', $request->status);
                }

                $shipments = $shipmentsQuery->get();

                // ✅ SKIP bulk assignment if no shipments found
                if ($shipments->isEmpty()) {
                    return null;
                }

                // Sort shipments according to the original order selected by admin
                $orderedShipments = collect();
                foreach ($shipmentIds as $id) {
                    $shipment = $shipments->firstWhere('id', $id);
                    if ($shipment) {
                        $orderedShipments->push($shipment);
                    }
                }

                // Calculate summary for this bulk assignment
                $summary = $this->calculateDriverBulkSummary($orderedShipments);

                // Transform shipments data for driver
                $shipmentsData = $orderedShipments->map(function ($shipment) {
                    return [
                        'id' => $shipment->id,
                        'shipment_id' => $shipment->shipment_id,
                        'current_status' => $shipment->status,
                        'status_label' => $this->getShipmentStatusLabel($shipment->status),
                        'priority' => $shipment->priority,
                        'priority_label' => ucfirst($shipment->priority),
                        'creator' => $shipment->creator ? $shipment->creator->name : 'Unknown',
                        'category' => $shipment->category ? [
                            'id' => $shipment->category->id,
                            'name' => $shipment->category->name,
                            'description' => $shipment->category->description,
                        ] : null,
                        'deadline' => $shipment->deadline ? $shipment->deadline->format('Y-m-d H:i') : null,
                        'is_overdue' => $shipment->deadline && $shipment->deadline < now() && $shipment->status !== 'completed',
                        'destinations' => $shipment->destinations->map(function ($dest) {
                            return [
                                'id' => $dest->id,
                                'delivery_address' => $dest->delivery_address,
                                'receiver_name' => $dest->receiver_name,
                                'receiver_company' => $dest->receiver_company ?? '',
                                'receiver_contact' => $dest->receiver_contact ?? '',
                                'current_status' => $dest->status,
                                'status_label' => $this->getDestinationStatusLabel($dest->status),
                            ];
                        }),
                        'items' => $shipment->items->map(function ($item) {
                            return [
                                'item_name' => $item->item_name,
                                'quantity' => $item->quantity,
                            ];
                        }),
                        'total_items' => $shipment->items->count(),
                        'total_destinations' => $shipment->destinations->count(),
                    ];
                });

                return [
                    'bulk_assignment_id' => $bulkAssignment->id,
                    'assigned_by' => $bulkAssignment->admin_name,
                    'vehicle_type' => $bulkAssignment->vehicle_type_name,
                    'assigned_at' => $bulkAssignment->assigned_at,
                    'assigned_at_formatted' => \Carbon\Carbon::parse($bulkAssignment->assigned_at)->format('d M Y, H:i'),
                    'days_since_assigned' => \Carbon\Carbon::parse($bulkAssignment->assigned_at)->diffInDays(now()),
                    'total_shipments' => $bulkAssignment->shipment_count,
                    'summary' => $summary,
                    'shipments' => $shipmentsData,
                ];
            })->filter(); // ✅ Remove null entries (bulk assignments with no active shipments)

            return response()->json([
                'message' => 'Driver bulk assignments retrieved successfully',
                'data' => $driverData,
                'pagination' => [
                    'current_page' => $bulkAssignments->currentPage(),
                    'per_page' => $bulkAssignments->perPage(),
                    'total' => $bulkAssignments->total(),
                    'last_page' => $bulkAssignments->lastPage(),
                    'from' => $bulkAssignments->firstItem(),
                    'to' => $bulkAssignments->lastItem(),
                    'has_more_pages' => $bulkAssignments->hasMorePages(),
                ],
                'filters' => [
                    'status' => $request->status ?? 'all',
                ],
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Failed to retrieve bulk assignments',
                'error' => $e->getMessage(),
                'trace' => config('app.debug') ? $e->getTraceAsString() : null,
            ], 500);
        }
    }

    /**
     * Get specific bulk assignment detail for current driver
     */
    public function getMyBulkAssignmentDetail(Request $request, $bulkAssignmentId): JsonResponse
    {
        $user = $request->user();
        
        // Only drivers can access this endpoint
        if (!$user->hasRole('Kurir')) {
            return response()->json([
                'message' => 'This endpoint is only for drivers'
            ], 403);
        }

        // Get bulk assignment and verify it belongs to this driver
        $bulkAssignment = DB::table('bulk_assignments as ba')
            ->join('users as admin', 'ba.admin_id', '=', 'admin.id')
            ->join('vehicle_types as vt', 'ba.vehicle_type_id', '=', 'vt.id')
            ->where('ba.id', $bulkAssignmentId)
            ->where('ba.driver_id', $user->id)
            ->select([
                'ba.*',
                'admin.name as admin_name',
                'vt.name as vehicle_type_name'
            ])
            ->first();

        if (!$bulkAssignment) {
            return response()->json([
                'message' => 'Bulk assignment not found or not assigned to you'
            ], 404);
        }

        $shipmentIds = json_decode($bulkAssignment->shipment_ids);
        
        // Get detailed shipments data - Show all shipments in bulk assignment that are still assigned to this driver
        $shipments = Shipment::with([
            'destinations.statusHistories',
            'items',
            'creator:id,name,email',
            'photos',
            'category:id,name,description'
        ])
        ->whereIn('id', $shipmentIds)
        ->where('assigned_driver_id', $user->id) // ✅ FILTER: Only shipments still assigned to this driver
        ->whereNotIn('status', ['cancelled', 'completed']) // ✅ FILTER: Exclude terminal statuses — konsisten dengan endpoint LIST agar shipment yang sudah completed (mis. duplikat di bulk lama) tidak ikut menyembunyikan bulk aktif di FE
        ->get();

        // ✅ If no shipments found, return not found
        if ($shipments->isEmpty()) {
            return response()->json([
                'message' => 'No shipments found in this bulk assignment for current driver'
            ], 404);
        }

        // Sort shipments according to the original order selected by admin
        $orderedShipments = collect();
        foreach ($shipmentIds as $id) {
            $shipment = $shipments->firstWhere('id', $id);
            if ($shipment) {
                $orderedShipments->push($shipment);
            }
        }

        // Transform detailed data for driver
        $detailedShipments = $orderedShipments->map(function ($shipment) {
            $destinationsData = $shipment->destinations->map(function ($destination) {
                $timing = $this->calculateDestinationTiming($destination);
                
                return [
                    'id' => $destination->id,
                    'delivery_address' => $destination->delivery_address,
                    'receiver_name' => $destination->receiver_name,
                    'receiver_contact' => $destination->receiver_contact,
                    'receiver_company' => $destination->receiver_company,
                    'current_status' => $destination->status,
                    'status_label' => $this->getDestinationStatusLabel($destination->status),
                    'shipment_note' => $destination->shipment_note,
                    'timing' => $timing,
                ];
            });

            return [
                'id' => $shipment->id,
                'shipment_id' => $shipment->shipment_id,
                'current_status' => $shipment->status,
                'status_label' => $this->getShipmentStatusLabel($shipment->status),
                'priority' => $shipment->priority,
                'priority_label' => ucfirst($shipment->priority),
                'notes' => $shipment->notes,
                'deadline' => $shipment->deadline ? $shipment->deadline->format('Y-m-d H:i') : null,
                'deadline_formatted' => $shipment->deadline ? $shipment->deadline->format('d M Y, H:i') : null,
                'is_overdue' => $shipment->deadline && $shipment->deadline < now() && $shipment->status !== 'completed',
                'creator' => [
                    'name' => $shipment->creator->name,
                    'email' => $shipment->creator->email,
                ],
                'category' => $shipment->category ? [
                    'id' => $shipment->category->id,
                    'name' => $shipment->category->name,
                    'description' => $shipment->category->description,
                ] : null,
                'destinations' => $destinationsData,
                'items' => $shipment->items->map(function ($item) {
                    return [
                        'item_name' => $item->item_name,
                        'quantity' => $item->quantity,
                        'description' => $item->description,
                    ];
                }),
                'photos' => $shipment->photos->map(function ($photo) {
                    return [
                        'id' => $photo->id,
                        'type' => $photo->type,
                        'photo_url' => $photo->photo_url,
                        'photo_thumbnail' => $photo->photo_thumbnail,
                        'notes' => $photo->notes,
                        'uploaded_at' => $photo->uploaded_at->format('Y-m-d H:i:s'),
                    ];
                }),
                'totals' => [
                    'items' => $shipment->items->count(),
                    'destinations' => $shipment->destinations->count(),
                ],
            ];
        });

        // Calculate comprehensive summary
        $comprehensiveSummary = $this->calculateDriverBulkSummary($orderedShipments);

        return response()->json([
            'message' => 'Bulk assignment detail retrieved successfully',
            'data' => [
                'bulk_assignment' => [
                    'id' => $bulkAssignment->id,
                    'assigned_by' => $bulkAssignment->admin_name,
                    'vehicle_type' => $bulkAssignment->vehicle_type_name,
                    'assigned_at' => $bulkAssignment->assigned_at,
                    'assigned_at_formatted' => \Carbon\Carbon::parse($bulkAssignment->assigned_at)->format('d M Y, H:i'),
                    'days_since_assigned' => \Carbon\Carbon::parse($bulkAssignment->assigned_at)->diffInDays(now()),
                    'total_shipments' => $bulkAssignment->shipment_count,
                ],
                'shipments' => $detailedShipments,
                'summary' => $comprehensiveSummary,
            ],
        ]);
    }

    /**
     * Complete shipments with shipping cost and vehicle info (Admin only)
     */
    public function completeShipments(\App\Http\Requests\CompleteShipmentRequest $request): JsonResponse
    {
        try {
            DB::beginTransaction();

            // Get shipments that can be completed with row lock
            $shipments = Shipment::whereIn('id', $request->shipment_ids)
                ->whereIn('status', ['pending', 'assigned', 'in_progress'])
                ->lockForUpdate()
                ->get();

            if ($shipments->count() !== count($request->shipment_ids)) {
                return response()->json([
                    'message' => 'Some shipments cannot be completed (invalid status or not found)',
                ], 400);
            }

            $completionPhotoPath = null;

            // Handle photo upload if provided
            if ($request->hasFile('completion_photo')) {
                $photo = $request->file('completion_photo');
                $filename = 'completion_' . time() . '_' . Str::random(10) . '.' . $photo->getClientOriginalExtension();
                $completionPhotoPath = $photo->storeAs('completion_photos', $filename, 'public');
            }

            // Pre-load destinations sekali untuk semua shipments (hindari N+1)
            $shipments->load(['destinations', 'creator', 'driver', 'items']);

            $completedAt    = now();
            $completedBy    = auth()->id();
            $completedCount = 0;

            foreach ($shipments as $shipment) {
                $oldStatus = $shipment->status;
                $driverId = $shipment->assigned_driver_id ?? $completedBy;

                $shipment->update([
                    'status'              => 'completed',
                    'shipping_cost'       => $request->shipping_cost,
                    'vehicle_used'        => $request->vehicle_used,
                    'online_tracking_url' => $request->online_tracking_url,
                    'completion_photo'    => $completionPhotoPath,
                    'completed_at'        => $completedAt,
                    'completed_by'        => $completedBy,
                ]);

                // Update destinations yang belum finished (Observer tetap terpanggil)
                foreach ($shipment->destinations as $destination) {
                    if ($destination->status !== 'finished') {
                        $destination->update(['status' => 'finished']);

                        ShipmentProgress::create([
                            'shipment_id'    => $shipment->id,
                            'destination_id' => $destination->id,
                            'driver_id'      => $driverId,
                            'status'         => 'finished',
                            'progress_time'  => $completedAt,
                            'note'           => 'Diselesaikan via complete-shipments',
                        ]);
                    }
                }

                ShipmentStatusHistory::record(
                    $shipment->id,
                    $oldStatus,
                    'completed',
                    'complete',
                    $completedBy,
                    $shipment->assigned_driver_id,
                    null,
                    'Diselesaikan via complete-shipments',
                    [
                        'shipping_cost' => $request->shipping_cost,
                        'vehicle_used'  => $request->vehicle_used,
                    ]
                );

                $completedCount++;
            }

            DB::commit();

            // Kirim notifikasi dan invalidate cache setelah commit
            $affectedUserIds = [$completedBy];
            foreach ($shipments as $shipment) {
                app(NotificationService::class)->shipmentCompleted($shipment);
                $affectedUserIds[] = $shipment->created_by;
                $affectedUserIds[] = $shipment->assigned_driver_id;
            }
            DashboardController::invalidateFor($affectedUserIds);

            $completedShipments = $shipments;

            return response()->json([
                'message' => "{$completedCount} shipments completed successfully",
                'completed_count' => $completedCount,
                'shipping_cost' => $request->shipping_cost,
                'vehicle_used' => $request->vehicle_used,
                'completion_photo' => $completionPhotoPath,
                'completed_at' => now()->format('Y-m-d H:i:s'),
                'shipments' => \App\Http\Resources\ShipmentResource::collection($completedShipments),
            ]);

        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'message' => 'Failed to complete shipments',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    // Helper methods
    private function calculateDestinationTiming($destination): array
    {
        $histories = $destination->relationLoaded('statusHistories')
            ? $destination->statusHistories->sortBy('changed_at')
            : $destination->statusHistories()->orderBy('changed_at', 'asc')->get();

        if ($histories->isEmpty()) {
            return ['status' => 'No timing data available'];
        }

        $statusTimes = [];
        foreach ($histories as $history) {
            $statusTimes[$history->new_status] = $history->changed_at;
        }

        $timing = [];

        // Pickup to Delivery
        if (isset($statusTimes['pending']) && isset($statusTimes['delivered'])) {
            $duration = $statusTimes['delivered']->diff($statusTimes['pending']);
            $totalMinutes = ($duration->days * 24 * 60) + ($duration->h * 60) + $duration->i;
            
            $timing['pickup_to_delivery'] = [
                'start_time' => $statusTimes['pending']->format('Y-m-d H:i:s'),
                'end_time' => $statusTimes['delivered']->format('Y-m-d H:i:s'),
                'duration_minutes' => $totalMinutes,
                'duration_human' => $this->formatDurationSimple($duration),
            ];
        }

        // Return to Office
        if (isset($statusTimes['returning']) && isset($statusTimes['finished'])) {
            $duration = $statusTimes['finished']->diff($statusTimes['returning']);
            $totalMinutes = ($duration->days * 24 * 60) + ($duration->h * 60) + $duration->i;
            
            $timing['return_to_office'] = [
                'start_time' => $statusTimes['returning']->format('Y-m-d H:i:s'),
                'end_time' => $statusTimes['finished']->format('Y-m-d H:i:s'),
                'duration_minutes' => $totalMinutes,
                'duration_human' => $this->formatDurationSimple($duration),
            ];
        }

        // Total Duration
        if (isset($statusTimes['pending']) && isset($statusTimes['finished'])) {
            $duration = $statusTimes['finished']->diff($statusTimes['pending']);
            $totalMinutes = ($duration->days * 24 * 60) + ($duration->h * 60) + $duration->i;
            
            $timing['total_duration'] = [
                'duration_minutes' => $totalMinutes,
                'duration_human' => $this->formatDurationSimple($duration),
            ];
        }

        return $timing;
    }

    private function formatDurationSimple(\DateInterval $duration): string
    {
        $parts = [];
        
        if ($duration->days > 0) {
            $parts[] = $duration->days . ' hari';
        }
        if ($duration->h > 0) {
            $parts[] = $duration->h . ' jam';
        }
        if ($duration->i > 0) {
            $parts[] = $duration->i . ' menit';
        }

        return empty($parts) ? '0 menit' : implode(' ', $parts);
    }

    private function calculateBulkSummary(array $shipmentsData): array
    {
        $totalShipments = count($shipmentsData);
        $completedShipments = 0;
        $totalPickupTime = 0;
        $totalReturnTime = 0;
        $pickupTimes = [];

        foreach ($shipmentsData as $shipment) {
            if ($shipment['current_status'] === 'completed') {
                $completedShipments++;
            }

            foreach ($shipment['destinations'] as $destination) {
                if (isset($destination['timing']['pickup_to_delivery']['duration_minutes'])) {
                    $pickupTime = $destination['timing']['pickup_to_delivery']['duration_minutes'];
                    $totalPickupTime += $pickupTime;
                    $pickupTimes[] = $pickupTime;
                }

                if (isset($destination['timing']['return_to_office']['duration_minutes'])) {
                    $totalReturnTime += $destination['timing']['return_to_office']['duration_minutes'];
                }
            }
        }

        $summary = [
            'total_shipments' => $totalShipments,
            'completed_shipments' => $completedShipments,
            'completion_rate' => $totalShipments > 0 ? round(($completedShipments / $totalShipments) * 100, 2) : 0,
        ];

        if (!empty($pickupTimes)) {
            $summary['pickup_analysis'] = [
                'fastest_delivery' => min($pickupTimes) . ' menit',
                'slowest_delivery' => max($pickupTimes) . ' menit',
                'average_delivery' => round(array_sum($pickupTimes) / count($pickupTimes), 2) . ' menit',
                'total_delivery_time' => array_sum($pickupTimes) . ' menit',
            ];
        }

        if ($totalReturnTime > 0) {
            $summary['return_analysis'] = [
                'total_return_time' => $totalReturnTime . ' menit',
                'average_return_time' => round($totalReturnTime / $totalShipments, 2) . ' menit',
            ];
        }

        return $summary;
    }

    /**
     * Calculate summary for driver bulk assignment
     */
    private function calculateDriverBulkSummary($shipments): array
    {
        $totalShipments = $shipments->count();
        $statusCounts = [
            'assigned' => 0,
            'in_progress' => 0,
            'completed' => 0,
        ];

        $totalDestinations = 0;
        $completedDestinations = 0;
        $overdueShipments = 0;
        $totalItems = 0;

        foreach ($shipments as $shipment) {
            // Count by status
            if (isset($statusCounts[$shipment->status])) {
                $statusCounts[$shipment->status]++;
            }

            // Check overdue
            if ($shipment->deadline && $shipment->deadline < now() && $shipment->status !== 'completed') {
                $overdueShipments++;
            }

            // Count destinations and items
            $totalDestinations += $shipment->destinations->count();
            $totalItems += $shipment->items->count();

            // Count completed destinations
            $completedDestinations += $shipment->destinations->where('status', 'finished')->count();
        }

        $completionRate = $totalShipments > 0 ? round(($statusCounts['completed'] / $totalShipments) * 100, 2) : 0;
        $destinationCompletionRate = $totalDestinations > 0 ? round(($completedDestinations / $totalDestinations) * 100, 2) : 0;

        return [
            'total_shipments' => $totalShipments,
            'status_breakdown' => [
                'assigned' => $statusCounts['assigned'],
                'in_progress' => $statusCounts['in_progress'],
                'completed' => $statusCounts['completed'],
            ],
            'completion_rate' => $completionRate,
            'destination_completion_rate' => $destinationCompletionRate,
            'overdue_shipments' => $overdueShipments,
            'totals' => [
                'destinations' => $totalDestinations,
                'completed_destinations' => $completedDestinations,
                'items' => $totalItems,
            ],
        ];
    }

    /**
     * Get destination status label
     */
    private function getDestinationStatusLabel(string $status): string
    {
        switch ($status) {
            case 'pending':
                return 'Menunggu Pickup';
            case 'picked':
                return 'Sudah Dipickup';
            case 'in_progress':
                return 'Dalam Perjalanan';
            case 'arrived':
                return 'Sampai di Lokasi';
            case 'delivered':
                return 'Sudah Diterima';
            case 'completed':
                return 'Selesai';
            case 'returning':
                return 'Perjalanan Pulang';
            case 'finished':
                return 'Sampai di Kantor';
            case 'takeover':
                return 'Takeover';
            case 'failed':
                return 'Gagal';
            default:
                return ucfirst($status);
        }
    }

    /**
     * Get shipment status label
     */
    private function getShipmentStatusLabel(string $status): string
    {
        switch ($status) {
            case 'pending':
                return 'Menunggu Persetujuan';
            case 'approved':
                return 'Disetujui';
            case 'assigned':
                return 'Ditugaskan';
            case 'in_progress':
                return 'Dalam Perjalanan';
            case 'completed':
                return 'Selesai';
            case 'cancelled':
                return 'Dibatalkan';
            default:
                return ucfirst($status);
        }
    }

    private function generateShipmentId(): string
    {
        $year = date('Y');
        $date = date('Ymd');

        // Must be called inside an active transaction with GET_LOCK already acquired.
        // Filter only the new sequential format (SPJ-YYYYMMDD-NNNNN) to avoid
        // old random-suffix entries (SPJ-YYYYMMDD-xXxXxX) corrupting the sequence.
        $last = Shipment::where('shipment_id', 'REGEXP', "^SPJ-{$year}[0-9]{4}-[0-9]{5}$")
            ->orderByDesc('shipment_id')
            ->lockForUpdate()
            ->value('shipment_id');

        $nextSeq = $last ? (int) substr($last, -5) + 1 : 1;

        return sprintf('SPJ-%s-%05d', $date, $nextSeq);
    }

    /**
     * Get shipments that need supervisor review (reached takeover limit)
     */
    public function getNeedsReview(Request $request): JsonResponse
    {
        $this->authorize('assign-drivers');

        $request->validate([
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:100',
            'search' => 'nullable|string|max:255',
            'sort_by' => 'nullable|in:created_at,last_takeover_at,takeover_count',
            'sort_order' => 'nullable|in:asc,desc',
        ]);

        $perPage = $request->get('per_page', 15);
        $sortBy = $request->get('sort_by', 'last_takeover_at');
        $sortOrder = $request->get('sort_order', 'desc');

        $query = Shipment::with([
            'creator:id,name,division_id',
            'driver:id,name',
            'destinations:id,shipment_id,receiver_name,delivery_address',
            'category:id,name',
        ])
        ->where('needs_review', true)
        ->orderBy($sortBy, $sortOrder);

        // Search by shipment ID or receiver name
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('shipment_id', 'LIKE', "%{$search}%")
                    ->orWhereHas('destinations', function ($destQ) use ($search) {
                        $destQ->where('receiver_name', 'LIKE', "%{$search}%")
                            ->orWhere('delivery_address', 'LIKE', "%{$search}%");
                    });
            });
        }

        $shipments = $query->paginate($perPage);

        return response()->json([
            'message' => 'Shipments needing supervisor review',
            'data' => $shipments->items(),
            'pagination' => [
                'total' => $shipments->total(),
                'per_page' => $shipments->perPage(),
                'current_page' => $shipments->currentPage(),
                'last_page' => $shipments->lastPage(),
                'from' => $shipments->firstItem(),
                'to' => $shipments->lastItem(),
            ],
        ]);
    }

    /**
     * Reset takeover count for a shipment (supervisor action)
     */
    public function resetTakeoverCount(Request $request, Shipment $shipment): JsonResponse
    {
        $this->authorize('assign-drivers');

        $request->validate([
            'new_count' => 'required|integer|min:0|max:10',
            'reason' => 'required|string|max:500',
        ]);

        $result = DB::transaction(function () use ($shipment, $request) {
            $locked = Shipment::whereKey($shipment->id)->lockForUpdate()->firstOrFail();

            $oldCount = $locked->takeover_count;
            $newCount = $request->new_count;

            $locked->update([
                'takeover_count' => $newCount,
                'needs_review' => false,
            ]);

            return $locked;
        });

        return response()->json([
            'message' => "Takeover count direset ke {$request->new_count}",
            'data' => $result->fresh(['creator', 'driver', 'destinations']),
        ]);
    }

    /**
     * Approve supervisor review and allow reassignment
     */
    public function approveSupervisorReview(Request $request, Shipment $shipment): JsonResponse
    {
        $this->authorize('assign-drivers');

        $request->validate([
            'action' => 'required|in:reset_and_reassign,reset_only,cancel',
            'new_driver_id' => 'required_if:action,reset_and_reassign|nullable|exists:users,id',
            'reset_count' => 'nullable|integer|min:0|max:10',
            'notes' => 'required|string|max:500',
        ]);

        $result = DB::transaction(function () use ($shipment, $request) {
            $locked = Shipment::whereKey($shipment->id)->lockForUpdate()->firstOrFail();

            if (!$locked->needs_review) {
                return ['error' => 'Shipment tidak memerlukan peninjauan', 'code' => 400];
            }

            $action = $request->action;
            $oldStatus = $locked->status;
            $oldDriver = $locked->assigned_driver_id;
            $oldCount = $locked->takeover_count;

            if ($action === 'reset_and_reassign') {
                // Validasi driver adalah kurir aktif
                $newDriver = \App\Models\User::findOrFail($request->new_driver_id);
                if (!$newDriver->hasRole('Kurir') || !$newDriver->is_active) {
                    return ['error' => 'Driver yang dipilih bukan kurir aktif', 'code' => 422];
                }

                $resetCount = $request->reset_count ?? 0;
                $locked->update([
                    'status' => 'assigned',
                    'assigned_driver_id' => $newDriver->id,
                    'takeover_count' => $resetCount,
                    'needs_review' => false,
                    'approved_by' => auth()->id(),
                    'approved_at' => now(),
                ]);

                // Notify new driver
                app(NotificationService::class)->shipmentAssigned($locked->fresh(['creator', 'driver']));

            } elseif ($action === 'reset_only') {
                $resetCount = $request->reset_count ?? 0;
                $locked->update([
                    'takeover_count' => $resetCount,
                    'needs_review' => false,
                ]);

            } elseif ($action === 'cancel') {
                $locked->update([
                    'status' => 'cancelled',
                    'cancelled_by' => auth()->id(),
                    'cancelled_at' => now(),
                    'cancel_reason' => "Dibatalkan oleh supervisor setelah review. Catatan: {$request->notes}",
                    'needs_review' => false,
                ]);

                // Notify creator
                app(NotificationService::class)->shipmentCancelled($locked->fresh(['creator', 'driver']));
            }

            return $locked;
        });

        if (isset($result['error'])) {
            return response()->json(['message' => $result['error']], $result['code']);
        }

        return response()->json([
            'message' => "Pengiriman berhasil di-review oleh supervisor dengan aksi: {$request->action}",
            'data' => $result->fresh(['creator', 'driver', 'destinations']),
        ]);
    }
}