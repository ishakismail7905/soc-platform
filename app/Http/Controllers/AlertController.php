<?php

namespace App\Http\Controllers;

use App\Enums\AlertSeverity;
use App\Http\Requests\AlertFilterRequest;
use App\Models\Alert;
use App\Models\Client;
use App\Support\ProcessingTrace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Alert Queue and Alert Detail (wireframes 05 and 06). Table 3.2 alerts.view.
 * Every query starts from Alert::visibleTo, so an analyst only ever sees their clients (FR-14).
 */
class AlertController extends Controller
{
    public function index(AlertFilterRequest $request): View
    {
        $user = $request->user();
        $filters = $request->validated();
        $tab = $filters['tab'] ?? 'all';

        // The triage queue is a work list: with no period chosen it holds every New alert, not just the last 24 h.
        $chosen = $filters['period'] ?? null;
        $filters['period'] = $chosen ?? ($tab === 'new' ? 'all' : '24h');

        $base = $this->filtered(Alert::visibleTo($user), $filters);

        // Each tab after "all" is one alert status (wireframe 05).
        $alerts = (clone $base)
            ->when($tab !== 'all', fn (Builder $q) => $q->where('status', $tab))
            ->with('client')
            ->orderByDesc('received_at')->orderByDesc('id')
            ->paginate(25)->withQueryString();

        $counts = ['all' => (clone $base)->count()] + (clone $base)
            ->whereIn('status', ['new', 'suppressed', 'false_positive'])
            ->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->all()
            + ['new' => 0, 'suppressed' => 0, 'false_positive' => 0];
        // The New tab lists all time when no period is chosen, so its count says the same.
        if ($chosen === null) {
            $counts['new'] = $this->filtered(Alert::visibleTo($user), array_merge($filters, ['period' => 'all']))->where('status', 'new')->count();
        }

        return view('alerts.index', [
            'alerts' => $alerts,
            'filters' => $filters,
            'tab' => $tab,
            'counts' => $counts,
            'clients' => Client::visibleTo($user)->orderBy('name')->get(),
            'tools' => Alert::visibleTo($user)->distinct()->orderBy('source_tool')->pluck('source_tool'),
            'severities' => AlertSeverity::cases(),
            'periods' => ['24h' => 'Last 24 h', '7d' => 'Last 7 days', '30d' => 'Last 30 days', 'all' => 'All time'],
        ]);
    }

    /** FR-14 reference pattern: scoped lookup, same 403 for another client's alert and a missing one. */
    public function show(Request $request, string $id): View
    {
        abort_unless(ctype_digit($id), 403);

        $alert = Alert::visibleTo($request->user())
            ->with(['client', 'source', 'whitelistEntry', 'triagedBy', 'incident.incidentCase'])
            ->find($id) ?? abort(403);

        return view('alerts.show', ['alert' => $alert, 'trace' => ProcessingTrace::for($alert)]);
    }

    private function filtered(Builder $query, array $f): Builder
    {
        $hours = AlertFilterRequest::PERIODS[$f['period'] ?? '24h'];

        return $query
            ->when($hours, fn (Builder $q) => $q->where('received_at', '>=', now()->subHours($hours)))
            ->when($f['client_id'] ?? null, fn (Builder $q, $id) => $q->where('client_id', $id))
            ->when($f['severity'] ?? null, fn (Builder $q, $s) => $q->where('severity', $s))
            ->when($f['status'] ?? null, fn (Builder $q, $s) => $q->where('status', $s))
            ->when($f['source_tool'] ?? null, fn (Builder $q, $t) => $q->where('source_tool', $t))
            ->when($f['q'] ?? null, fn (Builder $q, string $term) => $this->search($q, trim($term)));
    }

    /** One box for an alert ID (ALR-123), an IP (exact) or an asset name (starts with). */
    private function search(Builder $query, string $term): Builder
    {
        if (preg_match('/^ALR-(\d{1,18})$/i', $term, $m)) {
            return $query->whereKey((int) $m[1]);
        }

        if (filter_var($term, FILTER_VALIDATE_IP)) {
            return $query->where(fn (Builder $q) => $q->where('source_ip', $term)->orWhere('destination_ip', $term));
        }

        // Wildcards typed by the user are matched literally.
        $prefix = addcslashes($term, '\\%_');

        return $query->where('asset', 'like', $prefix.'%');
    }
}
