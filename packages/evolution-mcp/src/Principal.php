<?php

namespace EvolutionCMS\Mcp;

use Illuminate\Support\Facades\DB;

/** OS/SSH selects the identity. Tool arguments can never select a CMS user. */
final class Principal
{
    public const SCOPES = ['read','edit','publish','trash','restore'];

    public function __construct(public readonly int $userId, public readonly array $scopes = ['read'], public readonly array $roots = [])
    {
        if ($userId < 1 || array_diff($scopes, self::SCOPES) || !$scopes) {
            throw new \InvalidArgumentException('Choose a manager user and valid scopes');
        }
        foreach ($roots as $root) {
            if (!is_int($root) || $root < 1) {
                throw new \InvalidArgumentException('Root IDs must be positive integers');
            }
        }
    }

    public function run(callable $action): mixed
    {
        $user = DB::table('user_attributes')->where('internalKey', $this->userId)->first();
        if (!$user || !DB::table('users')->where('id', $this->userId)->exists() || empty($user->role)
            || !empty($user->blocked) || (int) ($user->blockeduntil ?? 0) > time()
            || ((int) ($user->blockedafter ?? 0) > 0 && (int) $user->blockedafter <= time())) {
            throw new ToolError('access_denied', 'Manager account is missing, blocked or revoked');
        }
        $role = DB::table('user_roles')->where('id', $user->role)->first();
        if (!$role) {
            throw new ToolError('access_denied', 'Manager role no longer exists');
        }
        $groups = DB::table('member_groups as m')->join('membergroup_access as a', 'a.membergroup', '=', 'm.user_group')->where('m.member', $this->userId)->pluck('a.documentgroup')->map(fn ($id) => (int)$id)->unique()->values()->all();
        $session = $_SESSION ?? [];
        $context = evo()->getContext();
        $_SESSION = ['mgrValidated' => true,'mgrInternalKey' => $this->userId,'mgrRole' => (int)$user->role,'mgrPermissions' => (array)$role,'mgrDocgroups' => $groups];
        evo()->setContext('mgr');
        try {
            return $action();
        } finally {
            $_SESSION = $session;
            evo()->setContext($context);
        }
    }

    public function scope(string $scope): void
    {
        if (!in_array($scope, $this->scopes, true)) {
            throw new ToolError('access_denied', "Scope $scope is not granted");
        }
    }

    public function permission(string $name): void
    {
        // Core::hasPermission() returns true unconditionally in CLI. Check the freshly loaded role instead.
        if ((int)($_SESSION['mgrRole'] ?? 0) !== 1 && empty($_SESSION['mgrPermissions'][$name])) {
            throw new ToolError('access_denied', "Manager permission $name is required");
        }
    }

    public function resource(int $id): void
    {
        $this->permission('edit_document');
        if ($this->roots) {
            $node = $id;
            $seen = [];
            $inside = false;
            while ($node > 0 && count($seen) < 1000 && !isset($seen[$node])) {
                if (in_array($node, $this->roots, true)) {
                    $inside = true;
                    break;
                }
                $seen[$node] = true;
                $node = (int) DB::table('site_content')->where('id', $node)->value('parent');
            }
            if (!$inside) {
                throw new ToolError('access_denied', 'Resource is outside the configured roots');
            }
        }
        $resource = DB::table('site_content')->where('id', $id)->first();
        if (!$resource) {
            throw new ToolError('not_found', 'Resource not found');
        }
        if (!(int)$resource->published) {
            $this->permission('view_unpublished');
        }
        if ((int)$resource->deleted) {
            $this->permission('delete_document');
        }
        if ((int)$_SESSION['mgrRole'] !== 1 && evo()->getConfig('use_udperms', 0) && (int)$resource->privatemgr) {
            $allowed = DB::table('document_groups')->where('document', $id)->whereIn('document_group', $_SESSION['mgrDocgroups'])->exists();
            if (!$allowed) {
                throw new ToolError('access_denied', 'Manager has no access to this resource');
            }
        }
    }

    public function parent(int $id): void
    {
        if ($id) {
            $this->resource($id);
            return;
        }
        if ($this->roots) {
            throw new ToolError('access_denied', 'Creating at site root is outside the configured roots');
        }
        if ((int)$_SESSION['mgrRole'] !== 1 && evo()->getConfig('use_udperms', 0) && !evo()->getConfig('udperms_allowroot', 0)) {
            throw new ToolError('access_denied', 'Manager cannot create at site root');
        }
    }
}
