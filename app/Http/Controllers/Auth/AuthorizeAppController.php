<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Passport\Client;
use Laravel\Passport\Scope;

/**
 * Passport's consent screen, shown when an app such as an MCP client asks
 * to act for the signed-in person. AppServiceProvider points Passport's
 * authorization view here.
 */
class AuthorizeAppController extends Controller
{
    /**
     * @param  array{client: Client, user: User, scopes: array<int, Scope>, request: Request, authToken: string}  $parameters
     */
    public function show(array $parameters): Response
    {
        $client = $parameters['client'];

        return Inertia::render('public/authorize', [
            'title' => __('api.authorize.title', ['app' => $client->name]),
            'clientName' => $client->name,
            'email' => $parameters['user']->email,
            'scopes' => collect($parameters['scopes'])->map(fn (Scope $scope): string => $scope->description)->values(),
            'redirectUri' => $parameters['request']->query('redirect_uri', $client->redirect_uris[0] ?? null),
            'clientId' => $client->id,
            'authToken' => $parameters['authToken'],
            'csrfToken' => csrf_token(),
            'urls' => [
                'approve' => route('passport.authorizations.approve'),
                'deny' => route('passport.authorizations.deny'),
            ],
        ]);
    }
}
