@if ($alert->source_ip || $alert->destination_ip){{ $alert->source_ip ?? '—' }} → {{ $alert->destination_ip ?? '—' }}@if ($alert->destination_port):{{ $alert->destination_port }}@endif @else—@endif
