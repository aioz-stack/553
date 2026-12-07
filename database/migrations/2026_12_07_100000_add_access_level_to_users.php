<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * users.access_level: a readable rank of the account in the hierarchy, e.g. "1 - Super Admin"
 * … "6 - Player", so the table itself shows who sits where. It is derived from role (and the
 * agent level for agents) and kept in step by the User and Agent models; it grants nothing —
 * authorization still reads role, abilities and policies.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('access_level', 40)->nullable()->after('role')->index();
        });

        User::query()->with('agent')->orderBy('id')->each(fn (User $user) => $user->syncAccessLevel());
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['access_level']);
            $table->dropColumn('access_level');
        });
    }
};
