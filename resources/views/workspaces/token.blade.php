@extends('layout')
@section('content')
<section><h1>API key created</h1><p>Copy this token now. It cannot be retrieved again.</p><code>{{ $token }}</code><p><a href="{{ route('workspaces.show', $workspace) }}">Return to workspace</a></p></section>
@endsection
