<?php
require __DIR__ . '/../packages/resource-versions/bootstrap.php';
use EvolutionCMS\ResourceVersions\{History, Installer as VersionsInstaller, ResourceVersionsServiceProvider, Auth};
use Illuminate\Database\Capsule\Manager as DB;
foreach (['OnBeforeDocFormSave','OnDocFormSave','OnDocFormRender'] as $event) DB::table('system_eventnames')->insert(['name' => $event]);
(new VersionsInstaller())->install(); (new VersionsInstaller())->install();
check(DB::table('site_plugins')->where('name','Resource Versions')->count() === 1 && DB::table('site_plugin_events')->where('pluginid',DB::table('site_plugins')->where('name','Resource Versions')->value('id'))->count() === 3, 'version installer idempotently registers native events');
check(str_contains(file_get_contents(EVO_CORE_PATH.'custom/config/app/providers/ResourceVersionsServiceProvider.php'), '/packages/resource-versions/bootstrap.php'), 'version package registers without Composer command');
check(str_contains(file_get_contents(EVO_CORE_PATH.'custom/config/app/providers/AiAssistantServiceProvider.php'), '/packages/ai-assistant/bootstrap.php'), 'AI archive registers without Composer command');
$history = new History();
$doc = $resources->create(['pagetitle'=>'Version A','alias'=>'history-test','template'=>$template->id,'content'=>'<p>Before</p>']);
$resources->updateTv($doc->id,'price','0');
$vA = $history->capture($doc->id,'before_save');
check($vA && $history->capture($doc->id,'before_save') === null, 'identical consecutive snapshots are deduplicated');
$resources->update($doc->id,['pagetitle'=>'Version B','content'=>'<p>After</p>']);
$resources->updateTv($doc->id,'price','100');
$vB = $history->capture($doc->id,'saved');
$hash = $history->hash($history->snapshot($doc->id));
$history->restore($doc->id,$vA,$hash);
check($resources->get($doc->id)['pagetitle'] === 'Version A' && $resources->getTvValues($doc->id)['price']['value'] === '0', 'restore recovers resource and zero TV value together');
check(DB::table('resource_versions')->where('resource_id',$doc->id)->count() === 3, 'restoration preserves previous state and records restored snapshot');
$history->restore($doc->id,$vB,$history->hash($history->snapshot($doc->id)));
check($resources->get($doc->id)['pagetitle'] === 'Version B', 'restoration can itself be undone');
$conflict = false;
try { $history->restore($doc->id,$vA,str_repeat('0',64)); } catch (RuntimeException $e) { $conflict = true; }
check($conflict && $resources->get($doc->id)['pagetitle'] === 'Version B', 'stale editor cannot overwrite a newer state');
$wrong = false;
try { $history->restore($child->id,$vA,$history->hash($history->snapshot($child->id))); } catch (RuntimeException $e) { $wrong = true; }
check($wrong, 'cannot restore another resource version');
$none = $resources->create(['pagetitle'=>'No overrides','template'=>$template->id]);
$emptyVersion = $history->capture($none->id,'saved');
$resources->updateTv($none->id,'price','23');
$history->restore($none->id,$emptyVersion,$history->hash($history->snapshot($none->id)));
check(!DB::table('site_tmplvar_contentvalues')->where('contentid',$none->id)->exists(), 'restore preserves absence of TV override');
$originalName = DB::table('site_tmplvars')->where('id',$tv->id)->value('name');
DB::table('site_tmplvars')->where('id',$tv->id)->update(['name'=>'replaced']);
$rejected = false;
try { $history->restore($doc->id,$vA,$history->hash($history->snapshot($doc->id))); } catch (RuntimeException $e) { $rejected = true; }
check($rejected && $resources->get($doc->id)['pagetitle'] === 'Version B', 'missing/replaced TV rejects restore before changing content');
DB::table('site_tmplvars')->where('id',$tv->id)->update(['name'=>$originalName]);
(new ResourceVersionsServiceProvider($app))->boot();
$observed = $resources->create(['pagetitle'=>'Observed A','template'=>$template->id]);
$resources->update($observed->id,['pagetitle'=>'Observed B']);
$resources->updateTv($observed->id,'price','8');
check(DB::table('resource_versions')->where('resource_id',$observed->id)->count() === 3, 'native model saves and TV writes are versioned');
History::$formSaving = true;
$resources->update($observed->id,['pagetitle'=>'Grouped']);
$resources->updateTv($observed->id,'price','9');
History::$formSaving = false;
$history->capture($observed->id,'saved');
check(DB::table('resource_versions')->where('resource_id',$observed->id)->count() === 4, 'manager form groups field and TV changes into one new snapshot');
// Actual upstream user tables, including current-name migrations.
(require $source.'/install/stubs/migrations/2018_06_29_182342_create_manager_users_table.php')->up();
(require $source.'/install/stubs/migrations/2018_06_29_182342_create_user_attributes_table.php')->up();
// Core 3.1.31 starts with manager_users; runtime User model uses the later users table.
if (!DB::schema()->hasTable('users')) DB::schema()->rename('manager_users','users');
DB::table('users')->insert(['id'=>1,'username'=>'fixture-admin','password'=>'fixture']);
DB::table('user_attributes')->insert(['internalKey'=>1,'role'=>1]);
$auth = new Auth();
$r = Illuminate\Http\Request::create('/resource-versions/1/restore','POST');
check($auth->handle($r,fn()=>response('ok'))->getStatusCode() === 403, 'version restoration rejects missing CSRF');
$r->request->set('_rv_token', EvolutionCMS\ResourceVersions\Access::token());
check($auth->handle($r,fn()=>response('ok'))->getStatusCode() === 200, 'version API accepts authorized manager with CSRF');
DB::table('user_attributes')->where('internalKey',1)->update(['blocked'=>1]);
check($auth->handle($r,fn()=>response('ok'))->getStatusCode() === 403, 'blocked manager cannot preview or restore versions');
DB::table('user_attributes')->where('internalKey',1)->update(['blocked'=>0]);
$controller = new EvolutionCMS\ResourceVersions\Controller();
$html = $controller->index(Illuminate\Http\Request::create('/resource-versions/'.$doc->id,'GET',['version'=>$vA]),$doc->id)->getContent();
check(str_contains($html,'sandbox=""') && str_contains($html,'default-src') && str_contains($html,'Восстановить версию'), 'version preview is sandboxed and exposes restore form');

$session = $_SESSION; $_SESSION = [];
check($auth->handle(Illuminate\Http\Request::create('/resource-versions/1'),fn()=>response('ok'))->getStatusCode() === 403, 'anonymous visitor cannot read historical content');
$_SESSION = $session;
$private = $resources->create(['pagetitle'=>'Private history']);
DB::table('site_content')->where('id',$private->id)->update(['privatemgr'=>1]);
$_SESSION['mgrRole']=2; evo()->settings['use_udperms']=1;
check($controller->index(Illuminate\Http\Request::create('/resource-versions/'.$private->id),$private->id)->getStatusCode() === 403, 'resource-group ACL protects history previews');
$_SESSION['mgrRole']=1; evo()->settings['use_udperms']=0;
$resources->publish($doc->id); $publishedVersion = $history->capture($doc->id,'published') ?: DB::table('resource_versions')->where('resource_id',$doc->id)->max('id');
$resources->unpublish($doc->id); evo()->denied=['publish_document'];
$deniedPublication=false;
try { $history->restore($doc->id,$publishedVersion,$history->hash($history->snapshot($doc->id))); } catch (RuntimeException $e) { $deniedPublication=true; }
check($deniedPublication && !$resources->get($doc->id)['published'], 'restore cannot bypass publishing permission');
evo()->denied=[];
