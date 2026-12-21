<?php

namespace App\Livewire;

use App\Livewire\Concerns\AuthorizesConsole;
use App\Livewire\Concerns\UsesConnectionAddressBook;
use App\Models\AuditConnection;
use App\Models\Device;
use App\Support\Csv;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ConnectionLog extends Component
{
    use AuthorizesConsole, UsesConnectionAddressBook, WithPagination;

    protected string $paginationTheme = 'bootstrap';

    public const TYPES = AuditConnection::TYPE_LABELS;

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $dateFrom = '';

    #[Url(except: '')]
    public string $dateTo = '';

    /** relay, direct, lan, unknown, or '' for all (issue #130). */
    #[Url(except: '')]
    public string $path = '';

    public int $perPage = 20;

    /**
     * Connections log is part of the operational log screens (PLAN D4).
     * /livewire/update is reachable directly, so the component guards itself
     * rather than trusting the route it happened to be rendered under.
     */
    public function mount(): void
    {
        $this->authorizeConsole('audit', 'r');
        $this->initializeConnectionAddressBook();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedDateFrom(): void
    {
        $this->resetPage();
    }

    public function updatedDateTo(): void
    {
        $this->resetPage();
    }

    public function updatedPath(): void
    {
        $this->resetPage();
    }

    public function updatedPerPage(): void
    {
        $this->resetPage();
    }

    public function resetFilters(): void
    {
        $this->reset('search', 'dateFrom', 'dateTo', 'path');
        $this->resetPage();
    }

    protected function query(): Builder
    {
        $user = auth()->user();

        return AuditConnection::query()
            ->when(! $user->seesAllDevices(), fn (Builder $q) => $q->whereIn(
                'rustdesk_id',
                Device::query()->visibleTo($user)->pluck('rustdesk_id')
            ))
            ->when($this->search !== '', function (Builder $q) {
                $s = '%'.$this->search.'%';
                $q->where(function (Builder $q) use ($s) {
                    $q->where('rustdesk_id', 'like', $s)
                        ->orWhere('from_peer', 'like', $s)
                        ->orWhere('from_name', 'like', $s)
                        ->orWhere('ip', 'like', $s)
                        ->orWhere('note', 'like', $s);
                });
            })
            ->when($this->dateFrom !== '', fn (Builder $q) => $q->whereDate('created_at', '>=', $this->dateFrom))
            ->when($this->dateTo !== '', fn (Builder $q) => $q->whereDate('created_at', '<=', $this->dateTo))
            ->when($this->path !== '', fn (Builder $q) => AuditConnection::whereTransport($q, $this->path))
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    public function export(): StreamedResponse
    {
        $rows = $this->query()->with(['noteUser', 'relaySession'])->limit(10000)->get();
        $bookEntries = $this->connectionAddressBookEntries(
            $rows->pluck('rustdesk_id')->concat($rows->pluck('from_peer')),
        );

        return response()->streamDownload(function () use ($rows, $bookEntries) {
            $out = fopen('php://output', 'w');
            fputcsv($out, [
                'When', 'Controlled Device', 'Controlled Address Book Name', 'Controlled Address Book Tags',
                'From ID', 'From Address Book Name', 'From Address Book Tags', 'From Name',
                'Type', 'Path', 'Relayed Bytes', 'IP', 'Closed At', 'Duration (s)', 'Note', 'Note By',
            ]);
            foreach ($rows as $row) {
                $target = $bookEntries->get($row->rustdesk_id);
                $source = $bookEntries->get($row->from_peer);
                fputcsv($out, Csv::row([
                    $row->created_at?->toDateTimeString(),
                    $row->rustdesk_id,
                    $target['name'] ?? '',
                    collect($target['tags'] ?? [])->pluck('name')->join(', '),
                    $row->from_peer,
                    $source['name'] ?? '',
                    collect($source['tags'] ?? [])->pluck('name')->join(', '),
                    $row->from_name,
                    AuditConnection::englishTypeLabel((int) $row->conn_type),
                    $row->transport() ?? '',
                    $row->relaySession?->bytes ?? '',
                    $row->ip,
                    $row->closed_at?->toDateTimeString() ?? 'active',
                    $row->closed_at ? $row->created_at->diffInSeconds($row->closed_at) : '',
                    $row->note,
                    $row->noteUser?->username,
                ]));
            }
            fclose($out);
        }, 'connection-log.csv');
    }

    public function render()
    {
        $connections = $this->query()
            ->with(['controlledDevice' => fn ($q) => $q->visibleTo(auth()->user())->select('rustdesk_id', 'alias')])
            ->with(['noteUser', 'relaySession'])
            ->paginate($this->perPage);
        $bookEntries = $this->connectionAddressBookEntries(
            $connections->getCollection()->pluck('rustdesk_id')
                ->concat($connections->getCollection()->pluck('from_peer')),
        );

        return view('livewire.connection-log', [
            'connections' => $connections,
            'addressBooks' => $this->connectionAddressBooks(),
            'addressBookEntries' => $bookEntries,
        ]);
    }
}
