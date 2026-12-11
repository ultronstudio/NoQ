{{-- A one-time link shown exactly once, to be passed to its owner in person. --}}
@props(['url' => null])

@if ($url)
    <div class="alert alert-warning" role="alert" x-data="{ copied: false }">
        <label class="form-label fw-semibold" for="hand-over-link">Jednorázový odkaz k předání</label>
        <div class="input-group">
            <input type="text" id="hand-over-link" class="form-control form-control-sm" value="{{ $url }}" readonly x-ref="link" x-on:focus="$el.select()">
            <button type="button" class="btn btn-sm btn-outline-secondary"
                x-on:click="$refs.link.select(); navigator.clipboard?.writeText($refs.link.value).then(() => copied = true)"
                x-text="copied ? 'Zkopírováno' : 'Kopírovat'">Kopírovat</button>
        </div>
        <div class="small mt-1">Zobrazí se jen teď. Předejte ho pouze majiteli účtu, bezpečnou cestou.</div>
    </div>
@endif
