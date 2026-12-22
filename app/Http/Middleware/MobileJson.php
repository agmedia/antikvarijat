<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class MobileJson
{
    public function handle(Request $request, Closure $next): Response
    {
        if (!$request->is('api/mobile', 'api/mobile/*')) {
            return $next($request);
        }

        $request->headers->set('Accept', 'application/json');
        $locale = $request->getPreferredLanguage(['hr', 'en']) ?: 'hr';
        app()->setLocale($locale);
        $private = $request->is('api/mobile/auth/*', 'api/mobile/profile*', 'api/mobile/addresses*',
            'api/mobile/cart*', 'api/mobile/checkout*', 'api/mobile/payments*', 'api/mobile/shipping*',
            'api/mobile/orders*', 'api/mobile/favorites*', 'api/mobile/follows*', 'api/mobile/searches*',
            'api/mobile/notifications*', 'api/mobile/devices*');
        $english = $locale === 'en';
        if ($private && !$request->secure() && !app()->environment('testing')) {
            $response = response()->json([], 403);
        } elseif ($private && !$request->isMethodSafe() && (!$request->isJson() && $request->getContent() !== '')) {
            $response = response()->json([], 415);
        } elseif ($private && ($request->isMethodSafe() ?
            array_diff(array_keys($request->query()), ['page', 'perPage', 'limit', 'q']) : $request->query())) {
            $response = response()->json([], 400);
        } else {
            $response = $next($request);
        }

        $status = $response->getStatusCode();
        if ($status >= 400 && !$request->attributes->get('mobile.publicError')) {
            $errors = [
                400 => ['invalid_request', 'Neispravan zahtjev.', 'Invalid request.'],
                401 => ['unauthenticated', 'Potrebna je prijava.', 'Sign in to continue.'],
                403 => ['forbidden', 'Pristup nije dopušten.', 'Access denied.'],
                404 => ['not_found', 'Traženi sadržaj nije pronađen.', 'The requested content was not found.'],
                405 => ['method_not_allowed', 'Metoda nije dopuštena.', 'Method not allowed.'],
                409 => ['conflict', 'Podaci su se promijenili.', 'The data has changed.'],
                415 => ['json_required', 'Potreban je JSON.', 'JSON is required.'],
                422 => ['validation_failed', 'Provjerite unesene podatke.', 'Please check the submitted data.'],
                429 => ['rate_limited', 'Previše zahtjeva. Pokušajte ponovno za minutu.', 'Too many requests. Try again in a minute.'],
            ];
            $error = $errors[$status] ?? ['unavailable', 'Zahtjev trenutačno nije moguće obraditi.', 'The request cannot be processed right now.'];
            $json = ['message' => $error[$english ? 2 : 1]];
            if ($private) {
                $json['code'] = $error[0];
            }
            if ($status === 422 && $response instanceof JsonResponse) {
                $json += array_intersect_key($response->getData(true), array_flip(['errors', 'code']));
            }
            if ($response instanceof JsonResponse) {
                $response->setData($json);
            } else {
                $response = response()->json($json, $status);
            }
        }
        $response->headers->set('Content-Language', $locale);
        $response->setVary('Accept-Language', false);
        if ($private || !$request->isMethodSafe() || $status >= 400) {
            $response->headers->set('Cache-Control', 'private, no-store');
        }

        return $response;
    }
}
