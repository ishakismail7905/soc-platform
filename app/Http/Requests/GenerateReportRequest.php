<?php

namespace App\Http\Requests;

use App\Enums\ReportType;
use App\Models\Client;
use App\Models\IncidentCase;
use App\Models\User;
use App\Support\ReportPeriod;
use App\Support\ReportSpec;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/** The "Generate report" form (wireframe 16). The preview checks its query string with the same rules. */
class GenerateReportRequest extends FormRequest
{
    protected $redirectRoute = 'reports.index';

    public function authorize(): bool
    {
        return $this->user()->can('reports.export');
    }

    public function rules(): array
    {
        return self::rulesFor($this->user(), $this->input('type'));
    }

    public function messages(): array
    {
        return self::MESSAGES;
    }

    public function spec(): ReportSpec
    {
        return self::toSpec($this->validated(), $this->user());
    }

    public const MESSAGES = [
        'type.*' => 'Choose a report type.',
        'case.required' => 'Enter the case for the incident report, such as CASE-12.',
        'case.regex' => 'Enter a case ID such as CASE-12.',
        'client_id.*' => 'Choose the client for the monthly report.',
        'period.required' => 'Choose a day in the period to report on.',
        'period.before_or_equal' => 'The period cannot be in the future.',
        'period.*' => 'Enter a valid date.',
    ];

    /** Fields that do not belong to the chosen type are ignored. */
    public static function rulesFor(User $user, mixed $type): array
    {
        return [
            'type' => ['bail', 'required', 'string', Rule::enum(ReportType::class)],
            'case' => ['exclude_unless:type,incident', 'bail', 'required', 'string', 'regex:/^(CASE-)?[1-9][0-9]{0,17}$/i',
                // Another client's case and a missing one get the same answer.
                function (string $attribute, mixed $value, Closure $fail) use ($user) {
                    if (self::findCase($value, $user) === null) {
                        $fail('No such case.');
                    }
                }],
            'client_id' => ['exclude_unless:type,monthly_client', 'bail', 'required', 'integer', Rule::in(Client::visibleTo($user)->pluck('id')->all())],
            'period' => ['exclude_if:type,incident', 'bail', 'required', 'string', 'date_format:Y-m-d', 'after_or_equal:2020-01-01', 'before_or_equal:today',
                function (string $attribute, mixed $value, Closure $fail) use ($type) {
                    // The client gets it, so its figures must be final.
                    if ($type === ReportType::MonthlyClient->value && ! ReportPeriod::containing(ReportType::MonthlyClient, Carbon::parse($value))->isOver()) {
                        $fail('A monthly client report can be made once the month is over.');
                    }
                }],
        ];
    }

    /** @param  array<string, mixed>  $data  validated */
    public static function toSpec(array $data, User $user): ReportSpec
    {
        $type = ReportType::from($data['type']);
        if ($type === ReportType::Incident) {
            return ReportSpec::incident(self::findCase($data['case'], $user) ?? abort(403));
        }

        $period = ReportPeriod::containing($type, Carbon::parse($data['period']));

        return $type === ReportType::MonthlyClient
            ? ReportSpec::monthlyClient(Client::visibleTo($user)->find($data['client_id']) ?? abort(403), $period)
            : ReportSpec::summary($type, $period);
    }

    private static function findCase(string $reference, User $user): ?IncidentCase
    {
        return IncidentCase::visibleTo($user)->find((int) preg_replace('/^CASE-/i', '', $reference));
    }
}
