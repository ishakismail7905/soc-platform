@extends('layouts.app')

@section('section', 'Administration')
@section('title', 'Users & Roles')

@section('content')
@include('admin.users.partials.tabs', ['active' => 'permissions'])

<div class="card">
    <div class="card-body">
        <h2 class="card-title mb-1">Role permissions</h2>
        <p class="small text-body-secondary">
            Generated from the permission matrix the server enforces, so this table always matches what each role can do.
        </p>
        <div class="table-responsive">
            <table aria-label="Role permissions" class="table table-sm align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th scope="col">Permission</th>
                        @foreach ($roles as $role)
                            <th scope="col" class="text-center">{{ $role->label() }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($permissions as $permission)
                        <tr>
                            <td class="font-monospace small">{{ $permission->value }}</td>
                            @foreach ($roles as $role)
                                <td class="text-center">
                                    @if ($role->allows($permission))
                                        <span class="status status-on">Yes</span>
                                    @else
                                        <span aria-hidden="true" class="text-body-secondary">—</span><span class="visually-hidden">No</span>
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection