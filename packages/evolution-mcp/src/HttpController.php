<?php

namespace EvolutionCMS\Mcp;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class HttpController
{
    private function json(array|object $body, int $status = 200, array $headers = []): \Illuminate\Http\JsonResponse
    {
        if (is_array($body) && ($body['jsonrpc'] ?? null) === '2.0' && isset($body['error']) && !is_int($body['id'] ?? null) && !is_string($body['id'] ?? null)) {
            unset($body['id']);
        }
        return response()->json($body, $status)->withHeaders($headers + ['Cache-Control' => 'no-store','Pragma' => 'no-cache','X-Content-Type-Options' => 'nosniff']);
    }
    private function settings(): array
    {
        $config = WebConfig::get();
        if (!$config['enabled']) {
            throw new ToolError('disabled', 'HTTPS MCP is not configured or disabled');
        }return $config;
    }
    private function error(ToolError $error, int $status = 400): \Illuminate\Http\JsonResponse
    {
        return $this->json(['error' => $error->reason,'error_description' => $error->getMessage()], $status);
    }
    private function throttle(Request $request, string $category, int $limit): void
    {
        $bucket = hash('sha256', $category.'|'.(string)$request->server('REMOTE_ADDR', 'unknown').'|'.intdiv(time(), 60));
        DB::table('mcp_rate_limits')->insertOrIgnore(['bucket' => $bucket,'expires_at' => time() + 120,'hits' => 0]);
        DB::table('mcp_rate_limits')->where('bucket', $bucket)->increment('hits');
        if ((int)DB::table('mcp_rate_limits')->where('bucket', $bucket)->value('hits') > $limit) {
            throw new ToolError('rate_limited', 'Too many requests; retry after one minute');
        }
        DB::table('mcp_rate_limits')->where('expires_at', '<', time())->delete();
    }
    public function resourceMetadata(): \Illuminate\Http\JsonResponse
    {
        try {
            $c = $this->settings();
            return $this->json(['resource' => $c['resource'],'resource_name' => 'Evolution CMS','authorization_servers' => [$c['issuer']],'scopes_supported' => $c['scopes'],'bearer_methods_supported' => ['header']]);
        } catch (ToolError $e) {
            return $this->error($e, 404);
        }
    }
    public function authorizationMetadata(): \Illuminate\Http\JsonResponse
    {
        try {
            $c = $this->settings();
            return $this->json(['issuer' => $c['issuer'],'authorization_endpoint' => $c['issuer'].'/authorize','token_endpoint' => $c['issuer'].'/token','registration_endpoint' => $c['issuer'].'/register','revocation_endpoint' => $c['issuer'].'/revoke','response_types_supported' => ['code'],'grant_types_supported' => ['authorization_code','refresh_token'],'token_endpoint_auth_methods_supported' => ['none'],'code_challenge_methods_supported' => ['S256'],'scopes_supported' => $c['scopes'],'authorization_response_iss_parameter_supported' => true,'client_id_metadata_document_supported' => false]);
        } catch (ToolError $e) {
            return $this->error($e, 404);
        }
    }
    public function register(Request $request): \Illuminate\Http\JsonResponse
    {
        try {
            $c = $this->settings();
            $this->throttle($request, 'register', 20);
            if (strlen($request->getContent()) > 16384) {
                throw new ToolError('invalid_request', 'Registration body too large');
            }$body = json_decode($request->getContent(), true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($body)) {
                throw new ToolError('invalid_request', 'Expected JSON object');
            }return $this->json((new OAuth($c))->register($body), 201);
        } catch (ToolError $e) {
            return $this->error($e, $e->reason === 'rate_limited' ? 429 : 400);
        } catch (\JsonException $e) {
            return $this->error(new ToolError('invalid_request', 'Invalid JSON'));
        }
    }
    public function token(Request $request): \Illuminate\Http\JsonResponse
    {
        try {
            $c = $this->settings();
            $this->throttle($request, 'token', 60);
            if (strlen($request->getContent()) > 16384) {
                throw new ToolError('invalid_request', 'Token body too large');
            }$body = $request->request->all();
            $result = (new OAuth($c))->exchange($body);
            return $this->json($result, isset($result['error']) ? 400 : 200);
        } catch (ToolError $e) {
            return $this->error($e, $e->reason === 'rate_limited' ? 429 : 400);
        }
    }
    public function revoke(Request $request): \Illuminate\Http\JsonResponse
    {
        try {
            $c = $this->settings();
            $this->throttle($request, 'revoke', 60);
            $token = $request->input('token');
            $client = $request->input('client_id');
            if (!is_string($token) || strlen($token) > 1000 || ($client !== null && !is_string($client))) {
                throw new ToolError('invalid_request', 'Invalid token');
            }(new OAuth($c))->revoke($token, $client);
            return $this->json((object)[]);
        } catch (ToolError $e) {
            return $this->error($e, $e->reason === 'rate_limited' ? 429 : 400);
        }
    }

    public function authorize(Request $request): \Illuminate\Http\Response
    {
        try {
            $c = $this->settings();
            $oauth = new OAuth($c);
            $auth = $oauth->authorization($request->isMethod('post') ? $request->request->all() : $request->query->all());
            $user = WebConfig::manager();
            $escape = [WebConfig::class,'escape'];
            if (!$user) {
                $manager = substr($c['url'], 0, -strlen('evolution-mcp')).(defined('MGR_DIR') ? MGR_DIR : 'manager').'/';
                return $this->html('<h1>Войдите в Evolution</h1><p>Для подключения подтвердите доступ своей учётной записью менеджера.</p><p><a href="'.$escape($manager).'" target="_blank" rel="noopener noreferrer">Открыть менеджер в новой вкладке</a></p><p>После входа вернитесь сюда и обновите страницу.</p>');
            }
            if ($request->isMethod('post')) {
                if (!WebConfig::validCsrf($request->input('_mcp_token'))) {
                    throw new ToolError('invalid_request', 'CSRF: refresh the consent page');
                }
                if ($request->input('decision') === 'deny') {
                    return $this->html('', 302, ['Location' => $oauth->callback($auth, ['error' => 'access_denied'])]);
                }
                if ($request->input('decision') !== 'allow') {
                    throw new ToolError('invalid_request', 'Confirm the selected permissions.');
                }
                $scopes = $request->input('granted_scopes', []);
                if (!is_array($scopes)) {
                    throw new ToolError('invalid_scope', 'Invalid granted scopes');
                }
                $roots = WebConfig::parseRoots($request->input('roots', ''));
                return $this->html('', 302, ['Location' => $oauth->authorize($auth, $user, $scopes, $roots)]);
            }
            $body = '<h1>Доступ к сайту через MCP</h1><p>Приложение <strong>'.$escape($auth['client']->name).'</strong> запрашивает доступ к Evolution.</p><p>Адрес возврата: '.$escape(parse_url($auth['query']['redirect_uri'], PHP_URL_HOST)).'. Название приложения указано его разработчиком.</p><form method="post"><input type="hidden" name="_mcp_token" value="'.$escape(WebConfig::csrf()).'">';
            foreach (['client_id','redirect_uri','response_type','code_challenge','code_challenge_method','resource','scope','state'] as $name) {
                if (isset($auth['query'][$name])) {
                    $body .= '<input type="hidden" name="'.$name.'" value="'.$escape($auth['query'][$name]).'">';
                }
            }
            $labels = ['read' => 'Читать страницы и историю','edit' => 'Создавать и изменять страницы и TV','publish' => 'Публиковать и снимать с публикации','trash' => 'Перемещать в корзину и возвращать','restore' => 'Восстанавливать сохранённые версии (нужно также редактирование)'];
            foreach ($auth['requested'] as $scope) {
                $body .= '<label><input type="checkbox" name="granted_scopes[]" value="'.$scope.'" '.($scope === 'read' ? 'checked' : '').'> '.$escape($labels[$scope]).'</label>';
            }
            $body .= '<p>Выдавайте только нужные права. Правка опубликованной страницы меняет её живое содержимое. Подтверждение отдельных действий настраивается в MCP-клиенте.</p><label>Корневые страницы (ID через запятую)<input name="roots" value="'.$escape(implode(',', $c['roots'])).'"></label><p>Пустое поле — разделы, разрешённые администратором сайта, и обычные права вашей роли.</p><button name="decision" value="allow">Разрешить выбранное</button> <button name="decision" value="deny" class="secondary">Отказать</button></form>';
            // Chromium also checks form-action on the redirect after the consent POST.
            // Use only the origin of the callback already matched to the registered client.
            $callback = parse_url($auth['query']['redirect_uri']);
            if (!preg_match('/^[a-zA-Z0-9.\-:\[\]]+$/D', $callback['host'])) {
                throw new ToolError('invalid_request', 'Invalid callback host');
            }
            $origin = $callback['scheme'].'://'.$callback['host'].(isset($callback['port']) ? ':'.$callback['port'] : '');
            return $this->html($body, 200, [], $origin);
        } catch (ToolError $e) {
            return $this->html('<h1>Подключение не выполнено</h1><p>'.WebConfig::escape($e->getMessage()).'</p>', 400);
        }
    }

    private function html(string $body, int $status = 200, array $headers = [], string $callbackOrigin = ''): \Illuminate\Http\Response
    {
        $html = '<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Evolution MCP</title><style>body{font:15px/1.6 system-ui;background:#f6f7f9;color:#252b38;padding:32px 16px}main{max-width:640px;margin:auto;background:white;padding:28px;border:1px solid #e2e5ec;border-radius:12px}h1{font-size:24px}label{display:block;margin:14px 0}input:not([type=checkbox]){display:block;padding:8px;width:95%;border:1px solid #ccd1da;border-radius:6px}button{padding:10px 14px;border:0;border-radius:7px;background:#7137d5;color:#fff;cursor:pointer}.secondary{background:#e8eaf0;color:#252b38}p{overflow-wrap:anywhere}</style></head><body><main>'.$body.'</main></body></html>';
        $formAction = trim("'self' ".$callbackOrigin);
        return response($html, $status)->withHeaders($headers + ['Content-Type' => 'text/html; charset=utf-8','Cache-Control' => 'no-store','Referrer-Policy' => 'no-referrer','X-Frame-Options' => 'DENY','X-Content-Type-Options' => 'nosniff','Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; form-action $formAction; base-uri 'none'; frame-ancestors 'none'"]);
    }

    public function mcp(Request $request): \Illuminate\Http\Response|\Illuminate\Http\JsonResponse
    {
        try {
            $c = $this->settings();
            $this->throttle($request, 'mcp', 180);
        } catch (ToolError $e) {
            return $this->error($e, $e->reason === 'disabled' ? 404 : 429);
        }
        $origin = $request->header('Origin');
        if ($origin !== null && !in_array($origin, [$c['origin'],'https://chatgpt.com','https://chat.openai.com'], true)) {
            return $this->error(new ToolError('forbidden_origin', 'Origin is not allowed'), 403);
        }
        if ($request->isMethod('options')) {
            return response('', 204)->withHeaders(['Allow' => 'POST, DELETE, OPTIONS','Access-Control-Allow-Origin' => $origin ?? $c['origin'],'Access-Control-Allow-Headers' => 'Authorization, Content-Type, Accept, MCP-Protocol-Version, MCP-Session-Id, Mcp-Method, Mcp-Name','Access-Control-Allow-Methods' => 'POST, DELETE, OPTIONS','Access-Control-Expose-Headers' => 'MCP-Session-Id, WWW-Authenticate']);
        }
        $auth = $request->header('Authorization', '');
        try {
            if (!preg_match('/^Bearer ([A-Za-z0-9_-]+)$/D', $auth, $m)) {
                throw new ToolError('invalid_token', 'OAuth access token required');
            }$identity = (new OAuth($c))->authenticate($m[1]);
        } catch (ToolError $e) {
            return $this->json(['error' => 'invalid_token'], 401, ['WWW-Authenticate' => 'Bearer resource_metadata="'.$c['resource_metadata'].'", error="invalid_token"']);
        }
        $session = $request->header('MCP-Protocol-Version') === '2026-07-28' ? null : $request->header('MCP-Session-Id');
        $stored = null;
        if ($session !== null) {
            $stored = DB::table('mcp_http_sessions')->where('hash', OAuth::hash($session))->where('grant_id', $identity['grant_id'])->where('expires_at', '>', time())->first();
            if (!$stored) {
                return $this->error(new ToolError('session_not_found', 'Reinitialize the MCP session'), 404);
            }
        }
        if ($request->isMethod('delete')) {
            if ($stored) {
                DB::table('mcp_http_sessions')->where('hash', $stored->hash)->delete();
            }return response('', 204)->header('Cache-Control', 'no-store');
        }
        if (!$request->isMethod('post')) {
            return $this->json(['error' => 'method_not_allowed'], 405, ['Allow' => 'POST, DELETE, OPTIONS']);
        }
        if (strtolower(trim(explode(';', $request->header('Content-Type', ''))[0])) !== 'application/json') {
            return $this->error(new ToolError('invalid_request', 'Use application/json'), 415);
        }
        $accept = $request->header('Accept', '');
        if (!str_contains($accept, 'application/json') || !str_contains($accept, 'text/event-stream')) {
            return $this->error(new ToolError('invalid_request', 'Accept must include application/json and text/event-stream'), 406);
        }
        $raw = $request->getContent();
        if (strlen($raw) > Protocol::MAX_MESSAGE) {
            return $this->error(new ToolError('invalid_request', 'Message exceeds 2 MiB'), 413);
        }
        $body = json_decode($raw);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return $this->json(['jsonrpc' => '2.0','id' => null,'error' => ['code' => -32700,'message' => 'Parse error']], 400);
        }
        if (!$body instanceof \stdClass) {
            return $this->json(['jsonrpc' => '2.0','id' => null,'error' => ['code' => -32600,'message' => 'Invalid request']], 400);
        }
        $method = $body->method ?? null;
        $modern = $body->params->_meta->{'io.modelcontextprotocol/protocolVersion'} ?? null;
        $version = $request->header('MCP-Protocol-Version');
        if ($modern !== null || $version === '2026-07-28') {
            if ($version !== $modern || $request->header('Mcp-Method') !== $method || (in_array($method, ['tools/call','resources/read','prompts/get'], true) && $request->header('Mcp-Name') !== ($body->params->name ?? $body->params->uri ?? null))) {
                return $this->json(['jsonrpc' => '2.0','id' => $body->id ?? null,'error' => ['code' => -32020,'message' => 'Missing or mismatched MCP request metadata headers']], 400);
            }
        } elseif ($method !== 'initialize' && !$stored) {
            return $this->error(new ToolError('session_required', 'Initialize the legacy MCP session first'), 400);
        }
        if ($stored && $modern === null && $version !== null && $version !== $stored->protocol) {
            return $this->error(new ToolError('invalid_request', 'Protocol version differs from the initialized session'), 400);
        }
        if ($version !== null && !in_array($version, Protocol::VERSIONS, true)) {
            return $this->json(['jsonrpc' => '2.0','id' => $body->id ?? null,'error' => ['code' => -32022,'message' => 'Unsupported protocol version','data' => ['supported' => Protocol::VERSIONS,'requested' => $version]]], 400);
        }
        if ($method === 'tools/call' && is_string($body->params->name ?? null) && isset(Catalog::definitions()[$body->params->name])) {
            $scope = Catalog::definitions()[$body->params->name]['scope'];
            if (!in_array($scope, $identity['principal']->scopes, true)) {
                return $this->json(['error' => 'insufficient_scope'], 403, ['WWW-Authenticate' => 'Bearer resource_metadata="'.$c['resource_metadata'].'", error="insufficient_scope", scope="'.$scope.'"']);
            }
        }
        $protocol = new Protocol($identity['principal'], new Content($identity['principal']));
        if ($stored) {
            $protocol->restoreLegacyPhase($stored->phase);
        }
        $level = ob_get_level();
        ob_start();
        try {
            $reply = $protocol->handle($raw);
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
        $headers = [];
        if ($method === 'initialize' && isset($reply['result']['protocolVersion'])) {
            $session = OAuth::random();
            DB::table('mcp_http_sessions')->insert(['hash' => OAuth::hash($session),'grant_id' => $identity['grant_id'],'phase' => $protocol->legacyPhase(),'protocol' => $reply['result']['protocolVersion'],'expires_at' => time() + 86400]);
            $headers['MCP-Session-Id'] = $session;
        } elseif ($stored) {
            DB::table('mcp_http_sessions')->where('hash', $stored->hash)->update(['phase' => $protocol->legacyPhase(),'expires_at' => time() + 86400]);
        }
        if ($reply === null) {
            return response('', 202)->header('Cache-Control', 'no-store');
        }
        if (strlen(json_encode($reply)) > Protocol::MAX_MESSAGE) {
            return $this->json(['jsonrpc' => '2.0','id' => $reply['id'] ?? null,'error' => ['code' => -32603,'message' => 'Response exceeds limit; read smaller content chunks']], 200);
        }
        $status = isset($reply['error']) ? ($reply['error']['code'] === -32601 ? 404 : 400) : 200;
        return $this->json($reply, $status, $headers);
    }
}
