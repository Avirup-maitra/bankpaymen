<?php

namespace App\Http\Controllers;

use App\Services\ExportService;
use Illuminate\Http\Request;

class ExportController extends Controller
{
    protected $exportService;

    public function __construct(ExportService $exportService)
    {
        $this->exportService = $exportService;
    }

    /**
     * Export all transactions
     * GET /api/export/all
     */
    public function exportAll()
    {
        abort_unless(auth()->user()->hasAccess(in_array(__FUNCTION__, ['exportAll','exportToday']) ? 'exports.create' : 'exports.view'), 403);
        $result = $this->exportService->exportAll();
        
        return request()->expectsJson() ? response()->json($result, $result['success'] ? 200 : 500) : redirect()->route('exports.index')->with('status',$result['message']);
    }

    /**
     * Export today's transactions (yesterday's data with PAID and REJECTED status)
     * GET /api/export/today
     */
    public function exportToday()
    {
        abort_unless(auth()->user()->hasAccess(in_array(__FUNCTION__, ['exportAll','exportToday']) ? 'exports.create' : 'exports.view'), 403);
        $result = $this->exportService->exportToday();
        
        return request()->expectsJson() ? response()->json($result, $result['success'] ? 200 : 500) : redirect()->route('exports.index')->with('status',$result['message']);
    }

    /**
     * Get export history
     * GET /api/export/history?type=ALL|TODAY&limit=50
     */
    public function history(Request $request)
    {
        abort_unless(auth()->user()->hasAccess(in_array(__FUNCTION__, ['exportAll','exportToday']) ? 'exports.create' : 'exports.view'), 403);
        $type = $request->query('type');
        $limit = min(200, max(1, (int) $request->query('limit', 50)));

        $history = $this->exportService->getExportHistory($type, $limit);

        return response()->json([
            'success' => true,
            'data' => $history,
            'count' => $history->count(),
        ]);
    }

    /**
     * Get today's export status
     * GET /api/export/status/today
     */
    public function statusToday()
    {
        abort_unless(auth()->user()->hasAccess(in_array(__FUNCTION__, ['exportAll','exportToday']) ? 'exports.create' : 'exports.view'), 403);
        $status = $this->exportService->getTodayExportStatus();

        return response()->json([
            'success' => true,
            'data' => $status,
        ]);
    }

    /**
     * Export a specific transaction by ID
     * GET /api/export/transaction/{id}
     */
    public function exportTransaction($id)
    {
        try {
            $transaction = app(\App\Services\PaymentReport::class)->visible(auth()->user())->findOrFail($id);

            return response()->json([
                'success' => true,
                'data' => $transaction,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Transaction not found',
            ], 404);
        }
    }
}
