<?php

namespace App\Http\Middleware;

use App\Models\Branch;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Limits the store reviewer account to the routes below. Any other route, including ones added later,
 * is refused until it is listed here. Before listing a route, check that it cannot return or change
 * anything belonging to a real student for this account.
 */
class ConfineReviewer
{
    private const ALLOWED = [
        'POST api/auth/logout',
        'GET api/user/profile',
        'PUT api/user/class',

        // Limited to the demo branch and class
        'GET api/branches',
        'GET api/classes',
        'GET api/class/members',
        'GET api/timetables',
        'GET api/announcements',
        'GET api/notes',

        // The account's own records
        'GET api/attendance',
        'POST api/attendance',
        'PATCH api/attendance/{id}',
        'POST api/attendance/{id}/reset',
        'PATCH api/attendance/{id}/log',
        'DELETE api/attendance/log/{logId}',
        'DELETE api/attendance/{id}',

        // No personal data
        'GET api/mess',
        'GET api/mess/menu',
        'POST api/feedback',

        // Limited to demo content by SeparatesDemoContent
        'GET api/lost-and-found',
        'POST api/lost-and-found',
        'GET api/lost-and-found/{id}',
        'PUT api/lost-and-found/{id}/resolve',
        'DELETE api/lost-and-found/{id}',
        'GET api/lost-and-found/{id}/comments',
        'POST api/lost-and-found/{id}/comments',
        'DELETE api/lost-and-found/comments/{id}',
        'POST api/lost-and-found/{id}/report',
        'GET api/marketplace',
        'POST api/marketplace',
        'GET api/marketplace/my-listings',
        'GET api/marketplace/{id}',
        'PATCH api/marketplace/{id}/status',
        'DELETE api/marketplace/{id}',
        'POST api/marketplace/{id}/report',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (!$user?->isReviewer()) {
            return $next($request);
        }

        $route = $request->method() . ' ' . $request->route()->uri();

        if (!in_array($route, self::ALLOWED, true) || $user->courseClass?->branch?->code !== Branch::DEMO_CODE) {
            return response()->json(['message' => 'This is not available in the review account.'], 403);
        }

        // Uploads go to public storage, so the shared account may not add files to it.
        if ($request->allFiles() !== []) {
            return response()->json(['message' => 'Photo uploads are turned off in the review account. Please post without a photo.'], 403);
        }

        return $next($request);
    }
}
