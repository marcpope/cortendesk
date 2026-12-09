{{-- Remote access (self-service, /my) form. Driven by App\Livewire\Concerns\EditsRemoteAccess;
     the host passes remoteAccessViewData() and wraps it (device page card, Devices dialog). --}}
<p class="text-muted fs-13">The owners can open this device from the self-service page (/my) without anyone at the device. One person at a time: while one owner is connected, the others see it as in use.</p>
@unless ($raFeatureOn)
    <div class="alert alert-secondary fs-13" role="status">Self-service is off on this server (CORTENDESK_SELF_SERVICE).</div>
@endunless
@unless ($raHasPassword)
    <div class="alert alert-warning fs-13" role="alert"><i class="ri-error-warning-line me-1"></i>No escrowed password in a shared address book: owners cannot connect unattended.</div>
@endunless

@if ($raCanEdit)
    <div class="form-check form-switch mb-3">
        <input class="form-check-input" type="checkbox" role="switch" id="ra-enabled-{{ $raDevice->id }}" wire:model="remoteEnabled">
        <label class="form-check-label" for="ra-enabled-{{ $raDevice->id }}">Remote access enabled</label>
    </div>

    <label class="form-label" for="ra-new-{{ $raDevice->id }}">Owners</label>
    @if ($remoteOwners === [])
        <div class="fs-13 text-muted mb-2">No owners yet. Remote access needs at least one.</div>
    @else
        <div class="d-flex flex-wrap gap-1 mb-2">
            @foreach ($remoteOwners as $owner)
                <span class="badge {{ $owner['oid'] ? 'bg-info-subtle text-info' : 'bg-warning-subtle text-warning' }} d-inline-flex align-items-center fs-13"
                      wire:key="ra-o-{{ $raDevice->id }}-{{ $owner['key'] }}"
                      title="{{ $owner['oid'] ? 'Entra object ID '.$owner['oid'].($owner['upn'] ? ' · UPN '.$owner['upn'] : '') : 'No Entra object ID: grants nothing. Remove it and pick the person again.' }}">
                    {{ $owner['label'] }}@unless ($owner['oid']) · no Entra ID @endunless
                    <button type="button" class="btn-close ms-2" style="font-size: .55rem;" aria-label="Remove {{ $owner['label'] }}"
                            title="Remove {{ $owner['label'] }}" wire:click="removeRemoteOwner(@js($owner['key']))"></button>
                </span>
            @endforeach
        </div>
    @endif
    <div class="position-relative">
        <div class="input-group mb-1">
            <input id="ra-new-{{ $raDevice->id }}" type="text" class="form-control @error('remoteNewOwner') is-invalid @enderror" maxlength="254"
                   wire:model.live.debounce.400ms="remoteNewOwner" wire:keydown.enter.prevent="addRemoteOwner"
                   placeholder="Name, UPN or email" autocomplete="off" role="combobox" aria-autocomplete="list"
                   aria-expanded="{{ $remoteMatches !== [] ? 'true' : 'false' }}" aria-controls="ra-matches-{{ $raDevice->id }}">
            <button type="button" class="btn btn-light" wire:click="addRemoteOwner()"><i class="ri-add-line"></i>Add</button>
            @error('remoteNewOwner') <div class="invalid-feedback">{{ $message }}</div> @enderror
        </div>
        @if ($remoteMatches !== [])
            <div class="list-group mb-1" id="ra-matches-{{ $raDevice->id }}" role="listbox">
                @foreach ($remoteMatches as $match)
                    <button type="button" class="list-group-item list-group-item-action py-1 fs-13" role="option"
                            wire:key="ra-m-{{ $raDevice->id }}-{{ $match['key'] }}" wire:click="addRemoteOwner(@js($match['oid']))">
                        <span class="fw-semibold">{{ $match['display_name'] ?: $match['email'] }}</span>
                        <span class="text-muted">{{ $match['mail'] ?: $match['upn'] }}@if ($match['upn'] && $match['mail'] && $match['upn'] !== $match['mail']) · {{ $match['upn'] }}@endif</span>
                    </button>
                @endforeach
            </div>
        @endif
    </div>
    @if ($raSuggestion)
        <div class="mb-1">
            <button type="button" class="btn btn-sm btn-outline-light" wire:click="addRemoteOwner(@js($raSuggestion['oid']))"
                    title="From the signed-in Windows user ({{ $raDevice->username }})">
                <i class="ri-user-add-line me-1"></i>Add {{ $raSuggestion['label'] }}
            </button>
        </div>
    @elseif ($raDevice->username)
        <div class="form-text">Signed-in OS user: {{ $raDevice->username }}</div>
    @endif
    <div class="form-text">Type 3+ letters of a name, UPN or email and pick the person. Owners are matched by Entra account, so mail and UPN sign-ins both work. Changes apply when you save; removing an owner, or turning access off, ends their open session.</div>
@else
    <dl class="mb-0">
        <dt>Owners</dt><dd>{{ $raDevice->remoteOwners->map->label()->implode(', ') ?: '—' }}</dd>
        <dt>Enabled</dt><dd>{{ $raDevice->remote_enabled ? 'Yes' : 'No' }}</dd>
    </dl>
@endif

@if ($raLive->isNotEmpty())
    <div class="mt-3 fs-13">
        <div class="fw-semibold">Open session</div>
        @foreach ($raLive as $s)
            <div>{{ $s->email }} · since {{ $s->started_at->diffForHumans() }} · {{ $s->ip }}@if ($s->country) ({{ $s->country }})@endif</div>
        @endforeach
    </div>
@endif
