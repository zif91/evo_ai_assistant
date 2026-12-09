<?php

namespace EvolutionCMS\Mcp;

use Illuminate\Support\Facades\Route;

final class McpServiceProvider extends \EvolutionCMS\ServiceProvider
{
    public function boot(): void
    {
        Route::middleware([Boundary::class])->group(static function () {
            $config = WebConfig::get();
            $resourcePath = parse_url($config['resource'], PHP_URL_PATH) ?: '/evolution-mcp/mcp';
            $issuerPath = parse_url($config['issuer'], PHP_URL_PATH) ?: '/evolution-mcp/oauth';
            Route::get('/.well-known/oauth-protected-resource'.$resourcePath, [HttpController::class,'resourceMetadata']);
            Route::get('/.well-known/oauth-authorization-server'.$issuerPath, [HttpController::class,'authorizationMetadata']);
            Route::prefix('evolution-mcp')->group(static function () {
                Route::match(['GET','POST','DELETE','OPTIONS'], 'mcp', [HttpController::class,'mcp']);
                Route::get('oauth/.well-known/oauth-authorization-server', [HttpController::class,'authorizationMetadata']);
                Route::post('oauth/register', [HttpController::class,'register']);
                Route::match(['GET','POST'], 'oauth/authorize', [HttpController::class,'authorize']);
                Route::post('oauth/token', [HttpController::class,'token']);
                Route::post('oauth/revoke', [HttpController::class,'revoke']);
            });
        });
    }
}
