<div class="card" id="remote-access">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h5 class="card-title mb-0"><i class="ri-home-wifi-line me-1"></i>Remote access (My PC)</h5>
        @if ($raDevice->remoteAccessOn())
            <span class="badge bg-success-subtle text-success">On</span>
        @else
            <span class="badge bg-secondary-subtle text-secondary">Off</span>
        @endif
    </div>
    <div class="card-body">
        <form wire:submit="saveRemoteAccess">
            @include('livewire.partials.remote-access-form')
            @if ($raCanEdit)
                <div class="mt-3">
                    <button type="submit" class="btn btn-sm btn-primary">Save</button>
                    @if ($remoteResult)<span class="fs-13 text-muted ms-2">{{ $remoteResult }}</span>@endif
                </div>
            @endif
        </form>
    </div>
</div>
