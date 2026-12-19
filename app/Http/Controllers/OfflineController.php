<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\Order;
use App\Models\Tag;
use Illuminate\Http\Request;

class OfflineController extends Controller
{
    public function __invoke(Request $request)
    {
        $recent = Order::latest('received_at')->limit(50)->pluck('id');
        $orders = Order::with([
            'client', 'creator:id,name', 'payments.recorder:id,name', 'cleaningSessions.shoe',
            'cleaningSessions.tag', 'cleaningSessions.photos', 'cleaningSessions.notifications',
            'cleaningSessions.statusHistory.changer:id,name',
        ])->whereNotIn('status', ['collected', 'cancelled'])->orWhereIn('id', $recent)
            ->latest('received_at')->get();

        return response()->json([
            'operator' => $request->user()->id,
            'orders' => $orders,
            'clients' => Client::with(['shoes' => fn ($query) => $query->withCount('cleaningSessions')
                ->withMax('cleaningSessions as last_service_at', 'received_at')])->latest()->get(),
            'tags' => Tag::orderBy('number')->get(['id', 'number']),
            'metrics' => (new DashboardController)($request)->getData(true)['metrics'],
        ])->header('Cache-Control', 'private, no-store');
    }
}
