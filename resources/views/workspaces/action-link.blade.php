@extends('layout')
@section('content')
<section><h1>Confirm acknowledgement</h1><p>Your current workspace permissions will be checked. This action acknowledges the alert without resolving it.</p><form method="post" action="{{ $url }}">@csrf<button>Acknowledge alert</button></form></section>
@endsection
