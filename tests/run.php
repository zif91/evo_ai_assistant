<?php
/** Integration suite: real Evolution 3.1.31 models, Illuminate 8, SQLite. */
// Evolution 3.1.31 also excludes vendor PHP 8.4 deprecations.
error_reporting(E_ALL & ~E_DEPRECATED);
require __DIR__ . '/../vendor/autoload.php';

use EvolutionCMS\AiAssistant\Services\{AiService, CheckpointService, Installer, ModelCatalog, ResourceService, TemplateService, TvService};
use EvolutionCMS\AiAssistant\Support\ManagerSecurity;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Facades\{Facade, Http};
use Illuminate\Http\Client\Factory;

$source = getenv('EVO_SOURCE');
if (!$source || !is_file($source . '/core/src/Models/SiteContent.php')) {
    fwrite(STDERR, "Set EVO_SOURCE to a checkout of evocms-community/evolution 3.1.31.\n");
    exit(1);
}
spl_autoload_register(function ($class) use ($source) {
    $prefix = 'EvolutionCMS\\';
    if (str_starts_with($class, $prefix)) {
        $path = $source . '/core/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($path)) require_once $path;
    }
});
$testRoot = sys_get_temp_dir() . '/evo-ai-tests-' . getmypid();
mkdir($testRoot . '/views', 0755, true);
mkdir($testRoot . '/storage', 0755, true);
define('MODX_BASE_PATH', $testRoot . '/');
define('EVO_CORE_PATH', $testRoot . '/core/');
define('MODX_SITE_URL', 'https://example.test/subdir/');
define('IN_MANAGER_MODE', true);
function public_path($path = '') { return MODX_BASE_PATH . $path; }
function resource_path($path = '') { return MODX_BASE_PATH . $path; }
function storage_path($path = '') { return MODX_BASE_PATH . 'storage/' . $path; }
function env($key, $default = null) { return $default; }
function app($key = null) { return $key === null ? Container::getInstance() : Container::getInstance()->make($key); }
function config($key = null, $default = null) { return app('config')->get($key, $default); }
function evo() { return $GLOBALS['evoFixture']; }
function evolutionCMS() { return evo(); }
function response($content = null, $status = 200) {
    if ($content !== null) return new Illuminate\Http\Response($content, $status);
    return new class { public function json($data, $status = 200) { return new Illuminate\Http\JsonResponse($data, $status); } };
}
$GLOBALS['evoFixture'] = new class {
    public int $clears = 0;
    public array $settings = [];
    public array $denied = [];
    private string $context = 'web';
    public function getContext() { return $this->context; }
    public function setContext($context) { $this->context = $context; }
    public function getLoginUserID($context = '') { return ($context ?: $this->context) === 'mgr' ? 1 : 0; }
    public function getConfig($key, $default = null) { return $this->settings[$key] ?? $default; }
    public function clearCache($type) { $this->clears++; }
    public function hasPermission($permission, $context = '') { return $context === 'mgr' && !in_array($permission, $this->denied, true); }
    public function normalizeFormat() { return 'Y-m-d H:i:s'; }
};
$app = new Container();
Container::setInstance($app);
Facade::setFacadeApplication($app);
$app->instance('config', new Illuminate\Config\Repository());
$app->instance(Factory::class, new Factory());
$app->instance('files', new Illuminate\Filesystem\Filesystem());
$app->instance('log', new Psr\Log\NullLogger());
$db = new Capsule($app);
$db->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 'evo_']);
$db->setEventDispatcher(new Illuminate\Events\Dispatcher($app));
$db->setAsGlobal();
$db->bootEloquent();
$app->instance('db', $db->getDatabaseManager());
$app->bind('db.schema', fn() => $db->schema());
$_SESSION = ['mgrValidated' => 1, 'mgrInternalKey' => 1, 'mgrRole' => 1];
$checks = 0;
function check($condition, $message) {
    global $checks;
    if (!$condition) throw new RuntimeException($message);
    $checks++;
    echo "PASS $message\n";
}
class_alias(Illuminate\Support\Facades\Schema::class, 'Schema');
class_alias(Illuminate\Support\Facades\DB::class, 'DB');
// Use upstream table definitions, including real defaults, primary keys,
// unique indexes and closure-table layout, rather than simplified fixtures.
foreach (['system_settings', 'site_plugins', 'site_modules', 'system_eventnames',
    'site_plugin_events', 'site_templates', 'site_tmplvars', 'site_tmplvar_templates',
    'site_tmplvar_contentvalues', 'site_content'] as $table) {
    $migration = require $source . '/install/stubs/migrations/2018_06_29_182342_create_' . $table . '_table.php';
    $migration->up();
}
(require $source . '/install/stubs/migrations/2020_09_12_110820_create_site_content_closure.php')->up();
(require $source.'/install/stubs/migrations/2018_06_29_182342_create_manager_users_table.php')->up();
(require $source.'/install/stubs/migrations/2018_06_29_182342_create_user_attributes_table.php')->up();
if (!Capsule::schema()->hasTable('users')) Capsule::schema()->rename('manager_users','users');
Capsule::table('users')->insert(['id'=>1,'username'=>'fixture-admin','password'=>'fixture']);
Capsule::table('user_attributes')->insert(['internalKey'=>1,'role'=>1]);
Capsule::table('system_eventnames')->insert(['name' => 'OnManagerMainFrameHeaderHTMLBlock']);
(new Installer())->install();
Capsule::table('system_settings')->where('setting_name', 'ai_assistant_api_key')->update(['setting_value' => 'secret-fixture']);
(new Installer())->install();
check(Capsule::table('site_plugins')->count() === 1 && Capsule::table('site_modules')->count() === 1, 'installer is idempotent');
check(Capsule::table('system_settings')->where('setting_name', 'ai_assistant_api_key')->value('setting_value') === 'secret-fixture', 'upgrade preserves API key');
check(Capsule::schema()->hasTable('ai_assistant_checkpoints'), 'installer creates model checkpoint table');
check(is_file(public_path('assets/ai-assistant/js/panel.js')), 'installer publishes assets');
$cp = new CheckpointService();
$templates = new TemplateService($cp);
$tvs = new TvService($cp);
$resources = new ResourceService($cp);
$template = $templates->create(['templatename' => 'Product']);
$tv = $tvs->create(['name' => 'price', 'templates' => [$template->id]]);
check($template->fresh()->tvs->count() === 1, 'TV creation with template bindings');
$parent = $resources->create(['pagetitle' => 'Products', 'isfolder' => 1]);
$child = $resources->create(['pagetitle' => 'Product 1', 'parent' => $parent->id, 'template' => $template->id]);
check($child->parent === $parent->id, 'creates nested resources using Evolution models');
$resources->update($child->id, ['pagetitle' => 'Changed']);
$checkpoint = EvolutionCMS\AiAssistant\Models\Checkpoint::latest('id')->first();
check($cp->rollback($checkpoint) && $resources->get($child->id)['pagetitle'] === 'Product 1', 'resource checkpoint rollback');
$resources->updateTv($child->id, 'price', '0');
check($resources->getTvValues($child->id)['price']['value'] === '0', 'TV accepts zero value');
$checkpoint = EvolutionCMS\AiAssistant\Models\Checkpoint::latest('id')->first();
check($cp->rollback($checkpoint) && Capsule::table('site_tmplvar_contentvalues')->count() === 0, 'TV rollback restores absence of override');
check($resources->publish($child->id)->published === 1 && $resources->unpublish($child->id)->published === 0, 'publish and unpublish');
file_put_contents(MODX_BASE_PATH . 'views/product.blade.php', 'Before');
$template->templatealias = 'product'; $template->save();
check($templates->updateBladeTemplate($template->id, 'After'), 'Blade update');
$checkpoint = EvolutionCMS\AiAssistant\Models\Checkpoint::latest('id')->first();
check($cp->rollback($checkpoint) && file_get_contents(MODX_BASE_PATH . 'views/product.blade.php') === 'Before', 'Blade rollback restores file');
$reflection = new ReflectionMethod(TemplateService::class, 'resolveViewPath'); $reflection->setAccessible(true);
check($reflection->invoke($templates, '../outside') === null, 'rejects template traversal');
check(!ManagerSecurity::validToken('wrong') && ManagerSecurity::validToken(ManagerSecurity::token()), 'CSRF tokens');
$middleware = new EvolutionCMS\AiAssistant\Http\Middleware\AiAssistantAuth();
$next = fn() => response('ok');
$request = Illuminate\Http\Request::create('/ai-assistant/api/chat', 'POST');
check($middleware->handle($request, $next)->getStatusCode() === 403, 'rejects mutation without CSRF');
$request->headers->set('X-AI-CSRF-Token', ManagerSecurity::token());
check($middleware->handle($request, $next)->getStatusCode() === 200, 'accepts admin with CSRF');
check($middleware->handle($request, function () use ($resources) {
    $resource = $resources->create(['pagetitle' => 'Manager author fixture']);
    return response((string) $resource->createdby);
})->getContent() === '1' && evo()->getContext() === 'web', 'manager context covers native model author events and restores frontend');
$_SESSION['mgrRole'] = 2;
check($middleware->handle($request, $next)->getStatusCode() === 403, 'rejects non-admin manager');
$_SESSION['mgrRole'] = 1;
$catalog = ModelCatalog::normalize([
 ['id' => 'valid/model', 'supported_parameters' => ['tools'], 'architecture' => ['output_modalities' => ['text']], 'pricing' => ['prompt' => '0.000001', 'completion' => '0.000002']],
 ['id' => 'no/tools', 'supported_parameters' => []],
]);
check(count($catalog) === 1 && $catalog[0]['prompt_per_million'] === 1.0, 'catalog filters tools and converts prices');
$config = require __DIR__ . '/../config/ai-assistant.php';
$config['providers']['openai']['api_key'] = 'fixture';
$config['providers']['anthropic']['api_key'] = 'fixture';
$tool = ['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'get_resource', 'arguments' => '{"id":1}']];
$sequence = Http::sequence()->push(['choices' => [['message' => ['role' => 'assistant', 'content' => null, 'tool_calls' => [$tool], 'reasoning_details' => [['type' => 'reasoning.text', 'text' => 'fixture']]]]]])->push(['choices' => [['message' => ['role' => 'assistant', 'content' => 'Done']]]]);
Http::fake(['*' => $sequence]);
$ai = new AiService($config); $ai->setToolExecutor(fn() => ['success' => true, 'data' => ['id' => 1]]);
$result = $ai->chat('Get page');
check($result['success'] && count($result['actions']) === 1, 'OpenRouter multi-turn tool loop');
check(count(Http::recorded(fn($r) => isset($r['messages'][2]['reasoning_details']) && ($r['messages'][3]['tool_call_id'] ?? '') === 'call_1')) === 1, 'OpenRouter request metadata');
$config['provider'] = 'anthropic';
Http::swap(new Factory());
Http::fake(['*' => Http::sequence()->push(['content' => [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'get_resource', 'input' => ['id' => 1]]]])->push(['content' => [['type' => 'text', 'text' => 'Done']]])]);
$ai = new AiService($config); $ai->setToolExecutor(fn() => ['success' => true]);
check($ai->chat('Get page')['success'], 'Anthropic multi-turn tool loop');
check(count(Http::recorded(fn($r) => ($r['messages'][2]['role'] ?? '') === 'user' && ($r['messages'][2]['content'][0]['type'] ?? '') === 'tool_result')) === 1, 'Anthropic request blocks');
// A complete article can need a resource update and more than 15 TV writes.
$articleConfig = require __DIR__ . '/../config/ai-assistant.php';
$articleConfig['providers']['openai']['api_key'] = 'fixture';
Http::swap(new Factory());
$articleSequence = Http::sequence();
for ($step = 0; $step < 18; $step++) {
    $articleTool = ['id' => 'article_' . $step, 'type' => 'function', 'function' => ['name' => 'update_tv', 'arguments' => '{"resource_id":1,"tv_name":"fixture","value":"text"}']];
    $articleSequence->push(['choices' => [['message' => ['role' => 'assistant', 'content' => null, 'tool_calls' => [$articleTool]]]]]);
}
$articleSequence->push(['choices' => [['message' => ['role' => 'assistant', 'content' => 'Article ready']]]]);
Http::fake(['*' => $articleSequence]);
$articleAi = new AiService($articleConfig);
$articleAi->setToolExecutor(fn() => ['success' => true]);
$articleResult = $articleAi->chat('Create a complete article with SEO and TV fields');
check($articleResult['success'] && count($articleResult['actions']) === 18, 'default budget completes article-sized tool workflow');
$config['provider'] = 'openai'; $config['max_iterations'] = 1;
Http::swap(new Factory());
Http::fake(['*' => Http::response(['choices' => [['message' => ['tool_calls' => [$tool]]]]])]);
$ai = new AiService($config); $ai->setToolExecutor(fn() => ['success' => true]);
$result = $ai->chat('Loop');
check(!$result['success'] && count($result['actions']) === 1, 'iteration cap reports partial work');
$tool['function']['arguments'] = '{broken';
Http::swap(new Factory()); Http::fake(['*' => Http::response(['choices' => [['message' => ['tool_calls' => [$tool]]]]])]);
$called = false; $ai = new AiService($config); $ai->setToolExecutor(function () use (&$called) { $called = true; return []; });
check(!$ai->chat('Broken')['success'] && !$called, 'invalid tool JSON never executes actions');
Http::swap(new Factory()); Http::fake(['*' => Http::response(['error' => ['message' => 'provider failed']])]);
check(!(new AiService($config))->chat('Error')['success'], 'HTTP 200 provider error is not success');
$controller = new EvolutionCMS\AiAssistant\Controllers\ApiController();
check($controller->status()->getStatusCode() === 200, 'status endpoint initializes its services');
check($controller->listTemplates()->getStatusCode() === 200, 'direct endpoint initializes its services');
check($controller->status()->getData(true)['data']['user']['id'] === 1 && $controller->status()->getData(true)['data']['user']['permissions']['save_document'], 'HTTP API checks manager context and attributes manager user');
check($controller->createTv(Illuminate\Http\Request::create('/tv', 'POST', ['name' => 'context_test']))->getStatusCode() === 200, 'direct TV creation uses manager permissions');
check(is_subclass_of(EvolutionCMS\AiAssistant\AiAssistantServiceProvider::class, EvolutionCMS\ServiceProvider::class), 'provider loads with upstream base class');
// Render the actual Blade panel through Illuminate's view engine.
$files = $app['files'];
$compiler = new Illuminate\View\Compilers\BladeCompiler($files, $testRoot . '/storage');
$resolver = new Illuminate\View\Engines\EngineResolver();
$resolver->register('blade', fn() => new Illuminate\View\Engines\CompilerEngine($compiler, $files));
$finder = new Illuminate\View\FileViewFinder($files, [__DIR__ . '/../views']);
$view = new Illuminate\View\Factory($resolver, $finder, new Illuminate\Events\Dispatcher($app));
$view->setContainer($app); $app->instance('view', $view);
$view->addNamespace('ai-assistant', __DIR__ . '/../views');
function view($name, $data = []) { return app('view')->make($name, $data); }
// Evolution's url() resolves document IDs, unlike Laravel's path helper.
function url(int $id, string $alias = '', string $args = '', string $scheme = '') { return MODX_SITE_URL . $id; }
function config_path($path) { return MODX_BASE_PATH . 'core/custom/config/' . $path; }
$panel = (new EvolutionCMS\AiAssistant\Controllers\PanelController())->index()->getContent();
check(str_contains($panel, 'ai-messages') && str_contains($panel, 'csrfToken') && str_contains($panel, '/subdir/assets/ai-assistant/js/panel.js'), 'renders real Blade panel with CSRF and subdirectory URLs');
// Register all package routes and boot against the real Evolution provider base.
$router = new Illuminate\Routing\Router(new Illuminate\Events\Dispatcher($app), $app);
$app->instance('router', $router);
$app->instance('translator', new Illuminate\Translation\Translator(new Illuminate\Translation\ArrayLoader(), 'en'));
(new EvolutionCMS\AiAssistant\AiAssistantServiceProvider($app))->boot();
check(count($router->getRoutes()) >= 30, 'provider boots and registers full API routes');
check(EvolutionCMS\AiAssistant\Support\ActionPolicy::allowed('update_resource', ['edit_resources' => false]) === false, 'disabled action policy');
Http::swap(new Factory());
Http::fake(['*' => Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => 'Done']]]])]);
$config['actions']['search_resources'] = false;
(new AiService($config))->chat('Hello');
check(count(Http::recorded(fn($r) => !in_array('get_resource', array_column(array_column($r['tools'], 'function'), 'name'), true))) === 1, 'disabled tools omitted from provider request');
// The manager requires its own CSRF field before the module can process POST.
function csrf_field() { return new Illuminate\Support\HtmlString('<input type="hidden" name="_token" value="native-test-token">'); }
$_SERVER['REQUEST_METHOD'] = 'GET';
ob_start(); include __DIR__ . '/../assets/modules/ai_assistant_settings.php'; $moduleHtml = ob_get_clean();
check(str_contains($moduleHtml, 'Cron-воркер не обнаружен') && str_contains($moduleHtml, 'docs/worker.md'), 'settings warn about timeouts and link to worker instructions');
check(str_contains($moduleHtml, 'name="_token"') && str_contains($moduleHtml, 'name="_ai_token"') && !str_contains($moduleHtml, 'secret-fixture'), 'manager settings include native and assistant CSRF without exposing key');
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = ['_ai_token' => ManagerSecurity::token(), 'save' => '1', 'provider' => 'openai', 'api_url' => 'https://openrouter.ai/api/v1', 'model' => 'fixture/model', 'api_key' => ''];
ob_start(); include __DIR__ . '/../assets/modules/ai_assistant_settings.php'; $moduleHtml = ob_get_clean();
check(str_contains($moduleHtml, 'Настройки сохранены') && Capsule::table('system_settings')->where('setting_name', 'ai_assistant_api_key')->value('setting_value') === 'secret-fixture', 'manager settings save preserves key with empty input');
$_POST = []; $_SERVER['REQUEST_METHOD'] = 'GET';
// Durable jobs: each request/process performs only one model or CMS step.
$jobs = new EvolutionCMS\AiAssistant\Services\JobService();
$jobConfig = $articleConfig;
$jobConfig['max_iterations'] = 30;
$ai = new AiService($jobConfig);
$createTool = ['id' => 'durable_create', 'type' => 'function', 'function' => ['name' => 'create_resource', 'arguments' => '{"pagetitle":"Durable draft"}']];
Http::swap(new Factory());
Http::fake(['*' => Http::sequence()
    ->push(['choices' => [['message' => ['role' => 'assistant', 'tool_calls' => [$createTool], 'reasoning_details' => [['type' => 'text', 'text' => 'metadata']]]]]])
    ->push(['choices' => [['message' => ['role' => 'assistant', 'content' => 'Draft saved']]]])]);
$job = $jobs->enqueue(1, 'fixture-session', str_repeat('a', 24), 'Create draft', $ai->beginJob('Create draft'));
check($job->mode === 'browser', 'missing worker selects AJAX fallback');
check($jobs->enqueue(1, 'other-session', str_repeat('a', 24), 'duplicate', [])->id === $job->id, 'submission retry is idempotent');
check($jobs->enqueue(1, 'other-session', str_repeat('b', 24), 'second task', [])->id === $job->id, 'one active task across manager tabs');
$executed = 0;
$executor = function ($name, $args) use ($resources, &$executed) {
    $executed++; $created = $resources->create($args);
    return ['success' => true, 'id' => $created->id];
};
$job = $jobs->advance($job, $ai, $executor);
check($executed === 0 && count($job->state['pending']) === 1, 'provider response persisted before mutation');
$lock = $jobs::lock('job-' . $job->id);
$jobs->advance($job, $ai, $executor);
check($executed === 0, 'concurrent step cannot execute a locked job');
$jobs::unlock($lock);
// Recreate service and model, as after PHP process exit / browser reload.
$job = (new EvolutionCMS\AiAssistant\Services\JobService())->advance(EvolutionCMS\AiAssistant\Models\Job::find($job->id), new AiService($jobConfig), $executor);
check($executed === 1 && count($job->state['actions']) === 1, 'fresh process resumes saved tool call');
$job = $jobs->advance($job, new AiService($jobConfig), $executor);
$jobs->advance($job, $ai, $executor);
check($job->status === 'completed' && $executed === 1, 'completed job cannot replay resource creation');
check(count(Http::recorded(fn($r) => isset($r['messages'][2]['reasoning_details']) && ($r['messages'][3]['tool_call_id'] ?? '') === 'durable_create')) === 1, 'job retains reasoning metadata and tool result across steps');
check(count($jobs->history(1)) === 2, 'durable conversation history survives session loss');
$jobs::heartbeat(1); $jobs::heartbeat(2);
check($jobs::workerStatus()['available'], 'worker detected through persisted heartbeat');
$workerJob = $jobs->enqueue(2, 'session2', str_repeat('c',24), 'Worker task', $ai->beginJob('Worker task'));
check($workerJob->mode === 'worker', 'available worker selects background queue');
$workerJob->status = 'applying'; $workerJob->save();
$workerJob = $jobs->advance($workerJob, $ai, $executor);
check($workerJob->status === 'needs_review' && $executed === 1, 'interrupted mutation requires review and is never blindly replayed');
$ownerController = new EvolutionCMS\AiAssistant\Controllers\ApiController();
check($ownerController->getJob($workerJob->id)->getStatusCode() === 404, 'job details restricted to submitting manager user');
$mine = $jobs->enqueue(1, 'fixture-session', str_repeat('d',24), 'Queued', $ai->beginJob('Queued'));
check($ownerController->stepJob($mine->id)->getStatusCode() === 409, 'browser cannot execute a worker-owned job');
check($ownerController->clearHistory()->getStatusCode() === 409, 'active job prevents history being cleared');
$jobs->cancel($mine);
check($mine->fresh()->status === 'cancelled', 'queued task can be cancelled without mutations');
Illuminate\Support\Facades\DB::table('ai_assistant_settings')->where('key', 'worker_heartbeat_1')->update(['value' => (string)(time()-421)]);
check(!$jobs::workerStatus()['available'], 'stale heartbeat switches new jobs to fallback');
$anthropicConfig = $jobConfig; $anthropicConfig['provider'] = 'anthropic'; $anthropicConfig['providers']['anthropic']['api_key'] = 'fixture';
Http::swap(new Factory());
Http::fake(['*' => Http::sequence()->push(['content' => [['type' => 'tool_use', 'id' => 'toolu_job', 'name' => 'get_resource', 'input' => ['id' => 1]]]])->push(['content' => [['type' => 'text', 'text' => 'Done']]])]);
$anthropicAi = new AiService($anthropicConfig);
$anthropicJob = $jobs->enqueue(3, 'session3', str_repeat('e',24), 'Anthropic', $anthropicAi->beginJob('Anthropic'));
for ($i=0;$i<3;$i++) $anthropicJob = $jobs->advance($anthropicJob, $anthropicAi, fn() => ['success' => true]);
check($anthropicJob->status === 'completed', 'Anthropic durable job reconstructs tool conversation');
$policyConfig = $jobConfig; $policyConfig['actions']['edit_resources'] = false;
// Runtime controller still enforces policy; fake executor checks are separate from that path.
$jobState = $ai->beginJob('Mutation exception');
$jobState['pending'] = [['id'=>'interrupt', 'name'=>'create_resource', 'arguments'=>[]]];
$interrupted = $jobs->enqueue(4, 'session4', str_repeat('f',24), 'Interrupted', $jobState);
$interrupted = $jobs->advance($interrupted, $ai, function () { throw new RuntimeException('secret-provider-payload'); });
check($interrupted->status === 'needs_review' && !str_contains($interrupted->error, 'secret-provider-payload'), 'mutation exception preserves uncertainty without exposing secrets');

$retryState = $ai->beginJob('Provider retry');
$retryJob = $jobs->enqueue(5, 'session5', str_repeat('g',24), 'Retry', $retryState);
Http::swap(new Factory()); Http::fake(['*' => Http::response(['error'=>['message'=>'private']], 429)]);
$retryJob = $jobs->advance($retryJob, $ai, fn() => []);
check($retryJob->status === 'failed' && $retryJob->state['retryable'] && str_contains($retryJob->error, 'HTTP 429'), 'provider failure can be retried with safe HTTP diagnostics');
$jobs->retry($retryJob);
Http::swap(new Factory()); Http::fake(['*' => Http::response(['choices'=>[['message'=>['role'=>'assistant','content'=>'Recovered']]]])]);
$retryJob = $jobs->advance($retryJob, $ai, fn() => []);
check($retryJob->status === 'completed' && $retryJob->state['content'] === 'Recovered', 'retry resumes same saved conversation');
$refused = false;
try { $jobs->retry($interrupted); } catch (RuntimeException $e) { $refused = true; }
check($refused, 'uncertain CMS mutation cannot use AI retry');
check(!$jobs::workerStatus(99)['available'], 'one administrator heartbeat cannot route other users to an absent worker');

require __DIR__ . '/opencode_go.php';
require __DIR__ . '/resource_versions.php';
require __DIR__ . '/documents.php';
require __DIR__ . '/mcp.php';
require __DIR__ . '/mcp_oauth.php';
echo "OK: $checks checks, PHP " . PHP_VERSION . "\n";
// Remove only the isolated test directory.
$app['files']->deleteDirectory($testRoot);
