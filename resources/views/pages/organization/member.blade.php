@extends('layouts.app')

@section('title', $user->name)

@section('content')
    <div class="container py-4">
        <livewire:organization.member :user="$user" />
    </div>
@endsection
