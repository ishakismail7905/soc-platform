<?php

namespace Tests\Feature\Portal;

use App\Enums\CaseStatus;
use App\Enums\Role;
use App\Models\Client;
use App\Models\Incident;
use App\Models\IncidentCase;
use App\Support\PortalCase;
use Tests\TestCase;

/** Wireframe 17 promises the client never sees internal IPs; staff type these two texts by hand. */
class PortalIpMaskingTest extends TestCase
{
    public function test_ip_addresses_in_staff_written_text_never_reach_the_client(): void
    {
        $client = Client::factory()->create();
        $case = IncidentCase::factory()->forIncident(Incident::factory()->forClient($client)->create())->create();
        $case->forceFill([
            'status' => CaseStatus::Resolved,
            'client_summary' => 'Login attempts on 192.0.2.10:22 stopped',
            'resolution_summary' => "Blocked 203.0.113.0/24 and 2001:db8::7.\nUpdated to version 13.45.0 at 10:30:15.",
        ])->save();

        $shown = PortalCase::for($case->fresh());
        $this->assertSame('Login attempts on [IP address] stopped', $shown->summary);
        // Versions and times are not IP addresses.
        $this->assertSame("Blocked [IP address] and [IP address].\nUpdated to version 13.45.0 at 10:30:15.", $shown->resolutionSummary);

        $this->actingAsRole(Role::ClientViewer, [$client]);
        $this->get(route('dashboard', ['case' => $case->id]))->assertOk()->assertDontSee('192.0.2.10')->assertDontSee('203.0.113.0')->assertDontSee('2001:db8');
    }
}
