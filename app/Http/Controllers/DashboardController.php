<?php

namespace App\Http\Controllers;

use App\Services\PaymentReport;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class DashboardController extends Controller
{
    public function index(Request $request, PaymentReport $report)
    {
        $filters = PaymentReport::validate($request);
        $end = $filters['date_to'] ?? $filters['date'] ?? Carbon::yesterday()->toDateString();
        $start = $filters['date_from'] ?? $filters['date'] ?? Carbon::parse($end)->subDays(29)->toDateString();
        if ($start > $end || Carbon::parse($start)->diffInDays(Carbon::parse($end)) > 365) {
            throw ValidationException::withMessages(['date_from' => 'Choose an ordered date range of up to 366 days.']);
        }
        unset($filters['date'], $filters['outcome'], $filters['beneficiary'], $filters['rejection_reason']);
        $filters = array_merge($filters, ['date_from' => $start, 'date_to' => $end, 'date_basis' => $filters['date_basis'] ?? 'payment']);

        return view('dashboard', $report->build($request->user(), $filters));
    }
}
