<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('must_change_password')->default(false)->after('password');
        });

        // Administrators still on the first-boot password, so a session that
        // is already open is stopped too. Anyone else is caught at sign-in;
        // hashing against every account would make a large upgrade slow.
        DB::table('users')->where('is_admin', true)->orderBy('id')->get(['id', 'password'])
            ->filter(fn ($user) => password_verify(User::DEFAULT_PASSWORD, (string) $user->password))
            ->each(fn ($user) => DB::table('users')->where('id', $user->id)->update(['must_change_password' => true]));
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('must_change_password');
        });
    }
};
