<?php

namespace App\Policies;

use App\Enums\CaseStatus;
use App\Enums\Permission;
use App\Models\IncidentCase;
use App\Models\User;

/**
 * Who may do what to one case (Table 3.2). Visibility always comes from IncidentCase::visibleTo,
 * the shared client scope, so there is still one visibility rule in the system. A user with no
 * role has no permissions and sees no clients, so every check fails closed.
 */
class IncidentCasePolicy
{
    /** Internal roles with cases.view; the Auditor reads closed cases only (cases.view_closed). */
    public function view(User $user, IncidentCase $case): bool
    {
        $allowed = $this->has($user, Permission::CasesView)
            || ($this->has($user, Permission::CasesViewClosed) && $case->status === CaseStatus::Closed);

        return $allowed && $this->visible($user, $case);
    }

    /** Acknowledge, add notes, actions and evidence, flag client data, resolve: the assignee only (D-1). */
    public function work(User $user, IncidentCase $case): bool
    {
        return $this->isAssignee($user, $case)
            && $this->has($user, Permission::CasesUpdateAssigned)
            && $this->visible($user, $case);
    }

    public function assign(User $user, IncidentCase $case): bool
    {
        return $this->has($user, Permission::CasesAssign) && $this->visible($user, $case);
    }

    public function changeSeverity(User $user, IncidentCase $case): bool
    {
        return $this->has($user, Permission::CasesChangeSeverity) && $this->visible($user, $case);
    }

    /** Close, return, record the client-notification decision and reopen (IT Manager). */
    public function close(User $user, IncidentCase $case): bool
    {
        return $this->has($user, Permission::CasesClose) && $this->visible($user, $case);
    }

    /** The client-facing summary (D-1): the assignee or the IT Manager. */
    public function editClientSummary(User $user, IncidentCase $case): bool
    {
        return $this->work($user, $case) || $this->close($user, $case);
    }

    /** "May print their own case" (Table 3.2). */
    public function printOwn(User $user, IncidentCase $case): bool
    {
        return $this->isAssignee($user, $case)
            && $this->has($user, Permission::CasesPrintOwn)
            && $this->visible($user, $case);
    }

    private function has(User $user, Permission $permission): bool
    {
        return $user->role?->allows($permission) ?? false;
    }

    private function isAssignee(User $user, IncidentCase $case): bool
    {
        return $case->assigned_to !== null && $case->assigned_to === $user->id;
    }

    private function visible(User $user, IncidentCase $case): bool
    {
        return IncidentCase::visibleTo($user)->whereKey($case->getKey())->exists();
    }
}
