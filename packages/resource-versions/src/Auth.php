<?php
namespace EvolutionCMS\ResourceVersions;

use Illuminate\Support\Facades\DB;

final class Auth
{
    public function handle($request, \Closure $next)
    {
        $user = (int) ($_SESSION['mgrInternalKey'] ?? 0);
        $attr = $user ? DB::table('user_attributes')->where('internalKey', $user)->first() : null;
        if (empty($_SESSION['mgrValidated']) || !$attr || !DB::table('users')->where('id', $user)->exists()
            || (int) $attr->role !== (int) ($_SESSION['mgrRole'] ?? 0) || !empty($attr->blocked)
            || (int) ($attr->blockeduntil ?? 0) > time()
            || ((int) ($attr->blockedafter ?? 0) > 0 && (int) $attr->blockedafter <= time())) {
            return response('Войдите в менеджер Evolution.', 403);
        }
        if ($request->method() !== 'GET' && (!is_string($request->input('_rv_token'))
            || !hash_equals(Access::token(), $request->input('_rv_token')))) return response('CSRF: обновите вкладку истории.', 403);
        $context = evo()->getContext(); evo()->setContext('mgr');
        try {
            return $next($request)->header('Cache-Control', 'no-store')->header('X-Frame-Options', 'SAMEORIGIN');
        } finally { evo()->setContext($context); }
    }
}
