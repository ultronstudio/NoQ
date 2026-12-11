@extends('layouts.app')

@section('title', $user->name)

@section('content')
    <div class="container py-4">
        <livewire:users.edit :user="$user" />
    </div>
@endsection
