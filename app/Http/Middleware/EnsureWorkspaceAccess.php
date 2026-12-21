<?php

namespace App\Http\Middleware;

use App\Authorization\RolePermissions;
use App\Enums\Permission;
use App\Models\Workspace;
use App\Realtime\Realtime;
use App\Realtime\TicketChannels;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class EnsureWorkspaceAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $workspace = $request->route('workspace');

        if (! $workspace instanceof Workspace) {
            $workspace = is_string($workspace)
                ? Workspace::query()->where('slug', $workspace)->first()
                : null;
            abort_unless($workspace instanceof Workspace, 404);
            $request->route()->setParameter('workspace', $workspace);
        }

        $user = $request->user();
        $role = $user->isSuperAdmin() ? null : $workspace->roleOf($user);

        abort_unless($user->isSuperAdmin() || $role !== null, 403, 'You are not a member of this workspace.');
        abort_unless($user->isSuperAdmin() || $role->can(Permission::AccessDesk), 403, 'Customers use the support portal, not the agent desk.');

        $request->attributes->set('memberRole', $user->isSuperAdmin() ? 'super_admin' : $role);

        Inertia::share([
            'currentWorkspace' => [
                'id' => $workspace->id,
                'name' => $workspace->name,
                'slug' => $workspace->slug,
            ],
            'memberRole' => $user->isSuperAdmin() ? 'super_admin' : $role->value,
            // What the UI may offer. The server still checks every action.
            'permissions' => $user->isSuperAdmin()
                ? array_map(fn (Permission $permission) => $permission->value, Permission::cases())
                : RolePermissions::valuesFor($role),
            // Live ticket activity this member may receive (routes/channels.php re-checks on subscribe).
            'ticketChannels' => fn () => Realtime::enabled() ? TicketChannels::forMember($user, $workspace) : [],
        ]);

        return $next($request);
    }
}
