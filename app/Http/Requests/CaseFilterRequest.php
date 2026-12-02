<?php

namespace App\Http\Requests;

use App\Enums\AlertSeverity;
use App\Enums\CaseStatus;
use App\Models\Client;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Filters on Incident Cases / My Cases (wireframe 10). */
class CaseFilterRequest extends FormRequest
{
    /** A refused filter goes back to the plain list, not to whatever page came before (Sprint 2 F-2). */
    protected $redirectRoute = 'cases.index';

    /** "active" = Open, In Progress and Resolved, the wireframe's default. */
    public const STATUSES = ['active', 'all', 'open', 'in_progress', 'resolved', 'closed', 'merged', 'dismissed'];

    public const TARGETS = ['attention' => 'Near or breached', 'near' => 'Near (75% used)', 'breached' => 'Breached'];

    public function authorize(): bool
    {
        return true; // the route checks cases.view
    }

    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(self::STATUSES)],
            'severity' => ['nullable', Rule::enum(AlertSeverity::class)],
            // Only clients this user may see: a filter cannot become a way round FR-14.
            'client_id' => ['nullable', 'integer', Rule::in(Client::visibleTo($this->user())->pluck('id')->all())],
            // me, all, unassigned or one person's id. It only narrows the cases the user can already see.
            'assigned' => ['nullable', 'string', 'regex:/^(me|all|unassigned|[1-9][0-9]{0,17})$/'],
            'target' => ['nullable', Rule::in(array_keys(self::TARGETS))],
        ];
    }

    public function messages(): array
    {
        return ['client_id.in' => 'Choose one of your clients.', 'assigned.regex' => 'Choose who the cases are assigned to from the list.'];
    }

    /** Status values shown in the filter, with labels. */
    public static function statusOptions(): array
    {
        return ['active' => 'Open, In Progress, Resolved', 'all' => 'All statuses']
            + collect(CaseStatus::cases())->mapWithKeys(fn (CaseStatus $s) => [$s->value => $s->label()])->all();
    }
}
