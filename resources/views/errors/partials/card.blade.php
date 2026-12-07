{{-- Never shows the exception message. --}}
<div class="card text-center">
    <div class="card-body">
        <div class="h1 text-body-secondary mb-2">{{ $code }}</div>
        <h1 class="h5 mb-2">{{ $heading }}</h1>
        <p class="text-body-secondary small mb-4">{{ $text }}</p>
        <a href="{{ url('/') }}" class="btn btn-dark w-100">Back to my dashboard</a>
    </div>
</div>
