<?php

namespace App\Http\Controllers;

use App\Models\Media;
use App\Services\Budgets\BudgetMedia;
use App\Services\Budgets\Budgets;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Foto ou vídeo do diagnóstico para o cliente, pelo link do orçamento (sem login). Só entrega a mídia que está
 * na cópia congelada daquele orçamento, na versão carimbada ou na miniatura: nunca o original nem outra mídia
 * da OS. Link cancelado não entrega nada.
 * Também entrega o PDF assinado a quem respondeu por este link.
 */
class PublicBudgetMediaController extends Controller
{
    public function show(string $token, int $media, string $variant, Budgets $budgets, BudgetMedia $budgetMedia): BinaryFileResponse
    {
        abort_unless(in_array($variant, ['foto', 'mini'], true), 404);

        $link = $budgets->findLink($token);
        abort_unless($link && $link->servesCustomer(), 404);

        $file = $budgetMedia->allowed($link->budget, $media);
        abort_unless($file, 404);

        $path = $file->isVideo() ? $file->original_path : $file->pathFor($variant);
        $disk = Storage::disk(Media::DISK);
        abort_unless($path && $disk->exists($path), 404);

        return response()->file($disk->path($path), [
            'Content-Type' => $file->isVideo() ? $file->mime : 'image/jpeg',
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex',
        ]);
    }

    /** PDF assinado (orçamento, aceite, assinatura e trilha): só para o link que foi usado para responder. */
    public function signed(string $token, Budgets $budgets): Response
    {
        $link = $budgets->findLink($token);
        abort_unless($link && $link->used_at !== null, 404);

        $binary = $budgets->signedPdf($link->budget);
        abort_unless($binary !== null, 404);

        return response($binary, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="orcamento-'.$link->budget->serviceOrder->number.'-assinado.pdf"',
            'Cache-Control' => 'private, no-store',
            'X-Robots-Tag' => 'noindex',
        ]);
    }
}
