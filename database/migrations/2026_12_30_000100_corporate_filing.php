<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Companies (ITR-6) and firms / LLPs (ITR-5) sign up with their own PAN.
 *  - users.entity_type: individual | company | firm (from the 4th letter of the PAN)
 *  - users.registration_no: CIN (company) / LLPIN (LLP)
 *  - filings.kind: same as the account; filings.business: all company / firm data (encrypted)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->string('entity_type', 20)->default('individual')->after('pan');
            $t->string('registration_no', 30)->nullable()->after('entity_type');
        });
        Schema::table('filings', function (Blueprint $t) {
            $t->string('kind', 20)->default('individual')->after('user_id');
            $t->longText('business')->nullable()->after('deductions');
        });
        // existing accounts: derive from the PAN
        foreach (['C' => 'company', 'F' => 'firm'] as $letter => $kind) {
            DB::table('users')->whereRaw('UPPER(SUBSTR(pan, 4, 1)) = ?', [$letter])->update(['entity_type' => $kind]);
        }
    }

    public function down(): void
    {
        Schema::table('filings', function (Blueprint $t) {
            $t->dropColumn(['kind', 'business']);
        });
        Schema::table('users', function (Blueprint $t) {
            $t->dropColumn(['entity_type', 'registration_no']);
        });
    }
};
