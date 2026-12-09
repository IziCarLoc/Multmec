<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Aceite ou assinatura: entrada, aceite e recusa do orçamento, liberação da conferência, retirada.
 * É "aceite eletrônico" (não "assinatura digital"): vale pelo conjunto do que fica gravado aqui (quem, como,
 * hora do servidor, IP, aparelho, texto legal da época e os SHA-256 da assinatura e dos dados assinados).
 */
class Consent extends Model
{
    public const PURPOSE_ENTRY = 'entrada';

    public const PURPOSE_APPROVAL = 'aceite';

    public const PURPOSE_REFUSAL = 'recusa';

    public const PURPOSE_FINAL_CHECK = 'conferencia';

    public const PURPOSE_PICKUP = 'retirada';

    public const METHOD_SCREEN = 'assinatura_tela';

    public const METHOD_LINK = 'link';

    public const METHOD_MESSAGE = 'mensagem';

    public const METHOD_IN_PERSON = 'presencial';

    public const METHOD_AUTHORITY = 'alcada';

    /** Confirmação de quem está logado (liberação da conferência). */
    public const METHOD_CONFIRMATION = 'confirmacao';

    /** Localização do aparelho no aceite pelo link: só entra com a permissão do cliente. */
    public const GEO_OBTAINED = 'obtida';

    public const GEO_DENIED = 'nao_autorizada';

    public const GEO_UNAVAILABLE = 'indisponivel';

    protected $fillable = [
        'service_order_id',
        'purpose',
        'method',
        'signer_name',
        'signer_document',
        'signer_phone',
        'signer_relation',
        'message_text',
        'message_at',
        'ip',
        'user_agent',
        'signed_at',
        'signature_path',
        'signature_sha256',
        'snapshot',
        'snapshot_sha256',
        'legal_text',
        'legal_text_sha256',
        'pdf_path',
        'pdf_sha256',
        'recorded_by',
        'geo_status',
        'geo_lat',
        'geo_lng',
        'geo_accuracy_m',
    ];

    protected function casts(): array
    {
        return [
            'snapshot' => 'array',
            'signed_at' => 'datetime',
            'message_at' => 'datetime',
            'geo_lat' => 'float',
            'geo_lng' => 'float',
            'geo_accuracy_m' => 'integer',
        ];
    }

    public function serviceOrder(): BelongsTo
    {
        return $this->belongsTo(ServiceOrder::class);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    /** Localização em texto para a tela e o PDF ("-29,68420, -53,80690 (±25 m)", "não autorizada pelo cliente"...). */
    public function geoLabel(): ?string
    {
        return match ($this->geo_status) {
            self::GEO_OBTAINED => number_format((float) $this->geo_lat, 5, ',', '').', '.number_format((float) $this->geo_lng, 5, ',', '')
                .($this->geo_accuracy_m !== null ? ' (±'.$this->geo_accuracy_m.' m)' : ''),
            self::GEO_DENIED => 'não autorizada pelo cliente',
            self::GEO_UNAVAILABLE => 'o aparelho não informou',
            default => null,
        };
    }

    /** CPF com o meio escondido nas telas e nos PDFs (***.456.789-**). */
    public function maskedDocument(): string
    {
        $digits = (string) $this->signer_document;

        return match (strlen($digits)) {
            11 => '***.'.substr($digits, 3, 3).'.'.substr($digits, 6, 3).'-**',
            14 => substr($digits, 0, 2).'.***.***/'.substr($digits, 8, 4).'-**',
            default => '',
        };
    }
}
