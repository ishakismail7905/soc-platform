<?php

namespace App\Support;

use App\Models\Client;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * The "Client: All" chip (D-6): an all-client user can narrow the dashboard to one client.
 * The choice lives in the session. It is checked when it is set (DashboardClientFilterRequest) and
 * again every time it is read, so a value left behind after a role change is ignored (fail closed).
 * Lists (alerts, cases) keep their own client filter in the URL and do not read this one (Plan 5 ruling).
 */
final class ClientFilter
{
    public const SESSION_KEY = 'dashboard_client_id';

    /** The client the dashboard is narrowed to, or null for all clients. */
    public static function currentId(?User $user): ?int
    {
        $id = session(self::SESSION_KEY);

        if ($user === null || ! self::available($user) || ! is_int($id)) {
            return null;
        }

        return Client::visibleTo($user)->whereKey($id)->exists() ? $id : null;
    }

    /** Only roles that see all clients and have an internal dashboard (Super Admin, IT Manager). */
    public static function available(User $user): bool
    {
        return ($user->role?->seesAllClients() ?? false) && $user->can('dashboard.internal');
    }

    /**
     * What the top-bar chip needs, or null when it is not shown. Shown on the dashboard only,
     * because the dashboard is the only page that honours it.
     *
     * @return array{current: ?Client, clients: Collection<int, Client>}|null
     */
    public static function chip(?User $user): ?array
    {
        if ($user === null || ! self::available($user) || ! request()->routeIs('dashboard')) {
            return null;
        }

        $clients = Client::visibleTo($user)->orderBy('name')->get(['id', 'name']);
        $currentId = self::currentId($user);

        return ['current' => $clients->firstWhere('id', $currentId), 'clients' => $clients];
    }
}
