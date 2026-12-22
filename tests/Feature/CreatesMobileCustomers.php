<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\CheckoutAccountService;
use Illuminate\Support\Facades\DB;

trait CreatesMobileCustomers
{
    protected function createMobileCustomerTables(): void
    {
        config(['hashing.bcrypt.rounds' => 4]);

        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        foreach ([
            '2014_10_12_000000_create_users_table' => 'CreateUsersTable',
            '2014_10_12_100000_create_password_resets_table' => 'CreatePasswordResetsTable',
            '2014_10_12_200000_add_two_factor_columns_to_users_table' => 'AddTwoFactorColumnsToUsersTable',
            '2019_12_14_000001_create_personal_access_tokens_table' => 'CreatePersonalAccessTokensTable',
            '2020_01_02_223800_create_bouncer_tables' => 'CreateBouncerTables',
            '2020_01_02_223901_create_user_details_table' => 'CreateUserDetailsTable',
        ] as $file => $class) {
            require_once database_path("migrations/$file.php");
            (new $class())->up();
        }
        (require database_path('migrations/2026_12_22_100000_create_customer_addresses_and_favorites.php'))->up();
    }

    protected function customer(string $email = 'ana@example.test'): User
    {
        return app(CheckoutAccountService::class)->create([
            'fname' => 'Ana', 'lname' => 'Anić', 'email' => $email, 'address' => 'Ilica 1a',
        ], 'sigurna-lozinka');
    }

    protected function tokenFor(User $user): array
    {
        return ['Authorization' => 'Bearer '.$user->createToken('biblos-mobile', ['mobile'])->plainTextToken];
    }
}
