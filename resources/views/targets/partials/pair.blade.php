{{-- One "value + unit" input group. $names holds the value and unit field names, $id the element id prefix. --}}
<div class="input-group input-group-sm flex-nowrap">
    <label for="{{ $id }}-value" class="visually-hidden">{{ $label }} (number)</label>
    <input id="{{ $id }}-value" name="{{ $names[0] }}" type="number" min="1" max="1440" required
           value="{{ $value }}" class="form-control @error($errorKey.'_value') is-invalid @enderror" @error($errorKey.'_value') aria-describedby="{{ $id }}-value-error" @enderror>
    <label for="{{ $id }}-unit" class="visually-hidden">{{ $label }} (unit)</label>
    <select id="{{ $id }}-unit" name="{{ $names[1] }}" class="form-select @error($errorKey.'_unit') is-invalid @enderror select-fit" @error($errorKey.'_unit') aria-describedby="{{ $id }}-unit-error" @enderror required>
        @foreach ($units as $unit)
            <option value="{{ $unit->value }}" @selected($selected === $unit->value)>{{ $unit->label() }}</option>
        @endforeach
    </select>
</div>
<x-field-error :name="$errorKey.'_value'" :id="$id.'-value'" />
<x-field-error :name="$errorKey.'_unit'" :id="$id.'-unit'" />
