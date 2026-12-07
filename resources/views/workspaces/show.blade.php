@extends('layout')
@section('content')
<h1>{{ $space->name }}</h1><p>Role: {{ $role->value }}</p>
@if($manage)
<section><h2>API keys</h2><p>Current scope: workspace:read. Keys expire and are displayed only once.</p>
<form method="post" action="{{ route('keys.issue', $space->id) }}">@csrf<label>Name <input name="name" required maxlength="100"></label><label>Validity (days) <input name="days" type="number" min="1" max="365" value="30" required></label><button>Create key</button></form>
<table><thead><tr><th>Name</th><th>Expires</th><th>Action</th></tr></thead><tbody>@forelse($keys as $key)<tr><td>{{ $key->name }}</td><td>{{ $key->expires_at }}</td><td>@if($key->revoked_at) Revoked @else<form method="post" action="{{ route('keys.revoke', [$space->id, $key->id]) }}">@csrf @method('DELETE')<button>Revoke</button></form>@endif</td></tr>@empty<tr><td colspan="3">No API keys.</td></tr>@endforelse</tbody></table>{{ $keys->links() }}</section>
<section><h2>Audit history</h2>@forelse($audit as $entry)<p>{{ $entry->created_at }} — {{ $entry->action }}</p>@empty<p>No audit entries.</p>@endforelse {{ $audit->links() }}</section>
@endif
@endsection
