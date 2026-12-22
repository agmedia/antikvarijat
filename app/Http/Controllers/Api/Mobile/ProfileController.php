<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Exceptions\MobileException;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Mobile\CustomerProfile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class ProfileController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return response()->json(['profile' => CustomerProfile::present($request->user())]);
    }

    public function update(Request $request): JsonResponse
    {
        $input = $request->json()->all();
        if (is_string($input['email'] ?? null)) {
            $input['email'] = mb_strtolower($input['email']);
        }
        $rules = CustomerProfile::rules();
        foreach (['firstName', 'lastName', 'email'] as $field) {
            $rules[$field][] = 'sometimes';
        }
        $rules['email'][] = Rule::unique('users')->ignore($request->user()->id);
        $rules['password'] = ['sometimes', 'required', 'string', 'max:1024'];
        $data = Validator::make($input, $rules)->validate();

        return DB::transaction(function () use ($request, $data) {
            $user = User::lockForUpdate()->findOrFail($request->user()->id);
            if (isset($data['email']) && mb_strtolower($data['email']) !== mb_strtolower($user->email)) {
                if (! Hash::check($data['password'] ?? '', $user->password)) {
                    throw new MobileException('password_required', 'Unesite trenutnu lozinku.', 422, 'Enter your current password.');
                }
                $user->email = mb_strtolower($data['email']);
            }
            $changedEmail = $user->isDirty('email');
            $details = $user->details;
            $details->fill(CustomerProfile::details($data))->save();
            if (isset($data['firstName']) || isset($data['lastName'])) {
                $user->name = trim($details->fname.' '.$details->lname);
            }
            $user->save();

            return response()->json(['profile' => CustomerProfile::present($user), 'loginRequired' => $changedEmail]);
        });
    }
}
