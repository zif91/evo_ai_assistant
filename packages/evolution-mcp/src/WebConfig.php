<?php

namespace EvolutionCMS\Mcp;

use Illuminate\Support\Facades\DB;

final class WebConfig
{
    public static function validUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (!$parts || !filter_var($url, FILTER_VALIDATE_URL) || str_contains($url, '\\')
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return false;
        }
        $path = $parts['path'] ?? '';
        if (!str_ends_with($path, '/evolution-mcp') || preg_match('~(?:^|/)(?:\.|\.\.)(?:/|$)|//|%(?:2e|2f|5c)~i', $path)) {
            return false;
        }
        return $parts['scheme'] === 'https' || ($parts['scheme'] === 'http'
            && in_array($parts['host'], ['localhost','127.0.0.1','[::1]'], true));
    }

    /** Only a proposal in the admin form. A protected POST explicitly pins the address. */
    public static function suggestedUrl(string $site): string
    {
        $url = rtrim($site, '/').'/evolution-mcp';
        return self::validUrl($url) ? $url : '';
    }

    public static function validScopes(mixed $scopes): bool
    {
        if (!is_array($scopes) || !array_is_list($scopes) || !$scopes) {
            return false;
        }
        foreach ($scopes as $scope) {
            if (!in_array($scope, Principal::SCOPES, true)) {
                return false;
            }
        }
        return !in_array('restore', $scopes, true) || in_array('edit', $scopes, true);
    }

    /** Only an explicitly empty field means all permitted sections. */
    public static function parseRoots(mixed $text): array
    {
        if (!is_string($text) || strlen($text) > 500) {
            throw new ToolError('invalid_request', 'Укажите ID разделов через запятую.');
        }
        if (trim($text) === '') {
            return [];
        }
        $roots = [];
        foreach (explode(',', $text) as $raw) {
            $id = filter_var(trim($raw), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false || !ctype_digit(trim($raw))) {
                throw new ToolError('invalid_request', 'Каждый ID раздела должен быть положительным целым числом.');
            }
            $roots[] = $id;
        }
        return array_values(array_unique($roots));
    }

    public static function get(): array
    {
        $settings = DB::table('system_settings')->whereIn('setting_name', ['mcp_http_enabled','mcp_public_url','mcp_allowed_scopes','mcp_roots'])->pluck('setting_value', 'setting_name');
        $url = rtrim((string)($settings['mcp_public_url'] ?? ''), '/');
        $parts = parse_url($url);
        $scopes = json_decode($settings['mcp_allowed_scopes'] ?? 'null');
        $roots = json_decode($settings['mcp_roots'] ?? 'null');
        $valid = self::validUrl($url) && self::validScopes($scopes) && is_array($roots)
            && !array_filter($roots, static fn ($id) => !is_int($id) || $id < 1);
        $origin = $parts ? ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '') : '';
        $basePath = $parts['path'] ?? '';
        return ['enabled' => $valid && ($settings['mcp_http_enabled'] ?? '0') === '1','url' => $url,'origin' => $origin,'resource' => $url.'/mcp','issuer' => $url.'/oauth','scopes' => self::validScopes($scopes) ? $scopes : ['read'],'roots' => is_array($roots) ? $roots : [],
            'resource_metadata' => $origin.'/.well-known/oauth-protected-resource'.$basePath.'/mcp',
            'authorization_metadata' => $origin.'/.well-known/oauth-authorization-server'.$basePath.'/oauth'];
    }

    public static function save(string $url, mixed $scopes, array $roots): void
    {
        if (!self::validUrl($url)) {
            throw new ToolError('invalid_request', 'Проверьте адрес сайта. Нужен полный HTTPS-адрес с окончанием /evolution-mcp.');
        }
        if (!self::validScopes($scopes)) {
            throw new ToolError('invalid_scope', 'Выберите права. Для восстановления версий нужно также редактирование.');
        }
        if ($roots && DB::table('site_content')->whereIn('id', $roots)->where('deleted', 0)->count() !== count($roots)) {
            throw new ToolError('invalid_request', 'Один из выбранных разделов удалён или отсутствует.');
        }
        DB::transaction(static function () use ($url, $scopes, $roots) {
            $previous = DB::table('system_settings')->where('setting_name', 'mcp_public_url')->lockForUpdate()->value('setting_value');
            $enabled = DB::table('system_settings')->where('setting_name', 'mcp_http_enabled')->value('setting_value');
            if ($previous !== $url || $enabled !== '1') {
                DB::table('mcp_oauth_grants')->whereNull('revoked_at')->update(['revoked_at' => time()]);
            }
            foreach (['mcp_public_url' => $url,'mcp_allowed_scopes' => json_encode(array_values(array_unique($scopes)), JSON_THROW_ON_ERROR),'mcp_roots' => json_encode($roots, JSON_THROW_ON_ERROR),'mcp_http_enabled' => '1'] as $key => $value) {
                DB::table('system_settings')->where('setting_name', $key)->update(['setting_value' => $value]);
            }
        });
    }

    public static function disable(): void
    {
        DB::transaction(static function () {
            DB::table('system_settings')->where('setting_name', 'mcp_public_url')->lockForUpdate()->first();
            DB::table('system_settings')->where('setting_name', 'mcp_http_enabled')->update(['setting_value' => '0']);
            DB::table('mcp_oauth_grants')->whereNull('revoked_at')->update(['revoked_at' => time()]);
        });
    }

    public static function csrf(): string
    {
        return $_SESSION['evolution_mcp_csrf'] ??= bin2hex(random_bytes(32));
    }

    public static function validCsrf(mixed $token): bool
    {
        return is_string($token) && isset($_SESSION['evolution_mcp_csrf']) && hash_equals($_SESSION['evolution_mcp_csrf'], $token);
    }

    public static function manager(): ?int
    {
        if (empty($_SESSION['mgrValidated']) || empty($_SESSION['mgrInternalKey'])) {
            return null;
        }
        $id = (int)$_SESSION['mgrInternalKey'];
        try {
            (new Principal($id))->run(fn () => null);
            return $id;
        } catch (\Throwable $e) {
            return null;
        }
    }

    public static function escape(mixed $value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
