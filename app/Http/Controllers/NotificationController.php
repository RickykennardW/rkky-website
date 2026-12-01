<?php

namespace App\Http\Controllers;

use App\Models\CampusNotification;
use App\Services\Supabase\Client;
use App\Services\Supabase\ReadQuery;
use Illuminate\Pagination\LengthAwarePaginator;

class NotificationController extends Controller
{
    public function index(Client $client)
    {
        $page = LengthAwarePaginator::resolveCurrentPage();
        $data = $client->rpc('list_notifications', ['p_offset' => ($page - 1) * 15, 'p_limit' => 15]);
        $rows = collect($data['items'] ?? [])->map(fn ($row) => ReadQuery::hydrate(CampusNotification::class, $row));

        return view('notifications.index', ['notifications' => new LengthAwarePaginator($rows, $data['total'] ?? 0, 15, $page, ['path' => request()->url()])]);
    }

    public function markRead(Client $client)
    {
        $client->rpc('mark_notifications_read');

        return back()->with('status', 'Notifications marked as read.');
    }
}
