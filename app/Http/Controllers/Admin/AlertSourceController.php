<?php

namespace App\Http\Controllers\Admin;

use App\Enums\SourceType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AlertSourceRequest;
use App\Models\AlertSource;
use App\Models\Client;
use App\Services\AlertSourceService;
use App\Support\IngestionErrorLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Alert Sources & Ingestion (wireframe 09). Super Admin only: Table 3.2 sources.manage. */
class AlertSourceController extends Controller
{
    public function __construct(private AlertSourceService $sources) {}

    public function index(Request $request): View
    {
        return $this->page($request, null);
    }

    public function create(Request $request): View
    {
        return $this->page($request, 'create');
    }

    public function store(AlertSourceRequest $request): RedirectResponse
    {
        [$source, $key] = $this->sources->register($request->validated(), $request->user());

        return $this->showKeyOnce($source, $key, "Source {$source->name} registered.");
    }

    public function rotate(Request $request, AlertSource $source): RedirectResponse
    {
        $this->requireConfirmation($request, 'Tick the box to confirm: the old key stops working at once.');
        $key = $this->sources->rotateKey($source, $request->user());

        return $this->showKeyOnce($source, $key, "Key for {$source->name} rotated. The old key no longer works.");
    }

    public function revoke(Request $request, AlertSource $source): RedirectResponse
    {
        $this->requireConfirmation($request, 'Tick the box to confirm: a revoked key can never be used again.');
        $this->sources->revoke($source, $request->user());

        return redirect()->route('sources.index')
            ->with('status', "Key for {$source->name} revoked. Alerts already received are kept.");
    }

    /** Both actions break a live integration, and revoke is permanent: one mis-click is not enough. */
    private function requireConfirmation(Request $request, string $message): void
    {
        $request->validate(['confirm' => ['accepted']], ['confirm.accepted' => $message]);
    }

    /** The plain key travels in a one-request flash, like Sprint 1's temporary passwords. */
    private function showKeyOnce(AlertSource $source, string $key, string $message): RedirectResponse
    {
        return redirect()->route('sources.index')
            ->with('status', $message)
            ->with('new_key', $key)
            ->with('new_key_for', $source->name);
    }

    protected function page(Request $request, ?string $panel): View
    {
        $period = $request->validate(['period' => ['nullable', 'in:'.implode(',', array_keys(IngestionErrorLog::PERIODS))]])['period'] ?? '24h';

        return view('admin.sources.index', [
            'period' => $period,
            'errorLines' => IngestionErrorLog::lines($period),
            'sources' => AlertSource::with('client')->orderByDesc('is_internal')->orderBy('name')->get(),
            'panel' => $panel,
            'clients' => Client::where('is_active', true)->orderBy('name')->get(),
            'types' => SourceType::registrable(),
        ]);
    }
}
