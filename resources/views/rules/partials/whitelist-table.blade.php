<div class="table-responsive">
    <table aria-label="Whitelist entries" class="table table-sm align-middle mb-2">
        <thead class="table-light">
            <tr>
                <th scope="col">IP / CIDR</th>
                <th scope="col">Label</th>
                <th scope="col">Client</th>
                <th scope="col">Expires</th>
                @if ($withRemove)
                    <th scope="col">Added by</th>
                    <th scope="col"><span class="visually-hidden">Remove</span></th>
                @endif
            </tr>
        </thead>
        <tbody>
            @forelse ($entries as $e)
                <tr>
                    <td class="font-monospace small">{{ $e->cidr }}</td>
                    <td>{{ $e->label }}</td>
                    <td>{{ $e->client?->name ?? 'All' }}</td>
                    <td class="text-nowrap">
                        @if ($e->expires_at === null)
                            Never
                        @else
                            {{ $e->expires_at->format('d M Y') }}
                            @if ($e->expires_at->isPast())
                                <span class="status status-off">Expired</span>
                            @endif
                        @endif
                    </td>
                    @if ($withRemove)
                        <td class="small">{{ $e->createdBy?->name ?? '—' }}<div class="text-body-secondary">{{ $e->created_at->format('d M Y, H:i') }} MYT</div></td>
                        <td>
                            <form method="POST" action="{{ route('rules.whitelist.remove', $e->id) }}" class="d-flex gap-1 justify-content-end">
                                @csrf
                                <label for="remove-reason-{{ $e->id }}" class="visually-hidden">Reason for removing {{ $e->cidr }}</label>
                                <input id="remove-reason-{{ $e->id }}" name="reason" class="form-control form-control-sm" maxlength="500" required placeholder="Reason">
                                <button type="submit" class="btn btn-sm btn-outline-danger">Remove</button>
                            </form>
                        </td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="{{ $withRemove ? 6 : 4 }}" class="text-body-secondary small">No active whitelist entries.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
