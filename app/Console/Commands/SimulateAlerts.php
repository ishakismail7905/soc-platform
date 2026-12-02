<?php

namespace App\Console\Commands;

use App\Enums\AlertChannel;
use App\Models\AlertSource;
use App\Services\AlertIngestor;
use App\Support\AlertPayload;
use App\Support\DocumentationIp;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Realistic test traffic for demos, UAT and the NFR-4 timing check. Every alert goes through
 * AlertPayload::check and AlertIngestor, the same path as the API. Addresses are RFC 5737 only.
 */
class SimulateAlerts extends Command
{
    protected $signature = 'soc:simulate-alerts
        {scenario : brute-force or noise}
        {--source= : id of the alert source the alerts come from}
        {--count=50 : number of alerts (brute-force: failed logins before the success), 1 to 10000}';

    protected $description = 'Generate simulated alerts (RFC 5737 addresses only) through the real ingestion path';

    /** title, event type, possible severities, asset type, destination port */
    private const NOISE = [
        ['Failed login', 'auth_failure', ['low', 'medium'], 'server', 22],
        ['Successful login', 'auth_success', ['low'], 'server', 22],
        ['SQL injection attempt', 'web_attack', ['medium', 'high'], 'web_application', 443],
        ['Port scan', 'port_scan', ['low'], 'network_device', null],
        ['Malware on server', 'malware', ['high', 'critical'], 'server', null],
        ['Service down', 'availability', ['low', 'medium'], 'server', 443],
        ['Blocked outbound connection', 'firewall_block', ['low'], 'network_device', 4444],
    ];

    public function handle(AlertIngestor $ingestor): int
    {
        if (app()->isProduction()) {
            $this->error('The simulator never runs in production.');

            return self::FAILURE;
        }

        $scenario = (string) $this->argument('scenario');
        $count = filter_var($this->option('count'), FILTER_VALIDATE_INT);
        $source = AlertSource::where('is_internal', false)->whereNull('revoked_at')->find($this->option('source'));

        if (! in_array($scenario, ['brute-force', 'noise'], true)) {
            $this->error('Scenario must be brute-force or noise.');

            return self::FAILURE;
        }
        if ($count === false || $count < 1 || $count > 10000) {
            $this->error('--count must be between 1 and 10000.');

            return self::FAILURE;
        }
        if ($source === null) {
            $this->error('--source must be the id of an active, non-internal alert source.');

            return self::FAILURE;
        }

        $items = $scenario === 'brute-force' ? $this->bruteForce($count) : $this->noise($count);

        $created = 0;
        foreach (array_chunk($items, 500) as $chunk) {
            $rows = [];
            foreach ($chunk as $item) {
                [$data, $errors] = AlertPayload::check($item);
                if ($data === null) {
                    $this->error('Generated an invalid alert: '.json_encode($errors));

                    return self::FAILURE;
                }
                $rows[] = ['data' => $data, 'raw' => json_encode($item, JSON_UNESCAPED_SLASHES)];
            }
            $created += count($ingestor->ingest($source, null, $rows, AlertChannel::Simulator)->createdIds);
        }

        $this->info("Created {$created} simulated alerts from {$source->name}.");

        return self::SUCCESS;
    }

    /**
     * FR-3 brute force: failed logins from one IP against one server, 20 seconds apart
     * (so at least 5 fall inside any 5-minute rule window), then a successful login from
     * the same IP. Raising that pair to High is the Sprint 3 rule's job (FR-5), not this one's.
     */
    private function bruteForce(int $failures): array
    {
        $attacker = '203.0.113.'.random_int(1, 254);
        $target = '192.0.2.'.random_int(1, 254);
        $users = ['admin', 'root', 'j.tan', 'backup', 'test'];
        $start = now()->subSeconds(20 * $failures + 60);

        $items = [];
        for ($i = 0; $i < $failures; $i++) {
            $items[] = $this->makeAlert('Failed SSH login', 'auth_failure', $i < 5 ? 'low' : 'medium', 'app-srv-01', 'server',
                $attacker, $target, 22, $start->copy()->addSeconds(20 * $i), $users[$i % count($users)]);
        }
        $items[] = $this->makeAlert('Successful SSH login', 'auth_success', 'medium', 'app-srv-01', 'server',
            $attacker, $target, 22, $start->copy()->addSeconds(20 * $failures + 30), 'j.tan');

        return $items;
    }

    private function noise(int $count): array
    {
        $assets = ['app-srv-01', 'app-srv-03', 'web-01', 'fs-02', 'edge-fw', 'vpn-gw-01'];
        $items = [];

        for ($i = 0; $i < $count; $i++) {
            [$title, $type, $severities, $assetType, $port] = self::NOISE[array_rand(self::NOISE)];
            $noIps = $type === 'malware';
            $items[] = $this->makeAlert($title, $type, $severities[array_rand($severities)], $assets[array_rand($assets)], $assetType,
                $noIps ? null : DocumentationIp::random(), $noIps ? null : DocumentationIp::random(), $port,
                now()->subSeconds(random_int(60, 86_000)), null);
        }

        return $items;
    }

    private function makeAlert(string $title, string $type, string $severity, string $asset, string $assetType,
        ?string $src, ?string $dst, ?int $port, Carbon $at, ?string $username): array
    {
        return array_filter([
            'external_id' => 'sim-'.Str::uuid(),
            'severity' => $severity,
            'title' => $title,
            'event_type' => $type,
            'asset' => $asset,
            'asset_type' => $assetType,
            'source_ip' => $src,
            'destination_ip' => $dst,
            'destination_port' => $port,
            'username' => $username,
            'detected_at' => $at->toIso8601String(),
            'simulated' => true,
        ], fn ($v) => $v !== null);
    }
}
