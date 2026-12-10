<footer class="site-footer">
    <div class="container">
        <div class="site-footer__inner">
            <span>
                <i class="fa-regular fa-copyright" aria-hidden="true"></i> {{ date('Y') }} <a href="https://petrvurm.cz?utm_source=noq" target="_blank" rel="noopener">Petr Vurm</a>
            </span>

            @if (in_array(\App\Enums\Instance::configured(), [\App\Enums\Instance::Staging, \App\Enums\Instance::Demo], true))
                @php $build = app(\App\Support\BuildInfo::class)->get(); @endphp
                <span>
                    Verze {{ $build['version'] ?? 'vývojová' }}
                    @if ($build['commit']) , commit {{ substr($build['commit'], 0, 7) }} @endif
                    @if ($build['built_at']) , sestaveno {{ \Illuminate\Support\Carbon::parse($build['built_at'])->setTimezone('Europe/Prague')->format('j. n. Y H:i') }} @endif
                </span>
            @endif
        </div>
    </div>
</footer>
