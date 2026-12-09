<?php

namespace App\Services\Budgets;

use App\Enums\MediaKind;
use App\Models\AuditLog;
use App\Models\Budget;
use App\Models\Media;
use App\Models\OrderItem;
use App\Models\ServiceOrder;
use App\Models\User;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * Fotos e vídeos do diagnóstico que o cliente vê no link do orçamento. O mecânico grava; por padrão vão para o
 * cliente, e o atendimento pode tirar da lista ou dizer a qual item cada um se refere. A lista entra na cópia
 * congelada do orçamento: o link só entrega o que está nela, nunca outra mídia da OS nem o arquivo original.
 */
final class BudgetMedia
{
    public const KINDS = [MediaKind::Diagnostico, MediaKind::Video];

    /** @return Collection<int, Media> */
    public function candidates(ServiceOrder $order): Collection
    {
        return $order->media()->whereIn('kind', array_map(fn (MediaKind $kind) => $kind->value, self::KINDS))->whereNull('replaced_at')->orderBy('id')->get();
    }

    public function setVisible(Media $media, bool $visible, User $by): Media
    {
        $this->assertCanEdit($media, $by);
        $media->update(['show_to_customer' => $visible]);
        AuditLog::record($media->serviceOrder, 'budget.media_visibility', null, ['midia' => $media->id, 'cliente_ve' => $visible]);

        return $media;
    }

    /** A qual peça ou serviço esta foto se refere (aparece junto no link). */
    public function linkItem(Media $media, ?int $itemId, User $by): Media
    {
        $this->assertCanEdit($media, $by);

        if ($itemId !== null && ! OrderItem::query()->where('service_order_id', $media->service_order_id)->whereKey($itemId)->exists()) {
            throw new DomainException('Esse item não é desta OS.');
        }

        $media->update(['os_item_id' => $itemId]);

        return $media;
    }

    /**
     * O que vai para a cópia congelada: só o que está marcado para o cliente e ainda não foi em orçamento anterior.
     *
     * @return list<array{id: int, tipo: string, item: ?int, legenda: ?string, sha256: ?string}>
     */
    public function forSnapshot(ServiceOrder $order): array
    {
        $sent = $order->budgets()->where('status', '!=', Budget::STATUS_CANCELLED)->get()->flatMap(fn (Budget $budget) => array_column($budget->snapshot['midias'] ?? [], 'id'))->all();

        return $this->candidates($order)
            ->filter(fn (Media $media) => $media->show_to_customer && ! in_array($media->id, $sent, true))
            ->map(fn (Media $media) => [
                'id' => $media->id,
                'tipo' => $media->isVideo() ? 'video' : 'foto',
                'item' => $media->os_item_id,
                'legenda' => $media->isVideo() ? null : $media->caption,
                'sha256' => $media->original_sha256,
            ])->values()->all();
    }

    /** A mídia pedida pelo link, só se estiver na cópia congelada deste orçamento. */
    public function allowed(Budget $budget, int $mediaId): ?Media
    {
        if (! in_array($mediaId, array_column($budget->snapshot['midias'] ?? [], 'id'), true)) {
            return null;
        }

        return Media::query()->where('service_order_id', $budget->service_order_id)->find($mediaId);
    }

    private function assertCanEdit(Media $media, User $by): void
    {
        if (! Gate::forUser($by)->allows('atendimento')) {
            throw new DomainException('Quem escolhe o que vai para o cliente é o atendimento.');
        }

        if (! in_array($media->kind, self::KINDS, true)) {
            throw new DomainException('Só foto ou vídeo do diagnóstico vai para o link do cliente.');
        }
    }
}
