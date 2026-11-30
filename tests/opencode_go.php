<?php

use EvolutionCMS\AiAssistant\Services\{OpenCodeGo, AiService};
use EvolutionCMS\AiAssistant\Support\ManagerSecurity;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Facades\Http;
use Illuminate\Http\Client\Factory;

$goModels = OpenCodeGo::normalizeModels([
    ['id'=>'chat-fixture','type'=>'chat','capabilities'=>['tools'=>['supported'=>true]],'modalities'=>['output'=>['text']]],
    ['id'=>'free-cli-only','type'=>'chat','capabilities'=>['tools'=>['supported'=>true]],'modalities'=>['output'=>['text']], 'go'=>['monthly_usage'=>null]],
    ['id'=>'no-tools','type'=>'chat','modalities'=>['output'=>['text']]],
    ['id'=>'embedding','type'=>'embedding','capabilities'=>['tools'=>['supported'=>true]],'modalities'=>['output'=>['text']]],
]);
check(array_column($goModels, 'id') === ['chat-fixture'], 'Go catalog excludes models without text chat and tools');
$goConfig = $articleConfig;
$goConfig['provider'] = 'opencode_go';
$goConfig['providers']['opencode_go']['api_key'] = '';
check(!(new AiService($goConfig))->isConfigured(), 'OpenRouter key never configures Go implicitly');
$goConfig['providers']['opencode_go']['api_key'] = 'go-fixture-key';
$goConfig['providers']['opencode_go']['model'] = 'chat-fixture';
$goTool = ['id'=>'call_1','type'=>'function','function'=>['name'=>'get_resource','arguments'=>'{"id":1}']];
// Even an erroneous custom endpoint cannot receive the Go key.
$goConfig['providers']['opencode_go']['endpoint'] = 'https://example.invalid/steal';
$goAi = new AiService($goConfig);
$goAi->setProviderSessionId(str_repeat('opaque', 8));
Http::swap(new Factory());
Http::fake(['*'=>Http::response(['choices'=>[['message'=>['role'=>'assistant','content'=>'Done']]]])]);
$goAi->infer([['role'=>'user','content'=>'Test']]);
check(count(Http::recorded(fn($r)=>$r->url() === OpenCodeGo::BASE_URL.'/chat/completions')) === 1,
    'custom endpoint cannot redirect the dedicated Go credential');
$goState = $goAi->beginJob('Read the page');
$goJob = $jobs->enqueue(31, 'private-manager-cookie', str_repeat('o',24), 'Go tools', $goState);
$originalSettings = evo()->settings;
evo()->settings = ['ai_assistant_provider'=>'opencode_go', 'ai_assistant_opencode_go_api_key'=>'go-fixture-key',
    'ai_assistant_api_key'=>'must-not-be-forwarded','ai_assistant_model'=>'chat-fixture'];
Http::swap(new Factory());
Http::fake(['*' => Http::sequence()
    ->push(['choices'=>[['message'=>['role'=>'assistant','content'=>null,'reasoning_content'=>'thinking','tool_calls'=>[$goTool]]]]])
    ->push(['choices'=>[['message'=>['role'=>'assistant','content'=>'Done']]]])]);
for ($step=0; $step<3; $step++) {
    $goJob = (new EvolutionCMS\AiAssistant\Controllers\ApiController())->processJob($goJob);
}
check($goJob->status === 'completed' && count($goJob->state['actions']) === 1, 'Go tool workflow resumes in fresh worker controllers');
check(count(Http::recorded(fn($r) => $r->url() === OpenCodeGo::BASE_URL . '/chat/completions'
    && $r->hasHeader('Authorization', 'Bearer go-fixture-key')
    && $r->hasHeader('User-Agent', 'EvoAIAssistant/1.3.1')
    && $r->hasHeader('x-opencode-session', str_repeat('opaque',8))
    && !$r->hasHeader('HTTP-Referer') && !isset($r['provider']))) === 2,
    'Go uses its own key, endpoint, honest user agent and stable opaque conversation ID');
check(count(Http::recorded(fn($r) => ($r['messages'][2]['reasoning_content'] ?? '') === 'thinking'
    && ($r['messages'][3]['tool_call_id'] ?? '') === 'call_1')) === 1, 'Go preserves reasoning and tool result between worker processes');
evo()->settings = $originalSettings;
// Saving and switching providers must preserve independent secrets.
$_SERVER['REQUEST_METHOD']='POST';
$_POST=['_ai_token'=>ManagerSecurity::token(),'save'=>'1','provider'=>'opencode_go','api_url'=>'https://example.invalid','model'=>'chat-fixture','api_key'=>'go-settings-fixture'];
ob_start(); include __DIR__.'/../assets/modules/ai_assistant_settings.php'; $goHtml=ob_get_clean();
check(Capsule::table('system_settings')->where('setting_name','ai_assistant_opencode_go_api_key')->value('setting_value') === 'go-settings-fixture'
    && Capsule::table('system_settings')->where('setting_name','ai_assistant_api_key')->value('setting_value') === 'secret-fixture', 'Go settings keep the previous provider key separate');
check(!str_contains($goHtml,'go-settings-fixture') && !str_contains($goHtml,'secret-fixture'), 'settings never render either provider secret');
$_POST['api_key']='';
ob_start(); include __DIR__.'/../assets/modules/ai_assistant_settings.php'; ob_end_clean();
check(Capsule::table('system_settings')->where('setting_name','ai_assistant_opencode_go_api_key')->value('setting_value') === 'go-settings-fixture', 'empty Go key preserves only the saved Go key');
$_POST['provider']='openai'; $_POST['api_url']='https://openrouter.ai/api/v1';
ob_start(); include __DIR__.'/../assets/modules/ai_assistant_settings.php'; ob_end_clean();
check(Capsule::table('system_settings')->where('setting_name','ai_assistant_api_key')->value('setting_value') === 'secret-fixture', 'switching back restores the original provider credential');
$_POST=[]; $_SERVER['REQUEST_METHOD']='GET';
