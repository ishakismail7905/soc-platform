<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\ActivityLog;
use App\Models\Client;
use App\Support\AuditDetail;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** System Settings (wireframe 18, NFR-7): retention, the read-only security values and the portal switch. */
class SystemSettingsTest extends TestCase
{
    private const VALID = [
        'alerts_online_days' => '120',
        'alerts_archive_years' => '2',
        'cases_years' => '3',
        'reason' => 'Client contract asks for longer retention',
    ];

    public function test_page_shows_the_nfr7_defaults_and_the_security_values(): void
    {
        $this->actingAsRole(Role::SuperAdmin);

        $this->get(route('settings.edit'))->assertOk()
            ->assertSeeInOrder(['Data retention', 'Account security', 'Client portal'])
            ->assertSee('name="alerts_online_days" value="90"', false)
            ->assertSee('name="alerts_archive_years" value="1"', false)
            ->assertSee('name="cases_years" value="2"', false)
            ->assertSee('Never deleted')
            ->assertSeeInOrder(['Minimum password length', '12 characters', 'Password reuse', 'Block last 5 passwords',
                'After 5 failed attempts', 'Idle logout', '15 minutes',
                'Two-factor required', 'Super Admin, IT Manager, SOC Analyst, Auditor', 'Two-factor optional', 'Client Viewer'])
            ->assertDontSee('name="min_length"', false)
            ->assertSee('Turn comments on');
    }

    public function test_only_the_super_admin_opens_or_changes_settings(): void
    {
        $client = Client::factory()->create();
        foreach ([Role::ItManager, Role::Auditor, Role::SocAnalyst, Role::ClientViewer] as $role) {
            $this->actingAsRole($role, $role->seesAllClients() ? [] : [$client]);
            $this->get(route('settings.edit'))->assertForbidden();
            $this->put(route('settings.retention'), self::VALID)->assertForbidden();
        }
        $this->assertSame(90, Settings::get(Settings::ALERTS_ONLINE_DAYS));
        $this->assertDatabaseCount('settings', 0);
    }

    public function test_retention_change_is_saved_and_logged_with_its_reason(): void
    {
        $admin = $this->actingAsRole(Role::SuperAdmin);

        $this->put(route('settings.retention'), self::VALID)->assertRedirect(route('settings.edit'))->assertSessionHasNoErrors();

        $this->assertSame(120, Settings::get(Settings::ALERTS_ONLINE_DAYS));
        $this->assertSame(2, Settings::get(Settings::ALERTS_ARCHIVE_YEARS));
        $this->assertSame(3, Settings::get(Settings::CASES_YEARS));

        $logs = ActivityLog::where('event', 'SETTINGS_UPDATED')->orderBy('id')->get();
        $this->assertCount(3, $logs);
        $this->assertSame($admin->id, $logs[0]->user_id);
        $this->assertSame(
            'retention.alerts_online_days: 90 → 120 · reason: Client contract asks for longer retention',
            AuditDetail::summarise($logs[0])
        );

        // The same values again change nothing and log nothing.
        $this->put(route('settings.retention'), self::VALID)->assertSessionHas('status', 'Nothing changed.');
        $this->assertSame(3, ActivityLog::where('event', 'SETTINGS_UPDATED')->count());
    }

    #[DataProvider('refusedRetention')]
    public function test_values_outside_nfr7_are_refused(string $field, mixed $value): void
    {
        $this->actingAsRole(Role::SuperAdmin);

        $this->put(route('settings.retention'), [...self::VALID, $field => $value])->assertSessionHasErrors($field);

        $this->assertDatabaseCount('settings', 0);
    }

    public static function refusedRetention(): array
    {
        return [
            'online below 35 days' => ['alerts_online_days', '34'],
            'online above 365 days' => ['alerts_online_days', '366'],
            'online not a whole number' => ['alerts_online_days', '90.5'],
            'online as a list' => ['alerts_online_days', ['90']],
            'archive below 1 year' => ['alerts_archive_years', '0'],
            'archive above 3 years' => ['alerts_archive_years', '4'],
            'cases below 2 years' => ['cases_years', '1'],
            'cases above 10 years' => ['cases_years', '11'],
            'no reason' => ['reason', '   '],
        ];
    }

    /** A value edited by hand in the database must never widen a purge. */
    public function test_stored_value_outside_the_limits_falls_back_to_the_default(): void
    {
        DB::table('settings')->insert([
            ['key' => 'retention.alerts_online_days', 'value' => '0'],
            ['key' => 'retention.cases_years', 'value' => '1'],
        ]);

        $this->assertSame(90, Settings::fresh(Settings::ALERTS_ONLINE_DAYS));
        $this->assertSame(2, Settings::fresh(Settings::CASES_YEARS));
    }

    public function test_service_refuses_a_value_outside_the_limits(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Settings::set(Settings::ALERTS_ONLINE_DAYS, 1, $this->actingAsRole(Role::SuperAdmin));
    }
}
