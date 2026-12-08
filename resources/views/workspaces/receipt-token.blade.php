@extends('layout')
@section('content')
<section><h1>Receipt credentials</h1><p>Copy this token now. It cannot be retrieved again.</p><code>{{ $token }}</code><p>POST {{ url('/api/v1/provider-receipts/'.$provider) }}</p><p>Use Authorization: Bearer and JSON. This credential only permits delivery receipt reporting.</p><a href="{{ route('providers.index',$workspace) }}">Return to providers</a></section>
@endsection
