<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Billing\Modules;
use App\Domain\Billing\SchoolModules;
use App\Domain\Tenancy\TenantManager;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 'module:finance': routes of an add-on the school must have. Runs after
 * 'tenant' and 'subscribed'.
 *
 * 403, not 402: the apps read 402 as "the subscription lapsed, renew it", and
 * renewing would not open this. Unlike 'subscribed' it stops superadmins too,
 * so support cannot create records in a school that does not have the module.
 * No tenant is refused as well (fail closed).
 */
class EnsureModuleEnabled
{
    public function __construct(
        private readonly TenantManager $tenancy,
        private readonly SchoolModules $modules,
    ) {}

    public function handle(Request $request, Closure $next, string $module): Response
    {
        $school = $this->tenancy->current();

        if ($school !== null && $this->modules->enabled($school, $module)) {
            return $next($request);
        }

        $name = Modules::NAMES[$module] ?? $module;

        return response()->json([
            'success' => false,
            'message' => ($school ? "{$school->name} does not have" : 'Choose a school that has')." the {$name} module. Ask Elimu Pass to add it.",
            'module_required' => $module,
        ], 403);
    }
}
