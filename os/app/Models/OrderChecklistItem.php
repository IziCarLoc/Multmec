<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Item de checklist dentro da OS (cópia da configuração do dia), com a resposta, quem respondeu e quando.
 *
 * As palavras da resposta dependem do tipo do item (`answer_type`, ver TYPES): funciona ou não, estado de
 * desgaste, nível, umidade do fluido de freio, vazamento ou condição. As chaves são sempre as mesmas: `ok`,
 * `atencao`, `troca`, `baixo`, `defeito` e `na`. Troca, abaixo do mínimo e defeito são não conformidade: pedem
 * foto. Item antigo (sem tipo) segue com as respostas de antes (STATES e FLUID_STATES).
 */
class OrderChecklistItem extends Model
{
    protected $table = 'os_checklist_items';

    public const STATES = ['ok' => 'Em funcionamento', 'troca' => 'Necessário troca', 'na' => 'Não se aplica'];

    public const FLUID_STATES = ['ideal' => 'Ideal', 'media' => 'Na média', 'baixo' => 'Baixo', 'na' => 'Não se aplica'];

    /**
     * Tipo de resposta => [nome em Ajustes, respostas]. A faixa da umidade é a escala comum dos medidores tipo
     * caneta; a oficina confere com o medidor que usa e com o manual do carro.
     */
    public const TYPES = [
        'funcao' => ['Funciona ou não (lâmpada, buzina)', ['ok' => 'Funcionando', 'defeito' => 'Com defeito', 'na' => 'Não se aplica']],
        'estado' => ['Desgaste (palheta, filtro, correia, pneu)', ['ok' => 'Bom', 'atencao' => 'Trocar em breve', 'troca' => 'Trocar agora', 'na' => 'Não se aplica']],
        'nivel' => ['Nível (óleo, arrefecimento, fluidos)', ['ok' => 'No nível', 'atencao' => 'Perto do mínimo', 'baixo' => 'Abaixo do mínimo', 'na' => 'Não se aplica']],
        'umidade' => ['Umidade do fluido de freio (medidor)', ['ok' => 'Até 1% (bom)', 'atencao' => 'Cerca de 2% (atenção)', 'troca' => '3% ou mais (trocar)', 'na' => 'Não medido']],
        'vazamento' => ['Vazamento', ['ok' => 'Sem vazamento', 'defeito' => 'Com vazamento', 'na' => 'Não se aplica']],
        'condicao' => ['Condição (suspensão, cabos, folga, ruído)', ['ok' => 'Em ordem', 'atencao' => 'Atenção', 'defeito' => 'Com problema', 'na' => 'Não se aplica']],
    ];

    /** Bloco dos pontos que o mecânico acrescenta na OS. */
    public const EXTRA_SECTION = 'Outros pontos observados';

    protected $fillable = [
        'service_order_id',
        'checklist_item_id',
        'kind',
        'round',
        'section',
        'label',
        'is_fluid',
        'answer_type',
        'requires_detail',
        'is_extra',
        'position',
        'state',
        'detail',
        'media_id',
        'answered_by',
        'answered_at',
    ];

    protected function casts(): array
    {
        return [
            'round' => 'integer',
            'is_fluid' => 'boolean',
            'requires_detail' => 'boolean',
            'is_extra' => 'boolean',
            'position' => 'integer',
            'answered_at' => 'datetime',
        ];
    }

    public function serviceOrder(): BelongsTo
    {
        return $this->belongsTo(ServiceOrder::class);
    }

    public function media(): BelongsTo
    {
        return $this->belongsTo(Media::class);
    }

    public function answerer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'answered_by');
    }

    /** @return array<string, string> */
    public function options(): array
    {
        if (isset(self::TYPES[$this->answer_type])) {
            return self::TYPES[$this->answer_type][1];
        }

        return $this->is_fluid ? self::FLUID_STATES : self::STATES;
    }

    /** Nível e umidade o mecânico tem que olhar de verdade: ficam fora do "o resto está em ordem". */
    public function needsMeasuring(): bool
    {
        return $this->is_fluid || in_array($this->answer_type, ['nivel', 'umidade'], true);
    }

    /** Cor da resposta na tela e no PDF: bom, atenção, ruim ou neutro. */
    public static function tone(?string $state): string
    {
        return match ($state) {
            'ok', 'ideal' => 'ok',
            'atencao', 'media' => 'warn',
            'troca', 'baixo', 'defeito' => 'bad',
            default => 'none',
        };
    }

    /** Atenção ou não conformidade: vale escrever o que foi visto. */
    public function takesNote(): bool
    {
        return in_array(self::tone($this->state), ['warn', 'bad'], true);
    }

    public function stateLabel(): ?string
    {
        return $this->state === null ? null : ($this->options()[$this->state] ?? $this->state);
    }

    /** Troca, abaixo do mínimo ou defeito: precisa de foto. */
    public function isNonConformity(): bool
    {
        return self::tone($this->state) === 'bad';
    }
}
