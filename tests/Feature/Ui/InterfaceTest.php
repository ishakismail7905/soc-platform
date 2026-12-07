<?php

namespace Tests\Feature\Ui;

use App\Enums\AlertSeverity;
use App\Enums\CaseStatus;
use App\Enums\TargetUnit;
use App\Models\IncidentCase;
use App\Support\CaseTargetCell;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** The redesign of December 2026: the response clock, the severity scale and the wording on screen. */
class InterfaceTest extends TestCase
{
    private function cellAfter(int $minutes): CaseTargetCell
    {
        $start = Carbon::parse('2026-12-07 09:00', 'Asia/Kuala_Lumpur');
        $case = (new IncidentCase)->forceFill([
            'status' => CaseStatus::Open, 'opened_at' => $start,
            'ack_due_at' => $start->copy()->addMinutes(100), 'ack_unit' => TargetUnit::Minutes,
            'resolve_due_at' => $start->copy()->addMinutes(1000), 'resolve_unit' => TargetUnit::Minutes,
        ]);

        return CaseTargetCell::for($case, $start->copy()->addMinutes($minutes));
    }

    public function test_the_response_clock_shows_how_much_of_the_target_is_used(): void
    {
        foreach ([[20, 20, false, false], [80, 80, true, false], [100, null, true, true]] as [$minutes, $percent, $alarm, $breached]) {
            $cell = $this->cellAfter($minutes);
            $this->assertSame([$percent, $alarm, $breached], [$cell->percent, $cell->alarm, $cell->breached], "after {$minutes} minutes");
        }
    }

    /** The notch on the bar is drawn in CSS at 75%. It must move together with the setting. */
    public function test_the_notch_matches_the_near_threshold(): void
    {
        $this->assertStringContainsString('$near-percent: '.config('soc.targets.near_percent').'%;', File::get(resource_path('css/app.scss')));
    }

    /** Each severity has its own style, and the word is always printed with it. */
    public function test_each_severity_has_its_own_badge(): void
    {
        foreach (AlertSeverity::cases() as $severity) {
            $this->assertSame('sev-'.$severity->value, $severity->badgeClass());
            $this->assertNotSame('', $severity->label());
        }
    }

    /** "Figure 3.26" or "screen 12" means something in the report, not to an analyst. */
    public function test_no_screen_mentions_report_figures_or_wireframes(): void
    {
        $found = [];
        foreach ([...File::allFiles(resource_path('views')), app_path('Support/ProcessingTrace.php')] as $file) {
            $text = preg_replace(['/\{\{--.*?--\}\}/s', '~/\*.*?\*/~s', '~//.*~'], '', File::get((string) $file));
            if (preg_match('/\((?:screens? \d|Figure \d|Table \d|Section \d|N?FR-\d)[^)]*\)/', $text, $match)) {
                $found[] = basename((string) $file).': '.$match[0];
            }
        }

        $this->assertSame([], $found);
    }
}
