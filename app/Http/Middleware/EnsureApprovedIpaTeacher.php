<?php

namespace App\Http\Middleware;

use App\Services\SchoolAccessService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureApprovedIpaTeacher
{
    public function __construct(
        private SchoolAccessService $schoolAccess
    ) {}

    public function handle(
        Request $request,
        Closure $next
    ): Response {
        abort_unless(
            $request->user()
                && $this->schoolAccess->isAuthorizedIpaTeacher($request->user()),
            403,
            'Fitur ini hanya tersedia bagi Guru IPA yang telah disetujui.'
        );

        return $next($request);
    }
}
