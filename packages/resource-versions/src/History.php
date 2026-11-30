<?php
namespace EvolutionCMS\ResourceVersions;

use EvolutionCMS\Models\SiteContent;
use Illuminate\Support\Facades\DB;

final class History
{
    public static bool $formSaving = false;
    public static bool $restoring = false;
    // Access groups, deletion flags, IDs and original author are never restored.
    public const FIELDS = ['pagetitle','longtitle','description','introtext','content','alias','menutitle',
        'template','parent','menuindex','isfolder','published','pub_date','unpub_date','richtext',
        'searchable','cacheable','hidemenu','type','contentType','content_dispo','link_attributes','alias_visible'];

    public function snapshot(int $id): array
    {
        $resource = DB::table('site_content')->where('id', $id)->first();
        if (!$resource || $resource->deleted) throw new \RuntimeException('Ресурс не найден или удалён.');
        $fields = array_intersect_key((array) $resource, array_flip(self::FIELDS));
        // Normalize PDO integer/string differences between MySQL and SQLite.
        foreach ($fields as $key => $value) $fields[$key] = $value === null ? '' : (string) $value;
        ksort($fields);
        $tvs = [];
        foreach (DB::table('site_tmplvar_contentvalues as v')->leftJoin('site_tmplvars as t', 't.id', '=', 'v.tmplvarid')->where('v.contentid', $id)->orderBy('v.tmplvarid')->get(['v.tmplvarid','v.value','t.name']) as $tv) {
            $tvs[] = ['id' => (int) $tv->tmplvarid, 'name' => $tv->name, 'value' => (string) $tv->value];
        }
        return ['fields' => $fields, 'tvs' => $tvs];
    }

    public function hash(array $snapshot): string
    {
        return hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    public function capture(int $id, string $reason): ?int
    {
        if (self::$restoring || $id < 1) return null;
        $snapshot = $this->snapshot($id);
        $hash = $this->hash($snapshot);
        $last = DB::table('resource_versions')->where('resource_id', $id)->orderByDesc('id')->value('hash');
        if ($last === $hash) return null;
        return DB::table('resource_versions')->insertGetId(['resource_id' => $id, 'hash' => $hash,
            'snapshot' => json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'user_id' => evo()->getLoginUserID('mgr') ?: null, 'reason' => $reason, 'created_at' => date('Y-m-d H:i:s')]);
    }

    public function version(int $id, int $version): object
    {
        $row = DB::table('resource_versions')->where('resource_id', $id)->where('id', $version)->first();
        if (!$row) throw new \RuntimeException('Версия этого ресурса не найдена.');
        return $row;
    }

    public function restore(int $id, int $version, string $expectedHash): void
    {
        // Refuse an unsafe multi-table restore on legacy MyISAM installations.
        if (DB::connection()->getDriverName() === 'mysql') {
            $prefix = DB::connection()->getTablePrefix();
            $tables = array_map(static fn($name) => $prefix . $name,
                ['site_content', 'site_content_closure', 'site_tmplvar_contentvalues', 'resource_versions']);
            $engines = DB::select('SELECT TABLE_NAME AS table_name, ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (?,?,?,?)', $tables);
            if (count($engines) !== 4 || array_filter($engines, static fn($row) => strtolower($row->engine) !== 'innodb')) {
                throw new \RuntimeException('Для безопасного восстановления таблицы ресурса, TV, дерева и истории должны использовать InnoDB. История остаётся доступна для просмотра.');
            }
        }
        DB::transaction(function () use ($id, $version, $expectedHash) {
            DB::table('site_content')->where('id', $id)->lockForUpdate()->first();
            $current = $this->snapshot($id);
            if (!hash_equals($this->hash($current), $expectedHash)) throw new \RuntimeException('Ресурс изменился. Обновите историю и проверьте актуальную версию.');
            $target = json_decode($this->version($id, $version)->snapshot, true, 512, JSON_THROW_ON_ERROR);
            $fields = array_intersect_key($target['fields'], array_flip(self::FIELDS));
            $this->validate($id, $fields, $target['tvs'], $current['fields']);
            $this->capture($id, 'before_restore');
            self::$restoring = true;
            try {
                $resource = SiteContent::findOrFail($id);
                foreach ($fields as $key => $value) $resource->setAttribute($key, $value);
                $resource->editedon = time();
                if ($fields['published'] !== $current['fields']['published']) {
                    $resource->publishedon = (int) $fields['published'] ? time() : 0;
                    $resource->publishedby = evo()->getLoginUserID('mgr');
                }
                if (!$resource->save()) throw new \RuntimeException('Сохранение ресурса отклонено CMS.');
                DB::table('site_tmplvar_contentvalues')->where('contentid', $id)->delete();
                foreach ($target['tvs'] as $tv) {
                    DB::table('site_tmplvar_contentvalues')->insert(['contentid' => $id, 'tmplvarid' => $tv['id'], 'value' => $tv['value']]);
                }
            } finally { self::$restoring = false; }
            $this->capture($id, 'restored');
        });
        evo()->clearCache('full');
    }

    private function validate(int $id, array $fields, array $tvs, array $current): void
    {
        if ((int) $fields['template'] && !DB::table('site_templates')->where('id', $fields['template'])->exists()) throw new \RuntimeException('Шаблон версии больше не существует.');
        $parent = (int) $fields['parent']; $visited = [$id];
        while ($parent) {
            if (in_array($parent, $visited, true)) throw new \RuntimeException('Нельзя восстановить циклическую вложенность.');
            $visited[] = $parent;
            $row = DB::table('site_content')->where('id', $parent)->where('deleted', 0)->first();
            if (!$row) throw new \RuntimeException('Родительская страница больше не существует.');
            $parent = (int) $row->parent;
        }
        if ($fields['parent'] !== $current['parent']) Access::resource((int) $fields['parent']);
        if (($fields['published'] !== $current['published'] || $fields['pub_date'] !== $current['pub_date'] || $fields['unpub_date'] !== $current['unpub_date'])
            && !evo()->hasPermission('publish_document', 'mgr')) throw new \RuntimeException('Нет права изменять публикацию ресурса.');
        if (!evo()->getConfig('allow_duplicate_alias', 0) && $fields['alias'] !== '') {
            $query = DB::table('site_content')->where('id', '<>', $id)->where('alias', $fields['alias']);
            if ($query->exists()) throw new \RuntimeException('Псевдоним версии уже занят другой страницей.');
        }
        foreach ($tvs as $tv) {
            if (DB::table('site_tmplvars')->where('id', $tv['id'])->value('name') !== $tv['name']) throw new \RuntimeException('TV версии удалена или заменена: ' . $tv['name']);
        }
    }
}
