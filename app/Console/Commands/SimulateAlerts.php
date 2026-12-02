<?php

namespace App\Console\Commands;

use App\Enums\AlertChannel;
use App\Enums\RuleCode;
use App\Models\AlertSource;
use App\Models\CorrelationRule;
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
        {scenario : brute-force, noise, same-ip (R1), multi-tool (R3), spread (R4) or malware-server (auto-case)}
        {--source= : id of the alert source the alerts come from}
        {--also=* : multi-tool only: id of another source of the same client (a second tool)}
        {--count= : number of alerts (brute-force: failed logins before the success), 1 to 10000; default 50, or the rule threshold for a rule scenario}';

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

    /** Rule scenarios and the rule each one shows. */
    private const RULE_SCENARIOS = [
        'same-ip' => RuleCode::R1,
        'multi-tool' => RuleCode::R3,
        'spread' => RuleCode::R4,
    ];

    /** A rule scenario never needs more than this; it keeps every source IP distinct. */
    private const RULE_SCENARIO_MAX = 200;

    public function handle(AlertIngestor $ingestor): int
    {
        if (app()->isProduction()) {
            $this->error('The simulator never runs in production.');

            return self::FAILURE;
        }

        $scenario = (string) $this->argument('scenario');
        $countGiven = $this->option('count') !== null;
        $count = $countGiven ? filter_var($this->option('count'), FILTER_VALIDATE_INT) : 50;
        $source = $this->activeSource($this->option('source'));

        if (! in_array($scenario, ['brute-force', 'noise', 'malware-server', ...array_keys(self::RULE_SCENARIOS)], true)) {
            $this->error('Scenario must be brute-force, noise, same-ip, multi-tool, spread or malware-server.');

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

        // Each scenario is a list of [source, alerts] batches. Several sources only for multi-tool.
        $batches = match ($scenario) {
            'brute-force' => [[$source, $this->bruteForce($count)]],
            'noise' => [[$source, $this->noise($count)]],
            'malware-server' => $countGiven && $count !== 1
                ? $this->refuse('malware-server sends exactly one alert; leave out --count.')
                : [[$source, [$this->malwareOnServer()]]],
            default => $this->ruleScenario($scenario, $source, $countGiven ? $count : null),
        };
        if ($batches === null) {
            return self::FAILURE;
        }

        $created = 0;
        foreach ($batches as [$batchSource, $items]) {
            $sent = $this->send($ingestor, $batchSource, $items);
            if ($sent < 0) {
                return self::FAILURE;
            }
            $created += $sent;
        }

        $names = implode(' and ', array_unique(array_map(fn ($b) => $b[0]->name, $batches)));
        $this->info("Created {$created} simulated alerts from {$names}.");

        return self::SUCCESS;
    }

    /** Check and store one source's alerts; -1 if the generator made an invalid alert. */
    private function send(AlertIngestor $ingestor, AlertSource $source, array $items): int
    {
        $created = 0;
        foreach (array_chunk($items, 500) as $chunk) {
            $rows = [];
            foreach ($chunk as $item) {
                [$data, $errors] = AlertPayload::check($item);
                if ($data === null) {
                    $this->error('Generated an invalid alert: '.json_encode($errors));

                    return -1;
                }
                $rows[] = ['data' => $data, 'raw' => json_encode($item, JSON_UNESCAPED_SLASHES)];
            }
            $created += count($ingestor->ingest($source, null, $rows, AlertChannel::Simulator)->createdIds);
        }

        return $created;
    }

    private function activeSource(mixed $id): ?AlertSource
    {
        return AlertSource::where('is_internal', false)->whereNull('revoked_at')->find($id);
    }

    private function refuse(string $message): null
    {
        $this->error($message);

        return null;
    }

    /**
     * R1, R3 and R4 demos. The count and timing come from the rule's current settings (FR-4),
     * so a scenario still forms exactly one incident after an admin changes a threshold or window.
     * Each scenario steers clear of the other rules: no failed logins (R2), a distinct source IP
     * per alert where the rule is not R1, one asset where the rule is not R4, nothing critical
     * and no malware on a server (auto-case).
     *
     * @return list<array{0: AlertSource, 1: array}>|null
     */
    private function ruleScenario(string $scenario, AlertSource $source, ?int $count): ?array
    {
        $code = self::RULE_SCENARIOS[$scenario];
        $rule = CorrelationRule::where('code', $code)->first();
        if ($rule === null || ! $rule->enabled) {
            return $this->refuse("Rule {$code->value} is turned off, so this scenario would group nothing.");
        }

        $sources = [$source];
        if ($scenario === 'multi-tool') {
            // An API source's tool is its name, so a second tool means a second source of the same client.
            foreach ((array) $this->option('also') as $id) {
                $other = $this->activeSource($id);
                if ($other === null || $other->client_id !== $source->client_id || $other->id === $source->id) {
                    return $this->refuse('--also must be another active source of the same client.');
                }
                $sources[$other->id] = $other;
            }
            $sources = array_values($sources);
            if (count($sources) < $rule->threshold) {
                return $this->refuse("R3 needs {$rule->threshold} different tools: add --also with another source of the same client.");
            }
        }

        $count ??= $scenario === 'multi-tool' ? count($sources) : $rule->threshold;
        if ($count < $rule->threshold || $count > self::RULE_SCENARIO_MAX) {
            return $this->refuse("--count must be between {$rule->threshold} (the rule threshold) and ".self::RULE_SCENARIO_MAX.'.');
        }

        // Spread over half the window, ending a minute ago, so every alert sits inside one window.
        $span = $rule->window_minutes * 30;
        $start = now()->subSeconds($span + 60);
        $at = fn (int $i) => $start->copy()->addSeconds(intdiv($span * $i, max(1, $count - 1)));

        $batches = [];
        for ($i = 0; $i < $count; $i++) {
            [$batchSource, $item] = match ($scenario) {
                // R1: one attacker IP probing one web server with different techniques.
                'same-ip' => [$source, $this->makeAlert(
                    ['SQL injection attempt', 'Port scan', 'Blocked outbound connection'][$i % 3],
                    ['web_attack', 'port_scan', 'firewall_block'][$i % 3], 'medium', 'web-01', 'web_application',
                    '203.0.113.77', '192.0.2.10', [443, null, 4444][$i % 3], $at($i), null)],
                // R3: different tools see the same host, each from a different address.
                'multi-tool' => [$sources[$i % count($sources)], $this->makeAlert('Suspicious activity on host', 'web_attack', 'medium',
                    'fs-02', 'server', $this->distinctIp($i), '192.0.2.20', 445, $at($i), null)],
                // R4: the same malware on several workstations (not servers: that would open a case at once).
                'spread' => [$source, $this->makeAlert('Malware detected on workstation', 'malware', 'high',
                    sprintf('ws-%02d', $i + 1), 'workstation', null, null, null, $at($i), null)],
            };
            $batches[$batchSource->id] ??= [$batchSource, []];
            $batches[$batchSource->id][1][] = $item;
        }

        return array_values($batches);
    }

    /** A different RFC 5737 address for each index (up to 762). */
    private function distinctIp(int $i): string
    {
        return DocumentationIp::RANGES[$i % 3].(intdiv($i, 3) + 1);
    }

    /** Auto-case (FR-5): malware on a server opens an incident and case at once, without any rule. */
    private function malwareOnServer(): array
    {
        return $this->makeAlert('Malware detected on server', 'malware', 'high', 'app-srv-01', 'server',
            null, null, null, now()->subMinute(), null);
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
