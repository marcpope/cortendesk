@if (\App\Support\MaintenanceWindow::configured())
    @php $ranges = \App\Support\MaintenanceWindow::ranges(); @endphp
    <div class="alert alert-info py-2 fs-13" role="status">
        <strong>{{ __('monitoring.commands') }} · {{ __('settings.maintenance') }} (UTC)</strong>:
        @if ($ranges)
            {{ config('monitoring_policy.maintenance_utc') }} · {{ \App\Support\MaintenanceWindow::open() ? __('common.active') : __('common.pending') }}
        @else
            {{ __('common.failed') }}
        @endif
    </div>
@endif
