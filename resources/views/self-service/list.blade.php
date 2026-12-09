@extends('self-service.layout')

@section('title', 'My PCs')

@section('body')
    <main class="ss-wrap" role="main">
        <div class="ss-brand"><img src="/assets/images/cortendesk-sm.svg" alt="">Remote PC</div>
        <h1>My PCs</h1>
        <p class="ss-sub">{{ $email }}</p>
        @foreach ($devices as $device)
            @php $online = $device->isOnline(); $busy = $inUse[$device->id] ?? null; @endphp
            @if ($busy)
                <div class="ss-card" aria-disabled="true">
            @else
                <a class="ss-card" href="/my?d={{ rawurlencode($device->rustdesk_id) }}">
            @endif
                <i class="ri-computer-line" aria-hidden="true"></i>
                <span>
                    <span class="ss-name">{{ $device->alias ?: $device->hostname ?: $device->rustdesk_id }}</span>
                    <span class="ss-badge {{ $online ? 'ss-on' : 'ss-off' }}">{{ $online ? 'Online' : 'Offline' }}</span>
                    @if ($busy)<span class="ss-badge ss-busy">In use by {{ $busy }}</span>@endif<br>
                    <span class="ss-meta">ID {{ $device->rustdesk_id }}@if ($device->hostname && $device->alias) · {{ $device->hostname }}@endif</span>
                </span>
            @if ($busy)
                </div>
            @else
                <i class="ri-arrow-right-s-line ss-go" aria-hidden="true"></i>
                </a>
            @endif
        @endforeach
        <p class="ss-foot">Every connection is logged. The PC locks when you disconnect.</p>
    </main>
@endsection
