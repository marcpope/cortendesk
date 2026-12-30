@php
    $states = [
        'ok' => [__('diagnostics.status_ok'), 'success'],
        'failed' => [__('diagnostics.status_failed'), 'danger'],
        'unknown' => [__('diagnostics.status_unknown'), 'secondary'],
    ];
@endphp
<div class="card">
    <div class="card-header d-flex flex-wrap gap-3 align-items-center">
        <h5 class="card-title mb-0 me-auto">{{ __('monitoring.fleet_compliance') }}</h5>
        @foreach ($states as $key => [$label, $tone])
            <span class="text-{{ $tone }}">{{ $label }}: {{ $compliance['counts'][$key] }}</span>
        @endforeach
    </div>
    <div class="table-responsive">
        <table class="table align-middle mb-0">
            <thead><tr>
                <th scope="col">{{ __('common.name') }}</th>
                <th scope="col">{{ __('common.status') }}</th>
                @foreach ($compliance['headings'] as $heading)
                    <th scope="col">{{ $heading }}</th>
                @endforeach
            </tr></thead>
            <tbody>
            @foreach ($agents as $agent)
                @php $row = $compliance['rows'][$agent->id]; @endphp
                <tr wire:key="compliance-{{ $agent->id }}">
                    <th scope="row"><a href="{{ $agent->url() }}">{{ $agent->displayName() }}</a></th>
                    @foreach ([$row['state'], ...array_values($row['checks'])] as $state)
                        <td><span class="badge bg-{{ $states[$state][1] }}-subtle text-{{ $states[$state][1] }}">{{ $states[$state][0] }}</span></td>
                    @endforeach
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    <div class="rd-tablefoot">
        <span>{{ __('common.showing_from_to_of_total', ['from' => $agents->firstItem(), 'to' => $agents->lastItem(), 'total' => $agents->total()]) }}</span>
        {{ $agents->links() }}
    </div>
</div>
