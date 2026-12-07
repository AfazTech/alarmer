@extends('layout')
@section('content')
<h1>Workspaces</h1><section>@forelse($spaces as $space)<p><a href="{{ route('workspaces.show', $space->id) }}">{{ $space->name }}</a> — {{ $space->role }}</p>@empty<p>No workspace memberships.</p>@endforelse {{ $spaces->links() }}</section>
@endsection
