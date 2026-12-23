<?php

namespace App\Http\Middleware;

use App\Enums\Locale;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

/**
 * The request's locale: the signed-in user's own setting, else the browser's preference among the
 * app's languages, else Serbian. The SPA renders its own copy (vue-i18n); this only decides the
 * language of server-made text (messages, later notifications).
 */
class SetLocaleFromUser
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        $locale = $user instanceof User
            ? $user->locale->value
            : ($request->getPreferredLanguage(Locale::values()) ?? Locale::Sr->value);

        App::setLocale($locale);

        return $next($request);
    }
}
