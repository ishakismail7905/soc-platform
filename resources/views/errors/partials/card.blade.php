{{-- Never shows the exception message. --}}
<div class="card shadow-sm border-0 text-center">
    <div class="card-body p-4">
        <div class="display-6 fw-bold text-body-secondary mb-2">{{ $code }}</div>
        <h1 class="h5 mb-2">{{ $heading }}</h1>
        <p class="text-body-secondary small mb-4">{{ $text }}</p>
        <a href="{{ url('/') }}" class="btn btn-primary w-100">Back to my dashboard</a>
    </div>
</div>
