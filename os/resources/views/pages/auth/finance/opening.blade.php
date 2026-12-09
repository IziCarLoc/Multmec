<?php

use App\Livewire\Concerns\FinanceAccess;
use App\Livewire\Concerns\RunsDomainActions;
use App\Models\Receivable;
use App\Services\Finance\OpeningBalances;
use App\Support\Money;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;

/*
 * Saldo anterior à virada: o que o cliente ainda deve de OS antiga. Lançamento rápido (um por vez) ou por CSV.
 * Cada linha vira um "A receber" marcado "saldo anterior": recebe parcial como os outros e fica fora da margem.
 */
new #[Title('Saldo anterior')] class extends Component
{
    use FinanceAccess;
    use RunsDomainActions;
    use WithFileUploads;

    /** @var array<string, string> */
    public array $form = [];

    public $csvFile;

    public string $csvText = '';

    /** @var list<array<string, mixed>> */
    public array $preview = [];

    public function mount(): void
    {
        $this->resetForm();
    }

    private function resetForm(): void
    {
        $this->form = array_fill_keys(OpeningBalances::COLUMNS, '');
    }

    #[Computed]
    public function rows()
    {
        return Receivable::query()->with('customer:id,name,whatsapp')->where('opening_balance', true)->orderByDesc('id')->limit(300)->get();
    }

    public function save(OpeningBalances $balances): void
    {
        if ($this->attempt(fn () => $balances->add($this->form, auth()->user()), 'form')) {
            $this->resetForm();
            unset($this->rows);
            $this->dispatch('toast', message: 'Saldo anterior lançado.', type: 'success');
        }
    }

    /** Lê o arquivo (ou o texto colado) e mostra o que vai entrar, sem gravar. */
    public function readCsv(OpeningBalances $balances): void
    {
        $this->resetErrorBag();

        if ($this->csvFile) {
            $this->validate(['csvFile' => 'file|max:1024'], ['csvFile.max' => 'O arquivo passa de 1 MB.']);
            $this->csvText = (string) file_get_contents($this->csvFile->getRealPath());
            $this->csvFile = null;
        }

        if (! mb_check_encoding($this->csvText, 'UTF-8')) {
            $this->csvText = mb_convert_encoding($this->csvText, 'UTF-8', 'Windows-1252');
        }

        $this->preview = $balances->preview($this->csvText);

        if ($this->preview === []) {
            $this->addError('csv', 'Não achei nenhuma linha no arquivo.');
        }
    }

    public function importCsv(OpeningBalances $balances): void
    {
        if ($result = $this->attempt(fn () => $balances->import($this->csvText, auth()->user()), 'csv')) {
            $this->reset('csvText', 'preview');
            unset($this->rows);
            $this->dispatch('toast', message: $result['created'].' lançado(s)'.($result['skipped'] ? ', '.$result['skipped'].' já estava(m) no sistema' : '').'.', type: 'success');
        }
    }
};
?>

@php
    $money = fn (int $cents) => Money::brl($cents);
    $labels = ['cliente' => 'Cliente', 'telefone' => 'Telefone', 'placa' => 'Placa', 'veiculo' => 'Veículo', 'os_antiga' => 'Nº da OS antiga', 'data_servico' => 'Data do serviço', 'valor_original' => 'Valor original (R$)', 'ja_recebido' => 'Já recebido (R$)', 'observacao' => 'Observação'];
@endphp

<div class="space-y-4">
    <x-finance-nav />
    <h1 class="font-display font-extrabold text-3xl uppercase tracking-wide flex items-center gap-2">
        <span class="w-1 h-6 rounded bg-brand-600"></span>Saldo anterior à virada
    </h1>
    <p class="text-sm text-gray-600 dark:text-gray-300">O que o cliente ainda deve de OS antiga. Entra só o saldo em aberto (valor original menos o que já foi recebido antes): o que foi recebido antes da virada não entra no caixa. Depois, receba em <a href="{{ route('finance.receivables') }}" wire:navigate class="text-brand-700 dark:text-brand-300 underline">A receber</a> como qualquer outro.</p>

    <form wire:submit="save" class="{{ $cardClass }} p-4 space-y-3" data-test="form-saldo-anterior">
        <h2 class="font-display font-bold text-xl uppercase tracking-wide">Lançamento rápido</h2>
        @error('form') <p class="text-sm text-red-600" data-test="erro-saldo">{{ $message }}</p> @enderror
        <div class="grid gap-3 grid-cols-2 sm:grid-cols-3">
            @foreach ($labels as $key => $label)
                <div @class(['col-span-2 sm:col-span-1' => in_array($key, ['cliente', 'veiculo'], true), 'col-span-2 sm:col-span-3' => $key === 'observacao'])>
                    <label class="{{ $labelClass }}" for="sa-{{ $key }}">{{ $label }}</label>
                    <input id="sa-{{ $key }}" type="{{ $key === 'data_servico' ? 'date' : ($key === 'telefone' ? 'tel' : 'text') }}" @if (in_array($key, ['valor_original', 'ja_recebido'], true)) inputmode="decimal" @endif wire:model="form.{{ $key }}" class="{{ $inputClass }}" data-test="sa-{{ $key }}">
                </div>
            @endforeach
        </div>
        <div class="flex justify-end"><button type="submit" class="{{ $btnPrimary }}" data-test="salvar-saldo"><i class="fas fa-plus"></i> Lançar</button></div>
    </form>

    <section class="{{ $cardClass }} p-4 space-y-3" data-test="csv-saldo-anterior">
        <h2 class="font-display font-bold text-xl uppercase tracking-wide">Importar lista (CSV)</h2>
        <p class="text-xs text-gray-500">Uma OS antiga por linha, nesta ordem de colunas: <span class="font-mono break-all">{{ implode(';', OpeningBalances::COLUMNS) }}</span>. Data como 31/12/2026; valores como 1.234,56. A mesma linha não entra duas vezes. Primeiro o sistema mostra o que leu; só grava quando você confirmar.</p>
        <div class="flex flex-wrap items-center gap-2">
            <input type="file" wire:model="csvFile" accept=".csv,text/csv,text/plain" class="text-sm" data-test="arquivo-csv">
            <button type="button" wire:click="readCsv" class="{{ $btnSecondary }}" data-test="ler-csv"><i class="fas fa-eye"></i> Ler arquivo</button>
        </div>
        <textarea wire:model="csvText" rows="3" class="{{ $inputClass }} text-xs font-mono" placeholder="ou cole aqui as linhas da planilha" data-test="texto-csv"></textarea>
        @error('csv') <p class="text-sm text-red-600" data-test="erro-csv">{{ $message }}</p> @enderror
        @error('csvFile') <p class="text-sm text-red-600">{{ $message }}</p> @enderror

        @if ($preview !== [])
            @php
                $bad = count(array_filter($preview, fn ($p) => $p['error'] !== null));
                $new = count(array_filter($preview, fn ($p) => $p['error'] === null && ! $p['duplicate']));
            @endphp
            <div class="rounded-lg border border-gray-200 dark:border-gray-700 divide-y divide-gray-100 dark:divide-gray-700 text-sm" data-test="previa-csv">
                @foreach ($preview as $line)
                    <div class="flex flex-wrap justify-between gap-2 p-2">
                        <span class="min-w-0 break-words">Linha {{ $line['line'] }} · {{ $line['row']['cliente'] ?: 'sem nome' }}{{ $line['row']['os_antiga'] ? ' · OS antiga '.$line['row']['os_antiga'] : '' }}</span>
                        @if ($line['error']) <span class="text-red-600 font-semibold">{{ $line['error'] }}</span>
                        @elseif ($line['duplicate']) <span class="text-gray-500">já lançado</span>
                        @else <span class="font-semibold">{{ $money($line['balance']) }}</span> @endif
                    </div>
                @endforeach
            </div>
            <div class="flex flex-wrap items-center justify-end gap-2">
                <span class="text-sm text-gray-600 dark:text-gray-300">{{ $new }} para lançar{{ $bad ? ', '.$bad.' com erro (corrija o arquivo)' : '' }}.</span>
                @if (! $bad && $new > 0)
                    <button type="button" wire:click="importCsv" class="{{ $btnPrimary }}" data-test="importar-csv"><i class="fas fa-check"></i> Lançar os {{ $new }}</button>
                @endif
            </div>
        @endif
    </section>

    <section class="{{ $cardClass }} divide-y divide-gray-100 dark:divide-gray-700" data-test="lista-saldo-anterior">
        @forelse ($this->rows as $row)
            <div class="flex flex-wrap justify-between gap-2 p-3 text-sm" wire:key="sa-{{ $row->id }}">
                <div class="min-w-0">
                    <p class="font-semibold break-words">{{ $row->customer?->name }} · {{ $row->order_number }}{{ $row->plate ? ' · '.$row->plate : '' }}</p>
                    <p class="text-xs text-gray-500 break-words">{{ $row->service_date?->format('d/m/Y') }} · {{ $row->notes }}</p>
                </div>
                <div class="text-right">
                    <p class="font-display font-bold">{{ $money($row->total_cents - $row->paid_cents) }}</p>
                    <p class="text-xs text-gray-500">{{ $row->paid_cents > 0 ? 'recebido '.$money($row->paid_cents) : 'em aberto' }}</p>
                </div>
            </div>
        @empty
            <p class="p-4 text-sm text-gray-500">Nenhum saldo anterior lançado.</p>
        @endforelse
    </section>
</div>
