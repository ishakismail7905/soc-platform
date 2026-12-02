<?php

namespace App\Http\Controllers;

use App\Enums\AlertSeverity;
use App\Enums\RuleCode;
use App\Http\Requests\Rules\ToggleRuleRequest;
use App\Http\Requests\Rules\UpdateRuleRequest;
use App\Models\ActivityLog;
use App\Models\CorrelationRule;
use App\Models\WhitelistEntry;
use App\Services\CorrelationRuleService;
use App\Support\AuditEvent;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Correlation Rules (wireframe 08), FR-4. Table 3.7 "Manage Correlation Rules and
 * Whitelist": Super Admin and IT Manager (rules.manage, checked on the routes).
 * Rules are global (decision D-4), so there is no client scoping on this page.
 */
class CorrelationRuleController extends Controller
{
    public function __construct(private CorrelationRuleService $rules) {}

    public function index(Request $request): View
    {
        $rules = CorrelationRule::orderBy('code')->get();
        $editing = $rules->first(fn (CorrelationRule $r) => $r->code->value === $request->query('edit'));

        return view('rules.index', [
            'rules' => $rules,
            'editing' => $editing,
            'severities' => [AlertSeverity::High, AlertSeverity::Critical],
            'whitelist' => WhitelistEntry::with('client')->whereNull('removed_at')
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->orderByDesc('id')->limit(5)->get(),
        ]);
    }

    public function update(UpdateRuleRequest $request, string $code): RedirectResponse
    {
        $rule = $this->find($code);
        $data = $request->validated();
        $changes = $this->rules->update($rule, $data, $data['reason'], $request->user());

        return redirect()->route('rules.index')->with('status', $changes === []
            ? "Nothing changed on {$rule->code->value}."
            : "{$rule->code->value} {$rule->code->label()} saved. The change is in the activity log.");
    }

    public function toggle(ToggleRuleRequest $request, string $code): RedirectResponse
    {
        $rule = $this->find($code);
        $data = $request->validated();
        $this->rules->setEnabled($rule, (bool) $data['enabled'], $data['reason'], $request->user());

        return redirect()->route('rules.index')->with('status',
            "{$rule->code->value} {$rule->code->label()} is now ".($rule->fresh()->enabled ? 'on.' : 'off.'));
    }

    /** RULE_UPDATE and WHITELIST_* rows from the activity log, newest first. */
    public function history(): View
    {
        return view('rules.history', [
            'logs' => ActivityLog::with(['user', 'client'])
                ->whereIn('event', [AuditEvent::RULE_UPDATE, AuditEvent::WHITELIST_ADDED, AuditEvent::WHITELIST_REMOVED])
                ->orderByDesc('id')
                ->paginate(25),
        ]);
    }

    /** The route only accepts R1 to R4; AUTO has no settings row. */
    private function find(string $code): CorrelationRule
    {
        return CorrelationRule::where('code', RuleCode::from($code)->value)->firstOrFail();
    }
}
