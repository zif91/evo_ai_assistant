<?php

namespace EvolutionCMS\Mcp;

use Illuminate\Support\Facades\DB;

final class Storage
{
    public static function transactional(array $names): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            return;
        }
        $tables = array_map(fn ($name) => DB::connection()->getTablePrefix().$name, $names);
        $rows = DB::select('SELECT ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME IN ('.implode(',', array_fill(0, count($tables), '?')).')', [DB::connection()->getDatabaseName(),...$tables]);
        if (count($rows) !== count($tables) || array_filter($rows, fn ($row) => strtolower($row->engine) !== 'innodb')) {
            throw new ToolError('storage_unsafe', 'Transactional InnoDB tables are required; run installer and check table engines');
        }
    }
}
