<div wire:poll.15s>
    @php
        // Stable tint per controlling peer, so the same operator keeps the same
        // colour between polls. Purely an aid to scanning the list.
        $tones = ['rd-tone-blue', 'rd-tone-purple', 'rd-tone-teal', 'rd-tone-amber', 'rd-tone-accent'];
    @endphp
    <div class="card">
        <div class="card-header d-flex flex-wrap align-items-center gap-2">
            <div class="min-width-0">
                <h5 class="card-title">{{ __('overview.active_sessions') }}</h5>
                <div class="rd-card-sub">{{ __('overview.connections_open_right_now') }}</div>
            </div>
            @if ($activeCount > 0)
                <div class="rd-card-actions">
                    <span class="badge bg-success-subtle text-success"><i class="rd-dot"></i>{{ __('overview.count_live', ['count' => $activeCount]) }}</span>
                </div>
            @endif
        </div>
        <div class="card-body">
            @if ($sessions->isEmpty())
                <div class="rd-empty">
                    <div class="rd-empty-icon"><i class="ri-broadcast-line"></i></div>
                    <p class="rd-empty-title">{{ __('overview.no_active_sessions') }}</p>
                    <p class="rd-empty-text">{{ __('overview.sessions_appear_here_moment_client') }}</p>
                    <a href="{{ route('logs.connections') }}" class="btn btn-sm btn-outline-light">{{ __('overview.view_connection_log_2') }}</a>
                </div>
            @else
                {{-- The card sits in an Overview column whose width has little to do
                     with the viewport, so the switch between table and card list
                     follows the card's own width (.rd-sessions, a container query).
                     The table needs about 700px (issue #182). --}}
                <div class="rd-sessions">
                <div class="table-responsive rd-sessions-wide">
                    <table class="table table-hover table-centered align-middle mb-0">
                        <thead>
                        <tr>
                            <th>{{ __('common.from') }}</th>
                            <th>{{ __('common.to') }}</th>
                            <th>{{ __('common.type') }}</th>
                            <th class="px-2">{{ __('logs.conn_path') }}</th>
                            <th>{{ __('overview.started') }}</th>
                            @if ($canDisconnect)
                                <th class="text-end">{{ __('common.action') }}</th>
                            @endif
                        </tr>
                        </thead>
                        <tbody>
                        @foreach ($sessions as $s)
                            @php
                                $who = $s->from_name ?: ($devices[$s->from_peer]->alias ?? null) ?: $s->from_peer;
                                $target = $devices[$s->rustdesk_id] ?? null;
                                $targetName = $target ? ($target->alias ?: $target->hostname) : null;
                                $tone = $tones[crc32((string) $s->from_peer) % count($tones)];
                            @endphp
                            <tr wire:key="s{{ $s->id }}">
                                <td>
                                    <div class="rd-cell">
                                        <span class="rd-avatar {{ $tone }}">{{ mb_substr($who, 0, 1) }}</span>
                                        <div class="min-width-0">
                                            <span class="rd-cell-title text-truncate">{{ $who }}</span>
                                            <span class="rd-cell-sub text-truncate">{{ $s->from_peer }}</span>
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    @if ($targetName)
                                        <span class="rd-cell-title text-truncate">{{ $targetName }}</span>
                                    @endif
                                    <a href="{{ \App\Support\ClientLink::to($s->rustdesk_id) }}" title="{{ __('common.connect_with_rustdesk') }}" class="fs-13">{{ $s->rustdesk_id }}</a>
                                </td>
                                <td>
                                    <x-conn-type :type="$s->conn_type" class="text-wrap"/>
                                </td>
                                <td class="px-2"><x-conn-path :conn="$s" class="text-wrap"/></td>
                                <td class="text-nowrap">
                                    <span class="rd-cell-title fw-normal"><i class="rd-dot text-success"></i><span
                                            title="{{ $s->created_at }}">{{ $s->created_at->diffForHumans(short: true) }}</span></span>
                                </td>
                                @if ($canDisconnect)
                                    <td class="text-end text-nowrap">
                                        @if ($s->isDisconnecting())
                                            {{-- The console cannot close the session itself; it waits for
                                                 the device's next heartbeat to carry the instruction. --}}
                                            <span class="badge bg-warning-subtle text-warning" title="{{ __('overview.sent_on_devices_next_heartbeat') }}">{{ __('overview.disconnecting') }}</span>
                                        @else
                                            <a href="#" class="text-danger fs-13" wire:click.prevent="disconnect({{ $s->id }})"
                                               wire:confirm="{{ __('overview.end_this_session_on_id', ['id' => $s->rustdesk_id]) }}">{{ __('overview.disconnect') }}</a>
                                        @endif
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>

                {{-- Card list for a narrow card. Same .rd-cardlist / .rd-mini object
                     as every other list screen, so it inherits the phone wrap guards;
                     p-0 because this list sits inside a card body rather than flush
                     against the panel edges. --}}
                <div class="rd-cardlist p-0 rd-sessions-narrow">
                    @foreach ($sessions as $s)
                        @php
                            $who = $s->from_name ?: ($devices[$s->from_peer]->alias ?? null) ?: $s->from_peer;
                            $target = $devices[$s->rustdesk_id] ?? null;
                            $targetName = $target ? ($target->alias ?: $target->hostname) : null;
                            $tone = $tones[crc32((string) $s->from_peer) % count($tones)];
                        @endphp
                        <div class="rd-mini" wire:key="ms{{ $s->id }}">
                            <div class="rd-mini-head">
                                <div class="rd-cell">
                                    <span class="rd-avatar {{ $tone }}">{{ mb_substr($who, 0, 1) }}</span>
                                    <div class="min-width-0">
                                        <span class="rd-mini-title text-truncate">{{ $who }}</span>
                                        <span class="rd-mini-sub text-truncate">{{ $s->from_peer }}</span>
                                    </div>
                                </div>
                                <x-conn-type :type="$s->conn_type"/>
                            </div>
                            <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mt-1">
                                <div class="d-flex align-items-center gap-1">
                                    <span class="rd-mini-sub">{{ __('logs.conn_path') }}</span>
                                    <x-conn-path :conn="$s"/>
                                </div>
                                @if ($canDisconnect)
                                    @if ($s->isDisconnecting())
                                        <span class="badge bg-warning-subtle text-warning">{{ __('overview.disconnecting') }}</span>
                                    @else
                                        <a href="#" class="text-danger fs-13" wire:click.prevent="disconnect({{ $s->id }})"
                                           wire:confirm="{{ __('overview.end_this_session_on_id', ['id' => $s->rustdesk_id]) }}">{{ __('overview.disconnect') }}</a>
                                    @endif
                                @endif
                            </div>
                            <div class="rd-mini-foot">
                                <a href="{{ \App\Support\ClientLink::to($s->rustdesk_id) }}" title="{{ __('common.connect_with_rustdesk') }}"
                                   class="fs-13 text-truncate">@if ($targetName){{ $targetName }} · @endif{{ $s->rustdesk_id }}</a>
                                <span class="rd-mini-sub text-nowrap"><i class="rd-dot text-success"></i><span
                                        title="{{ $s->created_at }}">{{ $s->created_at->diffForHumans(short: true) }}</span></span>
                            </div>
                        </div>
                    @endforeach
                </div>
                </div>
            @endif
        </div>
    </div>
</div>
