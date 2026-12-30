<section class="rd-dd-pane card" aria-labelledby="device-timeline">
    <div class="card-header">
        <h5 class="card-title mb-1" id="device-timeline">{{ __('devices.timeline') }}</h5>
        <p class="text-muted fs-13 mb-0">{{ __('devices.timeline_hint', ['limit' => \App\Services\DeviceActivity::LIMIT]) }}</p>
    </div>
    <ol class="list-group list-group-flush">
        @forelse ($timeline as $event)
            <li class="list-group-item d-flex flex-column flex-sm-row align-items-sm-center gap-1 gap-sm-2 py-3">
                <span class="me-auto text-break">
                    <i class="{{ $event['icon'] }} text-primary me-2" aria-hidden="true"></i>{{ $event['label'] }}
                </span>
                <time class="text-muted fs-13" datetime="{{ $event['at']->toIso8601String() }}">{{ $event['at']->format('Y-m-d H:i:s T') }}</time>
            </li>
        @empty
            <li class="list-group-item text-muted">{{ __('devices.timeline_empty') }}</li>
        @endforelse
    </ol>
</section>
