<?php
namespace EvolutionCMS\ResourceVersions;

final class Access
{
    public static function token(): string
    {
        return $_SESSION['resource_versions_csrf'] ??= bin2hex(random_bytes(32));
    }

    public static function resource(int $id): void
    {
        if (!evo()->hasPermission('edit_document', 'mgr')) throw new \RuntimeException('Нет права редактирования ресурсов.');
        $permissions = new \EvolutionCMS\Legacy\Permissions();
        $permissions->user = (int) $_SESSION['mgrInternalKey'];
        $permissions->role = (int) $_SESSION['mgrRole'];
        $permissions->document = $id;
        if (!$permissions->checkPermissions()) throw new \RuntimeException('Нет доступа к этому ресурсу.');
    }
}
