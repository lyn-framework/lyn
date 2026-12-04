<?php

declare(strict_types=1);

namespace Lyn\Laravel\Http;

use Illuminate\Http\Response;
use Lyn\Dev\Hmr;
use Lyn\Project;

/**
 * GET /_lyn/hmr (development only): a fingerprint of the .lyn sources, the Blade views and public/ stylesheets.
 * Open pages poll it; Lyn pages update in place when it changes, other pages reload.
 */
final class HmrController
{
    public function __invoke(Project $project): Response
    {
        $result = (new Hmr($project, public_path(), [resource_path('views')]))->response();
        return new Response($result->body, $result->status, $result->headers);
    }
}
