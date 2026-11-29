@extends('layouts.auth')

@section('title', 'První spuštění')

@section('auth-title')
    <h1>První spuštění</h1>
@endsection

@section('auth-info')
    <p>Vytvořte účet správce systému pro první použití NoQ</p>
@endsection

@section('content')
    <livewire:auth.first-setup />
@endsection
