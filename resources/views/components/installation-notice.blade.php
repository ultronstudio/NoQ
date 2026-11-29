@unless (app(\App\Support\InstallationState::class)->isCompleted())
    <div class="alert alert-warning mb-4" role="status">
        <p class="fw-semibold mb-1">Nastavení aplikace zatím nebylo dokončeno.</p>
        <p class="mb-0">Pro zahájení provozu musí správce aplikace dokončit její nastavení.</p>
    </div>
@endunless
