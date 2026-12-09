<?php

use App\Livewire\Concerns\RunsDomainActions;
use App\Models\OrderItem;
use App\Models\ServiceOrder;
use App\Models\SupplyItem;
use App\Services\Items\Supplies;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithFileUploads;

/*
 * "Usei mais alguma coisa": lançamento rápido de insumos (execução e conferência). O mecânico escolhe da lista,
 * informa a quantidade e pronto. Nenhum preço aparece aqui: o valor vem do catálogo, no servidor.
 */
new class extends Component
{
    use RunsDomainActions;
    use WithFileUploads;

    public ServiceOrder $order;

    /** Foto que acabou de subir ($wire.upload). */
    public $upload;

    public bool $supplyOpen = false;

    public string $supplySearch = '';

    public ?int $supplyId = null;

    public string $supplyQty = '1';

    public bool $supplyOffList = false;

    public string $supplyText = '';

    public function mount(ServiceOrder $order, bool $open = false): void
    {
        $this->order = $order;
        $this->supplyOpen = $open && $this->canLaunchSupply();
    }

    private function changed(): void
    {
        unset($this->supplies);
        $this->order->refresh();
        $this->dispatch('order-updated');
    }

    /** Lista de insumos para escolher: sem preço (o mecânico não vê valor nenhum). */
    #[Computed]
    public function supplyOptions()
    {
        return app(Supplies::class)->picker($this->supplySearch);
    }

    #[Computed]
    public function supplies()
    {
        return app(Supplies::class)->launched($this->order);
    }

    public function canLaunchSupply(): bool
    {
        return in_array($this->order->stage, Supplies::STAGES, true) && auth()->user()->canAny(['oficina', 'atendimento']);
    }

    public function updatedSupplySearch(): void
    {
        unset($this->supplyOptions);
    }

    public function closeSupply(): void
    {
        $this->reset('supplyOpen', 'supplySearch', 'supplyId', 'supplyQty', 'supplyOffList', 'supplyText');
        $this->resetValidation();
        unset($this->supplyOptions);
    }

    public function stepSupply(int $by): void
    {
        $this->supplyQty = (string) max(1, (int) round((float) str_replace(',', '.', $this->supplyQty)) + $by);
    }

    public function launchSupply(Supplies $supplies): void
    {
        $user = auth()->user();
        $done = $this->supplyOffList
            ? $this->attempt(fn () => $supplies->offList($this->order, $this->supplyText, $this->supplyQty, $user), 'supplyText')
            : $this->attempt(fn () => $supplies->use($this->order, SupplyItem::query()->findOrFail($this->supplyId), $this->supplyQty, $user), 'supplyQty');

        if ($done) {
            $this->dispatch('toast', message: 'Lançado na OS.', type: 'success');
            $this->closeSupply();
            $this->changed();
        }
    }

    public function removeSupply(int $id, Supplies $supplies): void
    {
        if ($this->attempt(fn () => $supplies->remove($this->find($id), auth()->user()))) {
            $this->changed();
        }
    }

    /** Foto do insumo lançado: "miudo:12". */
    public function savePhoto(string $slot, ?string $hash, ?int $takenAt, Supplies $supplies): void
    {
        if (! $this->upload) {
            return;
        }

        $this->validate(['upload' => 'image|max:15360'], ['upload.image' => 'O arquivo precisa ser uma foto.', 'upload.max' => 'A foto pode ter no máximo 15 MB.']);
        $id = (int) (explode(':', $slot, 2)[1] ?? 0);
        $done = $this->attempt(fn () => $supplies->attachPhoto($this->find($id), $this->upload, $hash, $takenAt, auth()->user()));
        $this->reset('upload');

        if ($done) {
            $this->changed();
        }
    }

    private function find(int $id): OrderItem
    {
        return OrderItem::query()->where('service_order_id', $this->order->id)->findOrFail($id);
    }
};
?>

<div x-data="photoCapture">
    @if ($this->canLaunchSupply() || $this->supplies->isNotEmpty())
        <section id="miudos" class="{{ $cardClass }} p-4 space-y-3" data-test="miudos">
            <div class="flex flex-wrap items-center gap-2">
                <h2 class="font-display font-bold text-xl uppercase tracking-wide mr-auto">Usei mais alguma coisa</h2>
                @if ($this->canLaunchSupply() && ! $supplyOpen)
                    <button type="button" wire:click="$set('supplyOpen', true)" class="{{ $btnPrimary }}" data-test="usei-mais"><i class="fas fa-plus"></i> Lançar</button>
                @endif
            </div>

            @if ($supplyOpen && $this->canLaunchSupply())
                @php($chosen = $supplyId ? SupplyItem::query()->find($supplyId)?->only(['id', 'description', 'unit']) : null)
                <div class="space-y-3" data-test="lista-miudos">
                    @if (! $chosen && ! $supplyOffList)
                        <input type="search" wire:model.live.debounce.300ms="supplySearch" placeholder="Procurar (óleo, lâmpada, abraçadeira…)" class="{{ $inputClass }}" data-test="busca-miudo" autocomplete="off">
                        <div class="grid grid-cols-2 gap-2">
                            @foreach ($this->supplyOptions as $option)
                                <button type="button" wire:click="$set('supplyId', {{ $option['id'] }})" wire:key="so-{{ $option['id'] }}" class="{{ $btnSecondary }} text-sm text-left justify-start" data-test="miudo-{{ $option['id'] }}">{{ $option['description'] }}</button>
                            @endforeach
                        </div>
                        @if ($this->supplyOptions->isEmpty())
                            <p class="text-sm text-gray-500">Nada com esse nome na lista.</p>
                        @endif
                        <div class="flex flex-wrap gap-2">
                            <button type="button" wire:click="$set('supplyOffList', true)" class="{{ $btnSecondary }} text-sm" data-test="fora-da-lista"><i class="fas fa-pen"></i> Não está na lista</button>
                            <button type="button" wire:click="closeSupply" class="{{ $btnSecondary }} text-sm">Fechar</button>
                        </div>
                    @else
                        @if ($supplyOffList)
                            <div>
                                <label class="{{ $labelClass }}" for="supplyText">O que você usou?</label>
                                <input id="supplyText" type="text" wire:model="supplyText" maxlength="160" placeholder="Ex.: conector do sensor de ré" class="{{ $inputClass }}" data-test="texto-miudo">
                                @error('supplyText') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                                <p class="mt-1 text-xs text-gray-500">O atendimento confere e cuida do resto. Depois de lançar dá para tirar uma foto.</p>
                            </div>
                        @else
                            <p class="font-semibold" data-test="miudo-escolhido">{{ $chosen['description'] ?? '' }}</p>
                        @endif
                        <div>
                            <label class="{{ $labelClass }}" for="supplyQty">Quantidade{{ ! $supplyOffList && $chosen ? ' ('.$chosen['unit'].')' : '' }}</label>
                            <div class="flex items-center gap-2">
                                <button type="button" wire:click="stepSupply(-1)" class="{{ $btnSecondary }} w-12" aria-label="Menos"><i class="fas fa-minus"></i></button>
                                <input id="supplyQty" type="text" inputmode="decimal" wire:model="supplyQty" class="{{ $inputClass }} text-center" data-test="qtd-miudo">
                                <button type="button" wire:click="stepSupply(1)" class="{{ $btnSecondary }} w-12" aria-label="Mais"><i class="fas fa-plus"></i></button>
                            </div>
                            @error('supplyQty') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div class="flex flex-wrap gap-2">
                            <button type="button" wire:click="launchSupply" class="{{ $btnPrimary }} flex-1" data-test="lancar-miudo"><i class="fas fa-check"></i> Lançar na OS</button>
                            <button type="button" wire:click="closeSupply" class="{{ $btnSecondary }}">Cancelar</button>
                        </div>
                    @endif
                </div>
            @endif

            @foreach ($this->supplies as $supply)
                @php($photo = $supply->media->sortByDesc('id')->first())
                @php($slot = 'miudo:'.$supply->id)
                <div class="flex flex-wrap items-center gap-2 text-sm border-t border-gray-100 dark:border-gray-700 pt-2" wire:key="su-{{ $supply->id }}" data-test="miudo-lancado-{{ $supply->id }}">
                    @if ($photo)
                        <a href="{{ $photo->url() }}" target="_blank" class="shrink-0"><img src="{{ $photo->url('mini') }}" alt="" class="size-11 rounded object-cover" loading="lazy"></a>
                    @endif
                    <div class="flex-1 min-w-[8rem]">
                        <p class="font-semibold">{{ $supply->description }}</p>
                        <p class="text-xs text-gray-500">{{ $supply->quantityLabel() }} · {{ $supply->mechanic?->short_name ?? 'atendimento' }} · {{ $supply->created_at->format('d/m H:i') }}{{ $supply->supply_item_id ? '' : ' · fora da lista' }}</p>
                    @if (! $supply->isFrozen())
                        @if ($supply->within_supplies_limit)
                            <p class="text-xs font-semibold text-emerald-700 dark:text-emerald-300" data-test="miudo-liberado-{{ $supply->id }}"><i class="fas fa-check"></i> liberado</p>
                        @else
                            <p class="text-xs font-semibold text-amber-700 dark:text-amber-300" data-test="miudo-espera-{{ $supply->id }}"><i class="fas fa-clock"></i> o atendimento precisa passar para o cliente</p>
                        @endif
                    @endif
                    </div>
                    @if ($this->canLaunchSupply() && ! $supply->isFrozen())
                        @if (! $supply->supply_item_id)
                            <label class="{{ $btnSecondary }} text-sm cursor-pointer" data-test="foto-miudo-{{ $supply->id }}">
                                <input type="file" accept="image/*" capture="environment" class="sr-only" x-on:change="take($event, '{{ $slot }}')">
                                <span x-show="busy !== '{{ $slot }}'"><i class="fas fa-camera"></i> {{ $photo ? 'Refazer' : 'Foto' }}</span>
                                <span x-show="busy === '{{ $slot }}'" x-cloak><i class="fas fa-spinner fa-spin"></i></span>
                            </label>
                        @endif
                        <button type="button" wire:click="removeSupply({{ $supply->id }})" wire:confirm="Tirar &quot;{{ $supply->description }}&quot; da OS?" class="min-h-11 px-3 text-red-600" title="Remover" data-test="tirar-miudo-{{ $supply->id }}"><i class="fas fa-trash"></i></button>
                    @endif
                </div>
            @endforeach
        </section>
    @endif
</div>
