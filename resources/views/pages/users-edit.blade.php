@extends('layouts.app')

@section('title', $user->name)

@section('content')
    <div class="container py-4">
        <x-platform-tabs />
        <livewire:users.edit :user="$user" />
    </div>
@endsection
