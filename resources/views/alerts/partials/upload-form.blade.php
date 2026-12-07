{{-- Upload alerts panel (wireframe 09). Used on the upload page and on Alert Sources & Ingestion. --}}
<div class="card">
    <div class="card-body">
        <h2 class="card-title mb-3">Upload alerts (CSV / JSON)</h2>

        @if ($errors->has('file') || $errors->has('client_id'))
            <div class="alert alert-danger py-2 small" role="alert">
                <ul class="mb-0 ps-3">
                    @foreach ($errors->get('client_id') as $error)<li>{{ $error }}</li>@endforeach
                    @foreach ($errors->get('file') as $error)<li>{{ $error }}</li>@endforeach
                </ul>
            </div>
        @endif

        <form method="POST" action="{{ route('alerts.upload.store') }}" enctype="multipart/form-data" novalidate>
            @csrf
            <div class="mb-3">
                <label for="upload_client_id" class="form-label small fw-semibold">Client</label>
                <select id="upload_client_id" name="client_id" class="form-select @error('client_id') is-invalid @enderror" required @if ($errors->has('client_id')) aria-describedby="upload_client_id-error" @endif>
                    <option value="">Choose a client</option>
                    @foreach ($clients as $c)
                        <option value="{{ $c->id }}" @selected((string) old('client_id') === (string) $c->id)>{{ $c->name }} ({{ $c->code }})</option>
                    @endforeach
                </select>
                <x-field-error name="client_id" id="upload_client_id" />
            </div>
            <div class="mb-3">
                <label for="upload_file" class="form-label small fw-semibold">File</label>
                <input id="upload_file" name="file" type="file" class="form-control @error('file') is-invalid @enderror" accept=".csv,.json" required aria-describedby="upload-help{{ $errors->has('file') ? ' upload_file-error' : '' }}">
                <x-field-error name="file" id="upload_file" />
                <div id="upload-help" class="form-text">.csv or .json, up to 1,000 alerts and 2 MB. Same validation as the API.</div>
            </div>
            <div class="d-flex gap-2">
                <a href="{{ asset('samples/alerts-template.csv') }}" class="btn btn-outline-secondary" download>Download template</a>
                <button type="submit" class="btn btn-dark">Validate &amp; import</button>
            </div>
        </form>

        @if ($result = session('upload_result'))
            <dl class="small border-top mt-3 pt-2 mb-0">
                <div class="d-flex justify-content-between py-1 border-bottom">
                    <dt class="fw-normal text-body-secondary">File</dt><dd class="mb-0 text-break">{{ $result['filename'] }}</dd>
                </div>
                <div class="d-flex justify-content-between py-1 border-bottom">
                    <dt class="fw-normal text-body-secondary">Accepted</dt><dd class="mb-0">{{ $result['accepted'] }} {{ \Illuminate\Support\Str::plural('alert', $result['accepted']) }}</dd>
                </div>
                <div class="d-flex justify-content-between py-1 border-bottom">
                    <dt class="fw-normal text-body-secondary">Already received</dt><dd class="mb-0">{{ $result['duplicates'] }}</dd>
                </div>
                <div class="d-flex justify-content-between py-1">
                    <dt class="fw-normal text-body-secondary">Rejected</dt><dd class="mb-0">{{ $result['rejected'] }} {{ \Illuminate\Support\Str::plural('row', $result['rejected']) }}</dd>
                </div>
            </dl>
            @if ($result['errors'])
                <ul class="small text-danger mt-2 mb-0 ps-3">
                    @foreach ($result['errors'] as $line)<li>{{ $line }}</li>@endforeach
                    @if ($result['more'])<li>and {{ $result['more'] }} more (see the ingestion error log)</li>@endif
                </ul>
            @endif
        @endif
    </div>
</div>
