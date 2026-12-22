<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Http\Controllers\Controller;
use App\Models\ProductReview;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class SubmitReviewController extends Controller
{
    private const CODE_LIFETIME = 600;
    private const CODE_ATTEMPTS = 5;

    public function __invoke(Request $request, int $id, RateLimiter $limiter): JsonResponse
    {
        $bypass = app()->environment(['local', 'testing']) && config('services.recaptcha.bypass_local', true);
        abort_unless($bypass || $request->secure(), 403);
        abort_unless($request->isJson(), 415);

        // Only accept the JSON body. Email addresses and codes do not belong in URLs.
        $data = Validator::make($request->json()->all(), [
            'reviewer_name' => ['required', 'string', 'max:191'],
            'reviewer_email' => ['required', 'email:rfc', 'max:191'],
            'rating' => ['required', 'integer', 'between:1,5'],
            'title' => ['nullable', 'string', 'max:191'],
            'body' => ['required', 'string', 'min:10', 'max:5000'],
            'website' => ['nullable', 'max:0'],
            'code' => ['sometimes', 'required', 'string', 'regex:/\A[0-9]{6}\z/'],
        ])->validate();

        $email = mb_strtolower(trim($data['reviewer_email']));
        $code = DB::transaction(function () use ($request, $limiter, $id, $data, $email, $bypass) {
            // Lock the book even for the first review, when there is no review row to lock.
            $book = MobileBook::query()->whereKey($id)->select('id')->toBase()->lockForUpdate()->first();
            abort_unless($book, 404);
            abort_unless(Schema::hasTable('product_reviews'), 503);

            if (! $bypass) {
                $emailKey = hash('sha256', $email);
                $key = "mobile-review:code:$id:$emailKey";
                if (! isset($data['code'])) {
                    $this->limitMail($limiter, $request->ip(), $emailKey);

                    return $this->issueCode($key);
                }

                $this->verifyCode($key, $data['code']);
            }

            // Do not reveal whether someone has reviewed a book before verifying the address.
            $exists = ProductReview::query()
                ->where('product_id', $id)
                ->whereRaw('LOWER(reviewer_email) = ?', [$email])
                ->exists();
            if ($exists) {
                throw ValidationException::withMessages(['reviewer_email' => __('front.reviews.already_submitted')]);
            }

            ProductReview::query()->create([
                'product_id' => $id,
                'reviewer_name' => trim($data['reviewer_name']),
                'reviewer_email' => $email,
                'rating' => $data['rating'],
                'title' => trim((string) ($data['title'] ?? '')) ?: null,
                'body' => trim($data['body']),
                'locale' => app()->getLocale(),
                'status' => ProductReview::STATUS_PENDING,
                'is_verified_purchase' => false,
            ]);

            return null;
        });

        if ($code !== null) {
            $this->sendCode($email, $code);

            return response()->json(['status' => 'code_required'], 202);
        }

        Cache::forget('admin.notification_counts');

        return response()->json(['status' => 'pending'], 201);
    }

    private function limitMail(RateLimiter $limiter, string $ip, string $emailKey): void
    {
        foreach ([
            ["mobile-review:ip:$ip", 10, 600],
            ["mobile-review:resend:$emailKey", 1, 60],
            ["mobile-review:email:$emailKey", 3, 600],
        ] as [$key, $limit, $seconds]) {
            if ($limiter->hit($key, $seconds) > $limit) {
                abort(429, '', ['Retry-After' => max(1, $limiter->availableIn($key))]);
            }
        }
    }

    private function issueCode(string $key): string
    {
        $code = sprintf('%06d', random_int(0, 999999));
        abort_unless(Cache::put($key, [
            'digest' => $this->digest($key, $code),
            'remaining' => self::CODE_ATTEMPTS,
            'expires' => now()->timestamp + self::CODE_LIFETIME,
        ], self::CODE_LIFETIME), 503);

        return $code;
    }

    private function digest(string $key, string $code): string
    {
        $secret = config('app.key');
        abort_unless($secret, 503);

        return hash_hmac('sha256', "$key:$code", $secret);
    }

    private function verifyCode(string $key, string $code): void
    {
        $challenge = Cache::get($key);
        if ($challenge && ($ttl = $challenge['expires'] - now()->timestamp) > 0) {
            if (hash_equals($challenge['digest'], $this->digest($key, $code))) {
                abort_unless(Cache::forget($key), 503);

                return;
            }

            if (--$challenge['remaining'] > 0) {
                abort_unless(Cache::put($key, $challenge, $ttl), 503);
            } else {
                abort_unless(Cache::forget($key), 503);
            }
        }

        throw ValidationException::withMessages(['code' => app()->isLocale('en') ? 'Invalid or expired code.' : 'Kod nije ispravan ili je istekao.']);
    }

    private function sendCode(string $email, string $code): void
    {
        $message = new class extends Mailable {
            public function build(): self
            {
                if (app()->isLocale('en')) {
                    return $this->subject('Biblos – verify your email to post a review')
                        ->html("<p>Enter <strong>{$this->viewData['code']}</strong> in the Biblos app.</p>"
                            . '<p>This code expires in 10 minutes. Ignore this message if you did not request it.</p>');
                }
                return $this->subject('Biblos – potvrda e-mail adrese za komentar')
                    ->html("<p>U aplikaciju Biblos unesite kod <strong>{$this->viewData['code']}</strong>.</p>"
                        . '<p>Kod vrijedi 10 minuta. Ako niste zatražili kod, zanemarite ovu poruku.</p>');
            }
        };

        Mail::to($email)->send($message->with('code', $code));
    }
}
