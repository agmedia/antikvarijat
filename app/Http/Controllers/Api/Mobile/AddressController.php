<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Http\Controllers\Controller;
use App\Services\Mobile\CustomerProfile;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class AddressController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $request->validate(['page' => 'sometimes|integer|between:1,10000']);
        $page = $this->addresses($request)->orderByDesc('id')->simplePaginate(20);

        return response()->json([
            'items' => $page->getCollection()->map(fn ($address) => $this->present($address)),
            'page' => $page->currentPage(),
            'hasMore' => $page->hasMorePages(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $id = DB::table('customer_addresses')->insertGetId($data + [
            'user_id' => $request->user()->id,
            'created_at' => now(),
        ]);

        return response()->json(['address' => $this->present($this->find($request, $id))], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $this->find($request, $id);
        $this->addresses($request)->where('id', $id)->update($this->validated($request));

        return response()->json(['address' => $this->present($this->find($request, $id))]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        abort_unless($this->addresses($request)->where('id', $id)->delete(), 404);

        return response()->json(['deleted' => true]);
    }

    private function addresses(Request $request): Builder
    {
        return DB::table('customer_addresses')->where('user_id', $request->user()->id);
    }

    private function find(Request $request, int $id): object
    {
        $address = $this->addresses($request)->where('id', $id)->first();
        abort_unless($address, 404);

        return $address;
    }

    private function validated(Request $request): array
    {
        $rules = CustomerProfile::rules(true) + ['label' => ['nullable', 'string', 'max:60']];
        $data = Validator::make($request->json()->all(), $rules)->validate();
        $row = ['updated_at' => now()];
        foreach ($rules as $key => $rule) {
            $row[Str::snake($key)] = $data[$key] ?? null;
        }

        return $row;
    }

    private function present(object $address): array
    {
        $item = ['id' => (int) $address->id];
        foreach (['label', 'first_name', 'last_name', 'email', 'phone', 'street', 'house_number',
            'zip', 'city', 'country', 'company', 'oib'] as $column) {
            $item[Str::camel($column)] = $address->{$column};
        }

        return $item;
    }
}
