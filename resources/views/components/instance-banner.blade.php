@php $instance = \App\Enums\Instance::configured(); @endphp

@if ($instance === \App\Enums\Instance::Staging)
    <div class="instance-banner" role="note">
        <strong>STAGING</strong> – vývojové prostředí s testovacími daty. Není určeno ke skutečnému provozu.
    </div>
@elseif ($instance === \App\Enums\Instance::Demo)
    @php
        $lastReset = \Illuminate\Support\Facades\DB::table('installation_state')->where('id', 1)->value('demo_reset_at');
        $nextReset = $lastReset && config('noq.demo.reset_enabled')
            ? \Illuminate\Support\Carbon::parse($lastReset)->addHours(config('noq.demo.reset_hours'))->setTimezone(config('noq.default_timezone', 'Europe/Prague'))
            : null;
    @endphp
    <div class="instance-banner instance-banner--demo" role="note">
        <strong>DEMO</strong> – Toto je veřejná demonstrační instance aplikace NoQ. Přihlašovací údaje jsou veřejné
        a prostředí je sdíleno s ostatními uživateli. Zadané údaje mohou být ostatními uživateli zobrazeny, upraveny
        nebo odstraněny. Data jsou pravidelně obnovována a jejich uchování není garantováno. Nevkládejte osobní,
        důvěrné ani citlivé údaje. Prostředí není určeno ke skutečnému provozu. Provozovatel negarantuje dostupnost
        ani správnost uživatelsky vytvořeného demonstračního obsahu.
        @if ($nextReset)
            <span class="d-block">Další obnova dat přibližně {{ $nextReset->format('j. n. Y H:i') }}.</span>
        @endif
    </div>
@endif
