<?php

namespace EvolutionCMS\Mcp;

use Illuminate\Support\Facades\DB;
use EvolutionCMS\Models\SiteContent;

final class Content
{
    public const FIELDS = ['pagetitle','longtitle','description','introtext','content','alias','menutitle','template','parent','menuindex','hidemenu','isfolder'];
    public const SNAPSHOT_FIELDS = [...self::FIELDS,'published','pub_date','unpub_date','deleted','editedon','publishedon','publishedby','deletedon','deletedby'];

    public function __construct(private readonly Principal $principal)
    {
    }

    public function call(string $tool, array $args): array
    {
        $definition = Catalog::definitions()[$tool];
        $this->principal->scope($definition['scope']);
        return match($tool) {
            'evo_site_info' => ['name' => (string)evo()->getConfig('site_name', 'Evolution CMS'),'user_id' => $this->principal->userId,'scopes' => $this->principal->scopes,'roots' => $this->principal->roots,'workflow' => 'get_schema → get_resource → dry_run → mutation with expected_version and operation_id','transport' => 'stdio or streamable-http','history' => 'MCP changes only'],
            'evo_list_resources' => $this->listing($args),
            'evo_get_resource' => $this->read($args['id'], $args),
            'evo_get_schema' => $this->schema($args),
            'evo_validate_resource' => $this->validation($this->snapshot($args['id']), $args['id']),
            'evo_list_versions' => $this->versions($args),
            'evo_get_version' => ['snapshot' => $this->saved($args)],
            'evo_get_operation' => $this->operation($args['operation_id']),
            default => $this->mutate($tool, $args),
        };
    }

    public function snapshot(int $id): array
    {
        $this->principal->resource($id);
        $row = DB::table('site_content')->where('id', $id)->first();
        if (!$row) {
            throw new ToolError('not_found', 'Resource not found');
        }
        $fields = array_intersect_key((array)$row, array_flip(self::SNAPSHOT_FIELDS));
        foreach ($fields as $key => $value) {
            $fields[$key] = $value === null ? '' : (string)$value;
        }
        ksort($fields);
        $tvs = [];
        foreach (DB::table('site_tmplvar_contentvalues as v')->leftJoin('site_tmplvars as t', 't.id', '=', 'v.tmplvarid')->where('v.contentid', $id)->orderBy('v.tmplvarid')->get(['v.tmplvarid','v.value','t.name']) as $tv) {
            $tvs[] = ['id' => (int)$tv->tmplvarid,'name' => $tv->name,'value' => (string)$tv->value];
        }
        return ['fields' => $fields,'tvs' => $tvs];
    }

    public function hash(array $snapshot): string
    {
        return hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    private function read(int $id, array $args = []): array
    {
        $snapshot = $this->snapshot($id);
        $fields = $snapshot['fields'];
        $content = $fields['content'];
        unset($fields['content']);
        $offset = $args['content_offset'] ?? 0;
        $limit = $args['content_limit'] ?? 12000;
        if ($offset > mb_strlen($content)) {
            throw new ToolError('invalid_offset', 'content_offset exceeds text length');
        }
        $chunk = mb_substr($content, $offset, $limit);
        $next = $offset + mb_strlen($chunk);
        $tvs = [];
        foreach ($this->templateTvs((int)$fields['template']) as $tv) {
            $override = null;
            foreach ($snapshot['tvs'] as $value) {
                if ($value['id'] === (int)$tv->id) {
                    $override = $value['value'];
                }
            }
            $effective = $override ?? (string)$tv->default_text;
            if (mb_strlen($effective) > 100000) {
                throw new ToolError('size_limit', 'TV value exceeds the MCP read limit');
            }
            $tvs[$tv->name] = ['id' => (int)$tv->id,'type' => $tv->type,'value' => $effective,'has_override' => $override !== null];
        }
        return ['id' => $id,'fields' => $fields,'content' => ['text' => $chunk,'offset' => $offset,'next_offset' => $next < mb_strlen($content) ? $next : null,'total_characters' => mb_strlen($content)],'tv_values' => (object)$tvs,'version' => $this->hash($snapshot)];
    }

    private function listing(array $args): array
    {
        $query = DB::table('site_content')->where('id', '>', $args['after_id'] ?? 0)->where('deleted', !empty($args['deleted']) ? 1 : 0)->orderBy('id');
        foreach (['parent','template','published'] as $field) {
            if (array_key_exists($field, $args)) {
                $query->where($field, (int)$args[$field]);
            }
        }
        if (!empty($args['keyword'])) {
            $query->where(function ($q) use ($args) {
                foreach (['pagetitle','longtitle','description','content'] as $field) {
                    $q->orWhere($field, 'like', '%'.$args['keyword'].'%');
                }
            });
        }
        $items = [];
        $last = null;
        $limit = $args['limit'] ?? 20;
        // Scan a bounded page; inaccessible IDs never appear in output.
        $rows = $query->limit(500)->get(['id','pagetitle','alias','parent','template','published','deleted','editedon']);
        foreach ($rows as $row) {
            $last = (int)$row->id;
            try {
                $this->principal->resource($last);
            } catch (ToolError $e) {
                if ($e->reason === 'access_denied') {
                    continue;
                }throw $e;
            }$items[] = (array)$row;
            if (count($items) >= $limit) {
                break;
            }
        }
        return ['items' => $items,'next_after_id' => $last && ($last !== (int)($rows->last()->id ?? 0) || count($rows) === 500) ? $last : null];
    }

    private function templateTvs(int $template): array
    {
        $query = DB::table('site_tmplvars as t')->join('site_tmplvar_templates as b', 'b.tmplvarid', '=', 't.id')->where('b.templateid', $template)->orderBy('t.id');
        if ((int)$_SESSION['mgrRole'] !== 1) {
            $query->where(function ($q) {
                $q->whereNotExists(function ($sub) {
                    $sub->select(DB::raw(1))->from('site_tmplvar_access as a')->whereColumn('a.tmplvarid', 't.id');
                })->orWhereExists(function ($sub) {
                    $sub->select(DB::raw(1))->from('site_tmplvar_access as a')->whereColumn('a.tmplvarid', 't.id')->whereIn('a.documentgroup', $_SESSION['mgrDocgroups']);
                });
            });
        }
        return $query->get(['t.id','t.name','t.caption','t.type','t.default_text'])->all();
    }

    private function schema(array $args): array
    {
        $this->principal->permission('edit_document');
        $templates = DB::table('site_templates')->orderBy('id')->limit(200)->get(['id','templatename','description'])->toArray();
        $tvs = isset($args['template']) ? array_map(static fn ($tv) => array_intersect_key((array)$tv, array_flip(['id','name','caption','type'])), $this->templateTvs($args['template'])) : [];
        return ['templates' => $templates,'tv_fields' => $tvs,'editable_fields' => self::FIELDS,'new_resources' => 'unpublished only'];
    }

    private function validation(array $snapshot, ?int $id = null): array
    {
        $f = $snapshot['fields'];
        $errors = [];
        $warnings = [];
        if (!trim($f['pagetitle'])) {
            $errors[] = 'pagetitle is required';
        }
        if ((int)$f['deleted']) {
            $errors[] = 'Resource is in trash';
        }
        if ((int)$f['pub_date'] > time()) {
            $errors[] = 'Publication date is in the future; change the schedule in the manager first';
        }
        if ((int)$f['unpub_date'] > 0 && (int)$f['unpub_date'] <= time()) {
            $errors[] = 'Unpublication date is in the past; change the schedule in the manager first';
        }
        if (!trim($f['content'])) {
            $warnings[] = 'content is empty; verify template/TV-based content before publication';
        }
        if (mb_strlen($f['longtitle']) > 70) {
            $warnings[] = 'longtitle is longer than 70 characters';
        }
        if (!trim($f['description'])) {
            $warnings[] = 'description is empty';
        }
        try {
            $this->validateFields($id, $f);
        } catch (ToolError $e) {
            $errors[] = $e->getMessage();
        }
        return ['valid' => !$errors,'errors' => $errors,'warnings' => $warnings];
    }

    private function versions(array $args): array
    {
        $this->snapshot($args['id']);
        $query = DB::table('mcp_changes')->where('resource_id', $args['id'])->orderByDesc('id');
        if (isset($args['before_id'])) {
            $query->where('id', '<', $args['before_id']);
        }
        $limit = $args['limit'] ?? 20;
        $rows = $query->limit($limit + 1)->get(['id','user_id','tool','operation_id','created_at'])->all();
        $more = count($rows) > $limit;
        if ($more) {
            array_pop($rows);
        }
        return ['items' => $rows,'next_before_id' => $more ? (int)end($rows)->id : null];
    }

    private function saved(array $args): array
    {
        $this->snapshot($args['id']);
        $row = DB::table('mcp_changes')->where('id', $args['version_id'])->where('resource_id', $args['id'])->first();
        if (!$row) {
            throw new ToolError('not_found', 'Version does not belong to this resource');
        }
        $raw = $row->{$args['side'] ?? 'before'};
        if ($raw === null) {
            throw new ToolError('not_found', 'Creation has no before snapshot; use trash to undo creation');
        }
        $snapshot = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        if (!(int)$snapshot['fields']['published']) {
            $this->principal->permission('view_unpublished');
        }
        if ((int)$snapshot['fields']['deleted']) {
            $this->principal->permission('delete_document');
        }
        $this->checkRestoreTvs($snapshot);
        return $snapshot;
    }

    private function operation(string $id): array
    {
        $row = DB::table('mcp_operations')->where('user_id', $this->principal->userId)->where('operation_id', $id)->first();
        if (!$row) {
            throw new ToolError('not_found', 'No committed operation with this ID');
        }
        $result = json_decode($row->result, true, 512, JSON_THROW_ON_ERROR);
        $this->principal->resource((int)$result['resource']['id']);
        return $result;
    }

    private function mutate(string $tool, array $args): array
    {
        $this->principal->permission('save_document');
        Storage::transactional(['site_content','site_content_closure','site_tmplvar_contentvalues','document_groups','mcp_operations','mcp_changes','mcp_mutex']);
        $canonical = $args;
        $this->sortKeys($canonical);
        $hash = hash('sha256', $tool.json_encode($canonical, JSON_THROW_ON_ERROR));
        $dry = !empty($args['dry_run']);
        $existing = DB::table('mcp_operations')->where('user_id', $this->principal->userId)->where('operation_id', $args['operation_id'])->first();
        if ($existing) {
            if (!hash_equals($existing->request_hash, $hash)) {
                throw new ToolError('operation_conflict', 'operation_id was already used with different arguments');
            }return $this->operation($args['operation_id']);
        }
        try {
            $result = DB::transaction(function () use ($tool, $args, $hash, $dry) {
                if (!DB::table('mcp_mutex')->where('id', 1)->lockForUpdate()->first()) {
                    throw new ToolError('not_installed', 'Run the MCP installer first');
                }
                if (!$dry) {
                    DB::table('mcp_operations')->insert(['user_id' => $this->principal->userId,'operation_id' => $args['operation_id'],'request_hash' => $hash,'tool' => $tool,'result' => '{}','created_at' => date('Y-m-d H:i:s')]);
                }
                $id = $args['id'] ?? null;
                $before = null;
                if ($id) {
                    DB::table('site_content')->where('id', $id)->lockForUpdate()->first();
                    $before = $this->snapshot($id);
                    if (!hash_equals($this->hash($before), $args['expected_version'])) {
                        throw new ToolError('version_conflict', 'Resource changed; read it again and review before retrying');
                    }
                }
                $patch = (array)($args['fields'] ?? (object)[]);
                $tvValues = (array)($args['tv_values'] ?? (object)[]);
                $replaceTvs = null;
                if ($tool === 'evo_create_resource') {
                    $this->principal->permission('new_document');
                    if (!isset($patch['parent']) || !isset($patch['pagetitle']) || !trim($patch['pagetitle'])) {
                        throw new ToolError('invalid_fields', 'Creating a draft requires fields.parent and a nonempty fields.pagetitle');
                    }
                    $fields = array_replace(['parent' => 0,'template' => 0,'pagetitle' => '','alias' => '','published' => 0,'deleted' => 0], $patch);
                } else {
                    $fields = array_replace($before['fields'], $patch);
                    if ($tool === 'evo_update_resource' && !$patch && !$tvValues) {
                        throw new ToolError('invalid_fields', 'Supply fields or tv_values');
                    }
                    if ($tool !== 'evo_restore_resource' && (int)$fields['deleted']) {
                        throw new ToolError('in_trash', 'Restore this resource from trash first');
                    }
                }
                if (in_array($tool, ['evo_publish_resource','evo_unpublish_resource'], true)) {
                    $this->principal->permission('publish_document');
                    $fields['published'] = $tool === 'evo_publish_resource' ? 1 : 0;
                    if ($fields['published']) {
                        $check = $this->validation(['fields' => $fields], $id);
                        if (!$check['valid']) {
                            throw new ToolError('validation_failed', implode('; ', $check['errors']));
                        }
                    }
                    $fields['publishedon'] = $fields['published'] ? time() : 0;
                    $fields['publishedby'] = $this->principal->userId;
                }
                if ($tool === 'evo_trash_resource') {
                    $this->principal->permission('delete_document');
                    foreach (['site_start','site_unavailable_page','error_page','unauthorized_page'] as $setting) {
                        if ($id === (int)evo()->getConfig($setting, 0)) {
                            throw new ToolError('protected_resource', 'Evolution uses this system page. Change the site setting before moving it to trash.');
                        }
                    }
                    if (DB::table('site_content')->where('parent', $id)->exists()) {
                        throw new ToolError('has_children', 'Move child resources first; recursive deletion is not supported');
                    }
                    $fields['deleted'] = 1;
                    $fields['deletedon'] = time();
                    $fields['deletedby'] = $this->principal->userId;
                }
                if ($tool === 'evo_restore_resource') {
                    $this->principal->permission('delete_document');
                    if (!(int)$fields['deleted']) {
                        throw new ToolError('not_in_trash', 'Resource is not deleted');
                    }
                    $fields['deleted'] = 0;
                    $fields['deletedon'] = 0;
                    $fields['deletedby'] = 0;
                    $fields['published'] = 0;
                }
                if ($tool === 'evo_restore_version') {
                    $this->principal->scope('edit');
                    $target = $this->saved($args);
                    if ((int)$target['fields']['deleted'] !== (int)$fields['deleted']) {
                        throw new ToolError('invalid_version', 'Use the trash/restore tools to change deletion state');
                    }
                    $fields = array_replace($fields, array_intersect_key($target['fields'], array_flip([...self::FIELDS,'published','pub_date','unpub_date'])));
                    if ((int)$fields['published'] !== (int)$before['fields']['published'] || $fields['pub_date'] !== $before['fields']['pub_date'] || $fields['unpub_date'] !== $before['fields']['unpub_date']) {
                        $this->principal->scope('publish');
                        $this->principal->permission('publish_document');
                    }
                    $this->checkRestoreTvs($before);
                    $replaceTvs = $target['tvs'];
                }
                foreach (self::FIELDS as $field) {
                    $value = $fields[$field] ?? null;
                    if (is_string($value) && $value !== ($before['fields'][$field] ?? null)) {
                        $this->checkContentTags($value);
                    }
                }
                $this->validateFields($id, $fields);
                if ($id && $id === (int)evo()->getConfig('site_start', 0)
                    && (!(int)$fields['published'] || (int)$fields['pub_date'] > time() || (int)$fields['unpub_date'] !== 0)) {
                    throw new ToolError('protected_resource', 'The Evolution start page must remain published.');
                }
                foreach ($tvValues as $name => $value) {
                    $this->checkTvValue($value);
                    $this->findTv((int)$fields['template'], $name);
                }
                if ($replaceTvs !== null) {
                    $oldValues = array_column($before['tvs'], 'value', 'id');
                    foreach ($replaceTvs as $tv) {
                        if (($oldValues[$tv['id']] ?? null) !== $tv['value']) {
                            $this->checkTvValue($tv['value']);
                        }
                        $currentName = DB::table('site_tmplvars')->where('id', $tv['id'])->value('name');
                        if ($currentName === null || $currentName !== $tv['name']) {
                            throw new ToolError('missing_tv', 'A TV from this version no longer exists');
                        }
                    }
                }
                if ($dry) {
                    return ['applied' => false,'operation_id' => $args['operation_id'],'resource_id' => $id,'fields' => $fields,'tv_values' => (object)$tvValues,'restoring_tv_overrides' => $replaceTvs !== null];
                }
                $resource = $id ? SiteContent::withTrashed()->findOrFail($id) : new SiteContent();
                foreach ($fields as $key => $value) {
                    if (in_array($key, self::SNAPSHOT_FIELDS, true)) {
                        $resource->setAttribute($key, $value);
                    }
                }
                $resource->editedon = time();
                $resource->editedby = $this->principal->userId;
                if (!$id) {
                    $resource->createdby = $this->principal->userId;
                    $resource->createdon = time();
                }
                if (!$resource->save()) {
                    throw new ToolError('save_rejected', 'CMS rejected the resource save');
                }
                $id = (int)$resource->id;
                if ($before === null && (int)$fields['parent']) {
                    $parentRow = DB::table('site_content')->where('id', $fields['parent'])->first();
                    DB::table('site_content')->where('id', $id)->update(['privatemgr' => (int)$parentRow->privatemgr,'privateweb' => (int)$parentRow->privateweb]);
                    foreach (DB::table('document_groups')->where('document', $fields['parent'])->get(['document_group']) as $group) {
                        DB::table('document_groups')->insert(['document' => $id,'document_group' => $group->document_group]);
                    }
                }
                if ($replaceTvs !== null) {
                    DB::table('site_tmplvar_contentvalues')->where('contentid', $id)->delete();
                    foreach ($replaceTvs as $tv) {
                        DB::table('site_tmplvar_contentvalues')->insert(['contentid' => $id,'tmplvarid' => $tv['id'],'value' => $tv['value']]);
                    }
                }
                foreach ($tvValues as $name => $value) {
                    $tv = $this->findTv((int)$fields['template'], $name);
                    DB::table('site_tmplvar_contentvalues')->updateOrInsert(['contentid' => $id,'tmplvarid' => $tv->id], ['value' => $value]);
                }
                $after = $this->snapshot($id);
                $changeId = DB::table('mcp_changes')->insertGetId(['resource_id' => $id,'user_id' => $this->principal->userId,'tool' => $tool,'operation_id' => $args['operation_id'],'before' => $before ? json_encode($before, JSON_THROW_ON_ERROR) : null,'after' => json_encode($after, JSON_THROW_ON_ERROR),'created_at' => date('Y-m-d H:i:s')]);
                $result = ['applied' => true,'operation_id' => $args['operation_id'],'change_id' => $changeId,'resource' => ['id' => $id,'pagetitle' => $after['fields']['pagetitle'],'published' => (bool)$after['fields']['published'],'deleted' => (bool)$after['fields']['deleted'],'version' => $this->hash($after)]];
                DB::table('mcp_operations')->where('user_id', $this->principal->userId)->where('operation_id', $args['operation_id'])->update(['result' => json_encode($result, JSON_THROW_ON_ERROR)]);
                return $result;
            });
        } catch (\Illuminate\Database\QueryException $e) {
            // A concurrent identical operation may have committed while our insert waited.
            $row = DB::table('mcp_operations')->where('user_id', $this->principal->userId)->where('operation_id', $args['operation_id'])->first();
            if ($row && hash_equals($row->request_hash, $hash)) {
                return $this->operation($args['operation_id']);
            }
            throw new ToolError('database_error', 'Mutation failed and transaction was rolled back; retry with the same operation_id');
        }
        if (!$dry) {
            try {
                evo()->clearCache('full');
            } catch (\Throwable $e) {
                $result['warning'] = 'Changes committed, but cache refresh failed. Clear CMS cache in the manager.';
            }
        }
        return $result;
    }

    private function validateFields(?int $id, array $fields): void
    {
        if (!trim((string)$fields['pagetitle'])) {
            throw new ToolError('invalid_fields', 'pagetitle cannot be empty');
        }
        $template = (int)$fields['template'];
        if ($template && !DB::table('site_templates')->where('id', $template)->exists()) {
            throw new ToolError('missing_template', 'Template does not exist');
        }
        $parent = (int)$fields['parent'];
        $oldParent = $id === null ? null : DB::table('site_content')->where('id', $id)->value('parent');
        if ($oldParent === null || $parent !== (int)$oldParent) {
            $this->principal->parent($parent);
        }
        $seen = $id ? [$id => true] : [];
        while ($parent) {
            if (isset($seen[$parent]) || count($seen) > 1000) {
                throw new ToolError('invalid_parent', 'Parent would create a cycle');
            }$seen[$parent] = true;
            $row = DB::table('site_content')->where('id', $parent)->where('deleted', 0)->lockForUpdate()->first();
            if (!$row) {
                throw new ToolError('invalid_parent', 'Parent is missing or deleted');
            }$parent = (int)$row->parent;
        }
        $alias = (string)$fields['alias'];
        if (preg_match('~[\\\\/\x00-\x1F?#]~u', $alias) || in_array($alias, ['.','..'], true)) {
            throw new ToolError('invalid_alias', 'Alias cannot contain path separators, control characters, query or fragment');
        }
        if ($alias !== '') {
            $q = DB::table('site_content')->where('alias', $alias)->where('id', '<>', $id ?? 0);
            if (evo()->getConfig('use_alias_path', 0)) {
                $q->where('parent', (int)$fields['parent']);
            }
            if (!evo()->getConfig('allow_duplicate_alias', 0) && $q->exists()) {
                throw new ToolError('alias_conflict', 'Alias is already used by another resource');
            }
        }
    }

    private function checkContentTags(string $value): void
    {
        // Content goes through the Evolution parser on a later request.
        foreach (['[[', '[!', '[(', '[*', '[+', '{{', '<?', '<@'] as $opening) {
            if (str_contains($value, $opening)) {
                throw new ToolError('active_content', 'Edit dynamic Evolution markup in the manager. MCP accepts text, HTML and resource links.');
            }
        }
    }

    private function checkTvValue(string $value): void
    {
        $this->checkContentTags($value);
        // Evolution interprets these prefixes on a subsequent render or manager edit.
        if (preg_match('/^@(?:@?EVAL|SELECT|FILE|DIRECTORY|DOCUMENT|CHUNK|INHERIT)/i', ltrim($value))) {
            throw new ToolError('invalid_tv', 'MCP accepts literal TV values. Configure Evolution bindings in the manager.');
        }
    }

    private function findTv(int $template, string $name): object
    {
        foreach ($this->templateTvs($template) as $tv) {
            if ($tv->name === $name) {
                return $tv;
            }
        }
        throw new ToolError('invalid_tv', 'TV is missing or not bound to the selected template: '.$name);
    }

    private function checkRestoreTvs(array $snapshot): void
    {
        if ((int)$_SESSION['mgrRole'] === 1) {
            return;
        }
        foreach ($snapshot['tvs'] as $tv) {
            if (!DB::table('site_tmplvars')->where('id', $tv['id'])->exists()) {
                throw new ToolError('access_denied', 'Version contains a TV that no longer exists');
            }
            $restricted = DB::table('site_tmplvar_access')->where('tmplvarid', $tv['id'])->exists();
            $allowed = DB::table('site_tmplvar_access')->where('tmplvarid', $tv['id'])->whereIn('documentgroup', $_SESSION['mgrDocgroups'])->exists();
            if ($restricted && !$allowed) {
                throw new ToolError('access_denied', 'Version contains TV overrides outside your current permissions');
            }
        }
    }

    private function sortKeys(array &$value): void
    {
        ksort($value);
        foreach ($value as &$item) {
            if ($item instanceof \stdClass) {
                $item = (array)$item;
            }if (is_array($item)) {
                $this->sortKeys($item);
            }
        }
    }
}
