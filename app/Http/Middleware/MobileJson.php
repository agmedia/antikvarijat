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
        $request->headers->set('Accept', 'application/json');
        $response = $next($request);
        $status = $response->getStatusCode();

        // Keep validation fields and HTTP headers, but never expose exception details.
        if ($response instanceof JsonResponse && $status >= 400 && $status !== 422) {
            $messages = [
                404 => 'Traženi sadržaj nije pronađen.',
                429 => 'Previše zahtjeva. Pokušajte ponovno za minutu.',
            ];
            $response->setData(['message' => $messages[$status] ?? 'Zahtjev trenutačno nije moguće obraditi.']);
        }

        return $response;
    }
}
