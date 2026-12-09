<?php

use App\Enums\MediaKind;
use App\Enums\PartOrigin;
use App\Enums\Stage;
use App\Livewire\Concerns\RunsDomainActions;
use App\Models\OrderItem;
use App\Models\ServiceOrder;
use App\Services\Execution\Execution;
use App\Services\Execution\WorkLog;
use App\Services\Items\OrderItems;
use App\Services\Items\Supplies;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithFileUploads;

/*
 * Execução: apontamento (Iniciar/Pausar), peças aprovadas (recebida, não usada, foto da velha e da nova),
 * rodas e torque, test drive exigido e lacres. O "Falta para concluir" fica no Próximo passo da OS.
 */
new class extends Component
{
    use RunsDomainActions;
    use WithFileUploads;

    public ServiceOrder $order;

    /** Foto que acabou de subir ($wire.upload). */
    public $upload;

    public bool $hasWheelWork = false;

    public string $torqueNm = '';

    public string $torqueWrench = '';

    public bool $requiresTestDrive = false;

    public string $sealNumber = '';

    /** "Usei mais alguma coisa": lista aberta, busca, item escolhido e quantidade. */
    public bool $supplyOpen = false;

    public string $supplySearch = '';

    public ?int $supplyId = null;

    public string $supplyQty = '1';

    public bool $supplyOffList = false;

    public string $supplyText = '';

    public function mount(ServiceOrder $order): void
    {
        $this->order = $order;
        $this->fillForm();
    }

    private function fillForm(): void
    {
        $this->order->refresh();
        $this->hasWheelWork = (bool) $this->order->has_wheel_work;
        $this->torqueNm = (string) $this->order->torque_nm;
        $this->torqueWrench = (string) $this->order->torque_wrench;
        $this->requiresTestDrive = (bool) $this->order->requires_test_drive;
    }

    private function changed(): void
    {
        unset($this->parts, $this->seals, $this->totals, $this->open, $this->supplies);
        $this->order->refresh();
        $this->dispatch('order-updated');
    }

    #[Computed]
    public function parts()
    {
        return app(Execution::class)->approvedParts($this->order);
    }

    #[Computed]
    public function seals()
    {
        return $this->order->media()->where('kind', MediaKind::Lacre->value)->whereNull('replaced_at')->get();
    }

    #[Computed]
    public function totals()
    {
        return app(WorkLog::class)->totals($this->order);
    }

    #[Computed]
    public function open()
    {
        return app(WorkLog::class)->open($this->order);
    }

    /** Lista de miúdos para escolher: sem preço (o mecânico não vê valor nenhum). */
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
        return $this->editable() && auth()->user()->canAny(['oficina', 'atendimento']);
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
            : $this->attempt(fn () => $supplies->use($this->order, \App\Models\SupplyItem::query()->findOrFail($this->supplyId), $this->supplyQty, $user), 'supplyQty');

        if ($done) {
            $this->dispatch('toast', message: 'Lançado na OS.', type: 'success');
            $this->closeSupply();
            $this->changed();
        }
    }

    public function removeSupply(int $id, OrderItems $items): void
    {
        $item = $this->find($id);

        if ($item->is_supply && $this->attempt(fn () => $items->remove($item, auth()->user()))) {
            $this->changed();
        }
    }

    public function inExecution(): bool
    {
        return $this->order->stage === Stage::EmExecucao;
    }

    public function editable(): bool
    {
        return in_array($this->order->stage, Execution::STAGES, true);
    }

    public function start(WorkLog $log): void
    {
        if ($this->attempt(fn () => $log->start($this->order, auth()->user()))) {
            $this->dispatch('toast', message: 'Apontamento iniciado.', type: 'success');
            $this->changed();
        }
    }

    public function pause(WorkLog $log): void
    {
        if ($this->attempt(fn () => $log->pause($this->order, auth()->user()))) {
            $this->dispatch('toast', message: 'Apontamento pausado.', type: 'success');
            $this->changed();
        }
    }

    public function toggleReceived(int $id, Execution $execution): void
    {
        $item = $this->find($id);

        if ($this->attempt(fn () => $execution->markReceived($item, $item->received_at === null, auth()->user()))) {
            $this->changed();
        }
    }

    public function toggleNotUsed(int $id, Execution $execution): void
    {
        $item = $this->find($id);

        if ($this->attempt(fn () => $execution->markNotUsed($item, ! $item->not_used, auth()->user()))) {
            $this->changed();
        }
    }

    /** Rodas, torque e test drive gravam ao mudar (ou ao sair do campo). */
    public function updated(string $property): void
    {
        $data = match ($property) {
            'hasWheelWork' => ['has_wheel_work' => $this->hasWheelWork],
            'torqueNm' => ['torque_nm' => $this->torqueNm],
            'torqueWrench' => ['torque_wrench' => $this->torqueWrench],
            'requiresTestDrive' => ['requires_test_drive' => $this->requiresTestDrive],
            default => null,
        };

        if ($data === null) {
            return;
        }

        if ($this->attempt(fn () => app(Execution::class)->update($this->order, $data, auth()->user()), $property)) {
            $this->changed();
        } else {
            $this->fillForm();
        }
    }

    /** Foto: "velha:12", "nova:12" (peça), "miudo:12" (miúdo lançado) ou "lacre" (com o número digitado). */
    public function savePhoto(string $slot, ?string $hash, ?int $takenAt, Execution $execution): void
    {
        if (! $this->upload) {
            return;
        }

        $this->validate(['upload' => 'image|max:15360'], ['upload.image' => 'O arquivo precisa ser uma foto.', 'upload.max' => 'A foto pode ter no máximo 15 MB.']);
        [$type, $key] = array_pad(explode(':', $slot, 2), 2, '');
        $user = auth()->user();

        $done = $this->attempt(fn () => match ($type) {
            'velha', 'nova' => $execution->storePartPhoto($this->find((int) $key), $type, $this->upload, $hash, $takenAt, $user),
            'miudo' => app(Supplies::class)->attachPhoto($this->find((int) $key), $this->upload, $hash, $takenAt, $user),
            'lacre' => $execution->storeSeal($this->order, $this->sealNumber, $this->upload, $hash, $takenAt, $user),
            default => null,
        });

        $this->reset('upload');

        if ($done) {
            if ($type === 'lacre') {
                $this->sealNumber = '';
            }

            $this->changed();
        }
    }

    private function find(int $id): OrderItem
    {
        return OrderItem::query()->where('service_order_id', $this->order->id)->findOrFail($id);
    }
};
?>

@php
    $user = auth()->user();
    $mechanic = $user->can('oficina');
    $running = $this->open->firstWhere('user_id', $user->id);
    $duration = fn (int $minutes) => intdiv($minutes, 60) > 0 ? intdiv($minutes, 60).'h'.($minutes % 60 ? ' '.str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT).'min' : '') : $minutes.' min';
@endphp

<div class="space-y-4" x-data="photoCapture">
    {{-- Apontamento --}}
    <section id="apontamento" class="{{ $cardClass }} p-4 space-y-3" data-test="apontamento">
        <div class="flex flex-wrap items-center gap-2">
            <h2 class="font-display font-bold text-xl uppercase tracking-wide mr-auto">Apontamento</h2>
            @if ($mechanic && $this->inExecution())
                @if ($running)
                    <button type="button" wire:click="pause" class="{{ $btnSecondary }}" data-test="pausar"><i class="fas fa-pause"></i> Pausar ({{ $running->started_at->format('H:i') }})</button>
                @else
                    <button type="button" wire:click="start" class="{{ $btnPrimary }}" data-test="iniciar"><i class="fas fa-play"></i> Iniciar</button>
                @endif
            @endif
        </div>
        @if ($order->stage === Stage::Aprovada || $order->stage === Stage::AguardandoPecas)
            <p class="text-sm text-gray-600 dark:text-gray-300">Para começar, toque em "Iniciar serviço" no Próximo passo: o apontamento começa junto.</p>
        @endif
        @forelse ($this->totals as $row)
            <div class="flex flex-wrap items-center gap-2 text-sm" wire:key="t-{{ $row['user']->id }}">
                <span class="font-semibold flex-1">{{ $row['user']->short_name }}</span>
                @if ($this->open->contains('user_id', $row['user']->id)) <span class="text-emerald-700 dark:text-emerald-300 font-semibold"><i class="fas fa-circle fa-xs"></i> trabalhando</span> @endif
                @if ($row['auto_closed']) <span class="text-amber-700 dark:text-amber-300 text-xs font-semibold" title="Ficou aberto e foi fechado à noite: conferir o horário">fechado automático</span> @endif
                <span>{{ $duration($row['minutes']) }}</span>
            </div>
        @empty
            <p class="text-sm text-gray-500">Nenhum apontamento ainda.</p>
        @endforelse
    </section>

    {{-- Peças aprovadas --}}
    <section class="{{ $cardClass }} divide-y divide-gray-100 dark:divide-gray-700" data-test="pecas-execucao">
        <h2 class="p-4 font-display font-bold text-xl uppercase tracking-wide">Peças aprovadas</h2>
        @forelse ($this->parts as $part)
            @php($old = $part->media->where('kind', MediaKind::PecaVelha)->sortByDesc('id')->first())
            @php($new = $part->media->where('kind', MediaKind::PecaNova)->sortByDesc('id')->first())
            <div id="peca-{{ $part->id }}" class="p-4 space-y-3" wire:key="p-{{ $part->id }}">
                <div class="flex flex-wrap items-start gap-2">
                    <div class="min-w-0 w-full sm:w-auto sm:flex-1">
                        <p @class(['font-semibold', 'line-through text-gray-400' => $part->not_used])>{{ $part->description }}</p>
                        <p class="text-xs text-gray-500">
                            {{ $part->quantityLabel() }}{{ $part->brand ? ' · '.$part->brand : '' }}{{ $part->origin ? ' · '.$part->origin->shortLabel() : '' }}
                            ·
                            @if ($part->not_used)
                                <span class="font-semibold">não usada</span>
                            @elseif ($part->received_at)
                                <span class="text-emerald-700 dark:text-emerald-300 font-semibold">recebida {{ $part->received_at->format('d/m H:i') }}</span>
                            @elseif ($part->origin === PartOrigin::Estoque)
                                <span>do estoque</span>
                            @else
                                <span class="text-amber-700 dark:text-amber-300 font-semibold">esperando chegar{{ $part->lead_time ? ' (prazo '.$part->lead_time.')' : '' }}</span>
                            @endif
                        </p>
                    </div>
                    @if ($this->editable())
                        <div class="flex flex-wrap gap-1">
                            @if ($part->origin !== PartOrigin::Estoque && ! $part->not_used)
                                <button type="button" wire:click="toggleReceived({{ $part->id }})" class="{{ $part->received_at ? $btnSecondary : $btnPrimary }} text-sm" data-test="recebida-{{ $part->id }}"><i class="fas fa-box"></i> {{ $part->received_at ? 'Desfazer recebida' : 'Chegou' }}</button>
                            @endif
                            <button type="button" wire:click="toggleNotUsed({{ $part->id }})" wire:confirm="{{ $part->not_used ? 'Voltar a usar esta peça?' : 'Marcar que esta peça não foi usada no serviço?' }}" class="{{ $btnSecondary }} text-sm" data-test="nao-usada-{{ $part->id }}">{{ $part->not_used ? 'Vai usar' : 'Não usada' }}</button>
                        </div>
                    @endif
                </div>
                @if (! $part->not_used)
                    @if ($part->requires_photos)
                        <div class="grid grid-cols-2 gap-2">
                            @foreach (['velha' => [$old, 'Peça velha'], 'nova' => [$new, 'Peça nova']] as $which => [$photo, $label])
                                <div class="rounded-lg border {{ $photo ? 'border-gray-200 dark:border-gray-700' : 'border-dashed border-gray-300 dark:border-gray-600' }} overflow-hidden" wire:key="ph-{{ $part->id }}-{{ $which }}">
                                    @if ($photo)
                                        <a href="{{ $photo->url() }}" target="_blank" class="block aspect-[4/3] bg-gray-100 dark:bg-gray-900"><img src="{{ $photo->url('mini') }}" alt="{{ $label }}" class="w-full h-full object-cover" loading="lazy"></a>
                                    @else
                                        <div class="aspect-[4/3] flex items-center justify-center bg-gray-50 dark:bg-gray-900 text-gray-400"><i class="fas fa-camera text-2xl"></i></div>
                                    @endif
                                    <div class="p-2 space-y-1">
                                        <p class="text-xs">{{ $label }}</p>
                                        @if ($mechanic && $this->inExecution())
                                            <label class="{{ $photo ? $btnSecondary : $btnPrimary }} w-full text-sm cursor-pointer" data-test="foto-{{ $which }}-{{ $part->id }}">
                                                <input type="file" accept="image/*" capture="environment" class="sr-only" x-on:change="take($event, '{{ $which }}:{{ $part->id }}')">
                                                <span x-show="busy !== '{{ $which }}:{{ $part->id }}'"><i class="fas fa-camera"></i> {{ $photo ? 'Refazer' : 'Tirar foto' }}</span>
                                                <span x-show="busy === '{{ $which }}:{{ $part->id }}'" x-cloak><i class="fas fa-spinner fa-spin"></i> Enviando…</span>
                                            </label>
                                        @endif
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @else
                        <p class="text-xs text-gray-500">Sem foto (fluido ou consumível).</p>
                    @endif
                @endif
            </div>
        @empty
            <p class="p-4 text-sm text-gray-500">Nenhuma peça aprovada.</p>
        @endforelse
    </section>

    {{-- Rodas, torque e test drive --}}
    <section id="torque" class="{{ $cardClass }} p-4 space-y-3" data-test="rodas">
        <h2 class="font-display font-bold text-xl uppercase tracking-wide">Rodas e test drive</h2>
        <fieldset @disabled(! $this->editable()) class="space-y-3">
            <label class="flex items-center gap-3 min-h-11">
                <input type="checkbox" wire:model.live="hasWheelWork" class="size-5 rounded border-gray-300 text-brand-600" data-test="mexeu-roda">
                Mexi em roda (tirou ou apertou roda)
            </label>
            @if ($hasWheelWork)
                <div class="grid gap-3 grid-cols-2">
                    <div>
                        <label class="{{ $labelClass }}" for="torqueNm">Torque aplicado (Nm)</label>
                        <input id="torqueNm" type="text" inputmode="numeric" wire:model.live.blur="torqueNm" placeholder="o valor que você usou" @disabled(! auth()->user()->can('oficina')) class="{{ $inputClass }}" data-test="torque-nm">
                        @error('torqueNm') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="{{ $labelClass }}" for="torqueWrench">Nº do torquímetro</label>
                        <input id="torqueWrench" type="text" wire:model.live.blur="torqueWrench" maxlength="30" @disabled(! auth()->user()->can('oficina')) class="{{ $inputClass }}" data-test="torquimetro">
                    </div>
                </div>
                <p class="text-xs text-gray-500">Use o torque da especificação do carro e marque os parafusos com a listra depois de apertar. A conferência fotografa cada roda.</p>
            @endif
            <label class="flex items-center gap-3 min-h-11">
                <input type="checkbox" wire:model.live="requiresTestDrive" class="size-5 rounded border-gray-300 text-brand-600" data-test="exige-test-drive">
                Este serviço exige test drive (freio, suspensão, direção, rodas)
            </label>
            @if ($requiresTestDrive && ! $order->test_drive_authorized)
                <p class="text-sm font-semibold text-amber-700 dark:text-amber-300"><i class="fas fa-triangle-exclamation"></i> O cliente não autorizou test drive na entrada: o atendimento precisa pedir a autorização.</p>
            @endif
        </fieldset>
    </section>

    {{-- Lacres --}}
    <section class="{{ $cardClass }} p-4 space-y-3" data-test="lacres">
        <h2 class="font-display font-bold text-xl uppercase tracking-wide">Lacres</h2>
        @if ($this->seals->isNotEmpty())
            <div class="grid grid-cols-3 sm:grid-cols-5 gap-2">
                @foreach ($this->seals as $seal)
                    <a href="{{ $seal->url() }}" target="_blank" class="block" wire:key="s-{{ $seal->id }}">
                        <img src="{{ $seal->url('mini') }}" alt="" class="aspect-square w-full object-cover rounded">
                        <span class="text-xs">nº {{ $seal->position }}</span>
                    </a>
                @endforeach
            </div>
        @endif
        @if ($mechanic && $this->inExecution())
            <div class="flex flex-wrap items-end gap-2">
                <div class="flex-1 min-w-[8rem]">
                    <label class="{{ $labelClass }}" for="sealNumber">Nº do lacre</label>
                    <input id="sealNumber" type="text" wire:model="sealNumber" maxlength="30" class="{{ $inputClass }}" data-test="numero-lacre">
                </div>
                <label class="{{ $btnSecondary }} cursor-pointer" data-test="foto-lacre">
                    <input type="file" accept="image/*" capture="environment" class="sr-only" x-on:change="take($event, 'lacre')">
                    <span x-show="busy !== 'lacre'"><i class="fas fa-camera"></i> Foto do lacre</span>
                    <span x-show="busy === 'lacre'" x-cloak><i class="fas fa-spinner fa-spin"></i> Enviando…</span>
                </label>
            </div>
        @elseif ($this->seals->isEmpty())
            <p class="text-sm text-gray-500">Nenhum lacre.</p>
        @endif
    </section>

    {{-- Usei mais alguma coisa: miúdos do catálogo, sem preço na tela --}}
    @if ($this->canLaunchSupply() || $this->supplies->isNotEmpty())
        <section id="miudos" class="{{ $cardClass }} p-4 space-y-3" data-test="miudos">
            <div class="flex flex-wrap items-center gap-2">
                <h2 class="font-display font-bold text-xl uppercase tracking-wide mr-auto">Usei mais alguma coisa</h2>
                @if ($this->canLaunchSupply() && ! $supplyOpen)
                    <button type="button" wire:click="$set('supplyOpen', true)" class="{{ $btnPrimary }}" data-test="usei-mais"><i class="fas fa-plus"></i> Lançar</button>
                @endif
            </div>

            @if ($supplyOpen && $this->canLaunchSupply())
                @php($chosen = $supplyId ? \App\Models\SupplyItem::query()->find($supplyId)?->only(['id', 'description', 'unit']) : null)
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

    @if ($this->inExecution())
        <div class="{{ $cardClass }} p-4 flex flex-wrap items-center gap-2 text-sm">
            <span class="flex-1">Achou outro defeito ou peça grande? Lance em "Peças e serviços": vira adendo e o cliente aprova antes.</span>
            <button type="button" wire:click="$parent.$set('tab', 'itens')" class="{{ $btnSecondary }}" data-test="achei-outra-coisa"><i class="fas fa-plus"></i> Lançar item</button>
        </div>
    @endif
</div>
