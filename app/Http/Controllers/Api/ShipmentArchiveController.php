<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ShipmentHistory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ShipmentArchiveController extends Controller
{
    /**
     * Ringkasan arsip pengiriman per tahun (Super Admin only).
     */
    public function summary(): JsonResponse
    {
        $byYear = DB::table('shipment_history')
            ->selectRaw('COALESCE(YEAR(created_at), YEAR(archived_at)) as year')
            ->selectRaw('COUNT(*) as total')
            ->selectRaw("SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as completed")
            ->selectRaw("SUM(CASE WHEN status = 'cancelled' THEN 1 ELSE 0 END) as cancelled")
            ->groupByRaw('COALESCE(YEAR(created_at), YEAR(archived_at))')
            ->orderByDesc('year')
            ->get()
            ->map(fn ($row) => [
                'year'      => (int) $row->year,
                'total'     => (int) $row->total,
                'completed' => (int) $row->completed,
                'cancelled' => (int) $row->cancelled,
            ]);

        return response()->json([
            'success' => true,
            'data'    => [
                'total_archived'  => $byYear->sum('total'),
                'total_completed' => $byYear->sum('completed'),
                'total_cancelled' => $byYear->sum('cancelled'),
                'years'           => $byYear->pluck('year')->values(),
                'by_year'         => $byYear->values(),
            ],
        ]);
    }

    /**
     * Daftar arsip pengiriman dengan filter tahun, status, pencarian & paginasi.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'year'     => 'nullable|integer|min:2020|max:2100',
            'status'   => 'nullable|in:all,completed,cancelled',
            'search'   => 'nullable|string|max:255',
            'page'     => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $perPage = (int) ($validated['per_page'] ?? 15);
        $year    = isset($validated['year']) ? (int) $validated['year'] : null;
        $status  = $validated['status'] ?? 'all';
        $search  = isset($validated['search']) ? trim($validated['search']) : '';

        $query = ShipmentHistory::query()
            ->with([
                'creator:id,name,division_id',
                'creator.division:id,name',
                'driver:id,name',
                'division:id,name',
                'category:id,name',
                'tugasPengiriman:id,tugas',
                'vehicleType:id,name',
            ]);

        if ($year !== null) {
            $query->byYear($year);
        }

        if ($status !== 'all') {
            $query->where('status', $status);
        }

        if ($search !== '') {
            $like = '%' . $search . '%';
            $query->where(function ($q) use ($like) {
                $q->where('shipment_id', 'LIKE', $like)
                    ->orWhere('surat_pengantar_kerja', 'LIKE', $like)
                    ->orWhere('notes', 'LIKE', $like)
                    ->orWhere('destinations_snapshot', 'LIKE', $like)
                    ->orWhere('items_snapshot', 'LIKE', $like)
                    ->orWhereHas('driver', fn ($dq) => $dq->where('name', 'LIKE', $like))
                    ->orWhereHas('creator', fn ($cq) => $cq->where('name', 'LIKE', $like));
            });
        }

        $paginated = $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        return response()->json([
            'success' => true,
            'data'    => $paginated->items(),
            'meta'    => [
                'current_page' => $paginated->currentPage(),
                'last_page'    => $paginated->lastPage(),
                'per_page'     => $paginated->perPage(),
                'total'        => $paginated->total(),
                'from'         => $paginated->firstItem() ?? 0,
                'to'           => $paginated->lastItem() ?? 0,
            ],
        ]);
    }

    /**
     * Detail lengkap satu arsip pengiriman beserta snapshot tujuan & barang.
     */
    public function show(ShipmentHistory $shipmentHistory): JsonResponse
    {
        $shipmentHistory->load([
            'creator:id,name,email,division_id',
            'creator.division:id,name',
            'approver:id,name',
            'driver:id,name',
            'division:id,name',
            'category:id,name',
            'tugasPengiriman:id,tugas',
            'vehicleType:id,name',
        ]);

        return response()->json([
            'success' => true,
            'data'    => $shipmentHistory,
        ]);
    }
}

