<?php

namespace EvolutionCMS\Mcp;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;

final class Installer
{
    public function install(): void
    {
        if (!Schema::hasTable('mcp_operations')) {
            Schema::create('mcp_operations', static function (Blueprint $t) {
                $t->engine = 'InnoDB';
                $t->bigIncrements('id');
                $t->unsignedInteger('user_id');
                $t->string('operation_id', 80);
                $t->char('request_hash', 64);
                $t->string('tool', 60);
                $t->longText('result');
                $t->timestamp('created_at');
                $t->unique(['user_id','operation_id']);
            });
        }
        if (!Schema::hasTable('mcp_changes')) {
            Schema::create('mcp_changes', static function (Blueprint $t) {
                $t->engine = 'InnoDB';
                $t->bigIncrements('id');
                $t->unsignedInteger('resource_id')->index();
                $t->unsignedInteger('user_id');
                $t->string('tool', 60);
                $t->string('operation_id', 80);
                $t->longText('before')->nullable();
                $t->longText('after');
                $t->timestamp('created_at');
            });
        }
        if (!Schema::hasTable('mcp_mutex')) {
            Schema::create('mcp_mutex', static function (Blueprint $t) {
                $t->engine = 'InnoDB';
                $t->unsignedInteger('id')->primary();
            });
        }
        DB::table('mcp_mutex')->insertOrIgnore(['id' => 1]);
        $this->network();
        evo()->clearCache('full');
        DB::table('system_settings')->updateOrInsert(['setting_name' => 'mcp_installed_version'], ['setting_value' => Protocol::VERSION]);
    }
    private function network(): void
    {
        if (!Schema::hasTable('mcp_oauth_clients')) {
            Schema::create('mcp_oauth_clients', static function (Blueprint $t) {
                $t->engine = 'InnoDB';
                $t->string('id', 80)->primary();
                $t->text('issuer');
                $t->string('name', 100);
                $t->text('redirect_uris');
                $t->unsignedBigInteger('created_at');
            });
        }
        if (!Schema::hasTable('mcp_oauth_grants')) {
            Schema::create('mcp_oauth_grants', static function (Blueprint $t) {
                $t->engine = 'InnoDB';
                $t->string('id', 43)->primary();
                $t->unsignedInteger('user_id')->index();
                $t->string('client_id', 80);
                $t->text('issuer');
                $t->text('resource');
                $t->text('scopes');
                $t->text('roots');
                $t->unsignedBigInteger('created_at');
                $t->unsignedBigInteger('revoked_at')->nullable();
            });
        }
        if (!Schema::hasTable('mcp_oauth_codes')) {
            Schema::create('mcp_oauth_codes', static function (Blueprint $t) {
                $t->engine = 'InnoDB';
                $t->char('hash', 64)->primary();
                $t->string('grant_id', 43)->index();
                $t->text('redirect_uri');
                $t->string('challenge', 43);
                $t->unsignedBigInteger('expires_at')->index();
                $t->unsignedBigInteger('used_at')->nullable();
            });
        }
        if (!Schema::hasTable('mcp_oauth_tokens')) {
            Schema::create('mcp_oauth_tokens', static function (Blueprint $t) {
                $t->engine = 'InnoDB';
                $t->char('hash', 64)->primary();
                $t->string('grant_id', 43)->index();
                $t->string('kind', 8);
                $t->unsignedBigInteger('expires_at')->index();
                $t->unsignedBigInteger('used_at')->nullable();
            });
        }
        if (!Schema::hasTable('mcp_http_sessions')) {
            Schema::create('mcp_http_sessions', static function (Blueprint $t) {
                $t->engine = 'InnoDB';
                $t->char('hash', 64)->primary();
                $t->string('grant_id', 43)->index();
                $t->string('phase', 12);
                $t->string('protocol', 16);
                $t->unsignedBigInteger('expires_at')->index();
            });
        }
        if (!Schema::hasTable('mcp_rate_limits')) {
            Schema::create('mcp_rate_limits', static function (Blueprint $t) {
                $t->engine = 'InnoDB';
                $t->char('bucket', 64)->primary();
                $t->unsignedBigInteger('expires_at')->index();
                $t->unsignedInteger('hits');
            });
        }
        foreach (['mcp_http_enabled' => '0','mcp_public_url' => '','mcp_allowed_scopes' => '["read"]','mcp_roots' => '[]'] as $key => $value) {
            if (!DB::table('system_settings')->where('setting_name', $key)->exists()) {
                DB::table('system_settings')->insert(['setting_name' => $key,'setting_value' => $value]);
            }
        }
        DB::table('site_modules')->updateOrInsert(['name' => 'Evolution MCP Settings'], ['description' => 'Configure HTTPS/OAuth access and revoke grants','modulecode' => "require EVO_CORE_PATH . 'custom/packages/evolution-mcp/assets/settings.php';",'disabled' => 0]);
        $providers = EVO_CORE_PATH.'custom/config/app/providers';
        if (!is_dir($providers) && !mkdir($providers, 0755, true) && !is_dir($providers)) {
            throw new \RuntimeException('Cannot register MCP provider');
        }
        $loader = $providers.'/McpServiceProvider.php';
        $code = "<?php\nrequire_once dirname(__DIR__, 3) . '/packages/evolution-mcp/bootstrap.php';\nreturn \\EvolutionCMS\\Mcp\\McpServiceProvider::class;\n";
        if (is_file($loader)) {
            if (file_get_contents($loader) !== $code) {
                throw new \RuntimeException('Provider filename already in use');
            }
            return;
        }
        $temp = tempnam($providers, 'mcp-');
        try {
            if ($temp === false || realpath(dirname($temp)) !== realpath($providers)
                || file_put_contents($temp, $code) !== strlen($code) || !chmod($temp, 0644) || !rename($temp, $loader)) {
                throw new \RuntimeException('Cannot register MCP provider');
            }
        } finally {
            if ($temp !== false && is_file($temp)) {
                unlink($temp);
            }
        }
    }

}
