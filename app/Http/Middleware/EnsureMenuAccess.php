<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Access\Services\MenuAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Blocks direct page visits to tenant menus that the user's role is not
 * allowed to open. Only page loads (GET/HEAD) are guarded; mutations remain
 * protected by their own permission/FormRequest checks.
 */
final class EnsureMenuAccess
{
    public function __construct(
        private readonly MenuAccess $menus,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethod('GET') && ! $request->isMethod('HEAD')) {
            return $next($request);
        }

        // Halaman tagihan adalah jalur pelunasan: jangan pernah dikunci oleh
        // pembatasan menu role, terutama saat akses operasional sedang diblokir.
        if ($request->is('billing') || $request->is('billing/*')) {
            return $next($request);
        }

        // Feed notifikasi dipanggil oleh header di semua layout (termasuk
        // central/platform admin yang tidak memiliki menu tenant). Ini bukan
        // halaman menu, jadi tidak boleh terkena guard menu.
        if ($request->is('api/notifications') || $request->is('api/notifications/*')) {
            return $next($request);
        }

        if (! $this->menus->allowsPath($request->user(), $request->path())) {
            abort(403, 'Menu ini tidak diizinkan untuk role Anda.');
        }

        return $next($request);
    }
}
