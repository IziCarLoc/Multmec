<?php

use App\Livewire\Concerns\RunsDomainActions;
use App\Models\SupplyItem;
use App\Services\Items\Supplies;
use App\Support\Money;
use App\Support\Settings;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

/*
 * Ajustes > Insumos (gestor): catálogo do que o mecânico lança na execução em "Usei mais alguma coisa".
 * Preço e custo em branco aparecem como "revisar": o sistema nunca supõe valor.
 */
new #[Title('Insumos')] class extends Component
{
    use RunsDomainActions;

    public ?int $editingId = null;

    public string $description = '';

    public string $unit = 'un';

    public string $price = '';

    public string $cost = '';

    /** Regras: limite pré-aprovado padrão e a faixa do aviso "entre X e Y" (em reais; vazio = desligado). */
    public string $limit = '';

    public string $noticeMin = '';

    public string $noticeMax = '';

    /** Taxa de materiais: modo ('' desligada, fixo, percentual), valor fixo, percentual e teto. */
    public string $feeMode = '';

    public string $feeFixed = '';

    public string $feePercent = '';

    public string $feeCap = '';

    public function mount(): void
    {
        $show = fn (?int $cents) => $cents === null ? '' : number_format($cents / 100, 2, ',', '.');
        $this->limit = $show(Settings::int('supplies.limit_cents'));
        $this->noticeMin = $show(Settings::int('supplies.notice_min_cents'));
        $this->noticeMax = $show(Settings::int('supplies.notice_max_cents'));
        $this->feeMode = (string) Settings::get('materials.mode');
        $this->feeFixed = $show(Settings::int('materials.fixed_cents'));
        $this->feePercent = Settings::int('materials.percent_hundredths') === null ? '' : rtrim(rtrim(number_format(Settings::int('materials.percent_hundredths') / 100, 2, ',', ''), '0'), ',');
        $this->feeCap = $show(Settings::int('materials.cap_cents'));
    }

    public function saveFee(): void
    {
        abort_unless(auth()->user()->can('gestor'), 403);
        $mode = array_key_exists($this->feeMode, \App\Services\Items\MaterialsFee::MODES) ? $this->feeMode : '';
        [$fixed, $cap] = [Money::parseBr($this->feeFixed), Money::parseBr($this->feeCap)];
        $percent = trim($this->feePercent) === '' ? null : (int) round(((float) str_replace(',', '.', $this->feePercent)) * 100);

        if ($mode === 'fixo' && ! $fixed) {
            $this->addError('feeFixed', 'Informe o valor fixo de materiais por OS.');

            return;
        }

        if ($mode === 'percentual' && (! $percent || $percent > 10000 || ! $cap)) {
            $this->addError('feePercent', 'Informe o percentual da mão de obra (até 100) e o teto em reais.');

            return;
        }

        Settings::set('materials.mode', $mode ?: null);
        Settings::set('materials.fixed_cents', $fixed ?: null);
        Settings::set('materials.percent_hundredths', $percent ?: null);
        Settings::set('materials.cap_cents', $cap ?: null);
        $this->dispatch('toast', message: 'Taxa de materiais salva. Vale para os próximos orçamentos.', type: 'success');
    }

    public function saveRules(): void
    {
        abort_unless(auth()->user()->can('gestor'), 403);
        [$limit, $min, $max] = [Money::parseBr($this->limit), Money::parseBr($this->noticeMin), Money::parseBr($this->noticeMax)];

        if (($min === null) !== ($max === null) || ($max !== null && $max < $min)) {
            $this->addError('noticeMax', 'Preencha os dois valores do aviso, o menor primeiro (ou deixe os dois em branco).');

            return;
        }

        Settings::set('supplies.limit_cents', $limit ?: null);
        Settings::set('supplies.notice_min_cents', $min);
        Settings::set('supplies.notice_max_cents', $max);
        $this->dispatch('toast', message: 'Regras dos insumos salvas.', type: 'success');
    }

    /** Saldo por item (compras para o estoque menos o que foi lançado nas OS). */
    #[Computed]
    public function stock(): array
    {
        return app(Supplies::class)->stock();
    }

    #[Computed]
    public function items()
    {
        return app(Supplies::class)->catalog();
    }

    public function edit(int $id): void
    {
        $item = SupplyItem::query()->findOrFail($id);
        $this->editingId = $item->id;
        $this->description = $item->description;
        $this->unit = $item->unit;
        $this->price = $item->price_cents === null ? '' : number_format($item->price_cents / 100, 2, ',', '.');
        $this->cost = $item->cost_cents === null ? '' : number_format($item->cost_cents / 100, 2, ',', '.');
        $this->resetValidation();
    }

    public function cancel(): void
    {
        $this->reset('editingId', 'description', 'unit', 'price', 'cost');
        $this->resetValidation();
    }

    public function save(Supplies $supplies): void
    {
        $data = ['description' => $this->description, 'unit' => $this->unit, 'price_cents' => Money::parseBr($this->price), 'cost_cents' => Money::parseBr($this->cost)];
        $item = $this->editingId ? SupplyItem::query()->findOrFail($this->editingId) : null;

        if ($this->attempt(fn () => $supplies->save($item, $data, auth()->user()), 'description')) {
            $this->dispatch('toast', message: 'Catálogo salvo.', type: 'success');
            $this->cancel();
            unset($this->items);
        }
    }

    public function toggle(int $id, Supplies $supplies): void
    {
        if ($this->attempt(fn () => $supplies->toggle(SupplyItem::query()->findOrFail($id), auth()->user()))) {
            unset($this->items);
        }
    }
};
?>

<div class="space-y-4">
    <a href="{{ route('settings') }}" wire:navigate class="text-sm text-brand-600 hover:underline"><i class="fas fa-arrow-left"></i> Ajustes</a>
    <h1 class="font-display font-extrabold text-3xl uppercase tracking-wide">Insumos</h1>
    <p class="text-sm text-gray-600 dark:text-gray-300">É a lista que o mecânico vê em "Usei mais alguma coisa" na execução (sem preço). O preço de venda daqui entra na OS sozinho. Item com "revisar" veio pronto e ainda está sem preço conferido.</p>

    <form wire:submit="saveFee" class="{{ $cardClass }} p-4 space-y-3" data-test="taxa-materiais">
        <h2 class="font-display font-bold text-xl uppercase tracking-wide">Taxa de materiais</h2>
        <p class="text-xs text-gray-500">Para o que não se conta (cola, limpa-contato, estopa, cinta de nylon, produto de limpeza). Ligada, a linha "Materiais de oficina" entra sozinha em todo orçamento que tem serviço, à vista do cliente. O atendimento pode mudar o valor ou zerar em cada OS. Enquanto estiver em branco, nada é cobrado.</p>
        <div class="grid gap-3 sm:grid-cols-4">
            <div>
                <label class="{{ $labelClass }}" for="feeMode">Como cobrar</label>
                <select id="feeMode" wire:model.live="feeMode" class="{{ $inputClass }}" data-test="taxa-modo">
                    @foreach (\App\Services\Items\MaterialsFee::MODES as $key => $label)
                        <option value="{{ $key }}">{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            @if ($feeMode === 'fixo')
                <div>
                    <label class="{{ $labelClass }}" for="feeFixed">Valor por OS (R$)</label>
                    <input id="feeFixed" type="text" inputmode="decimal" wire:model="feeFixed" placeholder="preencher" class="{{ $inputClass }}" data-test="taxa-fixo">
                    @error('feeFixed') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                </div>
            @elseif ($feeMode === 'percentual')
                <div>
                    <label class="{{ $labelClass }}" for="feePercent">% da mão de obra</label>
                    <input id="feePercent" type="text" inputmode="decimal" wire:model="feePercent" placeholder="preencher" class="{{ $inputClass }}" data-test="taxa-percentual">
                    @error('feePercent') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="{{ $labelClass }}" for="feeCap">Teto por OS (R$)</label>
                    <input id="feeCap" type="text" inputmode="decimal" wire:model="feeCap" placeholder="preencher" class="{{ $inputClass }}" data-test="taxa-teto">
                </div>
            @endif
        </div>
        <div class="flex justify-end"><button type="submit" class="{{ $btnPrimary }}" data-test="salvar-taxa"><i class="fas fa-check"></i> Salvar taxa</button></div>
    </form>

    <form wire:submit="saveRules" class="{{ $cardClass }} p-4 space-y-3" data-test="regras-miudos">
        <h2 class="font-display font-bold text-xl uppercase tracking-wide">Regras no orçamento</h2>
        <div class="grid gap-3 sm:grid-cols-3">
            <div>
                <label class="{{ $labelClass }}" for="limit">Limite pré-aprovado por OS (R$)</label>
                <input id="limit" type="text" inputmode="decimal" wire:model="limit" placeholder="desligado" class="{{ $inputClass }}" data-test="limite-padrao">
            </div>
            <div>
                <label class="{{ $labelClass }}" for="noticeMin">Aviso: custo adicional de (R$)</label>
                <input id="noticeMin" type="text" inputmode="decimal" wire:model="noticeMin" placeholder="sem aviso" class="{{ $inputClass }}" data-test="aviso-de">
            </div>
            <div>
                <label class="{{ $labelClass }}" for="noticeMax">até (R$)</label>
                <input id="noticeMax" type="text" inputmode="decimal" wire:model="noticeMax" placeholder="sem aviso" class="{{ $inputClass }}" data-test="aviso-ate">
                @error('noticeMax') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
            </div>
        </div>
        <p class="text-xs text-gray-500">Com limite: o orçamento leva "Insumos até R$ X" e o cliente já aprova junto; o insumo lançado na execução dentro do limite não pede novo aceite, e acima dele vira adendo. Sem limite e com a faixa preenchida: o orçamento só avisa do custo adicional, e todo insumo continua pedindo o aceite. As frases ficam em Ajustes &gt; Textos dos termos. Dá para mudar o limite de uma OS na montagem do orçamento.</p>
        <div class="flex justify-end"><button type="submit" class="{{ $btnPrimary }}" data-test="salvar-regras-miudos"><i class="fas fa-check"></i> Salvar regras</button></div>
    </form>

    <form wire:submit="save" class="{{ $cardClass }} p-4 space-y-3" data-test="form-miudo">
        <h2 class="font-display font-bold text-xl uppercase tracking-wide">{{ $editingId ? 'Editar item' : 'Novo item' }}</h2>
        <div class="grid gap-3 grid-cols-2 sm:grid-cols-6">
            <div class="col-span-2 sm:col-span-3">
                <label class="{{ $labelClass }}" for="description">Descrição</label>
                <input id="description" type="text" wire:model="description" maxlength="160" class="{{ $inputClass }}" data-test="descricao-miudo">
                @error('description') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
            </div>
            <div class="col-span-2 sm:col-span-1">
                <label class="{{ $labelClass }}" for="unit">Unidade</label>
                <input id="unit" type="text" wire:model="unit" maxlength="12" list="unidades" class="{{ $inputClass }}" data-test="unidade-miudo">
                <datalist id="unidades">
                    @foreach (['un', 'L', 'm', 'par', 'kit'] as $option)
                        <option value="{{ $option }}"></option>
                    @endforeach
                </datalist>
            </div>
            <div>
                <label class="{{ $labelClass }}" for="price">Preço de venda (R$)</label>
                <input id="price" type="text" inputmode="decimal" wire:model="price" placeholder="revisar" class="{{ $inputClass }}" data-test="preco-miudo">
            </div>
            <div>
                <label class="{{ $labelClass }}" for="cost">Custo de referência (R$)</label>
                <input id="cost" type="text" inputmode="decimal" wire:model="cost" placeholder="revisar" class="{{ $inputClass }}" data-test="custo-miudo">
            </div>
        </div>
        <div class="flex justify-end gap-2">
            @if ($editingId) <button type="button" wire:click="cancel" class="{{ $btnSecondary }}">Cancelar</button> @endif
            <button type="submit" class="{{ $btnPrimary }}" data-test="salvar-miudo"><i class="fas fa-check"></i> {{ $editingId ? 'Salvar' : 'Adicionar' }}</button>
        </div>
    </form>

    <div class="{{ $cardClass }} divide-y divide-gray-100 dark:divide-gray-700" data-test="catalogo-miudos">
        @foreach ($this->items as $item)
            <div class="flex flex-wrap items-center gap-2 p-3" wire:key="si-{{ $item->id }}">
                <div class="flex-1 min-w-[10rem]">
                    <p @class(['font-semibold text-sm', 'line-through text-gray-400' => ! $item->active])>
                        {{ $item->description }} <span class="font-normal text-gray-500">({{ $item->unit }})</span>
                        @if ($item->needs_review || $item->price_cents === null) <span class="ml-1 rounded bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-200 px-1.5 text-[11px] font-semibold">revisar</span> @endif
                    </p>
                    <p class="text-xs text-gray-500">
                        Venda: {{ $item->price_cents === null ? 'sem preço' : Money::brl($item->price_cents) }}
                        · Custo: {{ $item->cost_cents === null ? 'sem custo' : Money::brl($item->cost_cents) }}
                        · usado {{ $item->uses }}x
                        @if (array_key_exists($item->id, $this->stock))
                            · <span @class(['font-semibold', 'text-red-600' => $this->stock[$item->id] < 0]) data-test="saldo-{{ $item->id }}">saldo {{ rtrim(rtrim(number_format($this->stock[$item->id], 2, ',', '.'), '0'), ',') }} {{ $item->unit }}{{ $this->stock[$item->id] < 0 ? ' (negativo: falta lançar compra para o estoque)' : '' }}</span>
                        @endif
                    </p>
                </div>
                <button type="button" wire:click="edit({{ $item->id }})" class="min-h-11 px-3 text-brand-600" title="Editar" data-test="editar-miudo-{{ $item->id }}"><i class="fas fa-pen"></i></button>
                <button type="button" wire:click="toggle({{ $item->id }})" class="min-h-11 px-3 {{ $item->active ? 'text-gray-500' : 'text-emerald-600' }}" title="{{ $item->active ? 'Desligar' : 'Religar' }}" data-test="ligar-miudo-{{ $item->id }}"><i class="fas {{ $item->active ? 'fa-eye-slash' : 'fa-eye' }}"></i></button>
            </div>
        @endforeach
    </div>
</div>
