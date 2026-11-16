@extends('layouts.app')
@section('title', 'Aktivovat SledovaniTV')
@section('menu') <x-freenetis-menu /> @endsection
@section('breadcrumbs')
<div id="breadcrumbs">
    <a href="{{ route('members.index') }}">Členové</a> &raquo;
    <a href="{{ route('members.show', $member->id) }}">{{ $member->name }}</a> &raquo;
    Aktivovat SledovaniTV
</div>
@endsection
@section('content')
<div class="m-page">
<div class="m-title-row"><h2>Aktivovat SledovaniTV: {{ $member->name }}</h2></div>

@if($errors->any())
<div class="m-alert m-alert-danger">
    <ul style="margin:0;padding-left:1.2em">
        @foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach
    </ul>
</div>
@endif

<form method="POST" action="{{ route('members.sledovanitv.activate.store', $member->id) }}">
@csrf
<div class="m-card" style="margin-bottom:16px;max-width:560px">
    <div class="m-form-hint" style="margin-bottom:12px">Řádný člen má TV zdarma na dobu neurčitou, nic se neúčtuje.</div>
    @if($account)
        <div class="m-field"><span class="m-field-label">Účet</span><span class="m-field-value">{{ $account['login'] ?? '—' }} ({{ $account['email'] ?? '—' }})</span></div>
        <div class="m-field"><span class="m-field-label">Platnost</span><span class="m-field-value">{{ $account['partnerActivation'] ?? 'bez služby' }}</span></div>
    @else
        <div class="m-form-hint" style="margin-bottom:12px">Člen zatím nemá účet na sledovanitv.cz — založí se s těmito údaji.</div>
        <div class="m-form-group">
            <label class="m-form-label" for="email">E-mail <span style="color:#c0392b">*</span></label>
            <input class="m-form-input" type="email" id="email" name="email" value="{{ old('email', $email) }}" required>
        </div>
        <div class="m-form-group">
            <label class="m-form-label" for="login">Login <span style="color:#c0392b">*</span></label>
            <input class="m-form-input" id="login" name="login" value="{{ old('login', $email) }}" required maxlength="64">
        </div>
        <div class="m-form-group">
            <label class="m-form-label" for="user_password">Heslo <span style="color:#c0392b">*</span></label>
            <input class="m-form-input" id="user_password" name="user_password" value="{{ $password }}" required minlength="8" maxlength="64" autocomplete="off" style="font-family:monospace">
            <div class="m-form-hint">Vygenerované, lze změnit. Předej ho členovi — FreenetIS ho nikam neukládá ani neposílá.</div>
        </div>
    @endif
</div>
<div class="m-actions">
    <button type="submit" class="m-btn m-btn-success">{{ $account ? 'Aktivovat' : 'Založit účet a aktivovat' }}</button>
    <a class="m-btn" href="{{ route('members.show', $member->id) }}">Zpět</a>
</div>
</form>
</div>
@endsection
