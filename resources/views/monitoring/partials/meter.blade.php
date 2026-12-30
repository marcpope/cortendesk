{{-- A usage bar: red at the configured resource threshold, otherwise amber from 75% or green. --}}
@if ($percent === null)
    <span class="text-muted">—</span>
@else
    @php
        $tone = $percent >= \App\Support\Monitoring::threshold($resource) ? 'rd-tone-red' : ($percent >= 75 ? 'rd-tone-amber' : 'rd-tone-green');
    @endphp
    <div class="rd-meter {{ $tone }}" @isset($title) title="{{ $title }}" @endisset>
        <div class="rd-meter-track"><div class="rd-meter-fill" style="width: {{ max(0, min(100, $percent)) }}%"></div></div>
        <span class="rd-meter-value">{{ number_format($percent, 0) }}%</span>
    </div>
@endif
