<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Exceptions\MobileException;
use App\Http\Controllers\Controller;
use App\Models\Back\Catalog\Product\Product as AdminProduct;
use App\Models\Front\Catalog\Author;
use App\Models\Front\Catalog\Product;
use App\Models\MobileWatch;
use App\Models\User;
use App\Services\Mobile\Catalogue;
use App\Services\Mobile\WatchMatches;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

final class WatchController extends Controller
{
    private const OPTIONS = ['name' => 'nullable|string|max:100', 'notify' => 'sometimes|boolean'];

    public function index(Request $request): JsonResponse
    {
        $request->validate(['page' => 'sometimes|integer|between:1,10000']);
        $page = $this->owned($request)->latest('id')->simplePaginate(20);

        return response()->json([
            'items' => $page->getCollection()->map->present(),
            'page' => $page->currentPage(),
            'hasMore' => $page->hasMorePages(),
        ]);
    }

    public function books(Request $request, int $id, WatchMatches $matches): JsonResponse
    {
        $request->validate(['page' => 'sometimes|integer|between:1,10000']);
        $watch = $this->owned($request)->findOrFail($id);
        $page = $matches->books($watch)->simplePaginate(20);

        return response()->json([
            'books' => $page->getCollection()->map([MobileBook::class, 'card']),
            'hasMore' => $page->hasMorePages(),
        ]);
    }

    public function store(Request $request, WatchMatches $matches): JsonResponse
    {
        $input = $request->json()->all();
        $options = Validator::make($input, self::OPTIONS)->validate();
        [$type, $criteria] = $request->routeIs('api.mobile.searches.*')
            ? $this->search($input)
            : $this->follow($input);
        $identity = $criteria;
        if ($type === 'author') {
            $identity = $criteria['authorId'];
        } elseif ($type === 'anyEdition') {
            $identity = [$criteria['authorId'], mb_strtolower($criteria['title'])];
        } elseif ($type !== 'search') {
            $identity = $criteria['isbn'] ?? $criteria['bookId'];
        }
        $fingerprint = hash('sha256', $type.json_encode($identity, JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($request, $matches, $options, $type, $criteria, $fingerprint) {
            $user = User::lockForUpdate()->findOrFail($request->user()->id);
            $watch = $this->owned($request)->where('fingerprint', $fingerprint)->first();
            if ($watch) {
                return response()->json(['item' => $watch->present()]);
            }

            $watch = new MobileWatch($options + compact('type', 'criteria', 'fingerprint') + ['notify' => true]);
            $watch->user_id = $user->id;
            $watch->save();
            if ($watch->notify) {
                $matches->baseline($watch);
            }

            return response()->json(['item' => $watch->present()], 201);
        }, 3);
    }

    public function update(Request $request, int $id, WatchMatches $matches): JsonResponse
    {
        $options = Validator::make($request->json()->all(), self::OPTIONS)->validate();

        return DB::transaction(function () use ($request, $id, $options, $matches) {
            User::lockForUpdate()->findOrFail($request->user()->id);
            $watch = $this->owned($request)->findOrFail($id);
            $watch->update($options);
            if ($watch->wasChanged('notify')) {
                if ($watch->notify) {
                    $matches->baseline($watch);
                } else {
                    $this->forgetIfInactive($watch->user_id);
                }
            }

            return response()->json(['item' => $watch->present()]);
        });
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        return DB::transaction(function () use ($request, $id) {
            User::lockForUpdate()->findOrFail($request->user()->id);
            $this->owned($request)->findOrFail($id)->delete();
            $this->forgetIfInactive($request->user()->id);

            return response()->json(['deleted' => true]);
        });
    }

    private function forgetIfInactive(int $userId): void
    {
        if (! MobileWatch::where('user_id', $userId)->where('notify', true)->exists()) {
            DB::table('mobile_watch_books')->where('user_id', $userId)->delete();
        }
    }

    private function owned(Request $request): Builder
    {
        $operator = $request->routeIs('api.mobile.searches.*') ? '=' : '!=';

        return MobileWatch::where('user_id', $request->user()->id)->where('type', $operator, 'search');
    }

    private function search(array $input): array
    {
        $filters = Validator::make($input, ['filters' => 'required|array'])->validate()['filters'];
        $rules = Catalogue::rules($filters);
        $parsed = Validator::make($filters, $rules)->validate();
        $parsed = array_filter($parsed, static fn ($value) => $value !== null);
        if (array_diff_key($filters, $rules) || ! array_diff_key($parsed, ['sort' => true])) {
            throw new MobileException('invalid_filters', 'Odaberite valjane filtre za pretragu.', 422, 'Choose valid search filters.');
        }

        foreach ($parsed as $field => $value) {
            if (! in_array($field, ['q', 'category', 'sort'], true)) {
                $parsed[$field] = (int) $value;
            }
        }
        ksort($parsed);

        return ['search', $parsed];
    }

    private function follow(array $input): array
    {
        $data = Validator::make($input, [
            'type' => 'required|string|in:author,anyEdition,exactEdition,restock',
            'authorId' => 'required_if:type,author|integer|min:1',
            'bookId' => 'required_if:type,anyEdition,exactEdition,restock|integer|min:1',
        ])->validate();
        $type = $data['type'];
        if ($type === 'author') {
            $author = MobileBook::publicContributors(Author::query())->whereKey($data['authorId'])->firstOrFail(['id', 'title']);

            return [$type, ['authorId' => (int) $author->id, 'title' => $author->title]];
        }

        // Sold-out products are valid follow targets even though availability no longer lists them.
        $columns = ['id', 'name', 'author_id'];
        if ($type === 'exactEdition' && Schema::hasColumn('products', 'isbn')) {
            $columns[] = 'isbn';
        }
        $book = Product::query()->withoutGlobalScopes()->active()->where('name', '!=', '')
            ->whereKey($data['bookId'])->toBase()->first($columns);
        abort_unless($book, 404);
        $criteria = ['bookId' => (int) $book->id, 'title' => trim($book->name)];
        if ($type === 'anyEdition') {
            $criteria['authorId'] = (int) $book->author_id;
        } elseif ($type === 'exactEdition') {
            $isbn = AdminProduct::normalizeIsbn($book->isbn ?? null);
            if ($isbn && AdminProduct::isValidIsbn($isbn)) {
                $criteria['isbn'] = $isbn;
            }
        }

        return [$type, $criteria];
    }
}
