<table aria-label="By severity" class="table table-sm small">
    <thead class="table-light"><tr>@foreach ($severity as $name => $count)<th scope="col">{{ ucfirst($name) }}</th>@endforeach</tr></thead>
    <tbody><tr>@foreach ($severity as $count)<td>{{ $count }}</td>@endforeach</tr></tbody>
</table>
