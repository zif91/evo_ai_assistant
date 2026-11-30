<?php
namespace EvolutionCMS\ResourceVersions;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;

final class Installer
{
    public function install(): void
    {
        if (!Schema::hasTable('resource_versions')) {
            Schema::create('resource_versions', static function (Blueprint $t) {
                $t->engine = 'InnoDB';
                $t->bigIncrements('id');
                $t->unsignedInteger('resource_id')->index();
                $t->char('hash', 64);
                $t->longText('snapshot');
                $t->unsignedInteger('user_id')->nullable();
                $t->string('reason', 40);
                $t->timestamp('created_at');
            });
        }
        $plugin = ['description' => '1.0.0 — History of resource fields and TV values',
            'plugincode' => "require MODX_BASE_PATH . 'core/custom/packages/resource-versions/assets/plugin.php';", 'disabled' => 0];
        $existing = DB::table('site_plugins')->where('name', 'Resource Versions')->first();
        if ($existing) {
            $id = $existing->id;
            DB::table('site_plugins')->where('id', $id)->update($plugin);
        } else {
            $id = DB::table('site_plugins')->insertGetId(['name' => 'Resource Versions'] + $plugin);
        }
        DB::table('site_plugin_events')->where('pluginid', $id)->delete();
        foreach (['OnBeforeDocFormSave', 'OnDocFormSave', 'OnDocFormRender'] as $name) {
            $event = DB::table('system_eventnames')->where('name', $name)->value('id');
            if (!$event) throw new \RuntimeException('Missing Evolution event: ' . $name);
            DB::table('site_plugin_events')->insert(['pluginid' => $id, 'evtid' => $event, 'priority' => 100]);
        }
        $providers = EVO_CORE_PATH . 'custom/config/app/providers';
        if (!is_dir($providers) && !mkdir($providers, 0755, true) && !is_dir($providers)) throw new \RuntimeException('Cannot create provider directory');
        $loader = "<?php\nrequire_once dirname(__DIR__, 3) . '/packages/resource-versions/bootstrap.php';\nreturn \\EvolutionCMS\\ResourceVersions\\ResourceVersionsServiceProvider::class;\n";
        if (file_put_contents($providers . '/ResourceVersionsServiceProvider.php', $loader, LOCK_EX) === false) throw new \RuntimeException('Cannot register provider');
        evo()->clearCache('full');
    }
}
