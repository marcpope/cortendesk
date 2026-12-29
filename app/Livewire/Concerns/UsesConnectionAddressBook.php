<?php

namespace App\Livewire\Concerns;

use App\Models\AddressBook;
use Illuminate\Support\Collection;
use Livewire\Attributes\Url;

trait UsesConnectionAddressBook
{
    #[Url(except: 0)]
    public int $connectionAddressBookId = 0;

    /** @var Collection<int, AddressBook>|null */
    protected ?Collection $connectionAddressBooksCache = null;

    protected function initializeConnectionAddressBook(): void
    {
        if ($user = auth()->user()) {
            AddressBook::personalFor($user);
            $this->connectionAddressBooksCache = null;
        }

        $books = $this->connectionAddressBooks();
        $selected = $books->firstWhere('id', $this->connectionAddressBookId);

        if (! $selected) {
            $user = auth()->user();
            $selected = $books->first(
                fn (AddressBook $book) => $book->is_personal && (int) $book->owner_user_id === (int) $user?->id,
            ) ?? $books->first();
        }

        $this->connectionAddressBookId = (int) ($selected?->id ?? 0);
    }

    public function updatedConnectionAddressBookId(): void
    {
        $this->connectionAddressBooksCache = null;
        $selected = $this->connectionAddressBooks()
            ->firstWhere('id', $this->connectionAddressBookId);

        if (! $selected) {
            $this->connectionAddressBookId = 0;
            $this->initializeConnectionAddressBook();
        }

        $this->resetPage();
    }

    /** @return Collection<int, AddressBook> */
    public function connectionAddressBooks(): Collection
    {
        return $this->connectionAddressBooksCache ??= AddressBook::query()
            ->visibleTo(auth()->user())
            ->with('owner')
            ->get()
            ->sort(function (AddressBook $a, AddressBook $b) {
                $rank = fn (AddressBook $book) => $book->is_personal
                    ? ((int) $book->owner_user_id === (int) auth()->id() ? 0 : 2)
                    : 1;

                return ($rank($a) <=> $rank($b)) ?: strcasecmp($a->name, $b->name);
            })
            ->values();
    }

    protected function selectedConnectionAddressBook(): ?AddressBook
    {
        return $this->connectionAddressBookId > 0
            ? $this->connectionAddressBooks()->firstWhere('id', $this->connectionAddressBookId)
            : null;
    }

    /**
     * Resolve names and tags only from the selected visible address book.
     *
     * @param  iterable<int, string|null>  $rustdeskIds
     * @return Collection<string, array{name: string, tags: Collection<int, array{id: int, name: string, color: int}>}>
     */
    protected function connectionAddressBookEntries(iterable $rustdeskIds): Collection
    {
        $book = $this->selectedConnectionAddressBook();
        if (! $book) {
            return collect();
        }

        $ids = collect($rustdeskIds)
            ->filter(fn ($id) => is_scalar($id) && (string) $id !== '')
            ->map(fn ($id) => (string) $id)
            ->unique()
            ->values();
        if ($ids->isEmpty()) {
            return collect();
        }

        $entries = $book->entries()
            ->whereIn('rustdesk_id', $ids)
            ->get(['rustdesk_id', 'alias', 'hostname', 'tag_ids']);
        $tagMap = $book->tags()
            ->whereIn('id', $entries->flatMap(fn ($entry) => $entry->tag_ids ?? [])->filter()->unique())
            ->get(['id', 'name', 'color'])
            ->keyBy('id');

        return $entries->mapWithKeys(fn ($entry) => [
            $entry->rustdesk_id => [
                'name' => (string) ($entry->alias ?: $entry->hostname ?: ''),
                'tags' => collect($entry->tag_ids ?? [])
                    ->map(fn ($id) => $tagMap->get((int) $id))
                    ->filter()
                    ->map(fn ($tag) => ['id' => $tag->id, 'name' => $tag->name, 'color' => (int) $tag->color])
                    ->values(),
            ],
        ]);
    }
}
