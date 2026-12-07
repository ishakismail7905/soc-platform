{{-- The message of one field, printed beside it. The field points here with aria-describedby="<id>-error". --}}
@props(['name', 'id' => null, 'bag' => 'default', 'when' => true])
@php($message = $errors->getBag($bag)->first($name) ?: $errors->getBag($bag)->first($name.'.*'))
@if ($when && $message)
    <div id="{{ $id ?? $name }}-error" class="invalid-feedback d-block order-last w-100">{{ $message }}</div>
@endif
