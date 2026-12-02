<div class="card border-0 shadow-sm">
    <div class="card-body">
        <h2 class="h6 fw-bold mb-3">Register source</h2>

        @if ($errors->any())
            <div class="alert alert-danger py-2 small" role="alert">
                <ul class="mb-0 ps-3">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <form method="POST" action="{{ route('sources.store') }}" novalidate>
            @csrf
            <div class="mb-3">
                <label for="name" class="form-label small fw-semibold">Source name</label>
                <input id="name" name="name" value="{{ old('name') }}" class="form-control" maxlength="100" required placeholder="e.g. VPN-GW">
            </div>
            <div class="mb-3">
                <label for="client_id" class="form-label small fw-semibold">Client</label>
                <select id="client_id" name="client_id" class="form-select" required>
                    <option value="">Choose a client</option>
                    @foreach ($clients as $c)
                        <option value="{{ $c->id }}" @selected((string) old('client_id') === (string) $c->id)>{{ $c->name }} ({{ $c->code }})</option>
                    @endforeach
                </select>
            </div>
            <div class="mb-3">
                <label for="type" class="form-label small fw-semibold">Type</label>
                <select id="type" name="type" class="form-select" required>
                    @foreach ($types as $t)
                        <option value="{{ $t->value }}" @selected(old('type') === $t->value)>{{ $t->label() }}</option>
                    @endforeach
                </select>
            </div>
            <div class="d-flex gap-2">
                <button type="submit" class="btn btn-dark">Register and issue key</button>
                <a href="{{ route('sources.index') }}" class="btn btn-outline-secondary">Cancel</a>
            </div>
        </form>
    </div>
</div>
