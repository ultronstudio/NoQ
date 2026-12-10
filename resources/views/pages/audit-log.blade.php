@extends('layouts.app')

@section('title', 'Záznamy')

@section('content')
    <div class="container py-4">
        <h1 class="h2 mb-4">Záznamy</h1>

        <livewire:users.audit-trail />
    </div>
@endsection
