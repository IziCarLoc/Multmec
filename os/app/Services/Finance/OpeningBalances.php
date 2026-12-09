<?php

namespace App\Services\Finance;

use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Receivable;
use App\Models\User;
use App\Support\Money;
use App\Support\Phone;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Contas a receber de abertura: o que o cliente ainda deve de OS anterior à virada. Cada OS antiga não paga
 * entra como um lançamento simples do "A receber" marcado "saldo anterior" (`opening_balance`): aceita
 * recebimento parcial (que entra no caixa) e fica fora do faturamento, da margem e de "OS sem nota".
 * O lançamento vale o saldo em aberto (valor original menos o que já foi recebido antes da virada): o que foi
 * recebido antes não entra no caixa do sistema. Entra um por vez ou por CSV; a mesma linha não entra duas vezes.
 */
final class OpeningBalances
{
    /** Colunas do CSV, nesta ordem (a primeira linha pode ser o cabeçalho). */
    public const COLUMNS = ['cliente', 'telefone', 'placa', 'veiculo', 'os_antiga', 'data_servico', 'valor_original', 'ja_recebido', 'observacao'];

    /**
     * @param  array<string, mixed>  $row  as colunas de COLUMNS
     */
    public function add(array $row, User $by): Receivable
    {
        if (! Gate::forUser($by)->allows('atendimento')) {
            throw new DomainException('Sem permissão para lançar saldo anterior.');
        }

        $data = $this->clean($row);

        return DB::transaction(function () use ($data, $by) {
            if (Receivable::query()->where('legacy_id', $data['legacy_id'])->exists()) {
                throw new DomainException('Este saldo já foi lançado ('.$data['name'].($data['old_order'] ? ', OS antiga '.$data['old_order'] : '').').');
            }

            $customer = $this->customer($data['name'], $data['phone']);
            $receivable = Receivable::create([
                'legacy_id' => $data['legacy_id'],
                'customer_id' => $customer->id,
                'order_number' => $data['old_order'] ? mb_substr('ANT '.$data['old_order'], 0, 20) : 'SALDO',
                'service_date' => $data['date'],
                'due_date' => $data['date'],
                'plate' => $data['plate'],
                'vehicle_model' => $data['vehicle'],
                'total_cents' => $data['balance'],
                'opening_balance' => true,
                'notes' => $data['notes'],
                'created_by' => $by->id,
            ]);
            AuditLog::record($receivable, 'receivable.created', 'Saldo anterior à virada', ['os_antiga' => $data['old_order'], 'original' => $data['original'], 'ja_recebido' => $data['received'], 'saldo' => $data['balance']]);

            return $receivable;
        });
    }

    /**
     * Lê o CSV (separado por ponto e vírgula, vírgula ou tabulação) sem gravar nada.
     *
     * @return list<array{line: int, row: array<string, string>, error: ?string, balance: ?int, duplicate: bool}>
     */
    public function preview(string $text): array
    {
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text) ?? $text;
        $lines = array_values(array_filter(preg_split('/\r\n|\r|\n/', $text) ?: [], fn ($l) => trim($l) !== ''));

        if ($lines === []) {
            return [];
        }

        $delimiter = collect([';', "\t", ','])->sortByDesc(fn ($d) => substr_count($lines[0], $d))->first();
        $result = [];

        foreach ($lines as $i => $line) {
            $cells = array_map(fn ($c) => trim((string) $c), str_getcsv($line, $delimiter, '"', ''));

            // Cabeçalho: a primeira célula é "cliente".
            if ($i === 0 && mb_strtolower($cells[0] ?? '') === 'cliente') {
                continue;
            }

            $row = [];

            foreach (self::COLUMNS as $index => $column) {
                $row[$column] = $cells[$index] ?? '';
            }

            try {
                $data = $this->clean($row);
                $duplicate = Receivable::query()->where('legacy_id', $data['legacy_id'])->exists()
                    || collect($result)->contains(fn ($r) => ($r['legacy_id'] ?? null) === $data['legacy_id']);
                $result[] = ['line' => $i + 1, 'row' => $row, 'error' => null, 'balance' => $data['balance'], 'duplicate' => $duplicate, 'legacy_id' => $data['legacy_id']];
            } catch (DomainException $e) {
                $result[] = ['line' => $i + 1, 'row' => $row, 'error' => $e->getMessage(), 'balance' => null, 'duplicate' => false, 'legacy_id' => null];
            }
        }

        return $result;
    }

    /**
     * Importa o CSV: tudo ou nada. Linha com erro trava a importação inteira (corrija o arquivo); linha que já
     * tinha entrado é pulada.
     *
     * @return array{created: int, skipped: int}
     */
    public function import(string $text, User $by): array
    {
        $rows = $this->preview($text);

        if ($rows === []) {
            throw new DomainException('O arquivo está vazio.');
        }

        $errors = array_filter($rows, fn ($r) => $r['error'] !== null);

        if ($errors !== []) {
            $first = reset($errors);

            throw new DomainException(count($errors).' linha(s) com erro. Linha '.$first['line'].': '.$first['error']);
        }

        return DB::transaction(function () use ($rows, $by) {
            $created = 0;

            foreach ($rows as $row) {
                if ($row['duplicate']) {
                    continue;
                }

                $this->add($row['row'], $by);
                $created++;
            }

            return ['created' => $created, 'skipped' => count($rows) - $created];
        });
    }

    /** @return array{name: string, phone: string, plate: ?string, vehicle: ?string, old_order: ?string, date: string, original: int, received: int, balance: int, notes: string, legacy_id: string} */
    private function clean(array $row): array
    {
        $name = mb_substr(trim(preg_replace('/\s+/', ' ', (string) ($row['cliente'] ?? '')) ?? ''), 0, 120);

        if (mb_strlen($name) < 2) {
            throw new DomainException('Informe o nome do cliente.');
        }

        $phone = Phone::digits((string) ($row['telefone'] ?? ''));

        if ($phone !== '' && ! Phone::isValid($phone)) {
            throw new DomainException('Telefone inválido para '.$name.' (use DDD + número, ou deixe em branco).');
        }

        $date = FinanceInput::date($this->date((string) ($row['data_servico'] ?? '')), 'Informe a data do serviço de '.$name.' (dia/mês/ano).');
        $original = (int) Money::parseBr((string) ($row['valor_original'] ?? ''));
        $received = (int) Money::parseBr((string) ($row['ja_recebido'] ?? ''));

        if ($original <= 0) {
            throw new DomainException('Informe o valor original da OS de '.$name.'.');
        }

        if ($received < 0 || $received >= $original) {
            throw new DomainException('O já recebido de '.$name.' precisa ser menor que o valor original (OS quitada não entra).');
        }

        $oldOrder = mb_substr(trim((string) ($row['os_antiga'] ?? '')), 0, 30) ?: null;
        $plate = mb_strtoupper(mb_substr(preg_replace('/[^A-Za-z0-9]/', '', (string) ($row['placa'] ?? '')) ?? '', 0, 8)) ?: null;
        $note = trim((string) ($row['observacao'] ?? ''));

        return [
            'name' => $name, 'phone' => $phone, 'plate' => $plate,
            'vehicle' => mb_substr(trim((string) ($row['veiculo'] ?? '')), 0, 80) ?: null,
            'old_order' => $oldOrder, 'date' => $date, 'original' => $original, 'received' => $received, 'balance' => $original - $received,
            'notes' => mb_substr('Anterior à virada'.($oldOrder ? ' · OS antiga '.$oldOrder : '').' · valor original '.Money::brl($original)
                .($received > 0 ? ' · já recebido antes '.Money::brl($received) : '').($note !== '' ? ' · '.$note : ''), 0, 500),
            'legacy_id' => 'abertura:'.substr(hash('sha256', mb_strtolower($name).'|'.$phone.'|'.($oldOrder ?? '').'|'.$date.'|'.$original), 0, 32),
        ];
    }

    /** Aceita 31/12/2026 e 2026-12-31. */
    private function date(string $value): string
    {
        $value = trim($value);

        if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $value, $m) === 1) {
            return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
        }

        return $value;
    }

    /** O cliente do cadastro com aquele telefone (ou o mesmo nome); senão, cadastra só com nome e telefone. */
    private function customer(string $name, string $phone): Customer
    {
        $found = $phone !== '' ? Customer::query()->where('whatsapp', $phone)->first() : null;
        $found ??= Customer::query()->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first();

        return $found ?? Customer::create(['name' => $name, 'whatsapp' => $phone ?: null]);
    }
}
