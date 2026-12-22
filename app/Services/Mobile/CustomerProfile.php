<?php

namespace App\Services\Mobile;

use App\Helpers\Country;
use App\Models\User;
use Illuminate\Validation\Rule;

final class CustomerProfile
{
    /** Web stores the complete street line in address and the country in state. */
    private const DETAIL_FIELDS = [
        'firstName' => 'fname',
        'lastName' => 'lname',
        'phone' => 'phone',
        'zip' => 'zip',
        'city' => 'city',
        'country' => 'state',
        'company' => 'company',
        'oib' => 'oib',
    ];

    public static function rules(bool $delivery = false): array
    {
        $optional = $delivery ? 'required' : 'nullable';

        return [
            'firstName' => ['required', 'string', 'max:90'],
            'lastName' => ['required', 'string', 'max:90'],
            'email' => ['required', 'string', 'email:rfc', 'max:191'],
            'phone' => [$optional, 'string', 'max:40'],
            'street' => [$optional, 'required_with:houseNumber', 'string', 'max:165'],
            'houseNumber' => [$optional, 'required_with:street', 'string', 'max:24'],
            'zip' => [$optional, 'string', 'max:20'],
            'city' => [$optional, 'string', 'max:100'],
            'country' => [$optional, 'string', 'max:100', Rule::in(Country::list()->pluck('name')->all())],
            'company' => ['nullable', 'required_with:oib', 'string', 'max:191'],
            'oib' => ['nullable', 'required_with:company', 'string', 'max:32'],
        ];
    }

    public static function details(array $input): array
    {
        $attributes = [];
        foreach (self::DETAIL_FIELDS as $field => $column) {
            if (array_key_exists($field, $input)) {
                $attributes[$column] = $input[$field] ?? '';
            }
        }
        if (array_key_exists('street', $input) || array_key_exists('houseNumber', $input)) {
            $attributes['address'] = trim(($input['street'] ?? '').' '.($input['houseNumber'] ?? ''));
            $attributes['house_number'] = $input['houseNumber'] ?? null;
        }

        return $attributes;
    }

    public static function present(User $user): array
    {
        $details = $user->details;
        $street = trim((string) $details->address);
        $number = (string) $details->house_number;
        if ($number !== '' && substr($street, -strlen($number) - 1) === ' '.$number) {
            $street = substr($street, 0, -strlen($number) - 1);
        } elseif (preg_match('/^(.+)\s+(\d+[\p{L}\d\/-]*|bb)$/iu', $street, $matches)) {
            // Old web addresses have no structured number. Leave ambiguous lines intact.
            [, $street, $number] = $matches;
        } else {
            $number = '';
        }

        $profile = [
            'id' => (int) $user->id,
            'name' => (string) $user->name,
            'email' => $user->email,
            'emailVerified' => $user->hasVerifiedEmail(),
            'street' => $street,
            'houseNumber' => $number,
        ];
        foreach (self::DETAIL_FIELDS as $field => $column) {
            $profile[$field] = (string) $details->{$column};
        }

        return $profile;
    }
}
