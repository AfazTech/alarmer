@extends('layout')
@section('content')
<section><h1>Source credentials</h1><p>Copy this token now. It cannot be retrieved again.</p><code>{{ $source['token'] }}</code>
<p>POST {{ url('/api/v1/'.($source['transport'] === 'native' ? 'events' : ($source['transport'] === 'webhook' ? 'webhooks' : 'inbound/'.$source['transport'])).'/'.$source['id']) }}</p>
<p>Send the token in the Authorization: Bearer header and use Content-Type: application/json.</p>
<p><a href="{{ route('sources.index', $workspace) }}">Return to sources</a></p></section>
@endsection
