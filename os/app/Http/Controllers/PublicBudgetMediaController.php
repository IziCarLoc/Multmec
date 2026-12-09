<?php

namespace App\Http\Controllers;

use App\Models\Media;
use App\Services\Budgets\BudgetMedia;
use App\Services\Budgets\Budgets;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Foto ou vídeo do diagnóstico para o cliente, pelo link do orçamento (sem login). Só entrega a mídia que está
 * na cópia congelada daquele orçamento, na versão carimbada ou na miniatura: nunca o original nem outra mídia
 * da OS. Link cancelado não entrega nada.
 */
class PublicBudgetMediaController extends Controller
{
    public function show(string $token, int $media, string $variant, Budgets $budgets, BudgetMedia $budgetMedia): BinaryFileResponse
    {
        abort_unless(in_array($variant, ['foto', 'mini'], true), 404);

        $link = $budgets->findLink($token);
        abort_unless($link && $link->revoked_at === null, 404);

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
}
