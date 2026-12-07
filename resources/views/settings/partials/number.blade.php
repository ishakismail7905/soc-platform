@php([$min, $max] = $limits[$field])
@php($value = old($field, $retention[$field]))
<label for="{{ $field }}" class="visually-hidden">{{ $label }}</label>
<div class="d-flex align-items-center gap-2">
    <input id="{{ $field }}" type="number" min="{{ $min }}" max="{{ $max }}" required name="{{ $field }}" value="{{ is_scalar($value) ? $value : '' }}"
           class="form-control form-control-sm w-auto @error($field) is-invalid @enderror" aria-describedby="{{ $field }}-limits{{ $errors->has($field) ? ' '.$field.'-error' : '' }}">
    <span class="small text-nowrap" id="{{ $field }}-limits">{{ $unit }} ({{ $min }} to {{ $max }})</span>
</div>
<x-field-error :name="$field" />
