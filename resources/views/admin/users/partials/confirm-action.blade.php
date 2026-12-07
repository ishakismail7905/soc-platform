{{-- An account action that ends someone's access: open the menu, tick the box, then press. Same pattern as API keys. --}}
<div class="dropdown">
    <button type="button" class="{{ $class }} dropdown-toggle" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false">{{ $label }}</button>
    <form method="POST" action="{{ route('admin.users.'.$action, $editing) }}" class="dropdown-menu dropdown-menu-end p-2 m-0">
        @csrf
        <div class="form-check small mb-2">
            <input class="form-check-input" type="checkbox" name="confirm" value="yes" id="confirm-{{ $action }}" required>
            <label class="form-check-label" for="confirm-{{ $action }}">{{ $effect }}</label>
        </div>
        <button type="submit" class="btn btn-sm btn-outline-danger w-100">{{ $submit }}</button>
    </form>
</div>
