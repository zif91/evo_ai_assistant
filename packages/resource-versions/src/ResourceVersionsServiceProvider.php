<?php
namespace EvolutionCMS\ResourceVersions;

use EvolutionCMS\Models\SiteContent;
use EvolutionCMS\Models\SiteTmplvarContentvalue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

class ResourceVersionsServiceProvider extends \EvolutionCMS\ServiceProvider
{
    public function boot(): void
    {
        Route::prefix('resource-versions')->middleware([Auth::class])->group(static function () {
            Route::get('/{id}', [Controller::class, 'index'])->where('id', '[0-9]+');
            Route::post('/{id}/restore', [Controller::class, 'restore'])->where('id', '[0-9]+');
        });
        $capture = static function ($resource, string $reason): void {
            if (!History::$formSaving && !History::$restoring && (int) $resource->id > 0
                && DB::table('site_content')->where('id', $resource->id)->where('deleted', 0)->exists()) {
                (new History())->capture((int) $resource->id, $reason);
            }
        };
        SiteContent::updating(static fn($r) => $capture($r, 'before_model_save'));
        SiteContent::updated(static fn($r) => $capture($r, 'model_saved'));
        SiteContent::created(static fn($r) => $capture($r, 'created'));
        $tvCapture = static function ($tv, string $reason): void {
            if (!History::$formSaving && !History::$restoring
                && DB::table('site_content')->where('id', $tv->contentid)->where('deleted', 0)->exists()) {
                (new History())->capture((int) $tv->contentid, $reason);
            }
        };
        SiteTmplvarContentvalue::saving(static fn($tv) => $tvCapture($tv, 'before_tv_save'));
        SiteTmplvarContentvalue::saved(static fn($tv) => $tvCapture($tv, 'tv_saved'));
        SiteTmplvarContentvalue::deleting(static fn($tv) => $tvCapture($tv, 'before_tv_delete'));
        SiteTmplvarContentvalue::deleted(static fn($tv) => $tvCapture($tv, 'tv_deleted'));
    }
}
