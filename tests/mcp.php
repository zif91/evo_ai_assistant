<?php

require __DIR__.'/../packages/evolution-mcp/bootstrap.php';
use EvolutionCMS\Mcp\{Principal,Content,Protocol,Installer as McpInstaller};
use Illuminate\Support\Facades\DB;

foreach (['user_roles','member_groups','membergroup_access','document_groups','site_tmplvar_access'] as $table) {
    if (!DB::getSchemaBuilder()->hasTable($table)) {
        (require $source.'/install/stubs/migrations/2018_06_29_182342_create_'.$table.'_table.php')->up();
    }
}
DB::table('user_roles')->insertOrIgnore(['id' => 1,'name' => 'Administrator']);
DB::table('user_roles')->insertOrIgnore(['id' => 2,'name' => 'MCP editor','edit_document' => 1,'view_unpublished' => 1,'new_document' => 1,'save_document' => 1,'publish_document' => 0,'delete_document' => 1]);
(new McpInstaller())->install();
(new McpInstaller())->install();
check(DB::getSchemaBuilder()->hasTable('mcp_changes') && DB::getSchemaBuilder()->hasTable('mcp_operations'), 'MCP installation is independent and idempotent');
$principal = new Principal(1, Principal::SCOPES);
$mcp = new Protocol($principal, new Content($principal));
function mcpRpc(Protocol $server, string $method, array $params = [], bool $modern = true, int $id = 1): array
{
    if ($modern) {
        $params['_meta'] = ['io.modelcontextprotocol/protocolVersion' => '2026-07-28','io.modelcontextprotocol/clientCapabilities' => (object)[],'io.modelcontextprotocol/clientInfo' => ['name' => 'test','version' => '1.0']];
    }
    return $server->handle(json_encode(['jsonrpc' => '2.0','id' => $id,'method' => $method,'params' => (object)$params], JSON_THROW_ON_ERROR));
}
function mcpCall(Protocol $server, string $name, array $args = []): array
{
    return mcpRpc($server, 'tools/call', ['name' => $name,'arguments' => (object)$args]);
}
function mcpData(array $reply): array
{
    if (!empty($reply['result']['isError']) || isset($reply['error'])) {
        throw new RuntimeException(json_encode($reply));
    }return (array)$reply['result']['structuredContent']['data'];
}
$discovery = mcpRpc($mcp, 'server/discover');
check($discovery['result']['resultType'] === 'complete' && in_array('2026-07-28', $discovery['result']['supportedVersions']), 'MCP modern discovery is stateless');
check(mcpRpc($mcp, 'tools/list', [], false)['error']['code'] === -32600, 'legacy MCP rejects tools before initialization');
$legacy = mcpRpc($mcp, 'initialize', ['protocolVersion' => '2025-06-18','capabilities' => (object)[]], false);
check($legacy['result']['protocolVersion'] === '2025-06-18', 'MCP negotiates legacy SDK protocol');
check($mcp->handle('{"jsonrpc":"2.0","method":"notifications/initialized"}') === null, 'MCP initialized notification has no response');
check(count(mcpRpc($mcp, 'tools/list', [], false)['result']['tools']) === 15, 'legacy initialized SDK can discover all granted tools');
check($mcp->handle('{"jsonrpc":"2.0","method":"tools/call","params":{"name":"evo_create_resource"}}') === null, 'notification cannot trigger a mutation');
check($mcp->handle('[')['error']['code'] === -32700 && $mcp->handle('[]')['error']['code'] === -32600, 'MCP distinguishes parse errors and unsupported batch');
check(mcpRpc($mcp, 'not/a/method')['error']['code'] === -32601, 'MCP unknown method has JSON-RPC method-not-found error');
$bad = mcpRpc($mcp, 'ping', ['_meta' => []]);
$unsupported = $mcp->handle('{"jsonrpc":"2.0","id":1,"method":"ping","params":{"_meta":{"io.modelcontextprotocol/protocolVersion":"1900-01-01"}}}');
check($unsupported['error']['code'] === -32022 && isset($unsupported['error']['data']['supported']), 'modern MCP unsupported version lists supported versions');
check(mcpCall($mcp, 'evo_get_resource', ['id' => '1'])['error']['code'] === -32602 && mcpCall($mcp, 'evo_site_info', ['admin' => true])['error']['code'] === -32602, 'MCP rejects wrong argument types and unknown fields');
$readonly = new Protocol(new Principal(1), new Content(new Principal(1)));
check(count(mcpRpc($readonly, 'tools/list')['result']['tools']) === 8, 'MCP discovers only tools enabled by scopes');
check(mcpCall($readonly, 'evo_create_resource', ['operation_id' => 'read-only-denied','fields' => (object)['parent' => 0,'pagetitle' => 'Forbidden']])['result']['structuredContent']['error']['code'] === 'access_denied', 'hidden write tools cannot be invoked by name');
$before = DB::table('site_content')->count();
$create = ['operation_id' => 'create-mcp-fixture','fields' => (object)['parent' => 0,'pagetitle' => 'MCP draft','alias' => 'mcp-draft','content' => '<p>ФИКУС 457</p>','template' => $template->id],'tv_values' => (object)['price' => '0']];
$created = mcpData(mcpCall($mcp, 'evo_create_resource', $create));
$id = $created['resource']['id'];
check(DB::table('site_content')->count() === $before + 1 && !$created['resource']['published'], 'MCP creates actual native Evolution draft');
$again = mcpData(mcpCall(new Protocol($principal, new Content($principal)), 'evo_create_resource', $create));
check($again === $created && DB::table('site_content')->count() === $before + 1, 'MCP retry across server processes returns the same committed resource');
$changed = $create;
$changed['fields'] = clone $create['fields'];
$changed['fields']->pagetitle = 'Other';
check(mcpCall($mcp, 'evo_create_resource', $changed)['result']['structuredContent']['error']['code'] === 'operation_conflict', 'MCP refuses operation ID reuse with different arguments');
$read = mcpData(mcpCall($mcp, 'evo_get_resource', ['id' => $id,'content_limit' => 5]));
check($read['content']['next_offset'] === 5 && $read['tv_values']->price['value'] === '0', 'MCP chunks content and preserves zero TV values');
$revision = $read['version'];
$base = ['id' => $id,'expected_version' => $revision,'operation_id' => 'edit-mcp-fixture','fields' => (object)['pagetitle' => 'Updated draft']];
$dry = $base;
$dry['operation_id'] = 'dry-run-fixture-1';
$dry['dry_run'] = true;
$plan = mcpData(mcpCall($mcp, 'evo_update_resource', $dry));
check(!$plan['applied'] && DB::table('site_content')->where('id', $id)->value('pagetitle') === 'MCP draft' && !DB::table('mcp_operations')->where('operation_id', $dry['operation_id'])->exists(), 'MCP dry run validates without CMS or journal writes');
$edited = mcpData(mcpCall($mcp, 'evo_update_resource', $base));
check($edited['resource']['pagetitle'] === 'Updated draft' && $edited['resource']['version'] !== $revision, 'MCP edits native resource with a new revision');
$stale = $base;
$stale['operation_id'] = 'stale-edit-fixture';
check(mcpCall($mcp, 'evo_update_resource', $stale)['result']['structuredContent']['error']['code'] === 'version_conflict', 'MCP rejects concurrent stale edits');
$update = ['id' => $id,'expected_version' => $edited['resource']['version'],'operation_id' => 'reject-tv-fixture','tv_values' => (object)['not-bound' => 'bad']];
check(mcpCall($mcp, 'evo_update_resource', $update)['result']['structuredContent']['error']['code'] === 'invalid_tv' && !DB::table('mcp_operations')->where('operation_id', $update['operation_id'])->exists(), 'failed MCP changes roll back operation reservation');
$publish = ['id' => $id,'expected_version' => $edited['resource']['version'],'operation_id' => 'publish-mcp-fixture'];
$published = mcpData(mcpCall($mcp, 'evo_publish_resource', $publish));
check($published['resource']['published'] && (int)DB::table('site_content')->where('id', $id)->value('publishedby') === 1, 'MCP publishes explicitly and records native author');
$restore = ['id' => $id,'expected_version' => $published['resource']['version'],'operation_id' => 'restore-mcp-fixture','version_id' => $edited['change_id'],'side' => 'before'];
$restored = mcpData(mcpCall($mcp, 'evo_restore_version', $restore));
check($restored['resource']['pagetitle'] === 'MCP draft' && !$restored['resource']['published'], 'MCP version restore recovers content and publication state');
$undo = $restore;
$undo['expected_version'] = $restored['resource']['version'];
$undo['operation_id'] = 'undo-restore-fixture';
$undo['version_id'] = $restored['change_id'];
$undone = mcpData(mcpCall($mcp, 'evo_restore_version', $undo));
check($undone['resource']['pagetitle'] === 'Updated draft' && $undone['resource']['published'], 'MCP restoration is itself undoable');
check(mcpData(mcpCall($mcp, 'evo_get_operation', ['operation_id' => $publish['operation_id']])) === $published, 'MCP operation status recovers a lost mutation response');
$trash = ['id' => $id,'expected_version' => $undone['resource']['version'],'operation_id' => 'trash-mcp-fixture'];
$trashed = mcpData(mcpCall($mcp, 'evo_trash_resource', $trash));
check($trashed['resource']['deleted'] && DB::table('site_content')->where('id', $id)->exists(), 'MCP uses reversible trash, not permanent deletion');
$untrash = ['id' => $id,'expected_version' => $trashed['resource']['version'],'operation_id' => 'untrash-mcp-fixture'];
$untrashed = mcpData(mcpCall($mcp, 'evo_restore_resource', $untrash));
check(!$untrashed['resource']['deleted'] && !$untrashed['resource']['published'], 'MCP restores trashed resource as a draft');
$scope = new Principal(1, Principal::SCOPES, [$id]);
$scoped = new Protocol($scope, new Content($scope));
check(mcpCall($scoped, 'evo_get_resource', ['id' => $child->id])['result']['structuredContent']['error']['code'] === 'access_denied', 'MCP restricts reads to configured roots');
check(mcpCall($scoped, 'evo_get_version', ['id' => $id,'version_id' => $created['change_id'] + 1000])['result']['isError'], 'MCP cannot read a version of another resource');
DB::table('user_attributes')->where('internalKey', 1)->update(['role' => 2]);
$nonadmin = new Protocol($principal, new Content($principal));
check(mcpCall($nonadmin, 'evo_publish_resource', ['id' => $id,'expected_version' => $untrashed['resource']['version'],'operation_id' => 'denied-publish-123'])['result']['structuredContent']['error']['code'] === 'access_denied', 'MCP checks real role permissions even when Evolution CLI grants hasPermission automatically');
DB::table('user_roles')->where('id', 2)->update(['save_document' => 0]);
check(mcpCall($nonadmin, 'evo_update_resource', ['id' => $id,'expected_version' => $untrashed['resource']['version'],'operation_id' => 'revoked-edit-1234','fields' => (object)['pagetitle' => 'Denied']])['result']['structuredContent']['error']['code'] === 'access_denied', 'MCP reloads role permissions before every request');
DB::table('user_attributes')->where('internalKey', 1)->update(['role' => 1,'blocked' => 1]);
check(mcpCall($mcp, 'evo_site_info')['result']['isError'], 'blocked native manager loses MCP access immediately');
DB::table('user_attributes')->where('internalKey', 1)->update(['blocked' => 0]);
$oldSession = $_SESSION;
$oldContext = evo()->getContext();
mcpCall($mcp, 'evo_site_info');
check($_SESSION === $oldSession && evo()->getContext() === $oldContext, 'MCP synthetic manager context never leaks to the browser session');

// Root limits must not prevent editing the root itself when its parent is unchanged.
$rootRead = mcpData(mcpCall($scoped, 'evo_get_resource', ['id' => $id]));
$rootEdit = mcpData(mcpCall($scoped, 'evo_update_resource', ['id' => $id,'expected_version' => $rootRead['version'],'operation_id' => 'edit-scoped-root-123','fields' => (object)['pagetitle' => 'Root can be edited']]));
check($rootEdit['applied'], 'MCP can edit a configured root without gaining access to its parent');
$hiddenTvId = DB::table('site_tmplvars')->insertGetId(['name' => 'mcp_hidden_tv','type' => 'text','caption' => 'Hidden fixture','default_text' => 'default fixture']);
DB::table('site_tmplvar_templates')->insert(['tmplvarid' => $hiddenTvId,'templateid' => $template->id]);
DB::table('site_tmplvar_access')->insert(['tmplvarid' => $hiddenTvId,'documentgroup' => 99]);
$adminRead = mcpData(mcpCall($mcp, 'evo_get_resource', ['id' => $id]));
$withHidden = mcpData(mcpCall($mcp, 'evo_update_resource', ['id' => $id,'expected_version' => $adminRead['version'],'operation_id' => 'write-hidden-tv-123','tv_values' => (object)['mcp_hidden_tv' => 'sensitive fixture']]));
DB::table('user_attributes')->where('internalKey', 1)->update(['role' => 2]);
DB::table('user_roles')->where('id', 2)->update(['save_document' => 1]);
$editorRead = mcpData(mcpCall($mcp, 'evo_get_resource', ['id' => $id]));
check(!isset($editorRead['tv_values']->mcp_hidden_tv), 'MCP does not expose TV values outside manager TV groups');
check(mcpCall($mcp, 'evo_get_version', ['id' => $id,'version_id' => $withHidden['change_id'],'side' => 'after'])['result']['structuredContent']['error']['code'] === 'access_denied', 'MCP history cannot bypass current TV permissions');
$hiddenPatch = ['id' => $id,'expected_version' => $editorRead['version'],'operation_id' => 'deny-hidden-tv-123','tv_values' => (object)['mcp_hidden_tv' => 'attempt']];
check(mcpCall($mcp, 'evo_update_resource', $hiddenPatch)['result']['structuredContent']['error']['code'] === 'invalid_tv', 'MCP cannot write a restricted template-bound TV');
DB::table('user_attributes')->where('internalKey',1)->update(['role' => 1]);
DB::table('site_tmplvars')->where('id',$hiddenTvId)->delete();
$orphanRead=mcpData(mcpCall($mcp,'evo_get_resource',['id'=>$id]));
$orphanSaved=mcpData(mcpCall($mcp,'evo_update_resource',['id'=>$id,'expected_version'=>$orphanRead['version'],'operation_id'=>'capture-orphan-tv-123','fields'=>(object)['pagetitle'=>'Orphan TV fixture']]));
$orphanRestore=mcpCall($mcp,'evo_restore_version',['id'=>$id,'expected_version'=>$orphanSaved['resource']['version'],'operation_id'=>'refuse-orphan-tv-1234','version_id'=>$orphanSaved['change_id']]);
check(($orphanRestore['result']['structuredContent']['error']['code']??'')==='missing_tv','MCP cannot restore an orphan TV even when its captured name was null');

$protectedId = (int)$id;
$rev = mcpData(mcpCall($mcp, 'evo_get_resource', ['id' => $protectedId]))['version'];
$change = ['id' => $protectedId, 'expected_version' => $rev, 'operation_id' => 'system-page-check-0001', 'dry_run' => true];
foreach (['site_start', 'error_page', 'unauthorized_page', 'site_unavailable_page'] as $setting) {
    evo()->settings[$setting] = $protectedId;
    check(mcpCall($mcp, 'evo_trash_resource', $change)['result']['structuredContent']['error']['code'] === 'protected_resource', "MCP protects the $setting resource from trash");
    unset(evo()->settings[$setting]);
}
evo()->settings['site_start'] = $protectedId;
check(mcpCall($mcp, 'evo_unpublish_resource', $change)['result']['structuredContent']['error']['code'] === 'protected_resource', 'MCP keeps the configured homepage published');
unset(evo()->settings['site_start']);
$binding = $change + ['tv_values' => (object)['price' => '@INHERIT']];
check(mcpCall($mcp, 'evo_update_resource', $binding)['result']['structuredContent']['error']['code'] === 'invalid_tv', 'write validation accepts literal TV values only');

$dynamicText = $change + ['fields' => (object)['content' => '[[ExampleSnippet]]']];
check(mcpCall($mcp, 'evo_update_resource', $dynamicText)['result']['structuredContent']['error']['code'] === 'active_content', 'content edits cannot introduce dynamic Evolution tags');
$ordinaryHtml = $change + ['fields' => (object)['content' => '<p><a href="[~1~]">Главная</a></p>']];
check(mcpData(mcpCall($mcp, 'evo_update_resource', $ordinaryHtml))['applied'] === false, 'literal article HTML with a resource link is accepted');

// Permissions apply to a saved revision even after its page has been published.
$publishedForHistory = mcpData(mcpCall($mcp, 'evo_publish_resource', ['id'=>$id, 'expected_version'=>$rev, 'operation_id'=>'publish-for-history-test']));
DB::table('user_attributes')->where('internalKey', 1)->update(['role' => 2]);
DB::table('user_roles')->where('id', 2)->update(['view_unpublished' => 0]);
$history = mcpCall($nonadmin, 'evo_get_version', ['id'=>$id, 'version_id'=>$publishedForHistory['change_id'], 'side'=>'before']);
check($history['result']['structuredContent']['error']['code'] === 'access_denied', 'reading a previous draft requires current permission to see drafts');
DB::table('user_attributes')->where('internalKey', 1)->update(['role' => 1]);
