<?php
namespace EvolutionCMS\ResourceVersions;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class Controller extends \Illuminate\Routing\Controller
{
    public function index(Request $request, int $id)
    {
        try {
            Access::resource($id);
            $history = new History();
            $current = $history->snapshot($id);
            $page = max(1, (int) $request->query('page', 1));
            $total = DB::table('resource_versions')->where('resource_id', $id)->count();
            $rows = DB::table('resource_versions as v')->leftJoin('users as u', 'u.id', '=', 'v.user_id')
                ->where('resource_id', $id)->orderByDesc('v.id')->offset(($page-1)*25)->limit(25)
                ->get(['v.id','v.hash','v.created_at','v.reason','v.user_id','u.username']);
            $selected = $request->query('version') ? $history->version($id, (int) $request->query('version')) : null;
            $snapshot = $selected ? json_decode($selected->snapshot, true, 512, JSON_THROW_ON_ERROR) : null;
            $hash = $history->hash($current);
            $base = rtrim(MODX_SITE_URL, '/') . '/resource-versions/' . $id;
            $escape = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $message = $request->query('restored') ? 'Версия восстановлена. Обновите редактор ресурса, чтобы увидеть сохранённые значения.' : '';
            ob_start(); require dirname(__DIR__) . '/views/history.php';
            return response(ob_get_clean())->header('Content-Type', 'text/html; charset=utf-8');
        } catch (\RuntimeException $e) {
            return response(htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8'), 403);
        }
    }

    public function restore(Request $request, int $id)
    {
        try {
            Access::resource($id);
            if (!evo()->hasPermission('save_document', 'mgr')) throw new \RuntimeException('Нет права сохранения ресурса.');
            $locked = evo()->elementIsLocked(7, $id);
            if ($locked && (int) ($locked['internalKey'] ?? 0) !== (int) $_SESSION['mgrInternalKey']) throw new \RuntimeException('Ресурс заблокирован другим редактором.');
            $hash = $request->input('current_hash', '');
            if (!is_string($hash) || !preg_match('/^[a-f0-9]{64}$/D', $hash)) throw new \RuntimeException('Обновите историю перед восстановлением.');
            (new History())->restore($id, (int) $request->input('version'), $hash);
            return response('', 303)->header('Location', rtrim(MODX_SITE_URL, '/') . '/resource-versions/' . $id . '?restored=1');
        } catch (\RuntimeException $e) {
            return response(htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8'), 409);
        }
    }
}
